<?php
/**
 * Real clock in the site timezone. Handles both timezone_string and manual gmt_offset
 * because wp_timezone() does.
 *
 * @package TourBooking
 */

namespace TourBooking\Support;

defined( 'ABSPATH' ) || exit;

final class SystemClock implements Clock {

	public function now(): \DateTimeImmutable {
		return new \DateTimeImmutable( 'now', wp_timezone() );
	}
}
