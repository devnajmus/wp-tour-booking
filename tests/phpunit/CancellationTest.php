<?php

namespace TourBooking\Tests;

use TourBooking\Bookings\BookingException;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Support\Db;

final class CancellationTest extends TestCase {

	public function test_cancel_twice_releases_seats_exactly_once(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$other     = $this->service->create( $this->request( $departure, array( 'seats' => '1' ) ) )->booking;
		$booking   = $this->service->create( $this->request( $departure, array( 'seats' => '2' ) ) )->booking;
		$this->assertSame( 3, $this->seats_reserved( $departure->id ) );

		$first  = $this->service->cancel( $booking->id );
		$second = $this->service->cancel( $booking->id );

		$this->assertTrue( $first->changed );
		$this->assertFalse( $second->changed, 'second cancel is a no-op' );
		$this->assertSame( BookingStatus::Cancelled, $second->booking->status );
		$this->assertSame( 1, $this->seats_reserved( $departure->id ), 'only the cancelled booking\'s seats were released, once' );
		$this->assertSame( BookingStatus::Pending, $this->repository->find( $other->id )->status );
	}

	public function test_cancelling_confirmed_booking_releases_seats(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$booking   = $this->service->create( $this->request( $departure, array( 'seats' => '3' ) ) )->booking;
		$this->service->confirm( $booking->id );

		$this->assertTrue( $this->service->cancel( $booking->id )->changed );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );
		$this->assertNotNull( $this->repository->find( $booking->id )->cancelled_at );
	}

	public function test_confirm_is_idempotent_and_keeps_seats(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$booking   = $this->service->create( $this->request( $departure ) )->booking;

		$this->assertTrue( $this->service->confirm( $booking->id )->changed );
		$this->assertFalse( $this->service->confirm( $booking->id )->changed );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
	}

	public function test_cancelled_booking_cannot_be_confirmed(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$booking   = $this->service->create( $this->request( $departure ) )->booking;
		$this->service->cancel( $booking->id );

		$this->assertBookingError( BookingException::INVALID_TRANSITION, fn() => $this->service->confirm( $booking->id ) );
		$this->assertSame( BookingStatus::Cancelled, $this->repository->find( $booking->id )->status );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );
	}

	public function test_lost_race_does_not_release_seats_again(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$booking   = $this->service->create( $this->request( $departure, array( 'seats' => '2' ) ) )->booking;
		$this->service->create( $this->request( $departure, array( 'seats' => '1' ) ) );

		// Another request cancels (and releases) between our read and our compare-and-swap.
		$raced = false;
		add_filter(
			'query',
			function ( $q ) use ( $booking, &$raced ) {
				if ( ! $raced && str_contains( $q, "SET status = 'cancelled'" ) ) {
					$raced = true;
					$this->repository->transition( $booking->id, array( 'pending', 'confirmed' ), BookingStatus::Cancelled );
					$this->departures->release_seats( $booking->departure_id, $booking->seats );
				}
				return $q;
			}
		);

		$result = $this->service->cancel( $booking->id );

		$this->assertTrue( $raced );
		$this->assertFalse( $result->changed, 'we lost the race' );
		$this->assertSame( 1, $this->seats_reserved( $departure->id ), 'released once (by the winner), not twice' );
	}

	public function test_corrupted_counter_refuses_release_and_keeps_status(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$booking   = $this->service->create( $this->request( $departure, array( 'seats' => '3' ) ) )->booking;
		Db::execute( Db::wpdb()->prepare( 'UPDATE ' . Db::table( 'departures' ) . ' SET seats_reserved = 1 WHERE id = %d', $departure->id ) );

		$this->assertBookingError( BookingException::INVENTORY_INTEGRITY, fn() => $this->service->cancel( $booking->id ) );
		$this->assertSame( BookingStatus::Pending, $this->repository->find( $booking->id )->status, 'status change rolled back' );
		$this->assertSame( 1, $this->seats_reserved( $departure->id ), 'never negative / clamped' );
	}

	public function test_cancel_unknown_booking(): void {
		$this->assertBookingError( BookingException::NOT_FOUND, fn() => $this->service->cancel( 987654 ) );
	}

	public function test_cancellation_email_sent_once(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$booking   = $this->service->create( $this->request( $departure ) )->booking;
		$this->mails = array();

		$this->service->cancel( $booking->id );
		$this->service->cancel( $booking->id );

		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'cancelled', strtolower( $this->mails[0]['subject'] ) );
	}

	public function test_state_machine(): void {
		$this->assertTrue( BookingStatus::Pending->can_transition_to( BookingStatus::Confirmed ) );
		$this->assertTrue( BookingStatus::Pending->can_transition_to( BookingStatus::Cancelled ) );
		$this->assertTrue( BookingStatus::Confirmed->can_transition_to( BookingStatus::Cancelled ) );
		$this->assertFalse( BookingStatus::Confirmed->can_transition_to( BookingStatus::Pending ) );
		$this->assertFalse( BookingStatus::Cancelled->can_transition_to( BookingStatus::Pending ) );
		$this->assertFalse( BookingStatus::Cancelled->can_transition_to( BookingStatus::Confirmed ) );
		// Task 2 added 'held' (paid flow): an unpaid hold can be cancelled too.
		$this->assertSame( array( 'held', 'pending', 'confirmed' ), BookingStatus::sources_of( BookingStatus::Cancelled ) );
	}
}
