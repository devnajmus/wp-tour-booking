<?php
/**
 * Safety net for the denormalised seat counter: recompute seats_reserved from the
 * seat-holding bookings and report (or fix) any drift.
 *
 * @package TourBooking
 */

namespace TourBooking\Bookings;

use TourBooking\Support\Db;

defined( 'ABSPATH' ) || exit;

final class Reconciler {

	/**
	 * @return array<int, array{departure_id:int, recorded:int, actual:int, capacity:int}>
	 */
	public function drift(): array {
		$wpdb       = Db::wpdb();
		$departures = Db::table( 'departures' );
		$bookings   = Db::table( 'bookings' );
		$holding    = BookingStatus::seat_holding_values();
		$in         = implode( ', ', array_fill( 0, count( $holding ), '%s' ) );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT d.id, d.seats_reserved, d.capacity, COALESCE(SUM(b.seats), 0) AS actual
				 FROM {$departures} d
				 LEFT JOIN {$bookings} b ON b.departure_id = d.id AND b.status IN ({$in})
				 GROUP BY d.id, d.seats_reserved, d.capacity
				 HAVING d.seats_reserved <> actual",
				$holding
			) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);

		return array_map(
			static fn( $r ) => array(
				'departure_id' => (int) $r->id,
				'recorded'     => (int) $r->seats_reserved,
				'actual'       => (int) $r->actual,
				'capacity'     => (int) $r->capacity,
			),
			$rows ?: array()
		);
	}

	/**
	 * Set each drifting counter to the true value. Departures whose bookings exceed
	 * capacity (overbooked) are reported but not touched - that needs a human decision.
	 *
	 * @return array{fixed:int[], overbooked:int[]}
	 */
	public function fix(): array {
		$wpdb   = Db::wpdb();
		$table  = Db::table( 'departures' );
		$result = array(
			'fixed'      => array(),
			'overbooked' => array(),
		);

		foreach ( $this->drift() as $row ) {
			if ( $row['actual'] > $row['capacity'] ) {
				$result['overbooked'][] = $row['departure_id'];
				continue;
			}
			// Guard on the recorded value so a concurrent booking isn't overwritten.
			$changed = Db::execute(
				$wpdb->prepare(
					"UPDATE {$table} SET seats_reserved = %d, updated_at = %s WHERE id = %d AND seats_reserved = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$row['actual'],
					current_time( 'mysql', true ),
					$row['departure_id'],
					$row['recorded']
				)
			);
			if ( 1 === $changed ) {
				$result['fixed'][] = $row['departure_id'];
				// Task 3: a supplier-linked departure's capacity is derived from the counter.
				Db::execute(
					$wpdb->prepare(
						"UPDATE {$table} SET capacity = GREATEST(seats_reserved, LEAST(65535, supplier_held_by_us + supplier_available))
						 WHERE id = %d AND supplier_departure_id IS NOT NULL AND supplier_available IS NOT NULL AND supplier_held_by_us IS NOT NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$row['departure_id']
					)
				);
			}
		}
		return $result;
	}
}
