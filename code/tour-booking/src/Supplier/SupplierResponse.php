<?php
/**
 * One answer from the supplier, classified once so callers never guess:
 *   ok()        2xx: it happened (or had already happened: idempotent replay).
 *   refused()   a definitive business answer (sold out, closed, hold expired, reference
 *               closed...): retrying the same request can never succeed.
 *   transient() no answer, a timeout, 5xx, 429 or an auth/config problem. The request MAY
 *               have taken effect (a timeout after the supplier committed), so the caller
 *               must retry with the SAME idempotency key - never treat it as a refusal.
 *
 * @package TourBooking
 */

namespace TourBooking\Supplier;

defined( 'ABSPATH' ) || exit;

final class SupplierResponse {

	/**
	 * @param int                 $status      HTTP status; 0 when there was no response.
	 * @param array<string,mixed> $body        Decoded JSON body.
	 * @param int                 $retry_after Seconds the supplier asked us to wait (Retry-After).
	 */
	public function __construct(
		public readonly int $status,
		public readonly array $body = array(),
		public readonly string $transport_error = '',
		public readonly int $retry_after = 0,
	) {}

	public static function no_response( string $why ): self {
		return new self( 0, array(), $why );
	}

	public function ok(): bool {
		return $this->status >= 200 && $this->status < 300;
	}

	public function transient(): bool {
		return ! $this->ok() && ! $this->refused();
	}

	public function refused(): bool {
		// 401/403: our credentials or configuration - an operator must fix it; bookings must
		// not be cancelled or refunded because of it. 408/409-with-no-code/429: retry later.
		if ( $this->status < 400 || $this->status >= 500 || in_array( $this->status, array( 401, 403, 408, 429 ), true ) ) {
			return false;
		}
		return '' !== $this->error();
	}

	/** Machine-readable error code from the body (sold_out, hold_expired, ...). */
	public function error(): string {
		return isset( $this->body['error'] ) && is_string( $this->body['error'] ) ? $this->body['error'] : '';
	}

	/** @return array<string,mixed>|null The departure snapshot carried by the response. */
	public function departure(): ?array {
		return isset( $this->body['departure'] ) && is_array( $this->body['departure'] ) ? $this->body['departure'] : null;
	}

	/** @return array<string,mixed>|null */
	public function hold(): ?array {
		return isset( $this->body['hold'] ) && is_array( $this->body['hold'] ) ? $this->body['hold'] : null;
	}

	/** Short description for logs and the admin (never contains credentials). */
	public function describe(): string {
		if ( 0 === $this->status ) {
			return 'no response: ' . substr( $this->transport_error, 0, 120 );
		}
		return trim( $this->status . ' ' . $this->error() );
	}
}
