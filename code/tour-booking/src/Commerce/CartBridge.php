<?php
/**
 * Bookings in the WooCommerce cart (classic cart/checkout, Cart/Checkout blocks, Store API).
 *
 * - A cart line is created ONLY by add_booking(), for a booking that is already `held`
 *   (seats reserved by BookingService). The booking product is otherwise not purchasable,
 *   so ?add-to-cart=, Store API add-item and "Order again" are refused by WooCommerce
 *   itself.
 * - The line's price is the booking's stored total, re-applied on every calculation:
 *   nothing the browser sends can change it, and quantity is fixed at 1 (sold individually).
 * - Lines are re-validated on session load and at checkout: the booking must still be a
 *   live hold owned by this shopper and its departure still open. Otherwise the line is
 *   removed with a notice and the hold released.
 * - Removing a line releases its hold at once (unless its order is already paid).
 *
 * Owner: a random token kept in the WooCommerce session (server side). A logged-in
 * customer also owns holds made under their account (persistent cart on another device).
 *
 * @package TourBooking
 */

namespace TourBooking\Commerce;

use TourBooking\Bookings\Booking;
use TourBooking\Bookings\BookingException;
use TourBooking\Bookings\BookingRepository;
use TourBooking\Bookings\BookingService;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Support\Format;
use TourBooking\Tours\DepartureRepository;

defined( 'ABSPATH' ) || exit;

final class CartBridge {

	public const ITEM_KEY      = 'wptb_booking_id';
	public const SESSION_OWNER = 'wptb_owner';

	/** True only while add_booking() is adding a line. */
	private static bool $adding = false;

	/** @var \WeakMap<\WC_Product, true> Product objects that belong to a booking cart line. */
	private \WeakMap $line_products;

	public function __construct(
		private BookingService $bookings,
		private BookingRepository $repository,
		private DepartureRepository $departures,
	) {
		$this->line_products = new \WeakMap();
	}

	public function register_hooks(): void {
		add_filter( 'woocommerce_is_purchasable', array( $this, 'is_purchasable' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_is_purchasable', array( $this, 'cart_item_is_purchasable' ), 10, 3 );
		add_filter( 'woocommerce_add_to_cart_validation', array( $this, 'validate_add' ), 10, 2 );
		add_filter( 'woocommerce_add_cart_item', array( $this, 'remember_line' ), 10, 1 );
		add_filter( 'woocommerce_get_cart_item_from_session', array( $this, 'remember_line' ), 10, 1 );
		add_filter( 'woocommerce_pre_remove_cart_item_from_session', array( $this, 'drop_invalid_from_session' ), 10, 3 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'apply_booking_prices' ), 20 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'item_data' ), 10, 2 );
		add_action( 'woocommerce_check_cart_items', array( $this, 'validate_cart' ), 5 );
		add_action( 'woocommerce_remove_cart_item', array( $this, 'on_line_removed' ), 10, 2 );
	}

	/**
	 * Put a held booking in the current shopper's cart (once).
	 *
	 * @throws BookingException If WooCommerce refuses the line.
	 */
	public function add_booking( Booking $booking ): string {
		$this->ensure_cart();
		foreach ( WC()->cart->get_cart() as $key => $item ) {
			if ( (int) ( $item[ self::ITEM_KEY ] ?? 0 ) === $booking->id ) {
				return (string) $key; // Replay / double click: the line is already there.
			}
		}

		self::$adding = true;
		try {
			$key = WC()->cart->add_to_cart( TourProduct::id(), 1, 0, array(), array( self::ITEM_KEY => $booking->id ) );
		} catch ( \Throwable $e ) {
			$key = false;
			BookingService::log( 'adding booking to cart failed: ' . $e->getMessage() );
		} finally {
			self::$adding = false;
		}
		if ( ! $key ) {
			throw BookingException::storage_failure( new \RuntimeException( 'WooCommerce refused the cart line.' ) );
		}
		return (string) $key;
	}

	/** The current shopper's owner token, created on first use (and the session started). */
	public function owner_token(): string {
		$this->ensure_cart();
		$session = WC()->session;
		if ( ! $session->has_session() ) {
			$session->set_customer_session_cookie( true );
		}
		$token = (string) $session->get( self::SESSION_OWNER, '' );
		if ( ! preg_match( '/^[A-Za-z0-9]{32}$/', $token ) ) {
			$token = wp_generate_password( 32, false, false );
			$session->set( self::SESSION_OWNER, $token );
		}
		return $token;
	}

	/** Does the current shopper own this booking? */
	public function owns( Booking $booking ): bool {
		$user_id = get_current_user_id();
		if ( $user_id > 0 && null !== $booking->user_id && $booking->user_id === $user_id ) {
			return true;
		}
		if ( '' === $booking->owner_token || ! function_exists( 'WC' ) || ! WC()->session ) {
			return false;
		}
		$token = (string) WC()->session->get( self::SESSION_OWNER, '' );
		return '' !== $token && hash_equals( $booking->owner_token, $token );
	}

