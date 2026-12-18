<?php
/**
 * Source of "now". Always expressed in the WordPress site timezone.
 *
 * @package TourBooking
 */

namespace TourBooking\Support;

defined( 'ABSPATH' ) || exit;

interface Clock {

	/** Current time in the site timezone (wp_timezone()). */
	public function now(): \DateTimeImmutable;
}
