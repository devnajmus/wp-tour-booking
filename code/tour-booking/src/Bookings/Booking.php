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
		public readonly ?int $order_id = null,
		public readonly ?int $order_item_id = null,
		public readonly ?string $expires_at = null,
		public readonly ?string $paid_at = null,
		public readonly string $cancel_reason = '',
		public readonly string $refund_state = self::REFUND_NONE,
		public readonly ?int $refund_id = null,
		public readonly string $owner_token = '',
		public readonly string $supplier_state = self::SUPPLIER_NONE,
		public readonly string $supplier_reference = '',
		public readonly int $supplier_generation = 0,
		public readonly ?string $supplier_hold_id = null,
		public readonly ?string $supplier_hold_expires_at = null,
		public readonly int $supplier_attempts = 0,
		public readonly ?string $supplier_next_attempt_at = null,
		public readonly string $supplier_error = '',
		public readonly string $supplier_flag = '',
	) {}

	/*
	 * Supplier reservation state (Task 3), for bookings on supplier-linked departures:
	 * none      not linked, or nothing asked of the supplier yet
	 * requested a hold request was sent and its outcome is not known yet
	 * held      the supplier holds the seats for us (until supplier_hold_expires_at)
	 * confirmed the supplier confirmed the booking (final)
	 * released  the supplier hold or booking was given back (reference tombstoned)
	 * rejected  the supplier definitively refused (sold out, closed, hold lost)
	 */
	public const SUPPLIER_NONE      = 'none';
	public const SUPPLIER_REQUESTED = 'requested';
	public const SUPPLIER_HELD      = 'held';
	public const SUPPLIER_CONFIRMED = 'confirmed';
	public const SUPPLIER_RELEASED  = 'released';
	public const SUPPLIER_REJECTED  = 'rejected';

	public const REFUND_NONE      = 'none';
	public const REFUND_REQUESTED = 'requested';
	public const REFUND_DONE      = 'done';
	public const REFUND_FAILED    = 'failed';
	/** Paid after the seats were lost (late payment, sold out): a person must refund or rebook. */
	public const REFUND_DUE       = 'due';

	/** A hold whose expiry time has passed at $now_utc ('Y-m-d H:i:s', UTC). */
	public function hold_lapsed( string $now_utc ): bool {
		return BookingStatus::Held === $this->status && null !== $this->expires_at && $this->expires_at <= $now_utc;
	}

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
			isset( $row->order_id ) ? (int) $row->order_id : null,
			isset( $row->order_item_id ) ? (int) $row->order_item_id : null,
			$row->expires_at ?? null,
			$row->paid_at ?? null,
			(string) ( $row->cancel_reason ?? '' ),
			(string) ( $row->refund_state ?? self::REFUND_NONE ),
			isset( $row->refund_id ) ? (int) $row->refund_id : null,
			(string) ( $row->owner_token ?? '' ),
			(string) ( $row->supplier_state ?? self::SUPPLIER_NONE ),
			(string) ( $row->supplier_reference ?? '' ),
			(int) ( $row->supplier_generation ?? 0 ),
			$row->supplier_hold_id ?? null,
			$row->supplier_hold_expires_at ?? null,
			(int) ( $row->supplier_attempts ?? 0 ),
			$row->supplier_next_attempt_at ?? null,
			(string) ( $row->supplier_error ?? '' ),
			(string) ( $row->supplier_flag ?? '' ),
		);
	}
}