	private function ensure_cart(): void {
		if ( null === WC()->cart || null === WC()->session ) {
			wc_load_cart();
		}
	}

	/* ---------------------------------------------------------------------------------
	 * Purchasability: only lines created by add_booking() can be bought.
	 * ------------------------------------------------------------------------------ */

	public function is_purchasable( $purchasable, $product ) {
		if ( ! $product instanceof \WC_Product || ! TourProduct::is_booking_product( $product ) ) {
			return $purchasable;
		}
		return self::$adding || isset( $this->line_products[ $product ] );
	}

	public function cart_item_is_purchasable( $purchasable, $key, $values ) {
		if ( isset( $values[ self::ITEM_KEY ] ) && (int) $values[ self::ITEM_KEY ] > 0 ) {
			return true; // Validity (live hold, owner) is checked in drop_invalid_from_session().
		}
		return $purchasable;
	}

	/** Defence in depth for ?add-to-cart= and Store API add-item. */
	public function validate_add( $passed, $product_id ) {
		if ( ! self::$adding && TourProduct::is_booking_product( (int) $product_id ) ) {
			wc_add_notice( __( 'Tours are booked from the tour page.', 'tour-booking' ), 'error' );
			return false;
		}
		return $passed;
	}

	/** @param array<string,mixed> $item */
	public function remember_line( $item ) {
		if ( is_array( $item ) && ! empty( $item[ self::ITEM_KEY ] ) && ( $item['data'] ?? null ) instanceof \WC_Product ) {
			$this->line_products[ $item['data'] ] = true;
		}
		return $item;
	}

	/**
	 * On session load: drop booking lines whose booking is gone, not ours, or no longer held.
	 *
	 * @param array<string,mixed> $values
	 */
	public function drop_invalid_from_session( $remove, $key, $values ) {
		if ( $remove || empty( $values['product_id'] ) ) {
			return $remove;
		}
		$booking_id = (int) ( $values[ self::ITEM_KEY ] ?? 0 );
		if ( ! $booking_id ) {
			return TourProduct::is_booking_product( (int) $values['product_id'] ) ? true : $remove;
		}
		$booking = $this->repository->find( $booking_id );
		if ( ! $booking || ! $this->owns( $booking ) ) {
			return true;
		}
		if ( BookingStatus::Held !== $booking->status ) {
			if ( BookingStatus::Confirmed !== $booking->status && function_exists( 'wc_add_notice' ) ) {
				wc_add_notice( $this->problem_message( $booking, 'expired' ), 'notice' );
			}
			return true;
		}
		return $remove;
	}

	/* ---------------------------------------------------------------------------------
	 * Price, name and details of each line come from the booking row.
	 * ------------------------------------------------------------------------------ */

	public function apply_booking_prices( $cart ): void {
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}
		// One line = one booking, quantity 1. WooCommerce enforces "sold individually" when
		// adding and in its cart forms/Store API, but not in WC_Cart::set_quantity().
		$contents = $cart->get_cart_contents();
		$clamped  = false;
		foreach ( $contents as $key => $item ) {
			if ( ! empty( $item[ self::ITEM_KEY ] ) && 1 !== (int) ( $item['quantity'] ?? 1 ) ) {
				$contents[ $key ]['quantity'] = 1;
				$clamped                      = true;
			}
		}
		if ( $clamped ) {
			$cart->set_cart_contents( $contents );
		}

