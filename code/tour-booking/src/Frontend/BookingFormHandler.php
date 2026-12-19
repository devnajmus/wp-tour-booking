<?php
/**
 * Handles the public booking form (admin-post.php, guests and logged-in users).
 *
 * Post/Redirect/Get: every outcome is a 303 redirect back to the tour page, so a
 * refresh never re-submits. process() holds all logic and returns the redirect URL,
 * which keeps it testable without exit().
 *
 * @package TourBooking
 */

namespace TourBooking\Frontend;

use TourBooking\Bookings\BookingException;
use TourBooking\Bookings\BookingService;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Bookings\ValidationException;
use TourBooking\Commerce\CartBridge;
use TourBooking\Commerce\Integration;
use TourBooking\Tours\TourPostType;

defined( 'ABSPATH' ) || exit;

final class BookingFormHandler {

	public const ACTION       = 'wptb_book';
	public const NONCE_ACTION = 'wptb_book';
	public const NONCE_FIELD  = '_wptb_nonce';
	public const HONEYPOT     = 'wptb_website';

	private const PREFILL_TTL       = 600;
	private const RATE_LIMIT_WINDOW = 600;
	private const PREFILL_FIELDS    = array( 'departure_id', 'seats', 'name', 'email', 'phone', 'notes' );

	public const HOLD_EXPIRED = 'hold_expired';

	/**
	 * @param CartBridge|null $cart Set when WooCommerce is active. Whether the paid flow is
	 *                              used is decided per request (Integration::payments_enabled()).
	 */
	public function __construct( private BookingService $bookings, private ?CartBridge $cart = null ) {}

