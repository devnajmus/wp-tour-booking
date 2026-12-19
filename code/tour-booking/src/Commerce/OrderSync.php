<?php
/**
 * Keeps bookings in step with their WooCommerce orders.
 *
 * Source of truth for the link: wptb_bookings.order_id (set by a compare-and-swap at
 * checkout). Every order event looks bookings up by that column, never by order meta
 * queries, so the same code runs on HPOS and on posts storage. Orders are only touched
 * through the CRUD API (wc_get_order, items, meta data, notes, update_status).
 *
 * Every handler is idempotent: payment gateways send duplicate and out-of-order
 * callbacks, and WooCommerce fires both woocommerce_payment_complete and a status change
 * for one payment. BookingService's compare-and-swap transitions make the second call a
 * no-op (no second e-mail, no second seat movement).
 *
 *   order placed      -> link booking to order, extend hold to the payment window
 *   paid              -> booking confirmed (late payment: re-reserve or flag for refund)
 *   failed            -> hold kept until it expires, so the customer can retry
 *   on-hold (offline) -> booking pending (an admin decides, as in Task 0)
 *   cancelled         -> holding bookings cancelled, seats released
 *   refunded          -> fully refunded booking lines cancelled
 *   trashed/deleted   -> unpaid holds released; paid bookings left alone (logged)
 *
 * @package TourBooking
 */

namespace TourBooking\Commerce;

use TourBooking\Bookings\Booking;
use TourBooking\Bookings\BookingException;
use TourBooking\Bookings\BookingRepository;
use TourBooking\Bookings\BookingService;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Bookings\CustomerStatus;
use TourBooking\Frontend\TourCatalog;
use TourBooking\Support\Format;

defined( 'ABSPATH' ) || exit;

final class OrderSync {

	public const ITEM_META        = '_wptb_booking_id';
	public const UNAVAILABLE_META = '_wptb_unavailable_bookings';
	public const ORPHAN_META      = '_wptb_orphan_payment';

	/**
	 * WooCommerce's customer e-mails that would tell a customer whose payment bought no
	 * seats that their order is going ahead. Our own notice replaces them for such orders.
	 */
	public const CUSTOMER_ORDER_EMAILS = array( 'customer_processing_order', 'customer_completed_order', 'customer_on_hold_order' );

	/** Id of the unpaid order this request is cancelling itself (expiry/release clean-up), or 0. */
	private int $releasing_unpaid = 0;

	/** Id of the order whose WC_Order::payment_complete() (a gateway callback) is running, or 0. */
	private int $completing_payment = 0;

