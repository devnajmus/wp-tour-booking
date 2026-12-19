<?php
/**
 * Demo customers and WooCommerce orders (Task 2), loaded by `wp tour-booking seed`
 * when WooCommerce is active. Idempotent: customers are matched by login, orders by the
 * fixed idempotency key of their booking.
 *
 * Everything goes through the real code paths: holds through BookingService, orders
 * through the WooCommerce CRUD API, linking through OrderSync, payments through
 * WC_Order::payment_complete() - so seat counters and order/booking states are
 * consistent by construction. No e-mails are sent while seeding.
 *
 * Order states: paid | awaiting_payment | failed | refunded | expired
 *
 * @package TourBooking
 */

namespace TourBooking\Cli;

use TourBooking\Bookings\BookingRequest;
use TourBooking\Commerce\OrderSync;
use TourBooking\Commerce\TourProduct;
use TourBooking\Plugin;
use TourBooking\Support\Db;

defined( 'ABSPATH' ) || exit;

final class ShopSeeder {

	public const ORDER_META = '_wptb_seed_key';

	/** @var array<string,int> */
	private array $stats = array(
		'customers' => 0,
		'orders'    => 0,
		'skipped'   => 0,
	);

	public function __construct( private Plugin $plugin ) {}

	/**
	 * @param array<int,array<string,mixed>> $customers
	 * @param array<int,array<string,mixed>> $orders
	 * @param callable(string,int):?\TourBooking\Tours\Departure $find_departure tour slug + departure index -> departure
	 * @return array<string,int>
	 */
	public function seed( array $customers, array $orders, callable $find_departure ): array {
		$commerce = $this->plugin->commerce();
		if ( ! $commerce ) {
			return $this->stats;
		}
		$silence = static fn() => static fn() => true; // WooCommerce e-mails: send nothing.
		add_filter( 'woocommerce_mail_callback', $silence );
		try {
			$user_ids = array();
			foreach ( $customers as $customer ) {
				$user_ids[ (string) $customer['login'] ] = $this->customer( (array) $customer );
			}
			foreach ( $orders as $order ) {
				$order = (array) $order;
				$this->order( $order, $user_ids[ (string) $order['customer'] ] ?? 0, $find_departure );
			}
		} finally {
			remove_filter( 'woocommerce_mail_callback', $silence );
		}
		return $this->stats;
	}

	private function customer( array $item ): int {
		$existing = get_user_by( 'login', $item['login'] );
		if ( $existing ) {
			return (int) $existing->ID;
		}
		$user_id = wp_insert_user(
			array(
				'user_login'   => $item['login'],
				'user_email'   => $item['email'],
				'user_pass'    => $item['password'],
				'first_name'   => $item['first_name'],
				'last_name'    => $item['last_name'],
				'display_name' => $item['first_name'] . ' ' . $item['last_name'],
				'role'         => 'customer',
			)
		);
		if ( is_wp_error( $user_id ) ) {
			throw new \RuntimeException( 'Could not create demo customer ' . $item['login'] . ': ' . $user_id->get_error_message() );
		}
		foreach ( array( 'first_name', 'last_name', 'email', 'phone', 'country', 'city', 'address_1', 'postcode' ) as $field ) {
			$value = 'email' === $field ? $item['email'] : ( $item[ $field ] ?? '' );
			if ( '' !== $value ) {
				update_user_meta( $user_id, 'billing_' . $field, $value );
			}
		}
		++$this->stats['customers'];
		return (int) $user_id;
	}

	private function order( array $item, int $user_id, callable $find_departure ): void {
		$repository = $this->plugin->booking_repository();
		if ( ! $user_id || $repository->find_by_idempotency_key( $item['key'] ) ) {
			++$this->stats['skipped'];
			return;
		}
		$departure = $find_departure( (string) $item['tour'], (int) $item['departure'] );
		if ( ! $departure ) {
			++$this->stats['skipped'];
			return;
		}
		$user     = get_userdata( $user_id );
		$service  = $this->plugin->bookings();
		$commerce = $this->plugin->commerce();
		$booking  = $service->hold(
			BookingRequest::for_cart(
				array(
					'idempotency_key' => $item['key'],
					'departure_id'    => (string) $departure->id,
					'seats'           => (string) $item['seats'],
				),
				$user_id,
				'seed' . wp_generate_password( 24, false, false ),
				$user->display_name,
				$user->user_email
			)
		)->booking;

		$order = wc_create_order(
			array(
				'customer_id' => $user_id,
				'created_via' => 'wptb-seed',
			)
		);
		$line = new \WC_Order_Item_Product();
		$line->set_product( wc_get_product( TourProduct::id() ) );
		$line->set_name( $commerce->cart()->line_name( $booking ) );
		$line->set_quantity( 1 );
		$line->set_subtotal( $booking->total );
		$line->set_total( $booking->total );
		$line->add_meta_data( OrderSync::ITEM_META, $booking->id, true );
		$line->add_meta_data( __( 'Booking reference', 'tour-booking' ), $booking->booking_ref, true );
		$line->add_meta_data( __( 'Travellers', 'tour-booking' ), (string) $booking->seats, true );
		$order->add_item( $line );
		foreach ( array( 'first_name', 'last_name', 'email', 'phone', 'country', 'city', 'address_1', 'postcode' ) as $field ) {
			$setter = 'set_billing_' . $field;
			$order->$setter( (string) get_user_meta( $user_id, 'billing_' . $field, true ) );
		}
		$order->set_payment_method( 'wptb_test' );
		$order->set_payment_method_title( 'Test card (development only)' );
		$order->update_meta_data( self::ORDER_META, $item['key'] );
		$order->calculate_totals( false );
		$order->save();

		// What checkout does: link the hold to the order and extend it for the payment step.
		$service->attach_order( $booking->id, $order->get_id(), (int) $line->get_id() );
		$repository->update_customer( $booking->id, $user->display_name, $user->user_email, (string) get_user_meta( $user_id, 'billing_phone', true ), $user_id );

		switch ( $item['state'] ?? 'paid' ) {
			case 'paid':
				$order->payment_complete( 'seed-' . substr( $item['key'], 0, 8 ) );
				break;
			case 'failed':
				$order->update_status( 'failed', 'Demo: card declined.' );
				break;
			case 'refunded':
				$order->payment_complete( 'seed-' . substr( $item['key'], 0, 8 ) );
				wc_create_refund(
					array(
						'order_id'       => $order->get_id(),
						'amount'         => $booking->total,
						'reason'         => 'Demo: refunded at the customer\'s request.',
						'line_items'     => array(
							$line->get_id() => array(
								'qty'          => 1,
								'refund_total' => $booking->total,
							),
						),
						'refund_payment' => false,
					)
				);
				break;
			case 'expired':
				// Let the hold run out (demo shortcut: move its deadline into the past),
				// then release it exactly as the hold sweeper would.
				Db::wpdb()->update( Db::table( 'bookings' ), array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'id' => $booking->id ) );
				$service->expire_due( 10, $departure->id );
				break;
			default: // awaiting_payment: the order stays "pending payment", seats held.
				break;
		}
		++$this->stats['orders'];
	}
}
