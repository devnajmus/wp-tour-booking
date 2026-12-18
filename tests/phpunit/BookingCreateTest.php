<?php

namespace TourBooking\Tests;

use TourBooking\Bookings\BookingException;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Bookings\ValidationException;
use TourBooking\Tours\TourPostType;

final class BookingCreateTest extends TestCase {

	public function test_happy_path_creates_pending_booking_and_reserves_seats(): void {
		$departure = $this->make_departure( $this->make_tour( array( 'price' => '49.99' ) ), 5 );

		$result = $this->service->create( $this->request( $departure, array( 'seats' => '3' ) ) );

		$this->assertFalse( $result->replayed );
		$this->assertSame( BookingStatus::Pending, $result->booking->status );
		$this->assertMatchesRegularExpression( '/^TB-[A-Z2-9]{9}$/', $result->booking->booking_ref );
		$this->assertSame( '49.99', $result->booking->unit_price );
		$this->assertSame( '149.97', $result->booking->total );
		$this->assertSame( 3, $this->seats_reserved( $departure->id ) );
		$this->assertCount( 2, $this->mails, 'customer + admin e-mail' );
	}

	public function test_logged_in_user_is_linked_guest_is_not(): void {
		$departure = $this->make_departure( $this->make_tour() );
		$user_id   = self::factory()->user->create();

		$this->assertSame( $user_id, $this->service->create( $this->request( $departure, array(), $user_id ) )->booking->user_id );
		$this->assertNull( $this->service->create( $this->request( $departure ) )->booking->user_id );
	}

	public function test_sold_out_leaves_no_booking_and_seats_unchanged(): void {
		$departure = $this->make_departure( $this->make_tour(), 3 );
		$this->service->create( $this->request( $departure, array( 'seats' => '2' ) ) );

		$this->assertBookingError( BookingException::SOLD_OUT, fn() => $this->service->create( $this->request( $departure, array( 'seats' => '2' ) ) ) );
		$this->assertSame( 1, $this->booking_count() );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
	}

	public function test_guarded_update_is_authoritative_even_if_early_check_passes(): void {
		$departure = $this->make_departure( $this->make_tour(), 3 );
		// Simulate another agency/request taking seats between the early check and the UPDATE.
		$sneaky = false;
		add_filter(
			'query',
			function ( $query ) use ( $departure, &$sneaky ) {
				if ( ! $sneaky && str_contains( $query, 'SET seats_reserved = seats_reserved +' ) ) {
					$sneaky = true;
					$this->departures->reserve_seats( $departure->id, 3, '1970-01-01 00:00:00' );
				}
				return $query;
			}
		);

		$this->assertBookingError( BookingException::SOLD_OUT, fn() => $this->service->create( $this->request( $departure, array( 'seats' => '1' ) ) ) );
		$this->assertSame( 0, $this->booking_count(), 'booking row rolled back' );
	}