	/**
	 * The order as stored now, not as this request cached it: a parallel request (a gateway
	 * callback, the hold sweeper) may have changed it since it was first loaded.
	 */
	public static function fresh_order( int $order_id ): ?\WC_Order {
		clean_post_cache( $order_id );
		wp_cache_delete( 'order-items-' . $order_id, 'orders' );
		if ( class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) ) {
			if ( \Automattic\WooCommerce\Utilities\OrderUtil::orders_cache_usage_is_enabled() ) {
				wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
			}
			if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
				wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::class )->clear_cached_data( array( $order_id ) );
			}
		}
		$order = wc_get_order( $order_id );
		return $order instanceof \WC_Order ? $order : null;
	}

	public function __construct(
		private BookingService $bookings,
		private BookingRepository $repository,
		private CartBridge $cart,
	) {}

	public function register_hooks(): void {
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'add_line_meta' ), 10, 4 );
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'on_classic_checkout' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'on_store_api_checkout' ), 10, 1 );
		add_action( 'woocommerce_before_pay_action', array( $this, 'before_pay' ), 10, 1 );

		add_action( 'woocommerce_pre_payment_complete', array( $this, 'before_payment_complete' ), 10, 1 );
		add_action( 'woocommerce_payment_complete', array( $this, 'on_payment_complete' ), 10, 1 );
		// Paid statuses are handled on WooCommerce's FIRST status hook, which runs before the
		// "{from}_to_{to}" hooks that send the customer e-mails: by the time WooCommerce decides
		// whether to send "we're processing your order", a payment without seats is flagged.
		foreach ( array_unique( array_merge( array( 'processing', 'completed' ), wc_get_is_paid_statuses() ) ) as $paid_status ) {
			add_action( 'woocommerce_order_status_' . $paid_status, array( $this, 'on_paid_status' ), 5, 2 );
		}
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 10, 4 );
		foreach ( self::CUSTOMER_ORDER_EMAILS as $email_id ) {
			add_filter( 'woocommerce_email_enabled_' . $email_id, array( $this, 'suppress_misleading_email' ), 10, 2 );
		}
		add_action( 'woocommerce_order_refunded', array( $this, 'on_refunded' ), 10, 2 );
		add_action( 'woocommerce_before_trash_order', array( $this, 'on_order_removed' ), 10, 1 );
		add_action( 'woocommerce_before_delete_order', array( $this, 'on_order_removed' ), 10, 1 );

		add_action( 'wptb_booking_cancelled', array( $this, 'after_booking_cancelled' ) );
		add_action( 'wptb_booking_expired', array( $this, 'after_booking_expired' ) );
		add_filter( 'wptb_skip_hold_expiry', array( $this, 'veto_expiry' ), 10, 2 );

		add_filter( 'woocommerce_hidden_order_itemmeta', array( $this, 'hide_item_meta' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'customer_order_bookings' ) );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( $this, 'admin_order_bookings' ) );
	}

	/* ---------------------------------------------------------------------------------
	 * Checkout: line items and linking.
	 * ------------------------------------------------------------------------------ */

	/**
	 * Copy the booking onto the order line (classic checkout and Store API share this).
	 *
	 * @param \WC_Order_Item_Product $item
	 * @param array<string,mixed>    $values Cart item.
	 * @throws \Exception For a booking-product line without a booking (cannot be bought).
	 */
	public function add_line_meta( $item, $cart_item_key, $values, $order ): void {
		$booking_id = (int) ( $values[ CartBridge::ITEM_KEY ] ?? 0 );
		if ( ! $booking_id ) {
			if ( TourProduct::is_booking_product( (int) ( $values['product_id'] ?? 0 ) ) ) {
				throw new \Exception( esc_html__( 'A tour booking in your cart is not valid. Please book again from the tour page.', 'tour-booking' ) );
			}
			return;
		}
		$booking = $this->repository->find( $booking_id );
		if ( ! $booking ) {
			throw new \Exception( esc_html__( 'A tour booking in your cart is not valid. Please book again from the tour page.', 'tour-booking' ) );
		}
		$item->update_meta_data( self::ITEM_META, $booking->id );
		$item->update_meta_data( __( 'Booking reference', 'tour-booking' ), $booking->booking_ref );
		$item->update_meta_data( __( 'Travellers', 'tour-booking' ), (string) $booking->seats );
	}

	public function on_classic_checkout( $order_id, $posted, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( $order ) {
			$this->link_order( $order ); // Throws \Exception: shown as a checkout error.
		}
	}

	public function on_store_api_checkout( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		try {
			$this->link_order( $order );
		} catch ( \Exception $e ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'wptb_hold_unavailable', esc_html( $e->getMessage() ), 409 );
		}
	}

	/**
	 * Attach every booking line of an order placed at checkout to the order, extend its
	 * hold for the payment step and copy the customer's details onto it. Runs just before
	 * payment, so a hold that lapsed in the meantime stops the payment here.
	 *
	 * @throws \Exception If a booking can no longer be paid for.
	 */
	public function link_order( \WC_Order $order ): void {
		$problems = array();
		foreach ( $this->booking_items( $order ) as $item_id => $booking_id ) {
			$booking = $this->repository->find( $booking_id );
			if ( ! $booking ) {
				$problems[] = __( 'A tour booking in your order no longer exists.', 'tour-booking' );
				continue;
			}
			if ( $booking->order_id === $order->get_id() && BookingStatus::Confirmed === $booking->status ) {
				continue; // Already paid on this order.
			}

			$customer_id = (int) $order->get_customer_id();
			$owner_ok    = ( $customer_id > 0 && $booking->user_id === $customer_id )
				|| ( function_exists( 'WC' ) && WC()->session && $this->cart->owns( $booking ) );
			if ( ! $owner_ok ) {
				$problems[] = __( 'A tour booking in your order belongs to another customer.', 'tour-booking' );
				continue;
			}

			$previous = 0;
			if ( $booking->order_id && $booking->order_id !== $order->get_id() ) {
				$old = wc_get_order( $booking->order_id );
				if ( $old && ( $old->is_paid() || $old->has_status( array( 'on-hold', 'processing', 'completed' ) ) ) ) {
					$problems[] = __( 'A tour booking in your cart is already being paid in another order.', 'tour-booking' );
					continue;
				}
				$previous = (int) $booking->order_id;
			}

			if ( $booking->hold_lapsed( $this->bookings->now_utc() ) ) {
				$this->safely( fn() => $this->bookings->expire( $booking->id ) );
			}
			if ( ! $this->bookings->attach_order( $booking->id, $order->get_id(), (int) $item_id, $previous ) ) {
				/* translators: %s: tour and date */
				$problems[] = sprintf( __( 'The seat hold for %s has expired. Please book again from the tour page.', 'tour-booking' ), $this->cart->line_name( $booking ) );
				continue;
			}
			/**
			 * Task 3: last check before money moves. A supplier-linked booking must have a live
			 * supplier hold covering the payment window; a listener extends it (or reports why it
			 * cannot) and returns a customer-facing problem, or null.
			 */
			$problem = apply_filters( 'wptb_checkout_hold_problem', null, $this->repository->find( $booking->id ) ?? $booking, $this->cart->line_name( $booking ) );
			if ( is_string( $problem ) && '' !== $problem ) {
				$problems[] = $problem;
				continue;
			}

			$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
			$this->repository->update_customer(
				$booking->id,
				'' !== $name ? $name : $booking->customer_name,
				(string) ( $order->get_billing_email() ?: $booking->customer_email ),
				preg_replace( '/[^0-9+().\-\s]/', '', (string) $order->get_billing_phone() ),
				$customer_id > 0 ? $customer_id : null
			);

			if ( $previous ) {
				$old = wc_get_order( $previous );
				if ( $old ) {
					/* translators: 1: booking reference, 2: new order number */
					$old->add_order_note( sprintf( __( 'Booking %1$s moved to order #%2$s.', 'tour-booking' ), $booking->booking_ref, $order->get_order_number() ) );
					// The old order must not stay payable for a booking it no longer holds.
					$this->cancel_order_if_nothing_left( $old, __( 'Its tour bookings were moved to a newer order; this one can no longer be paid.', 'tour-booking' ) );
				}
			}
		}

		if ( $problems ) {
			if ( function_exists( 'WC' ) && WC()->cart ) {
				$this->cart->validate_cart(); // Drops the lapsed lines from the cart.
			}
			throw new \Exception( esc_html( implode( ' ', array_unique( $problems ) ) ) );
		}
	}

	/** Classic order-pay page (retry after a failed payment): refuse if a hold lapsed. */
	public function before_pay( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$now = $this->bookings->now_utc();
		foreach ( $this->repository->find_by_order( $order->get_id() ) as $booking ) {
			if ( $booking->hold_lapsed( $now ) ) {
				$this->safely( fn() => $this->bookings->expire( $booking->id ) );
				$booking = $this->repository->find( $booking->id ) ?? $booking;
			}
			if ( ! $booking->status->holds_seats() ) {
				wc_add_notice(
					/* translators: %s: booking reference */
					sprintf( __( 'The seats for booking %s are no longer held, so this order can no longer be paid. Please book again from the tour page.', 'tour-booking' ), $booking->booking_ref ),
					'error'
				);
				continue;
			}
			if ( BookingStatus::Held === $booking->status ) {
				// Task 3: a supplier-linked hold must be live at the supplier before paying.
				$problem = apply_filters( 'wptb_checkout_hold_problem', null, $booking, $this->cart->line_name( $booking ) );
				if ( is_string( $problem ) && '' !== $problem ) {
					wc_add_notice( $problem, 'error' );
				}
			}
		}
	}

	/* ---------------------------------------------------------------------------------
	 * Payment and status events.
	 * ------------------------------------------------------------------------------ */

	/** Fires at the start of WC_Order::payment_complete(), before the status is changed. */
	public function before_payment_complete( $order_id ): void {
		$this->completing_payment = (int) $order_id;
	}

	public function on_payment_complete( $order_id ): void {
		$this->completing_payment = 0;
		$order = wc_get_order( $order_id );
		if ( $order ) {
			$this->pay_order( $order, true );
		}
	}

	/**
	 * woocommerce_order_status_{paid status}: the first hook of a status change, before the
	 * customer e-mails. A gateway's payment_complete() counts as a gateway callback; a
	 * status set by hand (an admin) does not, so an admin's decision is respected.
	 *
	 * @param int            $order_id
	 * @param \WC_Order|null $order The order being saved (the same object WooCommerce e-mails).
	 */
	public function on_paid_status( $order_id, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( $order ) {
			$this->pay_order( $order, $this->completing_payment === $order->get_id() );
		}
	}

	/**
	 * No "we're processing your order" (or completed / on-hold) e-mail for an order whose
	 * payment bought no seats: the customer gets our notice that a refund is coming instead.
	 *
	 * @param bool           $enabled
	 * @param \WC_Order|null $order
	 */
	public function suppress_misleading_email( $enabled, $order = null ) {
		if ( ! $enabled || ! $order instanceof \WC_Order ) {
			return $enabled;
		}
		return $this->paid_without_seats( $order ) ? false : $enabled;
	}

	/** The order's payment was flagged: its bookings have no seats, or belong to another order. */
	public function paid_without_seats( \WC_Order $order ): bool {
		if ( $order->get_meta( self::ORPHAN_META ) ) {
			return true;
		}
		foreach ( $this->repository->find_by_order( $order->get_id() ) as $booking ) {
			if ( BookingStatus::Expired === $booking->status && Booking::REFUND_NONE !== $booking->refund_state ) {
				return true;
			}
		}
		return false;
	}

	public function on_status_changed( $order_id, $from, $to, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( in_array( $to, wc_get_is_paid_statuses(), true ) ) {
			$this->pay_order( $order );
			return;
		}

		$bookings = $this->repository->find_by_order( $order->get_id() );
		if ( ! $bookings ) {
			return;
		}
		switch ( $to ) {
			case 'on-hold':
				foreach ( $bookings as $booking ) {
					if ( BookingStatus::Held === $booking->status ) {
						$this->safely( fn() => $this->bookings->mark_awaiting_payment( $booking->id ) );
					}
				}
				break;
			case 'failed':
				$held = array_filter( $bookings, static fn( Booking $b ) => BookingStatus::Held === $b->status );
				if ( $held ) {
					$until = min( array_map( static fn( Booking $b ) => (string) $b->expires_at, $held ) );
					$order->add_order_note(
						/* translators: %s: time */
						sprintf( __( 'Payment failed. The seats stay held until %s so the customer can retry; then they are released.', 'tour-booking' ), (string) get_date_from_gmt( $until, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) )
					);
				}
				break;
			case 'cancelled':
				if ( $this->releasing_unpaid === $order->get_id() ) {
					// Our own clean-up of an order that had nothing left to pay for. A payment may
					// have confirmed a booking since that was checked: never cancel a paid booking
					// here (restore_if_paid_meanwhile() puts the order back instead).
					$bookings = array_filter( $bookings, static fn( Booking $b ) => BookingStatus::Confirmed !== $b->status );
				}
				$this->cancel_holding( $bookings, 'order_cancelled', $order );
				break;
			case 'refunded':
				$this->cancel_holding( $bookings, 'refunded', $order );
				foreach ( $bookings as $booking ) {
					$this->repository->set_refund_state( $booking->id, Booking::REFUND_DONE ); // Money went back (hook runs after the gateway succeeded).
				}
				break;
		}
	}

	/**
	 * Confirm every booking of a paid order. Safe to call any number of times.
	 * A payment that arrives after a hold expired re-reserves the seats if it can; if the
	 * departure has sold out meanwhile, the order is put on hold for a refund (once) and
	 * the admin is told. Money is never kept without either a seat or a refund task.
	 */
	/**
	 * @param bool $gateway_callback True for the gateway's payment-complete event. A duplicate
	 *                               of it must not leave a flagged order "processing"; a status
	 *                               change made by an admin is respected.
	 */
	public function pay_order( \WC_Order $order, bool $gateway_callback = false ): void {
		$this->flag_orphan_payment( $order, $gateway_callback );
		$this->claim_unlinked( $order );
		$bookings = $this->repository->find_by_order( $order->get_id() );
		if ( ! $bookings ) {
			return;
		}

		$unavailable = array();
		$confirmed   = false;
		foreach ( $bookings as $booking ) {
			try {
				$result = $this->bookings->mark_paid( $booking->id );
				if ( $result->changed ) {
					$confirmed = true;
					/* translators: %s: booking reference */
					$order->add_order_note( sprintf( __( 'Booking %s confirmed (paid).', 'tour-booking' ), $booking->booking_ref ) );
				}
			} catch ( BookingException $e ) {
				if ( BookingException::STORAGE_FAILURE === $e->error_code() ) {
					// Database trouble: the hold sweeper and `reconcile` will retry/flag it.
					BookingService::log( sprintf( 'confirming paid booking #%d failed: %s', $booking->id, $e->getMessage() ) );
					continue;
				}
				$unavailable[] = $booking;
			}
		}
		if ( $unavailable ) {
			$this->flag_unavailable( $order, $unavailable, $gateway_callback );
		}
		if ( $confirmed && ! $this->releasing_unpaid ) {
			$this->restore_if_paid_meanwhile( $order->get_id() ); // The hold sweeper may have cancelled the order meanwhile.
		}
	}

	/**
	 * Paid, but the seats could not be (re)secured: put the order on hold for a refund.
	 * Exactly once per booking, even when duplicate gateway callbacks run in parallel: the
	 * guard is a compare-and-swap on the booking row (refund_state none -> due), not an
	 * order-meta read-modify-write.
	 *
	 * @param Booking[] $unavailable
	 */
	private function flag_unavailable( \WC_Order $order, array $unavailable, bool $gateway_callback = false ): void {
		$new = array_values(
			array_filter(
				$unavailable,
				fn( Booking $b ) => $this->repository->set_refund_state( $b->id, Booking::REFUND_DUE, null, Booking::REFUND_NONE )
			)
		);
		if ( ! $new ) {
			// Already flagged. A duplicate gateway callback running in parallel may have moved
			// the order back to "processing" after the first one put it on hold: undo that,
			// without a second note or alert. An admin's own status change is respected.
			if ( $gateway_callback ) {
				$this->keep_on_hold( $order );
			}
			return;
		}
		$refs    = implode( ', ', array_map( static fn( Booking $b ) => $b->booking_ref, $new ) );
		$flagged = array_map( 'intval', (array) $order->get_meta( self::UNAVAILABLE_META ) );
		$order->update_meta_data( self::UNAVAILABLE_META, array_values( array_unique( array_merge( $flagged, array_map( static fn( Booking $b ) => $b->id, $new ) ) ) ) );
		$note = sprintf(
			/* translators: %s: booking references */
			__( 'Payment received, but the seats for booking(s) %s are no longer available (the hold had expired and the departure has since sold out or closed). Refund the customer or rebook them.', 'tour-booking' ),
			$refs
		);
		if ( $order->has_status( wc_get_is_paid_statuses() ) ) {
			$order->update_status( 'on-hold', $note );
		} else {
			$order->add_order_note( $note );
			$order->save();
		}

		if ( apply_filters( 'wptb_send_emails', true ) ) {
			$sent = wp_mail(
				(string) get_option( 'admin_email' ),
				/* translators: %s: order number */
				sprintf( __( 'Action needed: paid order #%s has no seats', 'tour-booking' ), $order->get_order_number() ),
				$note . "\n\n" . $order->get_edit_order_url()
			);
			if ( ! $sent ) {
				BookingService::log( 'admin alert for unavailable paid booking could not be sent' );
			}
		}
		BookingService::log( sprintf( 'order #%d paid but bookings %s have no seats', $order->get_id(), $refs ) );

		// Tell the customer, once: only the request whose compare-and-swap flagged these
		// bookings gets here, so duplicate callbacks cannot send it twice.
		$flagged_now = array_values( array_filter( array_map( fn( Booking $b ) => $this->repository->find( $b->id ), $new ) ) );
		/**
		 * A payment arrived for bookings whose seats are gone; a refund is due.
		 *
		 * @param string    $order_number
		 * @param Booking[] $bookings     The bookings, as stored now (refund_state "due").
		 * @param string    $account_url  Where the customer can see the booking.
		 */
		$account_url = 1 === count( $flagged_now ) ? AccountEndpoint::booking_url( $flagged_now[0]->booking_ref ) : wc_get_account_endpoint_url( AccountEndpoint::ENDPOINT );
		// Order number first: do_action() unwraps a lone first argument of array( object ).
		do_action( 'wptb_paid_without_seats', (string) $order->get_order_number(), $flagged_now, $account_url );
	}

	/** A flagged paid order stays "on hold" for the admin, whatever a late duplicate callback did. */
	private function keep_on_hold( \WC_Order $order ): void {
		$order = self::fresh_order( $order->get_id() );
		if ( $order && $order->has_status( wc_get_is_paid_statuses() ) ) {
			$order->set_status( 'on-hold' );
			$order->save();
		}
	}

	/**
	 * An order paid for bookings that now belong to ANOTHER order (the customer retried in
	 * a new checkout and an asynchronous gateway later paid the superseded order too).
	 * Nothing is confirmed twice; the order goes on hold for a refund and the admin is told.
	 * Guarded by an order-meta flag: this is a rare manual-follow-up path.
	 */
	private function flag_orphan_payment( \WC_Order $order, bool $gateway_callback = false ): void {
		$orphans = array();
		foreach ( $this->booking_items( $order ) as $booking_id ) {
			$booking = $this->repository->find( $booking_id );
			if ( $booking && null !== $booking->order_id && $booking->order_id !== $order->get_id() ) {
				$orphans[] = $booking->booking_ref . ' (#' . $booking->order_id . ')';
			}
		}
		if ( ! $orphans ) {
			return;
		}

		// Check-and-set of the order flag under a per-order lock, so parallel duplicate
		// callbacks flag (and e-mail) once. Without the lock, fall back to the plain check.
		$wpdb   = \TourBooking\Support\Db::wpdb();
		$lock   = 'wptb_orphan_' . $order->get_id();
		$locked = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) );
		try {
			$stored = $locked ? self::fresh_order( $order->get_id() ) : $order;
			if ( $order->get_meta( self::ORPHAN_META ) || ( $stored && $stored->get_meta( self::ORPHAN_META ) ) ) {
				if ( $gateway_callback ) {
					$this->keep_on_hold( $order );
				}
				return;
			}
			$order->update_meta_data( self::ORPHAN_META, 1 );
			$note = sprintf(
				/* translators: %s: booking references with their current order numbers */
				__( 'Payment received for booking(s) that belong to another order: %s. Nothing was booked twice. Refund this order.', 'tour-booking' ),
				implode( ', ', $orphans )
			);
			if ( $order->has_status( wc_get_is_paid_statuses() ) ) {
				$order->update_status( 'on-hold', $note );
			} else {
				$order->add_order_note( $note );
				$order->save();
			}
		} finally {
			if ( $locked ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
			}
		}

		if ( apply_filters( 'wptb_send_emails', true ) ) {
			/* translators: %s: order number */
			wp_mail( (string) get_option( 'admin_email' ), sprintf( __( 'Action needed: refund duplicate payment on order #%s', 'tour-booking' ), $order->get_order_number() ), $note . "\n\n" . $order->get_edit_order_url() );
		}
		BookingService::log( sprintf( 'order #%d paid for bookings of other orders: %s', $order->get_id(), implode( ', ', $orphans ) ) );

		/**
		 * A second payment arrived for bookings already paid under another order.
		 *
		 * @param string $email        The paying customer's e-mail.
		 * @param string $name         Their first name.
		 * @param string $order_number The order that was paid twice over.
		 * @param string $amount       The amount to refund, formatted.
		 */
		do_action(
			'wptb_duplicate_payment',
			(string) $order->get_billing_email(),
			(string) $order->get_billing_first_name(),
			(string) $order->get_order_number(),
			Format::money( (string) $order->get_total(), (string) $order->get_currency() )
		);
	}

	/**
	 * A paid order whose booking lines were never linked (the checkout hook did not run or
	 * failed): link them now, but only bookings not linked to any order yet.
	 */
	private function claim_unlinked( \WC_Order $order ): void {
		foreach ( $this->booking_items( $order ) as $item_id => $booking_id ) {
			$booking = $this->repository->find( $booking_id );
			if ( $booking && null === $booking->order_id ) {
				$this->repository->claim_for_order( $booking->id, $order->get_id(), (int) $item_id );
			}
		}
	}

	public function on_refunded( $order_id, $refund_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$by_item = array();
		foreach ( $this->repository->find_by_order( $order->get_id() ) as $booking ) {
			if ( $booking->order_item_id ) {
				$by_item[ $booking->order_item_id ] = $booking;
			}
		}
		foreach ( $order->get_items() as $item_id => $item ) {
			$booking = $by_item[ $item_id ] ?? null;
			if ( ! $booking ) {
				continue;
			}
			$total    = (float) $item->get_total();
			$refunded = (float) $order->get_total_refunded_for_item( $item_id );
			if ( $total <= 0 || $refunded + 0.005 < $total ) {
				continue; // A partial amount: recorded by WooCommerce, the booking stays.
			}
			if ( $booking->status->holds_seats() ) {
				$this->safely( fn() => $this->bookings->cancel( $booking->id, 'refunded' ) );
			}
			$this->repository->set_refund_state( $booking->id, Booking::REFUND_DONE, (int) $refund_id );
		}
	}

	public function on_order_removed( $order_id ): void {
		foreach ( $this->repository->find_by_order( (int) $order_id ) as $booking ) {
			if ( in_array( $booking->status, array( BookingStatus::Held, BookingStatus::Pending ), true ) ) {
				$this->safely( fn() => $this->bookings->cancel( $booking->id, 'order_deleted' ) );
			} elseif ( BookingStatus::Confirmed === $booking->status ) {
				BookingService::log( sprintf( 'order #%d deleted while booking %s is confirmed; booking kept', (int) $order_id, $booking->booking_ref ) );
			}
		}
	}

	/** @param Booking[] $bookings */
	private function cancel_holding( array $bookings, string $reason, \WC_Order $order ): void {
		$cancelled_paid = false;
		foreach ( $bookings as $booking ) {
			if ( $booking->status->holds_seats() ) {
				$cancelled_paid = $cancelled_paid || BookingStatus::Confirmed === $booking->status;
				$this->safely( fn() => $this->bookings->cancel( $booking->id, $reason ) );
			}
		}
		if ( $cancelled_paid && 'order_cancelled' === $reason ) {
			$order->add_order_note( __( 'Paid bookings on this order were cancelled with it and their seats released. Cancelling an order does not refund it: refund the customer if due.', 'tour-booking' ) );
		}
	}

	/* ---------------------------------------------------------------------------------
	 * Booking events -> order.
	 * ------------------------------------------------------------------------------ */

	public function after_booking_cancelled( Booking $booking ): void {
		$order = $booking->order_id ? wc_get_order( $booking->order_id ) : null;
		if ( ! $order || in_array( $booking->cancel_reason, array( 'order_cancelled', 'refunded', 'order_deleted' ), true ) ) {
			return;
		}
		/* translators: 1: booking reference, 2: reason */
		$note = sprintf( __( 'Booking %1$s cancelled (%2$s); its seats were released.', 'tour-booking' ), $booking->booking_ref, str_replace( '_', ' ', $booking->cancel_reason ) );
		if ( 'supplier_rejected' === $booking->cancel_reason ) {
			$note .= ' ' . __( 'The tour operator could not confirm it; a full refund is issued automatically.', 'tour-booking' );
		} elseif ( $order->is_paid() && 'customer' !== $booking->cancel_reason ) {
			$note .= ' ' . __( 'No refund was issued automatically: refund the customer if due.', 'tour-booking' );
		}
		$order->add_order_note( $note );
		$this->cancel_order_if_nothing_left( $order, __( 'All tour bookings on this unpaid order were released.', 'tour-booking' ) );
	}

	public function after_booking_expired( Booking $booking ): void {
		$order = $booking->order_id ? wc_get_order( $booking->order_id ) : null;
		if ( ! $order ) {
			return;
		}
		/* translators: %s: booking reference */
		$order->add_order_note( sprintf( __( 'Seat hold for booking %s expired before payment; seats released.', 'tour-booking' ), $booking->booking_ref ) );
		$this->cancel_order_if_nothing_left( $order, __( 'Seat holds expired before payment.', 'tour-booking' ) );
	}

	/** Cancel an unpaid order once none of its bookings holds seats, so it can no longer be paid. */
	private function cancel_order_if_nothing_left( \WC_Order $order, string $note ): void {
		if ( ! $order->has_status( array( 'pending', 'failed' ) ) ) {
			return;
		}
		foreach ( $this->repository->find_by_order( $order->get_id() ) as $other ) {
			if ( $other->status->holds_seats() ) {
				return;
			}
		}
		$this->releasing_unpaid = $order->get_id();
		try {
			$order->update_status( 'cancelled', $note );
		} finally {
			$this->releasing_unpaid = 0;
		}
		$this->restore_if_paid_meanwhile( $order->get_id() );
	}

	/**
	 * The hold sweeper (cancelling an order with nothing left to pay for) and a late payment
	 * (confirming the booking again) can interleave: the payment confirms the booking after
	 * the sweeper's check, and the sweeper's "cancelled" overwrites the gateway's "processing".
	 * Both sides call this AFTER their own write, so at least one of them sees the other's and
	 * puts the paid order back. A confirmed booking on the order proves it was paid.
	 */
	private function restore_if_paid_meanwhile( int $order_id ): void {
		$paid = array_filter( $this->repository->find_by_order( $order_id ), static fn( Booking $b ) => BookingStatus::Confirmed === $b->status );
		if ( ! $paid ) {
			return;
		}
		$order = self::fresh_order( $order_id );
		if ( $order && $order->has_status( 'cancelled' ) ) {
			$order->update_status(
				$order->needs_processing() ? 'processing' : 'completed',
				__( 'A payment arrived while this order was being cancelled for expired seat holds. Its bookings are confirmed, so the order was restored.', 'tour-booking' )
			);
			BookingService::log( sprintf( 'order #%d restored: paid while being cancelled', $order_id ) );
		}
	}

	/**
	 * Called by the hold sweeper before it expires a hold: if the order was in fact paid
	 * (a payment hook failed or ran late), confirm the booking instead of releasing it.
	 */
	public function veto_expiry( $skip, Booking $booking ) {
		if ( $skip || ! $booking->order_id ) {
			return $skip;
		}
		$order = wc_get_order( $booking->order_id );
		if ( ! $order ) {
			return $skip;
		}
		if ( $order->is_paid() ) {
			$this->pay_order( $order );
			return true;
		}
		if ( $order->has_status( 'on-hold' ) ) {
			$this->safely( fn() => $this->bookings->mark_awaiting_payment( $booking->id ) );
			return true;
		}
		return $skip;
	}

	/* ---------------------------------------------------------------------------------
	 * Display.
	 * ------------------------------------------------------------------------------ */

	/** @param string[] $keys */
	public function hide_item_meta( $keys ) {
		$keys   = is_array( $keys ) ? $keys : array();
		$keys[] = self::ITEM_META;
		return $keys;
	}

	public function customer_order_bookings( $order ): void {
		if ( ! $order instanceof \WC_Order || (int) $order->get_customer_id() !== get_current_user_id() ) {
			return;
		}
		$bookings = $this->repository->find_by_order( $order->get_id() );
		if ( ! $bookings ) {
			return;
		}
		echo '<section class="wptb-order-bookings"><h2>' . esc_html__( 'Your tour bookings', 'tour-booking' ) . '</h2><ul>';
		foreach ( $bookings as $booking ) {
			printf(
				'<li><a href="%s"><code>%s</code></a> &middot; %s &middot; %s</li>',
				esc_url( AccountEndpoint::booking_url( $booking->booking_ref ) ),
				esc_html( $booking->booking_ref ),
				esc_html( $this->cart->line_name( $booking ) ),
				esc_html( CustomerStatus::label( $booking ) )
			);
		}
		echo '</ul></section>';
	}

	public function admin_order_bookings( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$bookings = $this->repository->find_by_order( $order->get_id() );
		if ( ! $bookings ) {
			return;
		}
		echo '<div class="form-field form-field-wide wptb-admin-order-bookings"><h3>' . esc_html__( 'Tour bookings', 'tour-booking' ) . '</h3><ul>';
		foreach ( $bookings as $booking ) {
			$url = add_query_arg( 's', rawurlencode( $booking->booking_ref ), \TourBooking\Admin\BookingsPage::url() );
			printf(
				'<li><a href="%s"><code>%s</code></a> &middot; %d &times; %s &middot; <strong>%s</strong>%s</li>',
				esc_url( $url ),
				esc_html( $booking->booking_ref ),
				(int) $booking->seats,
				esc_html( Format::money( $booking->unit_price, $booking->currency ) ),
				esc_html( $booking->status->label() ),
				in_array( $booking->refund_state, array( Booking::REFUND_FAILED, Booking::REFUND_DUE ), true ) ? ' &middot; <strong style="color:#b32d2e">' . esc_html( Booking::REFUND_DUE === $booking->refund_state ? __( 'paid without seats: refund due', 'tour-booking' ) : __( 'refund failed', 'tour-booking' ) ) . '</strong>' : ''
			);
		}
		echo '</ul></div>';
	}

	/* ---------------------------------------------------------------------------------
	 * Helpers.
	 * ------------------------------------------------------------------------------ */

	/** @return array<int,int> order item id => booking id */
	public function booking_items( \WC_Order $order ): array {
		$items = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$booking_id = (int) $item->get_meta( self::ITEM_META );
			if ( $booking_id > 0 ) {
				$items[ (int) $item_id ] = $booking_id;
			}
		}
		return $items;
	}

	private function safely( callable $work ): void {
		try {
			$work();
		} catch ( \Throwable $e ) {
			BookingService::log( 'order sync: ' . $e->getMessage() );
		}
	}
}
