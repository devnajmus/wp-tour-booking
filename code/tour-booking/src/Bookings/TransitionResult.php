<?php
/**
 * Outcome of a status change. changed=false means it was a no-op (e.g. cancelling an
 * already-cancelled booking) and nothing - including inventory - was touched.
 *
 * @package TourBooking
 */

namespace TourBooking\Bookings;

defined( 'ABSPATH' ) || exit;

final class TransitionResult {

	public function __construct(
		public readonly Booking $booking,
		public readonly bool $changed,
	) {}
}
