<?php
/**
 * Fixed clock for tests and deterministic tooling. The instant is fixed; it is
 * re-expressed in the *current* site timezone so tests can switch timezones.
 *
 * @package TourBooking
 */

namespace TourBooking\Support;

defined( 'ABSPATH' ) || exit;

final class FrozenClock implements Clock {

	public function __construct( private \DateTimeImmutable $instant ) {}

	public function now(): \DateTimeImmutable {
		return $this->instant->setTimezone( wp_timezone() );
	}
}
