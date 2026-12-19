<?php
/**
 * Task 2: My Account > Bookings, ownership, customer cancellation and refunds.
 *
 * @group woocommerce
 */

namespace TourBooking\Tests;

use TourBooking\Bookings\Booking;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Commerce\AccountEndpoint;

/**
 * @group woocommerce
 */
final class CustomerAccountTest extends WooTestCase {

	/** A paid booking for $customer on a departure $days ahead. */
	private function paid_booking( int $customer, int $days = 7, int $seats = 2 ): array {
		$departure = $this->make_departure( $this->make_tour( array( 'price' => '50.00' ) ), 10, $days );
		wp_set_current_user( $customer );
		$booking = $this->hold( $departure, $customer, $seats );
		$order   = $this->make_order( array( $booking ), $customer );
		$order->payment_complete( 'txn-' . $booking->id );
		return array( $this->fresh( $booking ), $this->fresh_order( $order ), $departure );
	}

	public function test_customer_cancels_a_paid_booking_and_is_refunded_exactly_once(): void {
		$customer                          = $this->make_customer();
		[ $booking, $order, $departure ] = $this->paid_booking( $customer );
		$cancellation                      = $this->commerce->cancellation();

		$first  = $cancellation->cancel_for_customer( $booking->id, $customer );
		$second = $cancellation->cancel_for_customer( $booking->id, $customer ); // Double submit.

		$this->assertSame( 'cancelled', $first['status'] );
		$this->assertSame( Booking::REFUND_DONE, $first['refund'] );
		$this->assertSame( 'noop', $second['status'] );
		$this->assertSame( 1, \WPTB_Unit_Gateway::$refund_calls );
		$this->assertCount( 1, $this->fresh_order( $order )->get_refunds() );
		$this->assertEqualsWithDelta( 100.0, (float) $this->fresh_order( $order )->get_total_refunded(), 0.001 );

		$fresh = $this->fresh( $booking );
		$this->assertSame( BookingStatus::Cancelled, $fresh->status );
		$this->assertSame( 'customer', $fresh->cancel_reason );
		$this->assertSame( Booking::REFUND_DONE, $fresh->refund_state );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );
	}

	public function test_a_failed_refund_keeps_the_booking_cancelled_and_alerts_the_admin(): void {
		$customer                          = $this->make_customer();
		[ $booking, $order, $departure ] = $this->paid_booking( $customer );
		\WPTB_Unit_Gateway::$fail_refunds  = true;
		$this->mails                       = array();

		$result = $this->commerce->cancellation()->cancel_for_customer( $booking->id, $customer );

		$this->assertSame( Booking::REFUND_FAILED, $result['refund'] );
		$fresh = $this->fresh( $booking );
		$this->assertSame( BookingStatus::Cancelled, $fresh->status );
		$this->assertSame( Booking::REFUND_FAILED, $fresh->refund_state );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ), 'Seats are not re-held after a failed refund.' );
		$this->assertCount( 0, $this->fresh_order( $order )->get_refunds() );
		$this->assertSame( 1, $this->count_notes( $order, 'automatic refund' ) );
		$this->assertSame( 1, $this->mails_matching( 'refund failed' ) );
		$this->assertContains( 'refund_failed', array_column( $this->commerce->reconciler()->problems(), 'problem' ) );

		// Retrying the cancellation never triggers a second refund attempt.
		\WPTB_Unit_Gateway::$fail_refunds = false;
		$this->assertSame( 'noop', $this->commerce->cancellation()->cancel_for_customer( $booking->id, $customer )['status'] );
		$this->assertSame( 1, \WPTB_Unit_Gateway::$refund_calls );
	}

	public function test_online_cancellation_closes_48_hours_before_departure_site_time(): void {
		$customer          = $this->make_customer();
		[ $late, , $dep ]  = $this->paid_booking( $customer, 1 ); // Tomorrow: inside the cutoff.
		$cancellation      = $this->commerce->cancellation();

		$this->assertSame( 'too_late', $cancellation->refusal( $late ) );
		$result = $cancellation->cancel_for_customer( $late->id, $customer );
		$this->assertSame( 'refused', $result['status'] );
		$this->assertSame( BookingStatus::Confirmed, $this->fresh( $late )->status );
		$this->assertSame( 0, \WPTB_Unit_Gateway::$refund_calls );

		// Unpaid holds can always be released, even close to departure.
		$held = $this->hold( $dep, $customer, 1 );
		$this->assertNull( $cancellation->refusal( $held ) );
		$this->assertSame( 'cancelled', $cancellation->cancel_for_customer( $held->id, $customer )['status'] );

		// The deadline is computed in the site timezone.
		update_option( 'timezone_string', 'Asia/Tokyo' );
		[ $far ] = $this->paid_booking( $customer, 5 );
		$deadline = $cancellation->deadline( $far );
		$this->assertSame( 'Asia/Tokyo', $deadline->getTimezone()->getName() );
		$this->assertSame( '10:00', $deadline->format( 'H:i' ) );
	}

	public function test_someone_elses_booking_is_not_found(): void {
		$alice       = $this->make_customer();
		$bob         = $this->make_customer();
		[ $booking ] = $this->paid_booking( $alice );

		$this->assertBookingError( 'not_found', fn() => $this->commerce->cancellation()->cancel_for_customer( $booking->id, $bob ) );
		$this->assertBookingError( 'not_found', fn() => $this->commerce->cancellation()->cancel_for_customer( $booking->id, 0 ) );
		$this->assertNull( $this->commerce->account()->owned_booking( $booking->booking_ref, $bob ) );
		$this->assertNotNull( $this->commerce->account()->owned_booking( $booking->booking_ref, $alice ) );
		$this->assertSame( BookingStatus::Confirmed, $this->fresh( $booking )->status );
	}

	public function test_account_actions_need_the_owner_and_a_nonce_bound_to_the_booking(): void {
		$alice           = $this->make_customer();
		$bob             = $this->make_customer();
		[ $booking ]     = $this->paid_booking( $alice );
		[ $bobs ]        = $this->paid_booking( $bob );
		$account         = $this->commerce->account();
		$field           = AccountEndpoint::ACTION_FIELD;

		// No nonce / forged nonce.
		wp_set_current_user( $alice );
		$account->process_action( array( $field => 'cancel' ), $booking->booking_ref, $alice );
		$account->process_action( array( $field => 'cancel', '_wpnonce' => 'forged' ), $booking->booking_ref, $alice );
		// A valid nonce for Alice's OTHER booking id cannot cancel this one.
		$account->process_action( array( $field => 'cancel', '_wpnonce' => wp_create_nonce( AccountEndpoint::nonce_action( 'cancel', $booking->id + 999 ) ) ), $booking->booking_ref, $alice );
		$this->assertSame( BookingStatus::Confirmed, $this->fresh( $booking )->status );

		// Bob, logged in with his own valid nonce for Alice's booking id: not found.
		wp_set_current_user( $bob );
		$account->process_action( array( $field => 'cancel', '_wpnonce' => wp_create_nonce( AccountEndpoint::nonce_action( 'cancel', $booking->id ) ) ), $booking->booking_ref, $bob );
		$this->assertSame( BookingStatus::Confirmed, $this->fresh( $booking )->status );

		// The owner with the right nonce succeeds.
		wp_set_current_user( $alice );
		$url = $account->process_action( array( $field => 'cancel', '_wpnonce' => wp_create_nonce( AccountEndpoint::nonce_action( 'cancel', $booking->id ) ) ), $booking->booking_ref, $alice );
		$this->assertSame( AccountEndpoint::booking_url( $booking->booking_ref ), $url );
		$this->assertSame( BookingStatus::Cancelled, $this->fresh( $booking )->status );
		$this->assertSame( BookingStatus::Confirmed, $this->fresh( $bobs )->status );
	}

	public function test_bookings_list_shows_only_my_bookings_with_escaped_output(): void {
		$alice = $this->make_customer();
		$bob   = $this->make_customer();
		[ $mine ]   = $this->paid_booking( $alice );
		[ $theirs ] = $this->paid_booking( $bob );
		wp_update_post(
			array(
				'ID'         => $mine->tour_id,
				'post_title' => 'Evil <img src=x onerror=alert(1)> tour',
			)
		);

		wp_set_current_user( $alice );
		ob_start();
		$this->commerce->account()->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( $mine->booking_ref, $html );
		$this->assertStringNotContainsString( $theirs->booking_ref, $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringContainsString( 'Upcoming', $html );
	}

	/** Found in the browser test: My Account told a charged customer "You were not charged". */
	public function test_my_account_tells_a_customer_paid_without_seats_about_the_refund(): void {
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour( array( 'price' => '59.00' ) ), 1 );
		wp_set_current_user( $customer );
		$booking = $this->hold( $departure, $customer, 1 );
		$order   = $this->make_order( array( $booking ), $customer );
		$this->lapse( $booking );
		$this->live->expire_due();
		$this->live->create( $this->request( $departure, array( 'seats' => '1' ) ) ); // Sold out.
		$this->fresh_order( $order )->payment_complete( 'txn-late' );
		$booking = $this->fresh( $booking );
		$this->assertSame( Booking::REFUND_DUE, $booking->refund_state );

		$detail = $this->render_detail( $booking );
		$this->assertStringContainsString( 'We received your payment', $detail );
		$this->assertStringContainsString( 'Refund due', $detail );
		$this->assertStringNotContainsString( 'not charged', $detail );

		ob_start();
		$this->commerce->account()->render();
		$this->assertStringContainsString( 'Refund due', (string) ob_get_clean(), 'The bookings list agrees.' );

		ob_start();
		$this->commerce->orders()->customer_order_bookings( $this->fresh_order( $order ) );
		$this->assertStringContainsString( 'Refund due', (string) ob_get_clean(), 'The order page agrees.' );

		// The admin refunds the order line: the wording follows.
		$order = $this->fresh_order( $order );
		$items = $order->get_items();
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => $order->get_total(),
				'line_items' => array(
					key( $items ) => array(
						'qty'          => 1,
						'refund_total' => $order->get_total(),
					),
				),
			)
		);
		$refunded = $this->fresh( $booking );
		$this->assertSame( Booking::REFUND_DONE, $refunded->refund_state );
		$detail = $this->render_detail( $refunded );
		$this->assertStringContainsString( 'was refunded to your original payment method', $detail );
		$this->assertStringContainsString( 'Refunded', $detail );
		$this->assertStringNotContainsString( 'not charged', $detail );
	}

	public function test_an_unpaid_expired_hold_still_says_not_charged(): void {
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour(), 5 );
		wp_set_current_user( $customer );
		$booking = $this->hold( $departure, $customer, 1 );
		$this->make_order( array( $booking ), $customer );
		$this->lapse( $booking );
		$this->live->expire_due();

		$detail = $this->render_detail( $this->fresh( $booking ) );
		$this->assertStringContainsString( 'You were not charged', $detail );
		$this->assertStringNotContainsString( 'Refund due', $detail );
	}

	private function render_detail( Booking $booking ): string {
		return \TourBooking\Frontend\Templates::render( 'account-booking', $this->commerce->account()->detail_args( $booking ) );
	}

	public function test_detail_view_offers_pay_now_for_a_live_hold_and_cancel_within_policy(): void {
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour(), 5, 7 );
		wp_set_current_user( $customer );
		$held  = $this->hold( $departure, $customer, 2 );
		$order = $this->make_order( array( $held ), $customer );
		$held  = $this->fresh( $held );

		$args = $this->commerce->account()->detail_args( $held );
		$this->assertTrue( $args['can_pay'] );
		$this->assertTrue( $args['can_cancel'] );
		$this->assertSame( $order->get_id(), $args['order']->get_id() );

		$url = $this->commerce->account()->process_action(
			array(
				AccountEndpoint::ACTION_FIELD => 'pay',
				'_wpnonce'                    => wp_create_nonce( AccountEndpoint::nonce_action( 'pay', $held->id ) ),
			),
			$held->booking_ref,
			$customer
		);
		$this->assertSame( $order->get_checkout_payment_url(), $url );

		$this->lapse( $held );
		$this->assertFalse( $this->commerce->account()->detail_args( $this->fresh( $held ) )['can_pay'] );
	}
}
