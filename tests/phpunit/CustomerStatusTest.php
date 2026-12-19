<?php
/**
 * What customers are told about a booking (My Account, order pages, e-mails) must match
 * its payment and refund state. Found in the Task 2 browser test: a customer whose late
 * payment found the departure sold out was told "You were not charged".
 *
 * Runs without WooCommerce: the wording is part of the booking core.
 */

namespace TourBooking\Tests;

use TourBooking\Bookings\Booking;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Bookings\CustomerStatus;
use TourBooking\Support\Db;

final class CustomerStatusTest extends TestCase {

	private function booking_in( BookingStatus $status, string $refund_state ): Booking {
		$booking = $this->service->create( $this->request( $this->make_departure( $this->make_tour( array( 'price' => '59.00' ) ), 5 ), array( 'seats' => '1' ) ) )->booking;
		Db::wpdb()->update(
			Db::table( 'bookings' ),
			array(
				'status'       => $status->value,
				'refund_state' => $refund_state,
			),
			array( 'id' => $booking->id )
		);
		return $this->repository->find( $booking->id );
	}

	public function test_an_unpaid_expired_hold_says_the_customer_was_not_charged(): void {
		$booking = $this->booking_in( BookingStatus::Expired, Booking::REFUND_NONE );

		$this->assertFalse( CustomerStatus::paid_without_seats( $booking ) );
		$this->assertSame( 'Expired', CustomerStatus::label( $booking ) );
		$this->assertStringContainsString( 'You were not charged', CustomerStatus::message( $booking )['text'] );
	}

	public function test_a_payment_without_seats_never_says_not_charged_and_promises_the_refund(): void {
		foreach ( array( Booking::REFUND_DUE, Booking::REFUND_REQUESTED, Booking::REFUND_FAILED ) as $state ) {
			$booking = $this->booking_in( BookingStatus::Expired, $state );
			$message = CustomerStatus::message( $booking );

			$this->assertTrue( CustomerStatus::paid_without_seats( $booking ), $state );
			$this->assertSame( 'Refund due', CustomerStatus::label( $booking ), $state );
			$this->assertSame( 'refund', CustomerStatus::css_class( $booking ), $state );
			$this->assertStringNotContainsString( 'not charged', $message['text'], $state );
			$this->assertStringContainsString( 'We received your payment', $message['text'], $state );
			$this->assertStringContainsString( '59.00', $message['text'], $state );
		}
	}

	public function test_a_refunded_payment_without_seats_says_it_was_refunded(): void {
		$booking = $this->booking_in( BookingStatus::Expired, Booking::REFUND_DONE );
		$message = CustomerStatus::message( $booking );

		$this->assertSame( 'Refunded', CustomerStatus::label( $booking ) );
		$this->assertStringContainsString( 'was refunded to your original payment method', $message['text'] );
		$this->assertStringNotContainsString( 'not charged', $message['text'] );
	}

	public function test_cancelled_bookings_describe_their_refund(): void {
		$done    = CustomerStatus::message( $this->booking_in( BookingStatus::Cancelled, Booking::REFUND_DONE ) )['text'];
		$failed  = CustomerStatus::message( $this->booking_in( BookingStatus::Cancelled, Booking::REFUND_FAILED ) )['text'];
		$no_paid = CustomerStatus::message( $this->booking_in( BookingStatus::Cancelled, Booking::REFUND_NONE ) )['text'];

		$this->assertStringContainsString( 'A refund was issued', $done );
		$this->assertStringContainsString( 'being processed by our team', $failed );
		$this->assertSame( 'This booking was cancelled.', $no_paid );
	}

	public function test_other_states_keep_their_plain_label(): void {
		$confirmed = $this->booking_in( BookingStatus::Confirmed, Booking::REFUND_NONE );
		$this->assertSame( 'Confirmed', CustomerStatus::label( $confirmed ) );
		$this->assertSame( 'confirmed', CustomerStatus::css_class( $confirmed ) );
		$this->assertNull( CustomerStatus::message( $confirmed ) );
	}
}
