<?php
/**
 * The mock supplier, in-process: a SupplierClient that runs the supplier's own request
 * handler (supplier/api.php, sup_dispatch) against a throw-away SQLite file. The plugin
 * tests therefore exercise exactly the code the Docker supplier serves, deterministically
 * and without a network. Transport failures are simulated on top (fail_next()).
 */

namespace TourBooking\Tests\Support;

use TourBooking\Supplier\SupplierClient;
use TourBooking\Supplier\SupplierResponse;

final class InProcessSupplier implements SupplierClient {

	private string $dir;
	private string $key;
	private string $admin;

	/** @var array<int,string> Queue of simulated transport outcomes: 'down' (no response) or 'lost' (processed, response lost). */
	private array $faults = array();

	/** @var array<int,array{method:string,path:string,status:int}> */
	public array $log = array();

	public function __construct() {
		$this->dir = sys_get_temp_dir() . '/wptb-supplier-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->dir . '/shared', 0700, true );
		mkdir( $this->dir . '/private', 0700, true );
		putenv( 'SUPPLIER_DATA=' . $this->dir );
		putenv( 'SUPPLIER_SHARED_SECRETS=' . $this->dir . '/shared' );
		putenv( 'SUPPLIER_PRIVATE_SECRETS=' . $this->dir . '/private' );
		putenv( 'SUPPLIER_TIMEZONE=Europe/London' );
		putenv( 'AGENCY_PING_URL=' );
		unset( $GLOBALS['sup_pdo'] ); // A new database for every test.
		require_once dirname( __DIR__, 3 ) . '/supplier/api.php';
		sup_init( $this->dir . '/no-fixture.json' );
		$this->key   = trim( (string) file_get_contents( $this->dir . '/shared/agency.key' ) );
		$this->admin = trim( (string) file_get_contents( $this->dir . '/private/admin.token' ) );
	}

	public function destroy(): void {
		unset( $GLOBALS['sup_pdo'] );
		foreach ( array( '', '/shared', '/private' ) as $sub ) {
			foreach ( (array) glob( $this->dir . $sub . '/*' ) as $file ) {
				if ( is_file( $file ) ) {
					unlink( $file );
				}
			}
		}
		@rmdir( $this->dir . '/shared' ); // phpcs:ignore
		@rmdir( $this->dir . '/private' ); // phpcs:ignore
		@rmdir( $this->dir ); // phpcs:ignore
	}

	public function ping_secret(): string {
		return trim( (string) file_get_contents( $this->dir . '/shared/ping.secret' ) );
	}

	/** Next N requests: 'down' = no response at all; 'lost' = processed, but the answer never arrives. */
	public function fail_next( string $mode, int $times = 1 ): void {
		for ( $i = 0; $i < $times; $i++ ) {
			$this->faults[] = $mode;
		}
	}

	public function request( string $method, string $path, array $query = array(), ?array $body = null, ?string $idempotency_key = null, float $timeout = 5.0 ): SupplierResponse {
		$fault = array_shift( $this->faults );
		if ( 'down' === $fault ) {
			$this->log[] = array( 'method' => $method, 'path' => $path, 'status' => 0 );
			return SupplierResponse::no_response( 'simulated: connection refused' );
		}
		$headers = array( 'authorization' => 'Bearer ' . $this->key );
		if ( null !== $idempotency_key ) {
			$headers['idempotency-key'] = $idempotency_key;
		}
		$uri                      = $path . ( $query ? '?' . http_build_query( $query ) : '' );
		[ $status, $data, $head ] = sup_dispatch( $method, $uri, $headers, null === $body ? '' : (string) wp_json_encode( (object) $body ) );
		$this->log[]              = array( 'method' => $method, 'path' => $path, 'status' => $status );
		if ( 'lost' === $fault ) {
			return SupplierResponse::no_response( 'simulated: timeout after the supplier processed the request' );
		}
		return new SupplierResponse( $status, $data, '', (int) ( $head['Retry-After'] ?? 0 ) );
	}

	/** Requests sent to $path_prefix (e.g. "/v1/holds"), optionally with a given method. */
	public function sent( string $path_prefix, string $method = '' ): int {
		return count( array_filter( $this->log, static fn( $r ) => str_starts_with( $r['path'], $path_prefix ) && ( '' === $method || $method === $r['method'] ) ) );
	}

	/* -- the supplier's own controls (as the rival agencies and the operator use them) -- */

	/** @return array<string,mixed> */
	public function sim( string $action, array $body = array() ): array {
		[ $status, $data ] = sup_dispatch( 'POST', '/_sim/' . $action, array( 'x-admin-token' => $this->admin ), (string) wp_json_encode( (object) $body ) );
		if ( $status >= 300 ) {
			throw new \RuntimeException( "sim {$action} failed: HTTP {$status} " . wp_json_encode( $data ) );
		}
		return $data;
	}

	/** Create a supplier departure; returns its id. */
	public function departure( string $product, string $date, string $time, int $capacity ): string {
		return (string) $this->sim( 'departure', array( 'product_id' => $product, 'start_date' => $date, 'start_time' => $time, 'capacity' => $capacity ) )['departure']['id'];
	}

	/** Another agency holds (and optionally confirms) seats through the public API. */
	public function rival( string $departure_id, int $seats, bool $confirm = true, string $agency = 'globetrotter' ): int {
		$key  = trim( (string) file_get_contents( $this->dir . '/private/' . $agency . '.key' ) );
		$auth = array( 'authorization' => 'Bearer ' . $key );
		[ $status, $data ] = sup_dispatch( 'POST', '/v1/holds', $auth + array( 'idempotency-key' => 'rival-' . bin2hex( random_bytes( 8 ) ) ), (string) wp_json_encode( array( 'departure_id' => $departure_id, 'seats' => $seats, 'agency_reference' => 'RIV-' . bin2hex( random_bytes( 4 ) ) ) ) );
		if ( 201 === $status && $confirm ) {
			sup_dispatch( 'POST', '/v1/holds/' . $data['hold']['id'] . '/confirm', $auth + array( 'idempotency-key' => 'rival-c-' . bin2hex( random_bytes( 8 ) ) ), '{}' );
		}
		return $status;
	}

	/** Seats the supplier has allocated to our agency on a departure. */
	public function ours( string $departure_id ): int {
		$seats = 0;
		foreach ( $this->sim( 'state' )['allocations'] as $row ) {
			if ( $row['departure_id'] === $departure_id && 'little-compass' === $row['code'] ) {
				$seats += (int) $row['seats'];
			}
		}
		return $seats;
	}

	/** Status of the supplier hold with this agency reference, or null. */
	public function hold_status( string $reference ): ?string {
		foreach ( $this->sim( 'state', array( 'reference_prefix' => $reference ) )['holds'] as $hold ) {
			if ( $hold['agency_reference'] === $reference ) {
				return (string) $hold['status'];
			}
		}
		return null;
	}
}