		foreach ( $cart->get_cart() as $item ) {
			$booking_id = (int) ( $item[ self::ITEM_KEY ] ?? 0 );
			if ( ! $booking_id || ! ( $item['data'] ?? null ) instanceof \WC_Product ) {
				continue;
			}
			$booking = $this->repository->find( $booking_id );
			if ( ! $booking ) {
				continue;
			}
			$product = $item['data'];
			$product->set_price( $booking->total );
			$product->set_regular_price( $booking->total );
			$product->set_name( $this->line_name( $booking ) );
			// The placeholder product's texts are not the customer's business (blocks show them).
			$product->set_short_description( '' );
			$product->set_description( '' );
			$thumbnail = (int) get_post_thumbnail_id( $booking->tour_id );
			if ( $thumbnail ) {
				$product->set_image_id( $thumbnail );
			}
		}
	}

	/**
	 * @param array<int,array<string,string>> $data
	 * @param array<string,mixed>             $item
	 * @return array<int,array<string,string>>
	 */
	public function item_data( $data, $item ) {
		$booking_id = (int) ( $item[ self::ITEM_KEY ] ?? 0 );
		$booking    = $booking_id ? $this->repository->find( $booking_id ) : null;
		if ( ! $booking ) {
			return $data;
		}
		$data   = is_array( $data ) ? $data : array();
		$data[] = array(
			'key'   => __( 'Travellers', 'tour-booking' ),
			'value' => sprintf(
				/* translators: 1: number of travellers, 2: price per person */
				__( '%1$d × %2$s', 'tour-booking' ),
				$booking->seats,
				Format::money( $booking->unit_price, $booking->currency )
			),
		);
		$data[] = array(
			'key'   => __( 'Reference', 'tour-booking' ),
			'value' => $booking->booking_ref,
		);
		if ( BookingStatus::Held === $booking->status && $booking->expires_at ) {
			$data[] = array(
				'key'   => __( 'Seats held until', 'tour-booking' ),
				'value' => (string) get_date_from_gmt( $booking->expires_at, (string) get_option( 'time_format' ) ),
			);
		}
		return $data;
	}

	public function line_name( Booking $booking ): string {
		$departure = $this->departures->find( $booking->departure_id );
		$title     = wp_specialchars_decode( get_the_title( $booking->tour_id ), ENT_QUOTES );
		return $departure ? $title . ' — ' . Format::departure( $departure ) : $title;
	}

	/* ---------------------------------------------------------------------------------
	 * Validation (classic checkout and Store API both run woocommerce_check_cart_items).
	 * ------------------------------------------------------------------------------ */

	public function validate_cart(): void {
		if ( ! WC()->cart ) {
			return;
		}
		$now = $this->bookings->now_utc();
		foreach ( WC()->cart->get_cart() as $key => $item ) {
			$product    = $item['data'] ?? null;
			$booking_id = (int) ( $item[ self::ITEM_KEY ] ?? 0 );
			if ( ! $booking_id ) {
				if ( $product instanceof \WC_Product && TourProduct::is_booking_product( $product ) ) {
					WC()->cart->remove_cart_item( $key );
				}
				continue;
			}

			$booking = $this->repository->find( $booking_id );
			$problem = $this->problem( $booking, $now );
			if ( null === $problem ) {
				continue;
			}
			if ( $booking && 'expired' === $problem && BookingStatus::Held === $booking->status ) {
				try {
					$this->bookings->expire( $booking->id ); // Release now rather than at the next sweep.
				} catch ( \Throwable $e ) {
					BookingService::log( 'expiring hold at checkout failed: ' . $e->getMessage() );
				}
			}
			if ( $booking && 'unavailable' === $problem && BookingStatus::Held === $booking->status ) {
				try {
					$this->bookings->cancel( $booking->id, 'not_bookable' );
				} catch ( \Throwable $e ) {
					BookingService::log( 'releasing unavailable hold failed: ' . $e->getMessage() );
				}
			}
			WC()->cart->remove_cart_item( $key );
			wc_add_notice( $this->problem_message( $booking, $problem ), 'error' );
		}
	}

	/** @return string|null null when the line can be paid for. */
	public function problem( ?Booking $booking, string $now_utc ): ?string {
		if ( ! $booking || ! $this->owns( $booking ) ) {
			return 'missing';
		}
		if ( BookingStatus::Held !== $booking->status || $booking->hold_lapsed( $now_utc ) ) {
			return 'expired';
		}
		if ( apply_filters( 'wptb_hold_lost_externally', false, $booking ) ) {
			return 'expired'; // Task 3: the supplier no longer holds these seats for us.
		}
		$departure = $this->departures->find( $booking->departure_id );
		if ( ! $departure || ! $departure->is_scheduled() || ! $this->bookings->rules()->is_bookable( $departure ) ) {
			return 'unavailable';
		}
		return null;
	}

	private function problem_message( ?Booking $booking, string $problem ): string {
		$name = $booking ? $this->line_name( $booking ) : __( 'A tour booking', 'tour-booking' );
		return match ( $problem ) {
			/* translators: %s: tour and date */
			'expired'     => sprintf( __( 'The seat hold for %s has expired, so it was removed from your cart. Please book again from the tour page.', 'tour-booking' ), $name ),
			/* translators: %s: tour and date */
			'unavailable' => sprintf( __( '%s can no longer be booked, so it was removed from your cart.', 'tour-booking' ), $name ),
			default       => __( 'A tour booking in your cart is no longer valid and was removed.', 'tour-booking' ),
		};
	}

	/**
	 * A shopper removed a line (classic cart, mini cart or Store API): release the hold
	 * now. Not if its order was already paid - money moves only through refunds.
	 */
	public function on_line_removed( $key, $cart ): void {
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}
		$item       = $cart->removed_cart_contents[ $key ] ?? $cart->get_cart_item( $key );
		$booking_id = (int) ( $item[ self::ITEM_KEY ] ?? 0 );
		$booking    = $booking_id ? $this->repository->find( $booking_id ) : null;
		if ( ! $booking || BookingStatus::Held !== $booking->status || ! $this->owns( $booking ) ) {
			return;
		}
		if ( $booking->order_id ) {
			$order = wc_get_order( $booking->order_id );
			if ( $order && ! $order->needs_payment() ) {
				return;
			}
		}
		try {
			$this->bookings->cancel( $booking->id, 'removed' );
		} catch ( \Throwable $e ) {
			BookingService::log( 'releasing removed cart line failed: ' . $e->getMessage() );
		}
	}

	/** Checkout requires an account when the cart holds a tour booking. */
	public function require_account( $required ) {
		if ( $required || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return $required;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! empty( $item[ self::ITEM_KEY ] ) ) {
				return true;
			}
		}
		return $required;
	}
}
