<?php
/**
 * Secures a booking that BookingService has just committed locally with whoever really
 * owns the inventory (Task 3: the supplier). Called after the commit, outside any
 * transaction, for new bookings and for replays of the same submission.
 *
 * @package TourBooking
 */

namespace TourBooking\Bookings;

defined( 'ABSPATH' ) || exit;

interface PlacementGuard {

	/**
	 * @return BookingResult The (possibly refreshed) result.
	 * @throws BookingException When the seats cannot be secured; the local booking has
	 *                          then already been cancelled and its seats released.
	 */
	public function secure( BookingResult $result ): BookingResult;
}