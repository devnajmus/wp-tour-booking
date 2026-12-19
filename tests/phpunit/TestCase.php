<?php
/**
 * Shared fixtures and helpers for the integration suite.
 */

namespace TourBooking\Tests;

use TourBooking\Bookings\BookingRepository;
use TourBooking\Bookings\BookingRequest;
use TourBooking\Bookings\BookingService;
use TourBooking\Support\Clock;
use TourBooking\Support\Db;
use TourBooking\Support\SystemClock;
use TourBooking\Support\Transaction;
use TourBooking\Tours\Departure;
use TourBooking\Tours\DepartureRepository;
use TourBooking\Tours\DepartureRules;
use TourBooking\Tours\TourPostType;

abstract class TestCase extends \WP_UnitTestCase {

	protected DepartureRepository $departures;
	protected BookingRepository $repository;
	protected BookingService $service;

	/** @var array<int,array{to:string,subject:string}> */
	protected array $mails = array();

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'Europe/London' );
		update_option( 'gmt_offset', 0 );
		update_option( 'wptb_rate_limit', 0 );

		$this->departures = new DepartureRepository();
		$this->repository = new BookingRepository();
		$this->service    = $this->make_service();

		// Capture e-mails instead of sending them.
		$this->mails = array();
		add_filter(
			'pre_wp_mail',
			function ( $short, $atts ) {
				$this->mails[] = array(
					'to'      => is_array( $atts['to'] ) ? implode( ',', $atts['to'] ) : (string) $atts['to'],
					'subject' => (string) $atts['subject'],
					'message' => (string) $atts['message'],
				);
				return true;
			},
			10,
			2
		);
	}

	protected function make_service( ?Clock $clock = null ): BookingService {
		return new BookingService(
			$this->repository,
			$this->departures,
			new DepartureRules( $clock ?? new SystemClock() ),
			new Transaction()
		);
	}

	protected function make_tour( array $overrides = array() ): int {
		$tour_id = self::factory()->post->create(
			array_merge(
				array(
					'post_type'   => TourPostType::POST_TYPE,
					'post_status' => 'publish',
					'post_title'  => 'Test tour',
				),
				$overrides
			)
		);
		update_post_meta( $tour_id, TourPostType::META_PRICE, $overrides['price'] ?? '50.00' );
		update_post_meta( $tour_id, TourPostType::META_MAX_PER_BOOKING, $overrides['max'] ?? 10 );
		return $tour_id;
	}

	/** Departure N days from today (site timezone). */
	protected function make_departure( int $tour_id, int $capacity = 5, int $days = 3, string $time = '10:00:00' ): Departure {
		$date = ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( "+{$days} days" )->format( 'Y-m-d' );
		return $this->make_departure_at( $tour_id, $date, $time, $capacity );
	}

	protected function make_departure_at( int $tour_id, string $date, string $time, int $capacity = 5 ): Departure {
		$id = $this->departures->create( $tour_id, $date, $time, $capacity );
		return $this->departures->find( $id );
	}

	/** @param array<string,mixed> $overrides */
	protected function request( Departure $departure, array $overrides = array(), ?int $user_id = null ): BookingRequest {
		return BookingRequest::from_input(
			array_merge(
				array(
					'idempotency_key' => wp_generate_uuid4(),
					'departure_id'    => (string) $departure->id,
					'seats'           => '2',
					'name'            => 'Test Customer',
					'email'           => 'customer@example.com',
					'phone'           => '+1 555 0100',
					'notes'           => '',
				),
				$overrides
			),
			$user_id
		);
	}

	protected function seats_reserved( int $departure_id ): int {
		return $this->departures->find( $departure_id )->seats_reserved;
	}

	protected function booking_count( string $where = '1=1' ): int {
		$wpdb = Db::wpdb();
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Db::table( 'bookings' ) . ' WHERE ' . $where ); // phpcs:ignore
	}

	/** Expect a BookingException with the given code from $fn. */
	protected function assertBookingError( string $code, callable $fn ): void {
		try {
			$fn();
		} catch ( \TourBooking\Bookings\BookingException $e ) {
			$this->assertSame( $code, $e->error_code(), 'Unexpected error: ' . $e->getMessage() );
			return;
		}
		$this->fail( "Expected BookingException '{$code}'" );
	}
}
