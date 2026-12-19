<?php
/**
 * All SQL of the supplier synchronisation. Every write is a single guarded statement.
 *
 * Departures: a supplier snapshot is applied only if it is not older than the one stored
 * (supplier_version), so duplicated, late or reordered snapshots cannot move the mirror
 * backwards. The sellable capacity of a linked departure is
 *
 *     capacity = GREATEST(seats_reserved, held_by_us + available)
 *
 * held_by_us + available is "what this agency can sell": the seats the supplier holds for
 * us plus those still free in the shared pool - both from the SAME supplier moment, so the
 * figure stays right while our own holds move. GREATEST keeps the CHECK constraint
 * (seats_reserved <= capacity) true even while a local booking is waiting for its supplier
 * hold. The existing seat counter, reserve_seats() and every search query are unchanged:
 * when another agency sells seats, capacity shrinks and the date drops out of searches.
 *
 * Bookings: supplier_state changes are compare-and-swaps; a short lease
 * (supplier_lease_until) makes sure one process at a time talks to the supplier about a
 * booking; supplier_next_attempt_at is the worker's queue.
 *
 * @package TourBooking
 */

namespace TourBooking\Supplier;

use TourBooking\Bookings\Booking;
use TourBooking\Support\Db;

defined( 'ABSPATH' ) || exit;

final class SupplierStore {

	private function departures(): string {
		return Db::table( 'departures' );
	}

	private function bookings(): string {
		return Db::table( 'bookings' );
	}

	/* ---------------------------------------------------------------------------------
	 * Departures.
	 * ------------------------------------------------------------------------------ */

