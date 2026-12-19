<?php
/**
 * Base class for tests that need WooCommerce (run with WPTB_TEST_WC=hpos|posts; see
 * bin/test.sh). Skipped when WooCommerce is not loaded.
 *
 * The WooCommerce hooks are the real ones registered by Plugin::boot(), so these tests
 * exercise the same code paths as the live site: orders are created and paid through
 * WooCommerce's CRUD API, and our listeners react to WooCommerce's own events.
 */

namespace TourBooking\Tests;

use TourBooking\Bookings\Booking;
use TourBooking\Bookings\BookingRequest;
use TourBooking\Bookings\BookingService;
use TourBooking\Commerce\Integration;
use TourBooking\Commerce\OrderSync;
use TourBooking\Commerce\TourProduct;
use TourBooking\Plugin;
use TourBooking\Support\Db;
use TourBooking\Tours\Departure;

abstract class WooTestCase extends TestCase {

	protected Integration $commerce;
	protected BookingService $live;

	public function set_up(): void {
		parent::set_up();
		if ( '' === WPTB_TEST_WC || ! Integration::woocommerce_active() ) {
			$this->markTestSkipped( 'WooCommerce is not loaded (run with WPTB_TEST_WC=hpos or posts).' );
		}
		$commerce = Plugin::instance()->commerce();
		$this->assertNotNull( $commerce, 'Plugin did not boot the WooCommerce integration.' );
		$this->commerce = $commerce;
		$this->live     = Plugin::instance()->bookings();

		\WPTB_Unit_Gateway::$fail_refunds = false;
		\WPTB_Unit_Gateway::$refund_calls = 0;
		update_option( 'admin_email', 'admin@example.org' );
		$this->reset_shopper();
	}

	public function tear_down(): void {
		$this->reset_shopper();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/** A fresh, empty WooCommerce session and cart (a new browser). */
	protected function reset_shopper(): void {
		if ( function_exists( 'WC' ) ) {
			// Detach the old browser's end-of-request saves before dropping it.
			if ( WC()->customer ) {
				remove_action( 'shutdown', array( WC()->customer, 'save' ), 10 );
			}
			if ( WC()->session ) {
				remove_action( 'shutdown', array( WC()->session, 'save_data' ), 20 );
			}
			WC()->cart     = null;
			WC()->session  = null;
			WC()->customer = null;
		}
		wc_clear_notices_if_loaded();
	}

	protected function make_customer( string $login = '' ): int {
		$login = '' !== $login ? $login : 'cust' . wp_generate_password( 6, false, false );
		return self::factory()->user->create(
			array(
				'role'       => 'customer',
				'user_login' => $login,
				'user_email' => $login . '@example.com',
				'first_name' => ucfirst( $login ),
				'last_name'  => 'Tester',
			)
		);
	}

	/** A held booking (paid flow) owned by $user_id and the current WooCommerce session. */
	protected function hold( Departure $departure, ?int $user_id, int $seats = 2, array $overrides = array() ): Booking {
		$token   = $this->commerce->cart()->owner_token();
		$request = BookingRequest::for_cart(
			array_merge(
				array(
					'idempotency_key' => wp_generate_uuid4(),
					'departure_id'    => (string) $departure->id,
					'seats'           => (string) $seats,
				),
				$overrides
			),
			$user_id,
			$token,
			'Holder Name',
			'holder@example.com'
		);
		return $this->live->hold( $request )->booking;
	}

	/**
	 * An order for these bookings, as checkout would create it, linked to them.
	 *
	 * @param Booking[] $bookings
	 */
	protected function make_order( array $bookings, int $customer_id, bool $link = true ): \WC_Order {
		$order = wc_create_order( array( 'customer_id' => $customer_id ) );
		foreach ( $bookings as $booking ) {
			$item = new \WC_Order_Item_Product();
			$item->set_product( wc_get_product( TourProduct::id() ) );
			$item->set_name( 'Tour booking ' . $booking->booking_ref );
			$item->set_quantity( 1 );
			$item->set_subtotal( $booking->total );
			$item->set_total( $booking->total );
			$item->add_meta_data( OrderSync::ITEM_META, $booking->id, true );
			$order->add_item( $item );
		}
		$order->set_payment_method( 'wptb_unit' );
		$order->set_billing_first_name( 'Billing' );
		$order->set_billing_last_name( 'Person' );
		$order->set_billing_email( 'billing@example.com' );
		$order->set_billing_phone( '+1 555 0199' );
		$order->calculate_totals( false );
		$order->save();
		if ( $link ) {
			$this->commerce->orders()->link_order( $order );
		}
		return wc_get_order( $order->get_id() );
	}

	protected function fresh( Booking $booking ): Booking {
		return $this->repository->find( $booking->id );
	}

	protected function fresh_order( \WC_Order $order ): \WC_Order {
		return wc_get_order( $order->get_id() );
	}

	/** Pretend the hold ran out a minute ago (test-only shortcut; seats are untouched). */
	protected function lapse( Booking $booking ): void {
		$wpdb = Db::wpdb();
		$wpdb->update(
			Db::table( 'bookings' ),
			array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ),
			array( 'id' => $booking->id )
		);
	}

	/** @return string[] Order note texts, newest first. */
	protected function notes( \WC_Order $order ): array {
		return array_map( static fn( $note ) => $note->content, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
	}

	protected function count_notes( \WC_Order $order, string $needle ): int {
		return count( array_filter( $this->notes( $order ), static fn( $n ) => str_contains( $n, $needle ) ) );
	}

	/**
	 * WooCommerce's e-mail classes hook themselves in once, when the WC_Emails singleton is
	 * built; the WordPress test case restores the hook table after every test, so in later
	 * tests the singleton survives without its hooks and WooCommerce's customer e-mails go
	 * silent. Rebuild it inside the test that asserts on those e-mails.
	 */
	protected function fresh_woocommerce_mailer(): void {
		$instance = new \ReflectionProperty( \WC_Emails::class, 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, null );
		WC()->mailer();
	}

	/** @return array<int, array{to: string, subject: string, message: string}> Captured mails to $address. */
	protected function mails_to( string $address ): array {
		return array_values( array_filter( $this->mails, static fn( $m ) => str_contains( strtolower( $m['to'] ), strtolower( $address ) ) ) );
	}

	protected function mails_matching( string $needle ): int {
		return count( array_filter( $this->mails, static fn( $m ) => str_contains( strtolower( $m['subject'] ), strtolower( $needle ) ) ) );
	}
}

/** wc_clear_notices() only exists once WooCommerce's frontend functions are loaded. */
function wc_clear_notices_if_loaded(): void {
	if ( function_exists( 'wc_clear_notices' ) && function_exists( 'WC' ) && WC()->session ) {
		wc_clear_notices();
	}
}
