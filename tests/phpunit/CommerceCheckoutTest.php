<?php
/**
 * Task 2: cart, checkout linking, payments, failures, late payments, refunds, expiry.
 *
 * @group woocommerce
 */

namespace TourBooking\Tests;

use TourBooking\Bookings\Booking;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Commerce\CartBridge;
use TourBooking\Commerce\Integration;
use TourBooking\Commerce\TourProduct;
use TourBooking\Frontend\BookingFormHandler;
use TourBooking\Plugin;

/**
 * @group woocommerce
 */
final class CommerceCheckoutTest extends WooTestCase {

	public function test_hpos_storage_matches_the_configuration_and_compatibility_is_declared(): void {
		$hpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$this->assertSame( 'hpos' === WPTB_TEST_WC, $hpos );

		$features = wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class );
		$plugins  = $features->get_compatible_plugins_for_feature( 'custom_order_tables' );
		$this->assertContains( plugin_basename( WPTB_FILE ), $plugins['compatible'] );
		$this->assertNotContains( plugin_basename( WPTB_FILE ), $plugins['incompatible'] );
		$blocks = $features->get_compatible_plugins_for_feature( 'cart_checkout_blocks' );
		$this->assertContains( plugin_basename( WPTB_FILE ), $blocks['compatible'] );
	}

	public function test_hold_reserves_seats_and_a_replay_returns_the_same_hold(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$key       = wp_generate_uuid4();
		$first     = $this->hold( $departure, null, 2, array( 'idempotency_key' => $key ) );
		$again     = $this->hold( $departure, null, 2, array( 'idempotency_key' => $key ) );

		$this->assertSame( BookingStatus::Held, $first->status );
		$this->assertSame( $first->id, $again->id );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
		$this->assertNotNull( $first->expires_at );
		$this->assertEqualsWithDelta( time() + 15 * 60, strtotime( $first->expires_at . ' UTC' ), 5 );

		// Same key from another browser (different owner token): never someone else's hold.
		$this->reset_shopper();
		$this->assertBookingError( 'duplicate_conflict', fn() => $this->hold( $departure, null, 2, array( 'idempotency_key' => $key ) ) );
	}

	public function test_cart_line_price_comes_from_the_booking_and_direct_adds_are_refused(): void {
		$departure = $this->make_departure( $this->make_tour( array( 'price' => '65.00' ) ), 5 );
		$booking   = $this->hold( $departure, null, 3 );
		$cart      = $this->commerce->cart();

		$key  = $cart->add_booking( $booking );
		$same = $cart->add_booking( $booking ); // Double click / refresh.
		$this->assertSame( $key, $same );
		$this->assertCount( 1, WC()->cart->get_cart() );

		WC()->cart->calculate_totals();
		$line = WC()->cart->get_cart_item( $key );
		$this->assertSame( 1, (int) $line['quantity'] );
		$this->assertEqualsWithDelta( 195.0, (float) $line['line_total'], 0.001 );
		$this->assertEqualsWithDelta( 195.0, (float) WC()->cart->get_total( 'edit' ), 0.001 );

		// A tampered quantity is ignored (sold individually) and the price stays the booking's.
		WC()->cart->set_quantity( $key, 5 );
		WC()->cart->calculate_totals();
		$this->assertEqualsWithDelta( 195.0, (float) WC()->cart->get_total( 'edit' ), 0.001 );

		// ?add-to-cart= / Store API add-item / "order again" all go through add_to_cart().
		$this->assertFalse( WC()->cart->add_to_cart( TourProduct::id(), 1 ) );
		$this->assertFalse( wc_get_product( TourProduct::id() )->is_purchasable() );
		$this->assertCount( 1, WC()->cart->get_cart() );
	}

	public function test_paid_form_flow_holds_seats_and_sends_the_customer_to_checkout(): void {
		update_option( Integration::OPTION_PAYMENTS, '1' );
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$handler   = new BookingFormHandler( $this->live, $this->commerce->cart() );
		$input     = array(
			'action'                        => BookingFormHandler::ACTION,
			BookingFormHandler::NONCE_FIELD => wp_create_nonce( BookingFormHandler::NONCE_ACTION ),
			'idempotency_key'               => wp_generate_uuid4(),
			'departure_id'                  => (string) $departure->id,
			'seats'                         => '2',
		);

		$this->assertSame( wc_get_checkout_url(), $handler->process( $input, '203.0.113.9' ) );
		$this->assertSame( wc_get_checkout_url(), $handler->process( $input, '203.0.113.9' ) ); // Replay.
		$this->assertSame( 1, $this->booking_count( "status = 'held'" ) );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
		$this->assertCount( 1, WC()->cart->get_cart() );

		// Replaying the same form after the hold lapsed does not resurrect it.
		$booking = $this->live->find_by_ref( $this->repository->find_by_idempotency_key( $input['idempotency_key'] )->booking_ref );
		$this->lapse( $booking );
		$this->live->expire( $booking->id );
		$url = $handler->process( $input, '203.0.113.9' );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		$this->assertSame( BookingFormHandler::HOLD_EXPIRED, $args['wptb_error'] ?? '' );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );
	}

	public function test_placing_the_order_links_the_booking_extends_the_hold_and_copies_the_customer(): void {
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$booking   = $this->hold( $departure, null, 2 ); // Guest hold; account created at checkout.
		wp_set_current_user( $customer );
		$order = $this->make_order( array( $booking ), $customer );

		$linked = $this->fresh( $booking );
		$this->assertSame( $order->get_id(), $linked->order_id );
		$this->assertSame( $customer, $linked->user_id );
		$this->assertSame( 'Billing Person', $linked->customer_name );
		$this->assertSame( 'billing@example.com', $linked->customer_email );
		$this->assertEqualsWithDelta( time() + 60 * 60, strtotime( $linked->expires_at . ' UTC' ), 5 );
		$this->assertSame( (string) $booking->id, (string) $order->get_items()[ $linked->order_item_id ]->get_meta( '_wptb_booking_id' ) );
	}

	public function test_an_order_cannot_take_a_lapsed_hold_or_someone_elses_booking(): void {
		$alice     = $this->make_customer();
		$bob       = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour(), 5 );

		$lapsed = $this->hold( $departure, $alice, 2 );
		$this->lapse( $lapsed );
		wp_set_current_user( $alice );
		$order = $this->make_order( array( $lapsed ), $alice, false );
		try {
			$this->commerce->orders()->link_order( $order );
			$this->fail( 'A lapsed hold must not be linked.' );
		} catch ( \Exception $e ) {
			$this->assertStringContainsString( 'expired', $e->getMessage() );
		}
		$this->assertSame( BookingStatus::Expired, $this->fresh( $lapsed )->status );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );

		$alices = $this->hold( $departure, $alice, 1 );
		$this->reset_shopper(); // Bob's browser: different session, different account.
		wp_set_current_user( $bob );
		$order = $this->make_order( array( $alices ), $bob, false );
		$this->expectException( \Exception::class );
		$this->commerce->orders()->link_order( $order );
	}

	public function test_duplicate_payment_events_confirm_once_and_send_one_email(): void {
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour(), 5 );
		wp_set_current_user( $customer );
		$booking = $this->hold( $departure, $customer, 2 );
		$order   = $this->make_order( array( $booking ), $customer );
		$this->mails = array();

		$order->payment_complete( 'txn-1' );
		$this->fresh_order( $order )->payment_complete( 'txn-1' );        // Gateway retries the callback.
		$this->fresh_order( $order )->update_status( 'completed' );      // Admin completes the order.
		do_action( 'woocommerce_payment_complete', $order->get_id(), 'txn-1' ); // Out-of-order replay.

		$fresh = $this->fresh( $booking );
		$this->assertSame( BookingStatus::Confirmed, $fresh->status );
		$this->assertNotNull( $fresh->paid_at );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
		$this->assertSame( 1, $this->count_notes( $order, 'confirmed (paid)' ) );
		$this->assertSame( 1, $this->mails_matching( 'confirmed' ) );
	}

	public function test_failed_payment_keeps_the_hold_and_a_retry_confirms(): void {
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour(), 5 );
		wp_set_current_user( $customer );
		$booking = $this->hold( $departure, $customer, 2 );
		$order   = $this->make_order( array( $booking ), $customer );

		$order->update_status( 'failed' );
		$this->assertSame( BookingStatus::Held, $this->fresh( $booking )->status );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
		$this->assertSame( 1, $this->count_notes( $order, 'stay held until' ) );
		$this->assertTrue( $this->fresh_order( $order )->needs_payment() );

		$this->fresh_order( $order )->payment_complete( 'txn-retry' );
		$this->assertSame( BookingStatus::Confirmed, $this->fresh( $booking )->status );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
	}

	/** Found in the browser test: the Checkout block retried a failed payment in a NEW order. */
	public function test_retry_in_a_new_order_cancels_the_old_order_and_a_late_payment_of_it_is_flagged(): void {
		$this->fresh_woocommerce_mailer(); // WooCommerce's customer e-mails live, so their absence is checked.
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour(), 5 );
		wp_set_current_user( $customer );
		$booking = $this->hold( $departure, $customer, 2 );
		$first   = $this->make_order( array( $booking ), $customer );
		$first->update_status( 'failed' );

		$second = $this->make_order( array( $this->fresh( $booking ) ), $customer ); // Retry: new order.
		$this->assertSame( $second->get_id(), $this->fresh( $booking )->order_id );
		$this->assertTrue( $this->fresh_order( $first )->has_status( 'cancelled' ), 'Superseded order can no longer be paid.' );
		$this->assertSame( BookingStatus::Held, $this->fresh( $booking )->status, 'Cancelling the old order keeps the hold.' );

		$this->fresh_order( $second )->payment_complete( 'txn-2' );
		$this->assertSame( BookingStatus::Confirmed, $this->fresh( $booking )->status );
		$this->mails = array();

		// An asynchronous gateway pays the superseded order anyway (twice).
		$this->fresh_order( $first )->payment_complete( 'txn-1' );
		do_action( 'woocommerce_payment_complete', $first->get_id(), 'txn-1' );
		$this->assertTrue( $this->fresh_order( $first )->has_status( 'on-hold' ) );
		$this->assertSame( 1, $this->count_notes( $first, 'belong to another order' ) );
		$this->assertSame( 1, $this->mails_matching( 'Action needed: refund duplicate payment' ) );
		// The customer is told once that this payment will be refunded, and is not sent
		// WooCommerce's "we're processing your order" for it.
		$to_customer = $this->mails_to( 'billing@example.com' );
		$this->assertCount( 1, $to_customer, 'Customer mails: ' . implode( ' | ', array_column( $to_customer, 'subject' ) ) );
		$this->assertStringContainsString( 'Duplicate payment for order #' . $first->get_order_number(), $to_customer[0]['subject'] );
		$this->assertSame( $second->get_id(), $this->fresh( $booking )->order_id );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
	}

	public function test_late_payment_after_expiry_gets_the_seats_back_when_available(): void {
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour(), 5 );
		wp_set_current_user( $customer );
		$booking = $this->hold( $departure, $customer, 2 );
		$order   = $this->make_order( array( $booking ), $customer );

		$this->lapse( $booking );
		$this->assertSame( 1, $this->live->expire_due() );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );
		$this->assertTrue( $this->fresh_order( $order )->has_status( 'cancelled' ), 'Unpaid order is cancelled once nothing is held.' );

		// The asynchronous gateway confirms the (cancelled) order afterwards.
		$this->fresh_order( $order )->payment_complete( 'txn-late' );
		$fresh = $this->fresh( $booking );
		$this->assertSame( BookingStatus::Confirmed, $fresh->status );
		$this->assertSame( '', $fresh->cancel_reason );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
		$this->assertEmpty( ( new \TourBooking\Bookings\Reconciler() )->drift() );
	}

	public function test_payment_landing_while_the_sweeper_cancels_the_order_keeps_the_booking_and_restores_the_order(): void {
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour(), 5 );
		wp_set_current_user( $customer );
		$booking = $this->hold( $departure, $customer, 2 );
		$order   = $this->make_order( array( $booking ), $customer );
		$this->lapse( $booking );

		// The race found by the adversarial suite: the sweeper expires the hold and checks that
		// nothing on the order holds seats; a gateway callback then re-reserves and confirms the
		// booking; only then does the sweeper's "cancelled" status reach the order hooks.
		$live   = $this->live;
		$inject = static function ( $order_id, $from, $to ) use ( $live, $booking, $order ) {
			if ( 'cancelled' === $to && (int) $order_id === $order->get_id() ) {
				$live->mark_paid( $booking->id );
			}
		};
		add_action( 'woocommerce_order_status_changed', $inject, 5, 3 );
		try {
			$this->assertSame( 1, $this->live->expire_due() );
		} finally {
			remove_action( 'woocommerce_order_status_changed', $inject, 5 );
		}

		$fresh = $this->fresh( $booking );
		$this->assertSame( BookingStatus::Confirmed, $fresh->status, 'A paid booking is never cancelled by the sweeper.' );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
		$stored = \TourBooking\Commerce\OrderSync::fresh_order( $order->get_id() );
		$this->assertTrue( $stored->has_status( wc_get_is_paid_statuses() ), 'Order restored, got ' . $stored->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, 'was restored' ) );
		$this->assertEmpty( ( new \TourBooking\Bookings\Reconciler() )->drift() );
	}

	public function test_late_payment_when_sold_out_puts_the_order_on_hold_and_alerts_once(): void {
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour(), 2 );
		wp_set_current_user( $customer );
		$booking = $this->hold( $departure, $customer, 2 );
		$order   = $this->make_order( array( $booking ), $customer );
		$this->lapse( $booking );
		$this->live->expire_due();

		$this->live->create( $this->request( $departure, array( 'seats' => '2' ) ) ); // Someone else takes the seats.
		$this->mails = array();

		$this->fresh_order( $order )->payment_complete( 'txn-late' );
		$this->assertTrue( $this->fresh_order( $order )->has_status( 'on-hold' ) );

		// An admin's own status change is respected (they may have rebooked the customer).
		$this->fresh_order( $order )->update_status( 'processing' );
		$this->assertTrue( $this->fresh_order( $order )->has_status( 'processing' ), 'Admin override kept.' );

		// A duplicate gateway callback that lands after the first one flagged the order (the
		// parallel-webhook interleaving) puts it back on hold, with no second note or alert.
		do_action( 'woocommerce_payment_complete', $order->get_id(), 'txn-late' );
		$this->assertTrue( $this->fresh_order( $order )->has_status( 'on-hold' ), 'Duplicate callback cannot leave it processing.' );

		$fresh = $this->fresh( $booking );
		$this->assertSame( BookingStatus::Expired, $fresh->status );
		$this->assertSame( Booking::REFUND_DUE, $fresh->refund_state );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ), 'Never overbooked.' );
		$this->assertSame( 1, $this->count_notes( $order, 'no longer available' ) );
		$this->assertSame( 1, $this->mails_matching( 'has no seats' ) );

		$problems = $this->commerce->reconciler()->problems();
		$this->assertContains( 'refund_due', array_column( $problems, 'problem' ) );
	}

	/**
	 * Found in the browser test: a customer whose late payment found the departure sold out
	 * was sent WooCommerce's "we're processing your order" and nothing else.
	 */
	public function test_payment_without_seats_tells_the_customer_once_and_never_says_processing(): void {
		$customer = $this->make_customer();
		wp_set_current_user( $customer );

		// Control: an ordinary payment does send WooCommerce's own customer e-mail, so its
		// absence below means the e-mail was suppressed, not that none are captured.
		$this->fresh_woocommerce_mailer();
		$ok = $this->make_order( array( $this->hold( $this->make_departure( $this->make_tour(), 5 ), $customer, 1 ) ), $customer );
		$this->mails = array();
		$ok->payment_complete( 'txn-ok' );
		$woo_mails = array_filter( $this->mails_to( 'billing@example.com' ), static fn( $m ) => ! str_contains( $m['subject'], 'Booking confirmed' ) );
		$this->assertNotEmpty( $woo_mails, 'WooCommerce e-mails the customer about an ordinary paid order.' );

		// The hold lapses and someone else takes the last seats.
		$departure = $this->make_departure( $this->make_tour( array( 'price' => '59.00' ) ), 2 );
		$booking   = $this->hold( $departure, $customer, 2 );
		$order     = $this->make_order( array( $booking ), $customer );
		$this->lapse( $booking );
		$this->live->expire_due();
		$this->live->create( $this->request( $departure, array( 'seats' => '2' ) ) );
		$this->mails = array();

		$this->fresh_order( $order )->payment_complete( 'txn-late' );
		// Duplicate callbacks: payment_complete() again (an on-hold order is payable, so
		// WooCommerce moves it back to processing and would e-mail again), and a replay.
		$this->fresh_order( $order )->payment_complete( 'txn-late' );
		do_action( 'woocommerce_payment_complete', $order->get_id(), 'txn-late' );

		$to_customer = $this->mails_to( 'billing@example.com' );
		$this->assertCount( 1, $to_customer, 'Customer mails: ' . implode( ' | ', array_column( $to_customer, 'subject' ) ) );
		$this->assertStringContainsString( 'could not confirm your booking ' . $booking->booking_ref, $to_customer[0]['subject'] );
		$this->assertStringContainsString( 'full refund of', $to_customer[0]['message'] );
		$this->assertStringContainsString( '118.00', $to_customer[0]['message'] );
		$this->assertStringContainsString( 'Refund due', $to_customer[0]['message'] );
		$this->assertStringNotContainsString( 'not charged', $to_customer[0]['message'] );

		$this->assertTrue( $this->fresh_order( $order )->has_status( 'on-hold' ) );
		$this->assertSame( Booking::REFUND_DUE, $this->fresh( $booking )->refund_state );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ), 'Never overbooked.' );
		$this->assertSame( 1, $this->mails_matching( 'has no seats' ), 'Admin alerted once.' );
		$this->assertTrue( $this->commerce->orders()->paid_without_seats( $this->fresh_order( $order ) ) );
		$this->assertFalse( $this->commerce->orders()->paid_without_seats( $this->fresh_order( $ok ) ) );
	}

	public function test_on_hold_order_moves_the_booking_to_pending_which_never_expires(): void {
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour(), 5 );
		wp_set_current_user( $customer );
		$booking = $this->hold( $departure, $customer, 2 );
		$order   = $this->make_order( array( $booking ), $customer );

		$order->update_status( 'on-hold' ); // e.g. bank transfer.
		$this->assertSame( BookingStatus::Pending, $this->fresh( $booking )->status );
		$this->lapse( $booking );
		$this->assertSame( 0, $this->live->expire_due() );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );

		$this->fresh_order( $order )->update_status( 'processing' );
		$this->assertSame( BookingStatus::Confirmed, $this->fresh( $booking )->status );
	}

	public function test_cancelling_the_order_releases_the_seats_once(): void {
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour(), 5 );
		wp_set_current_user( $customer );
		$booking = $this->hold( $departure, $customer, 2 );
		$order   = $this->make_order( array( $booking ), $customer );

		$order->update_status( 'cancelled' );
		$this->fresh_order( $order )->update_status( 'cancelled' );

		$fresh = $this->fresh( $booking );
		$this->assertSame( BookingStatus::Cancelled, $fresh->status );
		$this->assertSame( 'order_cancelled', $fresh->cancel_reason );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );
	}

	public function test_a_full_line_refund_cancels_that_booking_and_a_partial_one_does_not(): void {
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour( array( 'price' => '40.00' ) ), 10 );
		wp_set_current_user( $customer );
		$a     = $this->hold( $departure, $customer, 2 );
		$b     = $this->hold( $departure, $customer, 3 );
		$order = $this->make_order( array( $a, $b ), $customer );
		$order->payment_complete( 'txn' );
		$a = $this->fresh( $a );
		$b = $this->fresh( $b );

		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => '10.00',
				'line_items' => array( $b->order_item_id => array( 'qty' => 0, 'refund_total' => '10.00' ) ),
			)
		);
		$this->assertSame( BookingStatus::Confirmed, $this->fresh( $b )->status, 'Partial amount: booking stays.' );

		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => '80.00',
				'line_items' => array( $a->order_item_id => array( 'qty' => 1, 'refund_total' => '80.00' ) ),
			)
		);
		$this->assertSame( BookingStatus::Cancelled, $this->fresh( $a )->status );
		$this->assertSame( 'refunded', $this->fresh( $a )->cancel_reason );
		$this->assertSame( Booking::REFUND_DONE, $this->fresh( $a )->refund_state );
		$this->assertSame( BookingStatus::Confirmed, $this->fresh( $b )->status );
		$this->assertSame( 3, $this->seats_reserved( $departure->id ) );
	}

	public function test_trashing_an_unpaid_order_releases_its_hold_but_paid_bookings_stay(): void {
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour(), 10 );
		wp_set_current_user( $customer );
		$unpaid = $this->hold( $departure, $customer, 2 );
		$order1 = $this->make_order( array( $unpaid ), $customer );
		$paid   = $this->hold( $departure, $customer, 3 );
		$order2 = $this->make_order( array( $paid ), $customer );
		$order2->payment_complete( 'txn' );

		$this->fresh_order( $order1 )->delete( false ); // Trash.
		$this->fresh_order( $order2 )->delete( true );  // Permanent delete.

		$this->assertSame( BookingStatus::Cancelled, $this->fresh( $unpaid )->status );
		$this->assertSame( BookingStatus::Confirmed, $this->fresh( $paid )->status );
		$this->assertSame( 3, $this->seats_reserved( $departure->id ) );
	}

	public function test_sweeper_confirms_instead_of_expiring_when_the_order_was_paid_without_our_hooks(): void {
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour(), 5 );
		wp_set_current_user( $customer );
		$booking = $this->hold( $departure, $customer, 2 );
		$order   = $this->make_order( array( $booking ), $customer );

		// Simulate a crash: WooCommerce records the payment but our listeners never run.
		$sync = $this->commerce->orders();
		remove_action( 'woocommerce_payment_complete', array( $sync, 'on_payment_complete' ) );
		remove_action( 'woocommerce_order_status_changed', array( $sync, 'on_status_changed' ) );
		remove_action( 'woocommerce_order_status_processing', array( $sync, 'on_paid_status' ), 5 );
		$order->payment_complete( 'txn' );
		add_action( 'woocommerce_payment_complete', array( $sync, 'on_payment_complete' ) );
		add_action( 'woocommerce_order_status_changed', array( $sync, 'on_status_changed' ), 10, 4 );
		add_action( 'woocommerce_order_status_processing', array( $sync, 'on_paid_status' ), 5, 2 );
		$this->assertSame( BookingStatus::Held, $this->fresh( $booking )->status );

		$this->lapse( $booking );
		$this->assertSame( 0, $this->live->expire_due() );
		$this->assertSame( BookingStatus::Confirmed, $this->fresh( $booking )->status );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
	}

	public function test_lapsed_holds_never_turn_a_new_customer_away(): void {
		$departure = $this->make_departure( $this->make_tour(), 2 );
		$stale     = $this->hold( $departure, null, 2 );
		$this->lapse( $stale );

		$this->reset_shopper();
		$fresh = $this->hold( $departure, null, 2 ); // Sweeper has not run: lazy expiry frees the seats.
		$this->assertSame( BookingStatus::Held, $fresh->status );
		$this->assertSame( BookingStatus::Expired, $this->fresh( $stale )->status );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
	}

	public function test_checkout_validation_removes_a_lapsed_line_and_releases_it(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$booking   = $this->hold( $departure, null, 2 );
		$this->commerce->cart()->add_booking( $booking );
		$this->lapse( $booking );

		do_action( 'woocommerce_check_cart_items' );

		$this->assertCount( 0, WC()->cart->get_cart() );
		$this->assertSame( 1, wc_notice_count( 'error' ) );
		$this->assertSame( BookingStatus::Expired, $this->fresh( $booking )->status );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );
	}

	public function test_removing_the_cart_line_releases_the_hold(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$booking   = $this->hold( $departure, null, 2 );
		$key       = $this->commerce->cart()->add_booking( $booking );

		WC()->cart->remove_cart_item( $key );

		$this->assertSame( BookingStatus::Cancelled, $this->fresh( $booking )->status );
		$this->assertSame( 'removed', $this->fresh( $booking )->cancel_reason );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );
		$this->assertSame( 0, $this->mails_matching( 'cancelled' ), 'Removing a cart line sends no cancellation e-mail.' );
	}

	public function test_a_foreign_or_finished_booking_is_dropped_when_the_cart_loads(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$booking   = $this->hold( $departure, null, 2 );
		$cart      = $this->commerce->cart();
		$values    = array(
			'product_id'          => TourProduct::id(),
			CartBridge::ITEM_KEY => $booking->id,
		);

		$this->assertFalse( $cart->drop_invalid_from_session( false, 'k', $values ), 'Own live hold stays.' );
		$this->reset_shopper();
		$cart->owner_token(); // Another browser.
		$this->assertTrue( $cart->drop_invalid_from_session( false, 'k', $values ), 'Foreign hold is dropped.' );
		$this->assertTrue( $cart->drop_invalid_from_session( false, 'k', array( 'product_id' => TourProduct::id() ) ), 'Line without booking is dropped.' );
	}

	public function test_admin_cancelling_a_paid_booking_notes_the_order_and_moves_no_money(): void {
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour(), 5 );
		wp_set_current_user( $customer );
		$booking = $this->hold( $departure, $customer, 2 );
		$order   = $this->make_order( array( $booking ), $customer );
		$order->payment_complete( 'txn' );

		$this->live->cancel( $booking->id, 'admin' );

		$this->assertSame( 0, \WPTB_Unit_Gateway::$refund_calls );
		$this->assertSame( 1, $this->count_notes( $order, 'No refund was issued automatically' ) );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );
		$this->assertTrue( $this->fresh_order( $order )->is_paid() );
	}

	public function test_order_reconciler_repairs_a_holding_booking_on_a_cancelled_order(): void {
		$customer  = $this->make_customer();
		$departure = $this->make_departure( $this->make_tour(), 5 );
		wp_set_current_user( $customer );
		$booking = $this->hold( $departure, $customer, 2 );
		$order   = $this->make_order( array( $booking ), $customer );

		$sync = $this->commerce->orders();
		remove_action( 'woocommerce_order_status_changed', array( $sync, 'on_status_changed' ) );
		$order->update_status( 'cancelled' );
		add_action( 'woocommerce_order_status_changed', array( $sync, 'on_status_changed' ), 10, 4 );

		$reconciler = $this->commerce->reconciler();
		$this->assertContains( 'holding_closed', array_column( $reconciler->problems(), 'problem' ) );
		$this->assertSame( 1, $reconciler->fix()['fixed'] );
		$this->assertSame( BookingStatus::Cancelled, $this->fresh( $booking )->status );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );
		$this->assertSame( array(), $reconciler->problems() );
	}
}
