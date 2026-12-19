<?php
/**
 * The supplier's agency API as typed calls, behind the circuit breaker.
 *
 * Idempotency keys are deterministic per agency reference and action
 * ("{reference}:confirm"), and request bodies are deterministic too (absolute expiry
 * times, fixed initial TTL), so retrying after an ambiguous failure - a timeout after
 * the supplier committed - replays the supplier's stored answer instead of acting twice.
 *
 * @package TourBooking
 */

namespace TourBooking\Supplier;

use TourBooking\Bookings\BookingService;

defined( 'ABSPATH' ) || exit;

final class SupplierApi {

	/** Initial lifetime of a new supplier hold; extended right after when more is needed. */
	public const CREATE_TTL = 1800;

	public const TIMEOUT_INLINE     = 3.0;
	public const TIMEOUT_BACKGROUND = 5.0;

	public function __construct( private SupplierClient $client, private CircuitBreaker $breaker ) {}

	public function breaker(): CircuitBreaker {
		return $this->breaker;
	}

	/** @param array<string,scalar> $query product, changed_after, limit */
	public function departures( array $query, float $timeout = self::TIMEOUT_BACKGROUND ): SupplierResponse {
		return $this->call( 'GET', '/v1/departures', $query, null, null, $timeout );
	}

	/** @param array<string,scalar> $query agency_reference, reference_prefix, status */
	public function holds( array $query, float $timeout = self::TIMEOUT_BACKGROUND ): SupplierResponse {
		return $this->call( 'GET', '/v1/holds', $query, null, null, $timeout );
	}

	public function create_hold( string $departure_id, int $seats, string $reference, float $timeout ): SupplierResponse {
		return $this->call(
			'POST',
			'/v1/holds',
			array(),
			array(
				'departure_id'     => $departure_id,
				'seats'            => $seats,
				'agency_reference' => $reference,
				'ttl_seconds'      => self::CREATE_TTL,
			),
			$reference . ':hold',
			$timeout
		);
	}

	public function extend_hold( string $hold_id, string $reference, int $expires_at, float $timeout ): SupplierResponse {
		return $this->call( 'POST', '/v1/holds/' . rawurlencode( $hold_id ) . '/extend', array(), array( 'expires_at' => $expires_at ), $reference . ':extend:' . $expires_at, $timeout );
	}

	public function confirm_hold( string $hold_id, string $reference, float $timeout ): SupplierResponse {
		return $this->call( 'POST', '/v1/holds/' . rawurlencode( $hold_id ) . '/confirm', array(), array(), $reference . ':confirm', $timeout );
	}

	public function cancel_hold( string $hold_id, string $reference, float $timeout ): SupplierResponse {
		return $this->call( 'POST', '/v1/holds/' . rawurlencode( $hold_id ) . '/cancel', array(), array(), $reference . ':cancel', $timeout );
	}

	/** Release whatever is held under the reference and close the reference for good. */
	public function release( string $reference, float $timeout ): SupplierResponse {
		return $this->call( 'POST', '/v1/holds/release', array(), array( 'agency_reference' => $reference ), $reference . ':release', $timeout );
	}

	private function call( string $method, string $path, array $query, ?array $body, ?string $key, float $timeout ): SupplierResponse {
		if ( $this->breaker->is_open() ) {
			return SupplierResponse::no_response( 'circuit open (supplier failing)' );
		}
		try {
			$response = $this->client->request( $method, $path, $query, $body, $key, $timeout );
		} catch ( \Throwable $e ) {
			$response = SupplierResponse::no_response( $e->getMessage() );
		}
		if ( $response->transient() ) {
			$this->breaker->record_failure();
			BookingService::log( sprintf( 'supplier %s %s failed: %s', $method, $path, $response->describe() ) );
		} else {
			$this->breaker->record_success();
		}
		return $response;
	}
}
