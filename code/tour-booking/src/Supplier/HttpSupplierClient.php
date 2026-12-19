<?php
/**
 * Supplier API over HTTP (wp_remote_request).
 *
 * The base URL and key come from constants only (wp-config / container environment),
 * never from options or requests, so the destination cannot be changed by user input
 * (no SSRF) and the key is never stored in the database or written to logs. Redirects
 * are not followed.
 *
 * @package TourBooking
 */

namespace TourBooking\Supplier;

defined( 'ABSPATH' ) || exit;

final class HttpSupplierClient implements SupplierClient {

	public function __construct( private string $base_url, private string $key ) {}

	public function request( string $method, string $path, array $query = array(), ?array $body = null, ?string $idempotency_key = null, float $timeout = 5.0 ): SupplierResponse {
		$url     = rtrim( $this->base_url, '/' ) . $path . ( $query ? '?' . http_build_query( $query ) : '' );
		$headers = array(
			'Authorization' => 'Bearer ' . $this->key,
			'Accept'        => 'application/json',
		);
		if ( null !== $idempotency_key ) {
			$headers['Idempotency-Key'] = $idempotency_key;
		}
		$args = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'headers'     => $headers,
			'user-agent'  => 'tour-booking/' . ( defined( 'WPTB_VERSION' ) ? WPTB_VERSION : '1' ),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = (string) wp_json_encode( (object) $body );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			return SupplierResponse::no_response( $response->get_error_message() );
		}
		$status  = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$retry   = (int) wp_remote_retrieve_header( $response, 'retry-after' );
		return new SupplierResponse( $status, is_array( $decoded ) ? $decoded : array(), '', max( 0, min( 3600, $retry ) ) );
	}
}
