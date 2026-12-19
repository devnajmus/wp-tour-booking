<?php
/**
 * My Account > Bookings: a customer's own bookings, with "Pay now" and "Cancel".
 *
 *   /my-account/bookings/          list (upcoming, then past)
 *   /my-account/bookings/<REF>/    one booking
 *
 * Authorization: logged in AND booking.user_id === current user (never an e-mail match).
 * A booking that is not yours gets exactly the same 404 as one that does not exist.
 * Actions are POST-only, nonce-bound to the action and the booking id, then redirect
 * (Post/Redirect/Get).
 *
 * @package TourBooking
 */

namespace TourBooking\Commerce;

use TourBooking\Bookings\Booking;
use TourBooking\Bookings\BookingException;
use TourBooking\Bookings\BookingRepository;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Frontend\Templates;
use TourBooking\Tours\DepartureRepository;

defined( 'ABSPATH' ) || exit;

final class AccountEndpoint {

	public const ENDPOINT     = 'bookings';
	public const ACTION_FIELD = 'wptb_account_action';

	private bool $not_found = false;

	public function __construct(
		private BookingRepository $repository,
		private DepartureRepository $departures,
		private CustomerCancellation $cancellation,
		private CartBridge $cart,
	) {}

	public function register_hooks(): void {
		// WooCommerce registers the rewrite endpoint for every query var listed here.
		add_filter( 'woocommerce_get_query_vars', array( $this, 'query_vars' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'menu_items' ) );
		add_filter( 'woocommerce_endpoint_' . self::ENDPOINT . '_title', array( $this, 'title' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( $this, 'render' ) );
		add_action( 'template_redirect', array( $this, 'handle_request' ), 5 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public static function list_url(): string {
		return wc_get_account_endpoint_url( self::ENDPOINT );
	}

	public static function booking_url( string $ref ): string {
		return wc_get_endpoint_url( self::ENDPOINT, rawurlencode( $ref ), wc_get_page_permalink( 'myaccount' ) );
	}

	/** @param array<string,string> $vars */
	public function query_vars( $vars ) {
		$vars                   = is_array( $vars ) ? $vars : array();
		$vars[ self::ENDPOINT ] = self::ENDPOINT;
		return $vars;
	}

	/** @param array<string,string> $items */
	public function menu_items( $items ) {
		$out = array();
		foreach ( (array) $items as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'orders' === $key ) {
				$out[ self::ENDPOINT ] = __( 'Bookings', 'tour-booking' );
			}
		}
		if ( ! isset( $out[ self::ENDPOINT ] ) ) {
			$out = array( self::ENDPOINT => __( 'Bookings', 'tour-booking' ) ) + $out;
		}
		return $out;
	}

	public function title( $title ) {
		$ref = $this->current_ref();
		/* translators: %s: booking reference */
		return '' !== $ref && ! $this->not_found ? sprintf( __( 'Booking %s', 'tour-booking' ), $ref ) : __( 'Bookings', 'tour-booking' );
	}

	public function enqueue(): void {
		if ( function_exists( 'is_account_page' ) && is_account_page() ) {
			wp_enqueue_style( 'wptb-frontend', WPTB_URL . 'assets/frontend.css', array(), Templates::asset_version( 'assets/frontend.css' ) );
		}
	}

	private function is_endpoint(): bool {
		global $wp_query;
		return function_exists( 'is_account_page' ) && is_account_page() && $wp_query instanceof \WP_Query && isset( $wp_query->query_vars[ self::ENDPOINT ] );
	}

	private function current_ref(): string {
		global $wp_query;
		$value = $wp_query instanceof \WP_Query ? (string) ( $wp_query->query_vars[ self::ENDPOINT ] ?? '' ) : '';
		$value = strtoupper( trim( rawurldecode( $value ), '/ ' ) );
		return preg_match( '/^TB-[A-Z0-9]{9}$/', $value ) ? $value : ( '' === $value ? '' : 'invalid' );
	}

	/** The booking at this URL if it belongs to the current user; null otherwise (not yours = not found). */
	public function owned_booking( string $ref, int $user_id ): ?Booking {
		if ( $user_id <= 0 || ! preg_match( '/^TB-[A-Z0-9]{9}$/', $ref ) ) {
			return null;
		}
		$booking = $this->repository->find_by_ref( $ref );
		return $booking && $booking->user_id === $user_id ? $booking : null;
	}

	/** POST actions (PRG) and the 404 status for unknown / foreign references. */
	public function handle_request(): void {
		if ( ! $this->is_endpoint() || ! is_user_logged_in() ) {
			return; // WooCommerce shows its login form to guests.
		}
		$ref     = $this->current_ref();
		$user_id = get_current_user_id();

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'POST' === $method && isset( $_POST[ self::ACTION_FIELD ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in process_action().
			$url = $this->process_action( wp_unslash( $_POST ), $ref, $user_id ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			wp_safe_redirect( $url, 303 );
			exit;
		}

		if ( '' !== $ref && ! $this->owned_booking( $ref, $user_id ) ) {
			$this->not_found = true;
			status_header( 404 );
			nocache_headers();
		}
	}

	/**
	 * @param array<string,mixed> $post Unslashed POST data.
	 * @return string Redirect URL.
	 */
	public function process_action( array $post, string $ref, int $user_id ): string {
		$action  = isset( $post[ self::ACTION_FIELD ] ) && is_string( $post[ self::ACTION_FIELD ] ) ? $post[ self::ACTION_FIELD ] : '';
		$booking = $this->owned_booking( $ref, $user_id );
		$nonce   = isset( $post['_wpnonce'] ) && is_string( $post['_wpnonce'] ) ? $post['_wpnonce'] : '';

		if ( ! $booking || ! in_array( $action, array( 'cancel', 'pay' ), true ) ) {
			wc_add_notice( __( 'Booking not found.', 'tour-booking' ), 'error' );
			return self::list_url();
		}
		if ( ! wp_verify_nonce( $nonce, self::nonce_action( $action, $booking->id ) ) ) {
			wc_add_notice( __( 'Your session expired. Please try again.', 'tour-booking' ), 'error' );
			return self::booking_url( $booking->booking_ref );
		}

		if ( 'pay' === $action ) {
			return $this->pay_url( $booking );
		}

		try {
			$outcome = $this->cancellation->cancel_for_customer( $booking->id, $user_id );
		} catch ( BookingException $e ) {
			wc_add_notice( BookingException::NOT_FOUND === $e->error_code() ? __( 'Booking not found.', 'tour-booking' ) : __( 'The booking could not be cancelled. Please try again or contact us.', 'tour-booking' ), 'error' );
			return self::booking_url( $booking->booking_ref );
		}

		switch ( $outcome['status'] ) {
			case 'cancelled':
				$refund = $outcome['refund'] ?? null;
				if ( Booking::REFUND_DONE === $refund ) {
					wc_add_notice( __( 'Your booking was cancelled and a full refund has been issued to your original payment method.', 'tour-booking' ), 'success' );
				} elseif ( Booking::REFUND_FAILED === $refund ) {
					wc_add_notice( __( 'Your booking was cancelled. We could not issue the refund automatically; our team has been notified and will refund you manually.', 'tour-booking' ), 'notice' );
				} else {
					wc_add_notice( __( 'Your booking was cancelled and its seats released.', 'tour-booking' ), 'success' );
				}
				break;
			case 'refused':
				wc_add_notice(
					'too_late' === ( $outcome['reason'] ?? '' )
						/* translators: %d: hours */
						? sprintf( __( 'This booking can no longer be cancelled online (less than %d hours before departure). Please contact us.', 'tour-booking' ), $this->cancellation->cutoff_hours() )
						: __( 'This booking cannot be cancelled.', 'tour-booking' ),
					'error'
				);
				break;
			default:
				wc_add_notice( __( 'This booking was already cancelled.', 'tour-booking' ), 'notice' );
		}
		return self::booking_url( $booking->booking_ref );
	}

	/** Where "Pay now" leads: the order's payment page, or checkout with the hold back in the cart. */
	private function pay_url( Booking $booking ): string {
		$fresh = $this->repository->find( $booking->id ) ?? $booking;
		if ( BookingStatus::Held !== $fresh->status || $fresh->hold_lapsed( current_time( 'mysql', true ) ) ) {
			wc_add_notice( __( 'The seat hold for this booking has expired. Please book again from the tour page.', 'tour-booking' ), 'error' );
			return self::booking_url( $fresh->booking_ref );
		}
		$order = $fresh->order_id ? wc_get_order( $fresh->order_id ) : null;
		if ( $order && $order->needs_payment() ) {
			return $order->get_checkout_payment_url();
		}
		try {
			$this->cart->add_booking( $fresh );
		} catch ( BookingException $e ) {
			wc_add_notice( __( 'The booking could not be added to your cart. Please try again.', 'tour-booking' ), 'error' );
			return self::booking_url( $fresh->booking_ref );
		}
		return wc_get_checkout_url();
	}

	public static function nonce_action( string $action, int $booking_id ): string {
		return 'wptb_booking_' . $action . '_' . $booking_id;
	}

	/** Endpoint content (WooCommerce calls this only for logged-in customers). */
	public function render( $value = '' ): void {
		$user_id = get_current_user_id();
		$ref     = $this->current_ref();

		if ( '' !== $ref ) {
			$booking = $this->owned_booking( $ref, $user_id );
			if ( ! $booking ) {
				echo Templates::render( 'account-booking-missing', array( 'list_url' => self::list_url() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- template escapes.
				return;
			}
			echo Templates::render( 'account-booking', $this->detail_args( $booking ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- template escapes.
			return;
		}

		$rows     = $this->repository->for_user( $user_id );
		$now      = new \DateTimeImmutable( 'now', wp_timezone() );
		$upcoming = array();
		$past     = array();
		foreach ( $rows as $row ) {
			$start = $row->start_date ? new \DateTimeImmutable( $row->start_date . ' ' . $row->start_time, wp_timezone() ) : null;
			$entry = array(
				'booking' => Booking::from_row( $row ),
				'title'   => $row->tour_title ? (string) $row->tour_title : __( '(tour removed)', 'tour-booking' ),
				'start'   => $start,
				'url'     => self::booking_url( (string) $row->booking_ref ),
			);
			if ( $start && $start > $now && $entry['booking']->status->holds_seats() ) {
				$upcoming[] = $entry;
			} else {
				$past[] = $entry;
			}
		}
		usort( $upcoming, static fn( $a, $b ) => $a['start'] <=> $b['start'] );

		echo Templates::render( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- template escapes.
			'account-bookings',
			array(
				'upcoming' => $upcoming,
				'past'     => $past,
				'tours'    => get_post_type_archive_link( \TourBooking\Tours\TourPostType::POST_TYPE ),
			)
		);
	}

	/** @return array<string,mixed> */
	public function detail_args( Booking $booking ): array {
		$departure = $this->departures->find( $booking->departure_id );
		$order     = $booking->order_id ? wc_get_order( $booking->order_id ) : null;
		$refusal   = $this->cancellation->refusal( $booking );
		$held_live = BookingStatus::Held === $booking->status && ! $booking->hold_lapsed( current_time( 'mysql', true ) );

		return array(
			'booking'        => $booking,
			'departure'      => $departure,
			'tour_title'     => get_the_title( $booking->tour_id ),
			'tour_url'       => get_permalink( $booking->tour_id ),
			'meeting_point'  => (string) get_post_meta( $booking->tour_id, \TourBooking\Tours\TourPostType::META_MEETING_POINT, true ),
			'order'          => $order && (int) $order->get_customer_id() === $booking->user_id ? $order : null,
			'can_cancel'     => null === $refusal,
			'refusal'        => $refusal,
			'deadline'       => BookingStatus::Confirmed === $booking->status ? $this->cancellation->deadline( $booking ) : null,
			'cutoff_hours'   => $this->cancellation->cutoff_hours(),
			'can_pay'        => $held_live,
			'action_url'     => self::booking_url( $booking->booking_ref ),
			'list_url'       => self::list_url(),
			'cancel_nonce'   => wp_create_nonce( self::nonce_action( 'cancel', $booking->id ) ),
			'pay_nonce'      => wp_create_nonce( self::nonce_action( 'pay', $booking->id ) ),
			'action_field'   => self::ACTION_FIELD,
		);
	}
}
