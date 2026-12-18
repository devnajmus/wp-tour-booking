<?php

namespace TourBooking\Tests;

use TourBooking\Admin\TourDetailsMetaBox;
use TourBooking\Bookings\BookingException;
use TourBooking\Support\FrozenClock;
use TourBooking\Tours\DepartureRules;

/**
 * Bookability is decided in the WordPress site timezone, never in UTC/server time.
 * Each scenario picks an instant where the site-local date differs from the UTC date.
 */
final class TimezoneTest extends TestCase {

	private function clock_at( string $utc ): FrozenClock {
		return new FrozenClock( new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) ) );
	}

	public function test_auckland_late_evening_same_day_departure_is_closed(): void {
		update_option( 'timezone_string', 'Pacific/Auckland' ); // UTC+13 in January (NZDT).
		// 2027-01-20 10:30 UTC = 2027-01-20 23:30 in Auckland.
		$rules = new DepartureRules( $this->clock_at( '2027-01-20 10:30:00' ) );
		$tour  = $this->make_tour();

		$today    = $this->make_departure_at( $tour, '2027-01-20', '09:00:00' );
		$tomorrow = $this->make_departure_at( $tour, '2027-01-21', '09:00:00' );

		$this->assertFalse( $rules->is_bookable( $today ), 'already started in Auckland (a UTC check would say it is still 2027-01-20 morning)' );
		$this->assertTrue( $rules->is_bookable( $tomorrow ) );
		$this->assertSame( '2027-01-20', $rules->today() );
	}

	public function test_los_angeles_evening_when_utc_is_already_tomorrow(): void {
		update_option( 'timezone_string', 'America/Los_Angeles' ); // UTC-8 in winter.
		// 2027-01-21 04:00 UTC = 2027-01-20 20:00 in Los Angeles.
		$rules = new DepartureRules( $this->clock_at( '2027-01-21 04:00:00' ) );
		$tour  = $this->make_tour();

		$tomorrow_morning = $this->make_departure_at( $tour, '2027-01-21', '09:00:00' );
		$tonight_late     = $this->make_departure_at( $tour, '2027-01-20', '21:00:00' );
		$this_afternoon   = $this->make_departure_at( $tour, '2027-01-20', '15:00:00' );

		$this->assertTrue( $rules->is_bookable( $tomorrow_morning ) );
		$this->assertTrue( $rules->is_bookable( $tonight_late ), 'still today in LA even though UTC date is the 21st' );
		$this->assertFalse( $rules->is_bookable( $this_afternoon ) );
		$this->assertSame( '2027-01-20', $rules->today() );
	}

	public function test_sql_guard_uses_site_local_cutoff(): void {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$rules = new DepartureRules( $this->clock_at( '2027-01-20 10:30:00' ) ); // 23:30 local.
		$tour  = $this->make_tour();
		$past  = $this->make_departure_at( $tour, '2027-01-20', '23:00:00' );
		$soon  = $this->make_departure_at( $tour, '2027-01-20', '23:45:00' );

		$this->assertSame( '2027-01-20 23:30:00', $rules->cutoff_local() );
		$this->assertFalse( $this->departures->reserve_seats( $past->id, 1, $rules->cutoff_local() ) );
		$this->assertTrue( $this->departures->reserve_seats( $soon->id, 1, $rules->cutoff_local() ) );
	}

	public function test_booking_rejected_for_departure_that_started_in_site_timezone(): void {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$service   = $this->make_service( $this->clock_at( '2027-01-20 10:30:00' ) );
		$departure = $this->make_departure_at( $this->make_tour(), '2027-01-20', '09:00:00' );

		$this->assertBookingError( BookingException::NOT_BOOKABLE, fn() => $service->create( $this->request( $departure ) ) );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );
	}

	public function test_cutoff_filter(): void {
		$rules     = new DepartureRules( $this->clock_at( '2027-01-20 10:00:00' ) ); // London = UTC in winter.
		$departure = $this->make_departure_at( $this->make_tour(), '2027-01-20', '11:00:00' );

		$this->assertTrue( $rules->is_bookable( $departure ) );
		add_filter( 'wptb_booking_cutoff_minutes', static fn() => 120 );
		$this->assertFalse( $rules->is_bookable( $departure ), 'starts in 60 min, cutoff is 120 min' );
		$this->assertSame( '2027-01-20 12:00:00', $rules->cutoff_local() );
	}

	public function test_manual_utc_offset_without_timezone_string(): void {
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 5.5 );
		// 2027-01-20 18:00 UTC = 23:30 at UTC+5:30.
		$rules = new DepartureRules( $this->clock_at( '2027-01-20 18:00:00' ) );
		$tour  = $this->make_tour();

		$this->assertFalse( $rules->is_bookable( $this->make_departure_at( $tour, '2027-01-20', '23:00:00' ) ) );
		$this->assertTrue( $rules->is_bookable( $this->make_departure_at( $tour, '2027-01-20', '23:45:00' ) ) );
	}

	public function test_admin_cannot_add_departure_in_the_past_site_timezone(): void {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$rules = new DepartureRules( $this->clock_at( '2027-01-20 10:30:00' ) ); // 23:30 local.
		$box   = new TourDetailsMetaBox( $this->departures, $rules );
		$tour  = $this->make_tour();

		$notices = $box->apply(
			$tour,
			array(
				'wptb_new' => array(
					array( 'date' => '2027-01-20', 'time' => '22:00', 'capacity' => '10' ), // past locally
					array( 'date' => '2027-01-21', 'time' => '09:00', 'capacity' => '10' ), // future
				),
			)
		);

		$this->assertCount( 1, $this->departures->for_tour( $tour ) );
		$this->assertSame( '2027-01-21', $this->departures->for_tour( $tour )[0]->start_date );
		$this->assertSame( 'error', $notices[0]['type'] );
		$this->assertStringContainsString( 'past', $notices[0]['message'] );
	}
}