	public function departure_id_for( string $supplier_departure_id ): ?int {
		$wpdb = Db::wpdb();
		$id   = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$this->departures()} WHERE supplier_departure_id = %s", $supplier_departure_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return null !== $id ? (int) $id : null;
	}

	/** Link a local departure to a supplier departure (only if neither is linked yet). */
	public function link( int $departure_id, string $supplier_departure_id ): bool {
		$wpdb = Db::wpdb();
		return 1 === Db::execute(
			$wpdb->prepare(
				"UPDATE {$this->departures()} SET supplier_departure_id = %s, supplier_version = 0, updated_at = %s
				 WHERE id = %d AND supplier_departure_id IS NULL
				   AND NOT EXISTS (SELECT 1 FROM (SELECT id FROM {$this->departures()} WHERE supplier_departure_id = %s) other)",
				$supplier_departure_id,
				current_time( 'mysql', true ),
				$departure_id,
				$supplier_departure_id
			) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Apply one supplier snapshot (agency-scoped: available, held_by_you). Returns true if
	 * it changed the stored row. Snapshots older than the stored version are ignored;
	 * an equal version re-applies (harmless) so capacity is re-derived after local changes.
	 *
	 * @param array<string,mixed> $snap
	 */
	public function apply_snapshot( array $snap, string $now_utc ): bool {
		$open      = 'open' === ( $snap['status'] ?? '' );
		$available = max( 0, (int) ( $snap['available'] ?? 0 ) );
		$held      = max( 0, (int) ( $snap['held_by_you'] ?? 0 ) );
		$wpdb      = Db::wpdb();
		return 1 === Db::execute(
			$wpdb->prepare(
				"UPDATE {$this->departures()}
				 SET supplier_capacity = %d, supplier_available = %d, supplier_held_by_us = %d,
				     supplier_status = %s, supplier_version = %d, supplier_synced_at = %s,
				     capacity = GREATEST(seats_reserved, %d),
				     status = %s
				 WHERE supplier_departure_id = %s AND supplier_version <= %d",
				max( 0, (int) ( $snap['capacity'] ?? 0 ) ),
				$available,
				$held,
				substr( (string) ( $snap['status'] ?? '' ), 0, 20 ),
				max( 0, (int) ( $snap['version'] ?? 0 ) ),
				$now_utc,
				min( 65535, $held + $available ),
				$open ? 'scheduled' : 'cancelled',
				(string) ( $snap['id'] ?? '' ),
				max( 0, (int) ( $snap['version'] ?? 0 ) )
			) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Re-derive a linked departure's capacity from the last snapshot after local seats were
	 * released (GREATEST may have kept it above our share while a booking was in flight).
	 */
	public function refresh_capacity( int $departure_id ): void {
		$wpdb = Db::wpdb();
		Db::execute(
			$wpdb->prepare(
				"UPDATE {$this->departures()}
				 SET capacity = GREATEST(seats_reserved, LEAST(65535, supplier_held_by_us + supplier_available))
				 WHERE id = %d AND supplier_departure_id IS NOT NULL AND supplier_available IS NOT NULL AND supplier_held_by_us IS NOT NULL",
				$departure_id
			) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/** After a supplier reset (new epoch): accept the next snapshot whatever its version. */
	public function reset_versions(): void {
		Db::execute( "UPDATE {$this->departures()} SET supplier_version = 0 WHERE supplier_departure_id IS NOT NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** @return object[] Linked departures (id, tour_id, supplier_departure_id, seats_reserved, capacity, ...). */
	public function linked_departures(): array {
		return Db::wpdb()->get_results( "SELECT * FROM {$this->departures()} WHERE supplier_departure_id IS NOT NULL ORDER BY start_date, start_time" ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/* ---------------------------------------------------------------------------------
	 * Bookings.
	 * ------------------------------------------------------------------------------ */

	/** Take the booking's lease (one supplier conversation at a time). */
	public function claim_lease( int $booking_id, string $now_utc, string $until_utc ): bool {
		$wpdb = Db::wpdb();
		return 1 === Db::execute(
			$wpdb->prepare(
				"UPDATE {$this->bookings()} SET supplier_lease_until = %s
				 WHERE id = %d AND (supplier_lease_until IS NULL OR supplier_lease_until < %s)",
				$until_utc,
				$booking_id,
				$now_utc
			) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Give the lease back and schedule the next look at the booking. If the booking's
	 * status changed while we worked (a payment, a cancellation), it is due again right away,
	 * whatever we planned: the event that changed it may have found the lease taken.
	 */
	public function finish( int $booking_id, string $status_seen, ?string $next_utc, string $now_utc ): void {
		$wpdb     = Db::wpdb();
		$next_sql = null === $next_utc ? 'NULL' : $wpdb->prepare( '%s', $next_utc );
		Db::execute(
			$wpdb->prepare(
				"UPDATE {$this->bookings()}
				 SET supplier_lease_until = NULL,
				     supplier_next_attempt_at = IF(status = %s, {$next_sql}, %s)
				 WHERE id = %d",
				$status_seen,
				$now_utc,
				$booking_id
			) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/** Due now for the worker (unless its lease is taken). */
	public function mark_due( int $booking_id, string $now_utc ): void {
		$wpdb = Db::wpdb();
		Db::execute(
			$wpdb->prepare(
				"UPDATE {$this->bookings()} SET supplier_next_attempt_at = %s
				 WHERE id = %d AND (supplier_next_attempt_at IS NULL OR supplier_next_attempt_at > %s)",
				$now_utc,
				$booking_id,
				$now_utc
			) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Change supplier fields, optionally only if supplier_state is still $expected
	 * (compare-and-swap). Columns are a fixed allow-list.
	 *
	 * @param array<string,scalar|null> $fields
	 */
	public function update( int $booking_id, array $fields, ?string $expected_state = null ): bool {
		$allowed = array( 'supplier_state', 'supplier_reference', 'supplier_generation', 'supplier_hold_id', 'supplier_hold_expires_at', 'supplier_attempts', 'supplier_next_attempt_at', 'supplier_error', 'supplier_flag' );
		$wpdb    = Db::wpdb();
		$sets    = array();
		foreach ( $fields as $column => $value ) {
			if ( ! in_array( $column, $allowed, true ) ) {
				throw new \InvalidArgumentException( 'Unknown supplier column ' . $column ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
			$sets[] = null === $value ? "{$column} = NULL" : $wpdb->prepare( "{$column} = %s", (string) $value ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$where = $wpdb->prepare( 'id = %d', $booking_id );
		if ( null !== $expected_state ) {
			$where .= $wpdb->prepare( ' AND supplier_state = %s', $expected_state );
		}
		return 1 === Db::execute( "UPDATE {$this->bookings()} SET " . implode( ', ', $sets ) . " WHERE {$where}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Bookings due for the worker.
	 *
	 * @return int[]
	 */
	public function due( string $now_utc, int $limit ): array {
		$wpdb = Db::wpdb();
		return array_map(
			'intval',
			$wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM {$this->bookings()}
					 WHERE supplier_next_attempt_at IS NOT NULL AND supplier_next_attempt_at <= %s
					   AND (supplier_lease_until IS NULL OR supplier_lease_until < %s)
					 ORDER BY supplier_next_attempt_at, id LIMIT %d",
					$now_utc,
					$now_utc,
					$limit
				) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			) ?: array()
		);
	}

	/**
	 * Bookings on linked departures that hold seats or have something at the supplier.
	 *
	 * @return Booking[]
	 */
	public function linked_bookings( bool $only_unsettled = false ): array {
		$wpdb  = Db::wpdb();
		$where = $only_unsettled
			? "(b.status IN ('held','pending','confirmed') AND b.supplier_state NOT IN ('held','confirmed'))
			   OR (b.status IN ('held','pending') AND b.supplier_state = 'confirmed')
			   OR (b.status = 'confirmed' AND b.supplier_state = 'held')
			   OR (b.status IN ('expired','cancelled') AND b.supplier_state IN ('requested','held','confirmed'))"
			: '1=1';
		$rows = $wpdb->get_results(
			"SELECT b.* FROM {$this->bookings()} b JOIN {$this->departures()} d ON d.id = b.departure_id
			 WHERE d.supplier_departure_id IS NOT NULL AND ({$where}) ORDER BY b.id" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		return array_map( array( Booking::class, 'from_row' ), $rows ?: array() );
	}

	/** @return Booking[] Seat-holding bookings of one departure (to adopt when it is linked). */
	public function holding_bookings_of( int $departure_id ): array {
		$wpdb = Db::wpdb();
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$this->bookings()} WHERE departure_id = %d AND status IN ('held','pending','confirmed')", $departure_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		return array_map( array( Booking::class, 'from_row' ), $rows ?: array() );
	}

	/** @return array<string,int> supplier references of our bookings => booking id (active and recent). */
	public function references(): array {
		$rows = Db::wpdb()->get_results( "SELECT id, booking_ref, supplier_reference FROM {$this->bookings()} WHERE supplier_reference <> ''" ) ?: array(); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$map  = array();
		foreach ( $rows as $row ) {
			$map[ (string) $row->supplier_reference ] = (int) $row->id;
		}
		return $map;
	}
}
