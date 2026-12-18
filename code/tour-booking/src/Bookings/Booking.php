<?php
/**
 * Booking value object (read model of a wptb_bookings row).
 *
 * @package TourBooking
 */

namespace TourBooking\Bookings;

defined( 'ABSPATH' ) || exit;

final class Booking {

	public function __construct(
		public readonly int $id,
		public readonly string $booking_ref,
		public readonly string $idempotency_key,
		public readonly string $request_hash,
		public readonly int $departure_id,
		public readonly int $tour_id,
		public readonly ?int $user_id,
		public readonly string $customer_name,
		public readonly string $customer_email,
		public readonly string $customer_phone,
		public readonly int $seats,
		public readonly string $unit_price,
		public readonly string $total,
		public readonly string $currency,
		public readonly BookingStatus $status,
		public readonly string $notes,
		public readonly ?string $confirmed_at,
		public readonly ?string $cancelled_at,
		public readonly string $created_at,
		public readonly string $updated_at,
	) {}

	public static function from_row( object $row ): self {
		return new self(
			(int) $row->id,
			(string) $row->booking_ref,
			(string) $row->idempotency_key,
			(string) $row->request_hash,
			(int) $row->departure_id,
			(int) $row->tour_id,
			null !== $row->user_id ? (int) $row->user_id : null,
			(string) $row->customer_name,
			(string) $row->customer_email,
			(string) $row->customer_phone,
			(int) $row->seats,
			(string) $row->unit_price,
			(string) $row->total,
			(string) $row->currency,
			BookingStatus::from( (string) $row->status ),
			(string) ( $row->notes ?? '' ),
			$row->confirmed_at,
			$row->cancelled_at,
			(string) $row->created_at,
			(string) $row->updated_at,
		);
	}
}
