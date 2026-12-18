<?php
/**
 * All SQL for departures. Every seat-changing statement is a single guarded UPDATE:
 * MySQL runs in non-strict mode under WordPress (UNSIGNED underflow clamps to 0
 * instead of failing), so the guards in the WHERE clauses are what keep counts correct.
 *
 * @package TourBooking
 */

namespace TourBooking\Tours;

use TourBooking\Support\Db;

defined( 'ABSPATH' ) || exit;

final class DepartureRepository {

	private function table(): string {
		return Db::table( 'departures' );
	}

	private function now_utc(): string {
		return current_time( 'mysql', true );
	}

	public function find( int $id ): ?Departure {
		$wpdb = Db::wpdb();
		$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? Departure::from_row( $row ) : null;
	}

	public function find_slot( int $tour_id, string $date, string $time ): ?Departure {
		$wpdb = Db::wpdb();
		$row  = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$this->table()} WHERE tour_id = %d AND start_date = %s AND start_time = %s", $tour_id, $date, $time ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		return $row ? Departure::from_row( $row ) : null;
	}

	/** @return Departure[] All departures of a tour, chronological. */
	public function for_tour( int $tour_id ): array {
		$wpdb = Db::wpdb();
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$this->table()} WHERE tour_id = %d ORDER BY start_date, start_time", $tour_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		return array_map( array( Departure::class, 'from_row' ), $rows ?: array() );
	}

	/**
	 * Scheduled departures of a tour that start after the given site-local cutoff.
	 *
	 * @return Departure[]
	 */
	/**
	 * Upcoming scheduled departures for many tours in ONE query (tour listings, no N+1).
	 *
	 * @param int[] $tour_ids
	 * @return array<int,Departure[]> keyed by tour ID, soonest first, at most $per_tour each.
	 */
	public function upcoming_for_tours( array $tour_ids, string $cutoff_local, int $per_tour = 4 ): array {
		$tour_ids = array_values( array_unique( array_filter( array_map( 'intval', $tour_ids ) ) ) );
		if ( ! $tour_ids ) {
			return array();
		}
		$wpdb         = Db::wpdb();
		$placeholders = implode( ',', array_fill( 0, count( $tour_ids ), '%d' ) );
		$rows         = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$this->table()}
				 WHERE tour_id IN ({$placeholders}) AND status = %s AND TIMESTAMP(start_date, start_time) > %s
				 ORDER BY start_date, start_time, id", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				array_merge( $tour_ids, array( Departure::STATUS_SCHEDULED, $cutoff_local ) )
			) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		$grouped = array_fill_keys( $tour_ids, array() );
		foreach ( $rows ?: array() as $row ) {
			$departure = Departure::from_row( $row );
			if ( count( $grouped[ $departure->tour_id ] ) < $per_tour ) {
				$grouped[ $departure->tour_id ][] = $departure;
			}
		}
		return $grouped;
	}

	public function upcoming_for_tour( int $tour_id, string $cutoff_local ): array {
		$wpdb = Db::wpdb();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$this->table()}
				 WHERE tour_id = %d AND status = %s AND TIMESTAMP(start_date, start_time) > %s
				 ORDER BY start_date, start_time",
				$tour_id,
				Departure::STATUS_SCHEDULED,
				$cutoff_local
			) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		return array_map( array( Departure::class, 'from_row' ), $rows ?: array() );
	}

	/**
	 * @throws \TourBooking\Support\DatabaseException Duplicate key 'tour_slot' if the slot exists.
	 */
	public function create( int $tour_id, string $date, string $time, int $capacity ): int {
		$now = $this->now_utc();
		return Db::insert(
			$this->table(),
			array(
				'tour_id'        => $tour_id,
				'start_date'     => $date,
				'start_time'     => $time,
				'capacity'       => $capacity,
				'seats_reserved' => 0,
				'status'         => Departure::STATUS_SCHEDULED,
				'created_at'     => $now,
				'updated_at'     => $now,
			),
			array( '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * Atomically take seats. Succeeds only if the departure is scheduled, still
	 * bookable at the site-local cutoff and has enough seats left.
	 */
	public function reserve_seats( int $id, int $seats, string $cutoff_local ): bool {
		$wpdb = Db::wpdb();
		return 1 === Db::execute(
			$wpdb->prepare(
				"UPDATE {$this->table()}
				 SET seats_reserved = seats_reserved + %d, updated_at = %s
				 WHERE id = %d
				   AND status = %s
				   AND seats_reserved + %d <= capacity
				   AND TIMESTAMP(start_date, start_time) > %s",
				$seats,
				$this->now_utc(),
				$id,
				Departure::STATUS_SCHEDULED,
				$seats,
				$cutoff_local
			) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/** Atomically give seats back. Refuses (returns false) rather than going negative. */
	public function release_seats( int $id, int $seats ): bool {
		$wpdb = Db::wpdb();
		return 1 === Db::execute(
			$wpdb->prepare(
				"UPDATE {$this->table()}
				 SET seats_reserved = seats_reserved - %d, updated_at = %s
				 WHERE id = %d AND seats_reserved >= %d",
				$seats,
				$this->now_utc(),
				$id,
				$seats
			) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/** Change capacity, never below the seats already reserved. */
	public function update_capacity( int $id, int $capacity ): bool {
		$wpdb = Db::wpdb();
		return 1 === Db::execute(
			$wpdb->prepare(
				"UPDATE {$this->table()} SET capacity = %d, updated_at = %s
				 WHERE id = %d AND seats_reserved <= %d AND capacity <> %d",
				$capacity,
				$this->now_utc(),
				$id,
				$capacity,
				$capacity
			) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	public function set_status( int $id, string $status ): bool {
		$wpdb = Db::wpdb();
		return 1 === Db::execute(
			$wpdb->prepare(
				"UPDATE {$this->table()} SET status = %s, updated_at = %s WHERE id = %d AND status <> %s",
				$status,
				$this->now_utc(),
				$id,
				$status
			) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/** Delete only if no booking (in any status) references the departure. */
	public function delete_if_unbooked( int $id ): bool {
		$wpdb     = Db::wpdb();
		$bookings = Db::table( 'bookings' );
		return 1 === Db::execute(
			$wpdb->prepare(
				"DELETE FROM {$this->table()}
				 WHERE id = %d AND NOT EXISTS (SELECT 1 FROM {$bookings} b WHERE b.departure_id = %d)",
				$id,
				$id
			) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}
}