	public function register_hooks(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( $this, 'handle' ) );
	}

	public function handle(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $method ) {
			wp_safe_redirect( home_url( '/' ), 303 );
			exit;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside process().
		$url = $this->process( wp_unslash( $_POST ), $this->client_ip() );
		wp_safe_redirect( $url, 303 );
		exit;
	}

	/**
	 * @param array<string,mixed> $input Unslashed POST data.
	 * @return string Redirect URL.
	 */
	public function process( array $input, string $ip ): string {
		$departure_id = isset( $input['departure_id'] ) && is_scalar( $input['departure_id'] ) ? absint( $input['departure_id'] ) : 0;
		$return       = $this->return_url( $departure_id );

		$nonce = isset( $input[ self::NONCE_FIELD ] ) && is_string( $input[ self::NONCE_FIELD ] ) ? $input[ self::NONCE_FIELD ] : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return $this->error_url( $return, 'expired' );
		}

		if ( ! empty( $input[ self::HONEYPOT ] ) ) {
			return $this->error_url( $return, 'rejected' );
		}

		if ( $this->rate_limited( $ip ) ) {
			return $this->error_url( $return, 'rate_limited' );
		}

		if ( $this->cart && Integration::payments_enabled() ) {
			return $this->process_paid( $input, $return );
		}

		try {
			$request = \TourBooking\Bookings\BookingRequest::from_input( $input, get_current_user_id() ?: null );
			$result  = $this->bookings->create( $request );
		} catch ( ValidationException $e ) {
			return $this->error_url( $return, 'validation', $input, array_keys( $e->errors() ) );
		} catch ( BookingException $e ) {
			return $this->error_url( $return, $e->error_code(), $input );
		} catch ( \Throwable $e ) {
			error_log( '[tour-booking] unexpected booking error: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return $this->error_url( $return, BookingException::STORAGE_FAILURE, $input );
		}

		$booking = $result->booking;
		return add_query_arg(
			array(
				'wptb_booking' => rawurlencode( $booking->booking_ref ),
				'wptb_token'   => self::confirmation_token( $booking->booking_ref ),
			),
			get_permalink( $booking->tour_id )
		) . '#wptb-booking';
	}

	/**
	 * Paid flow (Task 2): hold the seats, put the hold in the WooCommerce cart and send the
	 * customer to checkout. The same idempotency key and session always lead to the same
	 * hold and the same single cart line (double clicks, refreshes, parallel requests).
	 *
	 * @param array<string,mixed> $input
	 */
	private function process_paid( array $input, string $return ): string {
		$cart = $this->cart;
		try {
			$user    = wp_get_current_user();
			$request = \TourBooking\Bookings\BookingRequest::for_cart(
				$input,
				$user->exists() ? (int) $user->ID : null,
				$cart->owner_token(),
				$user->exists() ? (string) $user->display_name : '',
				$user->exists() ? (string) $user->user_email : ''
			);
			$booking = $this->bookings->hold( $request )->booking;
			if ( BookingStatus::Held !== $booking->status || ! $cart->owns( $booking ) ) {
				// Replay of a form whose hold has since expired, been paid or been removed.
				return $this->error_url( $return, self::HOLD_EXPIRED, $input );
			}
			$cart->add_booking( $booking );
		} catch ( ValidationException $e ) {
			return $this->error_url( $return, 'validation', $input, array_keys( $e->errors() ) );
		} catch ( BookingException $e ) {
			return $this->error_url( $return, $e->error_code(), $input );
		} catch ( \Throwable $e ) {
			error_log( '[tour-booking] unexpected booking error: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return $this->error_url( $return, BookingException::STORAGE_FAILURE, $input );
		}
		return wc_get_checkout_url();
	}

	/** Unforgeable token so a confirmation page cannot be viewed by guessing references. */
	public static function confirmation_token( string $ref ): string {
		return substr( wp_hash( $ref . '|wptb-confirmation', 'nonce' ), 0, 24 );
	}

	public static function verify_confirmation_token( string $ref, string $token ): bool {
		return '' !== $ref && hash_equals( self::confirmation_token( $ref ), $token );
	}

	/** @return array<string,string>|null Previously submitted values for re-rendering the form. */
	public static function prefill( string $token ): ?array {
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			return null;
		}
		$data = get_transient( 'wptb_prefill_' . $token );
		return is_array( $data ) ? $data : null;
	}

	private function return_url( int $departure_id ): string {
		if ( $departure_id ) {
			$departure = \TourBooking\Plugin::instance()->departures()->find( $departure_id );
			if ( $departure && TourPostType::POST_TYPE === get_post_type( $departure->tour_id ) ) {
				return (string) get_permalink( $departure->tour_id );
			}
		}
		$referer = wp_get_referer();
		return $referer ? $referer : home_url( '/' );
	}

	/**
	 * @param array<string,mixed> $input
	 * @param string[]            $fields
	 */
	private function error_url( string $return, string $code, array $input = array(), array $fields = array() ): string {
		$args = array( 'wptb_error' => $code );
		if ( $fields ) {
			$args['wptb_fields'] = implode( ',', array_map( 'sanitize_key', $fields ) );
		}
		if ( $input ) {
			$token = md5( wp_generate_uuid4() );
			$keep  = array();
			foreach ( self::PREFILL_FIELDS as $field ) {
				if ( isset( $input[ $field ] ) && is_scalar( $input[ $field ] ) ) {
					$keep[ $field ] = mb_substr( sanitize_textarea_field( (string) $input[ $field ] ), 0, 1000 );
				}
			}
			set_transient( 'wptb_prefill_' . $token, $keep, self::PREFILL_TTL );
			$args['wptb_prefill'] = $token;
		}
		return add_query_arg( $args, $return ) . '#wptb-booking';
	}

	/**
	 * Fixed-window attempt counter per IP. Best effort (transients are not atomic);
	 * the integrity guarantees do not depend on it. Limit 0 disables it.
	 */
	private function rate_limited( string $ip ): bool {
		$limit = (int) apply_filters( 'wptb_booking_rate_limit', (int) get_option( 'wptb_rate_limit', 20 ) );
		if ( $limit <= 0 || '' === $ip ) {
			return false;
		}
		$key   = 'wptb_rl_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return true;
		}
		set_transient( $key, $count + 1, self::RATE_LIMIT_WINDOW );
		return false;
	}

	/** REMOTE_ADDR only: forwarded headers are client-controlled and not trusted. */
	private function client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}
}
