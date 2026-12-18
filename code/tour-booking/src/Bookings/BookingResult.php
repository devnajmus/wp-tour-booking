<?php
/**
 * Outcome of BookingService::create().
 *
 * @package TourBooking
 */

namespace TourBooking\Bookings;

defined( 'ABSPATH' ) || exit;

final class BookingResult {

	/**
	 * @param bool $replayed True when an identical earlier submission (same idempotency key
	 *                       and fingerprint) was returned instead of creating a new booking.
	 */
	public function __construct(
		public readonly Booking $booking,
		public readonly bool $replayed,
	) {}
}
