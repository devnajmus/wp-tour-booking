<?php
/**
 * Departure value object (one scheduled run of a tour).
 * start_date / start_time are site-local wall-clock values.
 *
 * @package TourBooking
 */

namespace TourBooking\Tours;

defined( 'ABSPATH' ) || exit;

final class Departure {

	public const STATUS_SCHEDULED = 'scheduled';
	public const STATUS_CANCELLED = 'cancelled';

	public function __construct(
		public readonly int $id,
		public readonly int $tour_id,
		public readonly string $start_date,
		public readonly string $start_time,
		public readonly int $capacity,
		public readonly int $seats_reserved,
		public readonly string $status,
		/** Supplier departure id when this departure is sold from a supplier's shared inventory (Task 3). */
		public readonly ?string $supplier_departure_id = null,
		public readonly ?int $supplier_available = null,
		public readonly ?int $supplier_held_by_us = null,
		public readonly ?string $supplier_status = null,
		public readonly ?string $supplier_synced_at = null,
	) {}

	public static function from_row( object $row ): self {
		return new self(
			(int) $row->id,
			(int) $row->tour_id,
			(string) $row->start_date,
			(string) $row->start_time,
			(int) $row->capacity,
			(int) $row->seats_reserved,
			(string) $row->status,
			isset( $row->supplier_departure_id ) ? (string) $row->supplier_departure_id : null,
			isset( $row->supplier_available ) ? (int) $row->supplier_available : null,
			isset( $row->supplier_held_by_us ) ? (int) $row->supplier_held_by_us : null,
			isset( $row->supplier_status ) ? (string) $row->supplier_status : null,
			$row->supplier_synced_at ?? null,
		);
	}

	public function seats_left(): int {
		return max( 0, $this->capacity - $this->seats_reserved );
	}

	/** Sold from the supplier's inventory: the supplier, not this table, is authoritative. */
	public function is_linked(): bool {
		return null !== $this->supplier_departure_id && '' !== $this->supplier_departure_id;
	}

	public function is_scheduled(): bool {
		return self::STATUS_SCHEDULED === $this->status;
	}

	/** Start as an absolute moment, interpreting the wall-clock values in the site timezone. */
	public function starts_at(): \DateTimeImmutable {
		return new \DateTimeImmutable( $this->start_date . ' ' . $this->start_time, wp_timezone() );
	}
}
