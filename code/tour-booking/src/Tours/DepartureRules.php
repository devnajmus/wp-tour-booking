<?php
/**
 * When can a departure be booked? Single source of truth, in the site timezone.
 *
 * Bookable iff: departure is scheduled AND starts_at > now + cutoff.
 * The same rule is re-checked inside the seat-reservation UPDATE using
 * cutoff_local(), a site-local wall-clock string computed here in PHP - the database
 * runs in UTC, so SQL NOW()/CURDATE() are never used.
 *
 * @package TourBooking
 */

namespace TourBooking\Tours;

use TourBooking\Support\Clock;

defined( 'ABSPATH' ) || exit;

final class DepartureRules {

	public function __construct( private Clock $clock ) {}

	public function clock(): Clock {
		return $this->clock;
	}

	public function cutoff_minutes(): int {
		return max( 0, (int) apply_filters( 'wptb_booking_cutoff_minutes', 0 ) );
	}

	/** The earliest start moment still bookable, in the site timezone. */
	public function cutoff(): \DateTimeImmutable {
		return $this->clock->now()->modify( '+' . $this->cutoff_minutes() . ' minutes' );
	}

	/** cutoff() as a site-local 'Y-m-d H:i:s' string for comparison with TIMESTAMP(start_date, start_time). */
	public function cutoff_local(): string {
		return $this->cutoff()->format( 'Y-m-d H:i:s' );
	}

	public function is_bookable( Departure $departure ): bool {
		return $departure->is_scheduled() && $departure->starts_at() > $this->cutoff();
	}

	/** Admin rule: a new departure must start in the future (site timezone). */
	public function is_in_past( string $date, string $time ): bool {
		$start = new \DateTimeImmutable( $date . ' ' . $time, wp_timezone() );
		return $start <= $this->clock->now();
	}

	/** Today's date in the site timezone (used for "upcoming" listings). */
	public function today(): string {
		return $this->clock->now()->format( 'Y-m-d' );
	}

	public function now_local(): string {
		return $this->clock->now()->format( 'Y-m-d H:i:s' );
	}
}
