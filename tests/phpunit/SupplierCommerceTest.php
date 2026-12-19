<?php
/**
 * Task 3 with payments: checkout, payment and refunds against the (in-process) supplier.
 *
 * @group woocommerce
 */

namespace TourBooking\Tests;

use TourBooking\Bookings\Booking;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Bookings\CustomerStatus;
use TourBooking\Plugin;
use TourBooking\Tests\Support\SupplierFixtures;

/**
 * @group woocommerce
 */
final class SupplierCommerceTest extends WooTestCase {

	use SupplierFixtures;

	public function set_up(): void {
		parent::set_up();
		update_option( 'wptb_payments', '1' );
		$this->start_supplier();
	}

	public function tear_down(): void {
		try {
			$this->stop_supplier();
		} finally {
			parent::tear_down();
		}
	}

	/** @return array{0: Booking, 1: \WC_Order} A linked hold with a placed order (checkout done). */
	private function checkout( int $departure_id, int $seats = 2 ): array {
		$customer = $this->make_customer();
		$booking  = $this->hold( $this->dep( $departure_id ), $customer, $seats );
		$this->assertSame( Booking::SUPPLIER_HELD, $booking->supplier_state );
		$order = $this->make_order( array( $booking ), $customer );
		return array( $this->fresh( $booking ), $order );
	}

	public function test_place_order_extends_the_supplier_hold_beyond_the_payment_window(): void {
		[ $dep ]            = $this->linked_departure( 6 );
		[ $booking ]        = $this->checkout( $dep->id );
		$supplier_expiry    = strtotime( $booking->supplier_hold_expires_at . ' UTC' );
		$local_expiry       = strtotime( $booking->expires_at . ' UTC' );
		$this->assertGreaterThanOrEqual( $local_expiry + 600, $supplier_expiry, 'the supplier hold outlives the local payment window' );
	}

	public function test_place_order_is_refused_while_the_supplier_cannot_be_reached(): void {
		[ $dep, $sid ] = $this->linked_departure( 6 );
		$customer      = $this->make_customer();
		$booking       = $this->hold( $dep, $customer, 2 );
		// The local payment window (60 min) is longer than the supplier hold: an extend is needed.
		$this->supplier->fail_next( 'down', 5 );
		try {
			$this->make_order( array( $booking ), $customer );
			$this->fail( 'the order must not be placed without a live supplier hold' );
		} catch ( \Exception $e ) {
			$this->assertStringContainsString( 'could not reach the tour operator', $e->getMessage() );
		}
		$after = $this->fresh( $booking );
		$this->assertSame( BookingStatus::Held, $after->status, 'seats still held; nothing cancelled' );
		$this->assertSame( 2, $this->supplier->ours( $sid ) );
	}

	public function test_paid_booking_is_confirmed_at_the_supplier_with_one_confirmation_email(): void {
		[ $dep, $sid ]        = $this->linked_departure( 6 );
		[ $booking, $order ]  = $this->checkout( $dep->id );
		$this->fresh_order( $order )->payment_complete( 'txn-sup-1' );
		$this->fresh_order( $order )->payment_complete( 'txn-sup-1' ); // Gateway retries the callback.

		$paid = $this->fresh( $booking );
		$this->assertSame( BookingStatus::Confirmed, $paid->status );
		$this->assertSame( Booking::SUPPLIER_CONFIRMED, $paid->supplier_state );
		$this->assertSame( 'confirmed', $this->supplier->hold_status( $paid->supplier_reference ) );
		$this->assertSame( 2, $this->supplier->ours( $sid ) );
		$this->assertSame( 1, $this->mails_with( 'Booking confirmed: ' . $booking->booking_ref ) );
		$this->assertFalse( CustomerStatus::awaiting_supplier( $paid ) );
	}

	public function test_confirmation_outage_after_payment_keeps_the_payment_and_recovers(): void {
		[ $dep, $sid ]       = $this->linked_departure( 6 );
		[ $booking, $order ] = $this->checkout( $dep->id );
		$this->supplier->fail_next( 'down', 1 );
		$this->fresh_order( $order )->payment_complete( 'txn-sup-2' );

		$paid = $this->fresh( $booking );
		$this->assertSame( BookingStatus::Confirmed, $paid->status, 'payment is kept' );
		$this->assertSame( Booking::SUPPLIER_HELD, $paid->supplier_state );
		$this->assertSame( Booking::REFUND_NONE, $paid->refund_state );
		$this->assertSame( 0, \WPTB_Unit_Gateway::$refund_calls, 'never refunded because of an outage' );
		$this->assertTrue( CustomerStatus::awaiting_supplier( $paid ) );
		$this->assertSame( 0, $this->mails_with( 'Booking confirmed: ' ), 'confirmation e-mail waits for the supplier' );

		$this->run_worker();
		$done = $this->fresh( $booking );
		$this->assertSame( Booking::SUPPLIER_CONFIRMED, $done->supplier_state );
		$this->assertSame( 2, $this->supplier->ours( $sid ) );
		$this->assertSame( 1, $this->mails_with( 'Booking confirmed: ' . $booking->booking_ref ) );
	}

	public function test_supplier_hold_lapsed_during_outage_is_reheld_then_confirmed(): void {
		[ $dep, $sid ]       = $this->linked_departure( 6 );
		[ $booking, $order ] = $this->checkout( $dep->id );
		$this->supplier->fail_next( 'down', 1 );
		$this->fresh_order( $order )->payment_complete( 'txn-sup-3' );
		$this->supplier->sim( 'expire', array( 'agency_reference' => $booking->supplier_reference ) );

		$this->run_worker();
		$done = $this->fresh( $booking );
		$this->assertSame( BookingStatus::Confirmed, $done->status );
		$this->assertSame( Booking::SUPPLIER_CONFIRMED, $done->supplier_state );
		$this->assertSame( $booking->booking_ref . '-1', $done->supplier_reference, 'held again under a new reference' );
		$this->assertSame( 2, $this->supplier->ours( $sid ) );
		$this->assertSame( 0, \WPTB_Unit_Gateway::$refund_calls );
	}

