<?php
/**
 * Transport to the supplier's agency API. One method on purpose: the HTTP client in
 * production, an in-process client in tests (which runs the mock supplier's own code).
 *
 * @package TourBooking
 */

namespace TourBooking\Supplier;

defined( 'ABSPATH' ) || exit;

interface SupplierClient {

	/**
	 * @param array<string,scalar>      $query
	 * @param array<string,mixed>|null  $body  JSON body (POST).
	 * @param string|null               $idempotency_key Required by the supplier for every mutation.
	 */
	public function request( string $method, string $path, array $query = array(), ?array $body = null, ?string $idempotency_key = null, float $timeout = 5.0 ): SupplierResponse;
}
