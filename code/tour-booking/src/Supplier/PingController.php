<?php
/**
 * POST /wp-json/tour-booking/v1/supplier/ping - the supplier's "something changed" signal.
 *
 * Notify-then-pull: the ping carries NO data. It only triggers a pull of the change feed,
 * so a forged, duplicated, delayed or lost ping can not put wrong data in the mirror -
 * the worst a valid replayed ping can do is cause one extra (coalesced) pull. It is still
 * authenticated, to keep strangers from making us call the supplier:
 *
 *   X-Supplier-Signature: t=<unix time>,v1=<hex HMAC-SHA256(secret, "<t>.<raw body>")>
 *
 * Accepted only within +-5 minutes of our clock, with a small body. Secret from the
 * WPTB_SUPPLIER_PING_SECRET constant (issued by the supplier; never stored in options).
 *
 * @package TourBooking
 */

namespace TourBooking\Supplier;

defined( 'ABSPATH' ) || exit;

final class PingController {

	public const NAMESPACE = 'tour-booking/v1';
	public const ROUTE     = '/supplier/ping';
	public const WINDOW    = 300;
	public const MAX_BODY  = 2048;

	public function __construct( private AvailabilitySync $sync, private string $secret ) {}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
	}

	public function register_route(): void {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $this, 'verify' ),
			)
		);
	}

	/** @return true|\WP_Error */
	public function verify( \WP_REST_Request $request ) {
		$body = (string) $request->get_body();
		if ( strlen( $body ) > self::MAX_BODY ) {
			return new \WP_Error( 'wptb_ping_too_large', 'Payload too large.', array( 'status' => 413 ) );
		}
		return self::valid_signature( (string) $request->get_header( 'x_supplier_signature' ), $body, $this->secret, time() )
			? true
			: new \WP_Error( 'wptb_ping_unauthorized', 'Invalid signature.', array( 'status' => 401 ) );
	}

	public static function valid_signature( string $header, string $body, string $secret, int $now ): bool {
		if ( '' === $secret || ! preg_match( '/^t=(\d{1,12}),v1=([a-f0-9]{64})$/', trim( $header ), $m ) ) {
			return false;
		}
		if ( abs( $now - (int) $m[1] ) > self::WINDOW ) {
			return false;
		}
		return hash_equals( hash_hmac( 'sha256', $m[1] . '.' . $body, $secret ), $m[2] );
	}

	public static function sign( string $body, string $secret, int $now ): string {
		return 't=' . $now . ',v1=' . hash_hmac( 'sha256', $now . '.' . $body, $secret );
	}

	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		ignore_user_abort( true ); // The supplier may hang up after a second; finish the pull.
		$result = $this->sync->pull();
		return new \WP_REST_Response( null, ! empty( $result['skipped'] ) || $result['ok'] ? 204 : 202 );
	}
}