	public function test_supplier_refusal_after_payment_cancels_and_refunds_exactly_once(): void {
		[ $dep, $sid ]       = $this->linked_departure( 3 );
		[ $booking, $order ] = $this->checkout( $dep->id, 2 );
		$this->supplier->sim( 'expire', array( 'agency_reference' => $booking->supplier_reference ) );
		$this->supplier->rival( $sid, 3 ); // Another agency takes every seat.
		$this->mails = array();

		$this->fresh_order( $order )->payment_complete( 'txn-sup-4' );
		$this->fresh_order( $order )->payment_complete( 'txn-sup-4' );
		$this->run_worker();
		$this->module->reconciler()->converge_all();

		$after = $this->fresh( $booking );
		$this->assertSame( BookingStatus::Cancelled, $after->status );
		$this->assertSame( 'supplier_rejected', $after->cancel_reason );
		$this->assertSame( Booking::REFUND_DONE, $after->refund_state );
		$this->assertSame( 1, \WPTB_Unit_Gateway::$refund_calls, 'one automatic full refund' );
		$this->assertCount( 1, $this->fresh_order( $order )->get_refunds() );
		$this->assertSame( 0, $this->seats_reserved( $dep->id ) );
		$this->assertSame( 0, $this->supplier->ours( $sid ) );
		$this->assertSame( 1, $this->mails_with( 'We could not confirm your booking ' . $booking->booking_ref ) );
		$this->assertSame( 1, $this->mails_with( 'Action needed: supplier refused booking ' . $booking->booking_ref ) );
		$this->assertSame( 0, $this->mails_with( 'Booking cancelled: ' ), 'no generic cancellation e-mail' );
		$this->assertSame( 0, $this->mails_with( 'Booking confirmed: ' ) );
	}

	public function test_tour_page_says_supplier_tours_are_confirmed_by_the_operator_after_payment(): void {
		$this->linked_departure( 6 );
		$supplier_tour = $this->tour_page( $this->linked_tour() );
		$this->assertStringContainsString( 'Choose a date and pay securely online.', $supplier_tour );
		$this->assertStringContainsString( 'once your payment goes through, we confirm your seats with them', $supplier_tour );
		$this->assertStringContainsString( 'you get a full refund automatically', $supplier_tour );
		$this->assertStringNotContainsString( 'confirmed the moment your payment goes through', $supplier_tour, 'a supplier tour is not confirmed by the payment itself' );
		$this->assertStringNotContainsString( 'No payment is taken online', $supplier_tour );

		// An agency-operated tour on the same site: the payment confirms it (Task 2 text).
		$local = $this->make_tour( array( 'post_title' => 'Our own walk' ) );
		$this->make_departure( $local, 4 );
		$agency_tour = $this->tour_page( $local );
		$this->assertStringContainsString( 'confirmed the moment your payment goes through', $agency_tour );
		$this->assertStringNotContainsString( 'partner tour operator', $agency_tour );

		// Supplier synchronisation off (SUPPLIER=0): the mapped tour is sold like any other.
		Plugin::instance()->disable_supplier();
		$this->assertStringContainsString( 'confirmed the moment your payment goes through', $this->tour_page( $this->linked_tour() ) );
	}

	public function test_late_payment_after_expiry_is_held_again_at_the_supplier(): void {
		[ $dep, $sid ]       = $this->linked_departure( 6 );
		[ $booking, $order ] = $this->checkout( $dep->id );
		$this->lapse( $booking );
		Plugin::instance()->bookings()->expire_due( 100, $dep->id );
		$this->run_worker(); // Released at the supplier.
		$this->assertSame( 0, $this->supplier->ours( $sid ) );

		$this->fresh_order( $order )->payment_complete( 'txn-sup-5' ); // The payment arrives late.
		$this->run_worker();
		$after = $this->fresh( $booking );
		$this->assertSame( BookingStatus::Confirmed, $after->status );
		$this->assertSame( Booking::SUPPLIER_CONFIRMED, $after->supplier_state );
		$this->assertSame( $booking->booking_ref . '-1', $after->supplier_reference );
		$this->assertSame( 2, $this->supplier->ours( $sid ) );
	}

	public function test_customer_self_cancel_refunds_now_and_cancels_at_the_supplier_later(): void {
		[ $dep, $sid ]       = $this->linked_departure( 6 );
		[ $booking, $order ] = $this->checkout( $dep->id );
		$this->fresh_order( $order )->payment_complete( 'txn-sup-6' );
		$this->assertSame( Booking::SUPPLIER_CONFIRMED, $this->fresh( $booking )->supplier_state );

		$this->supplier->fail_next( 'down', 1 ); // The supplier is down at that moment.
		$this->commerce->cancellation()->cancel_for_customer( $booking->id, (int) $booking->user_id );
		$after = $this->fresh( $booking );
		$this->assertSame( BookingStatus::Cancelled, $after->status );
		$this->assertSame( Booking::REFUND_DONE, $after->refund_state, 'the refund does not wait for the supplier' );

		$this->run_worker();
		$this->run_worker();
		$this->assertSame( Booking::SUPPLIER_RELEASED, $this->fresh( $booking )->supplier_state );
		$this->assertSame( 0, $this->supplier->ours( $sid ) );
	}
}