	public function test_exception_before_commit_rolls_back_booking_and_seats(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		add_action(
			'wptb_booking_before_commit',
			static function () {
				throw new \RuntimeException( 'supplier hold failed' );
			}
		);

		try {
			$this->service->create( $this->request( $departure ) );
			$this->fail( 'Expected exception' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'supplier hold failed', $e->getMessage() );
		}
		$this->assertSame( 0, $this->booking_count() );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );
		$this->assertCount( 0, $this->mails, 'no e-mail for a rolled-back booking' );
	}

	public function test_database_error_after_insert_rolls_back(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		// Break the seat UPDATE (runs after the booking INSERT inside the transaction).
		add_filter(
			'query',
			static fn( $q ) => str_contains( $q, 'SET seats_reserved = seats_reserved +' ) ? 'UPDATE wptb_table_that_does_not_exist SET x = 1' : $q
		);

		$this->assertBookingError( BookingException::STORAGE_FAILURE, fn() => $this->service->create( $this->request( $departure ) ) );
		$this->assertSame( 0, $this->booking_count() );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );
	}

	public function test_mail_failure_does_not_undo_committed_booking(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		remove_all_filters( 'pre_wp_mail' );
		add_filter( 'pre_wp_mail', '__return_false' );
		$failed = 0;
		add_action(
			'wptb_mail_failed',
			static function () use ( &$failed ) {
				++$failed;
			}
		);

		$result = $this->service->create( $this->request( $departure ) );

		$this->assertNotNull( $this->repository->find( $result->booking->id ) );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
		$this->assertSame( 2, $failed, 'both failures reported' );
	}

	public function test_throwing_listener_after_commit_does_not_fail_booking(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		add_action(
			'wptb_booking_created',
			static function () {
				throw new \RuntimeException( 'listener boom' );
			},
			1
		);

		$result = $this->service->create( $this->request( $departure ) );
		$this->assertNotNull( $this->repository->find( $result->booking->id ) );
	}

	public function test_price_is_snapshotted(): void {
		$tour      = $this->make_tour( array( 'price' => '100.00' ) );
		$departure = $this->make_departure( $tour );
		$booking   = $this->service->create( $this->request( $departure ) )->booking;

		update_post_meta( $tour, TourPostType::META_PRICE, '150.00' );
		$this->assertSame( '100.00', $this->repository->find( $booking->id )->unit_price );
	}

	public function test_max_per_booking_enforced(): void {
		$departure = $this->make_departure( $this->make_tour( array( 'max' => 2 ) ), 10 );
		$this->expectException( ValidationException::class );
		$this->service->create( $this->request( $departure, array( 'seats' => '3' ) ) );
	}

	public function test_unbookable_targets_are_rejected(): void {
		$draft = $this->make_departure( $this->make_tour( array( 'post_status' => 'draft' ) ) );
		$this->assertBookingError( BookingException::NOT_BOOKABLE, fn() => $this->service->create( $this->request( $draft ) ) );

		$no_price_tour = $this->make_tour();
		delete_post_meta( $no_price_tour, TourPostType::META_PRICE );
		$no_price = $this->make_departure( $no_price_tour );
		$this->assertBookingError( BookingException::NOT_BOOKABLE, fn() => $this->service->create( $this->request( $no_price ) ) );

		$cancelled = $this->make_departure( $this->make_tour() );
		$this->departures->set_status( $cancelled->id, 'cancelled' );
		$this->assertBookingError( BookingException::NOT_BOOKABLE, fn() => $this->service->create( $this->request( $this->departures->find( $cancelled->id ) ) ) );

		$this->assertBookingError(
			BookingException::NOT_BOOKABLE,
			fn() => $this->service->create( \TourBooking\Bookings\BookingRequest::from_input( array( 'idempotency_key' => wp_generate_uuid4(), 'departure_id' => '999999', 'seats' => '1', 'name' => 'Ghost', 'email' => 'ghost@example.com' ) ) )
		);
		$this->assertSame( 0, $this->booking_count() );
	}

	/** @dataProvider invalid_inputs */
	public function test_invalid_input_is_rejected_before_touching_the_database( array $overrides, string $field ): void {
		$departure = $this->make_departure( $this->make_tour() );
		try {
			$this->request( $departure, $overrides );
			$this->fail( 'Expected ValidationException' );
		} catch ( ValidationException $e ) {
			$this->assertArrayHasKey( $field, $e->errors() );
		}
		$this->assertSame( 0, $this->booking_count() );
	}

	public function invalid_inputs(): array {
		return array(
			'zero seats'         => array( array( 'seats' => '0' ), 'seats' ),
			'negative seats'     => array( array( 'seats' => '-1' ), 'seats' ),
			'huge seats'         => array( array( 'seats' => '999' ), 'seats' ),
			'decimal seats'      => array( array( 'seats' => '1.5' ), 'seats' ),
			'missing key'        => array( array( 'idempotency_key' => '' ), 'idempotency_key' ),
			'malformed key'      => array( array( 'idempotency_key' => "' OR 1=1 --" ), 'idempotency_key' ),
			'array injection'    => array( array( 'name' => array( 'x' ) ), 'name' ),
			'oversized name'     => array( array( 'name' => str_repeat( 'a', 191 ) ), 'name' ),
			'blank name'         => array( array( 'name' => '   ' ), 'name' ),
			'bad email'          => array( array( 'email' => 'not-an-email' ), 'email' ),
			'header injection'   => array( array( 'email' => "a@example.com\r\nBcc: x@example.com" ), 'email' ),
			'bad phone'          => array( array( 'phone' => '<script>' ), 'phone' ),
			'oversized notes'    => array( array( 'notes' => str_repeat( 'n', 1001 ) ), 'notes' ),
			'non-numeric dep id' => array( array( 'departure_id' => '1 OR 1=1' ), 'departure_id' ),
		);
	}

	public function test_sql_like_input_is_stored_literally_and_markup_stripped(): void {
		$departure = $this->make_departure( $this->make_tour() );
		$booking   = $this->service->create(
			$this->request(
				$departure,
				array(
					'name'  => "Robert'); DROP TABLE wp_users;--",
					'notes' => '<script>alert(1)</script>Window seat',
				)
			)
		)->booking;

		$stored = $this->repository->find( $booking->id );
		$this->assertSame( "Robert'); DROP TABLE wp_users;--", $stored->customer_name );
		$this->assertSame( 'Window seat', $stored->notes );
	}
}
