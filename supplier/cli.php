<?php
/**
 * Demo and test controls for the mock supplier (run inside the supplier container;
 * `bin/supplier.sh` wraps it). Other agencies' sales go through the PUBLIC agency API with
 * that agency's own key, exactly like a real competitor's booking would.
 *
 *   php cli.php status [product]                 departures, availability and who holds what
 *   php cli.php sell <departure> <seats> [agency] another agency books seats (hold + confirm)
 *   php cli.php hold <departure> <seats> [agency] another agency only holds seats
 *   php cli.php sell-out <departure> [agency]    another agency buys everything left
 *   php cli.php steal <our booking ref>          expire our hold for that booking, then another
 *                                                agency buys every free seat of its departure
 *   php cli.php faults <down|error|slow|commit_then_drop|clear> [scope] [count] [ms]
 *   php cli.php pings <on|off>
 *   php cli.php expire <agency reference|hold id>
 *   php cli.php capacity <departure> <n>
 *   php cli.php close <departure>
 *   php cli.php reset                            wipe and re-seed the supplier (new epoch)
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';

function cli_secret( string $name ): string {
	$file = rtrim( sup_env( 'SUPPLIER_PRIVATE_SECRETS', '/secrets/sim' ), '/' ) . '/' . $name;
	return is_readable( $file ) ? trim( (string) file_get_contents( $file ) ) : '';
}

/** @return array{0:int,1:array<string,mixed>} */
function cli_http( string $method, string $path, ?array $body = null, array $headers = array() ): array {
	$header = "Content-Type: application/json\r\n";
	foreach ( $headers as $name => $value ) {
		$header .= $name . ': ' . $value . "\r\n";
	}
	$context = stream_context_create(
		array(
			'http' => array(
				'method'        => $method,
				'header'        => $header,
				'content'       => null === $body ? '' : json_encode( $body ),
				'timeout'       => 30,
				'ignore_errors' => true,
			),
		)
	);
	$raw    = (string) @file_get_contents( 'http://127.0.0.1:8080' . $path, false, $context ); // phpcs:ignore
	$status = 0;
	foreach ( $http_response_header ?? array() as $line ) {
		if ( preg_match( '#^HTTP/\S+\s+(\d+)#', $line, $m ) ) {
			$status = (int) $m[1];
		}
	}
	return array( $status, (array) json_decode( $raw, true ) );
}

function agency_call( string $agency, string $method, string $path, ?array $body = null ): array {
	$key = cli_secret( $agency . '.key' );
	if ( '' === $key ) {
		fwrite( STDERR, "Unknown agency {$agency} (globetrotter, wanderlust)\n" );
		exit( 2 );
	}
	$headers = array( 'Authorization' => 'Bearer ' . $key );
	if ( 'GET' !== $method ) {
		$headers['Idempotency-Key'] = 'cli-' . bin2hex( random_bytes( 8 ) );
	}
	return cli_http( $method, $path, $body, $headers );
}

function sim_call( string $action, array $body = array() ): array {
	return cli_http( 'POST', '/_sim/' . $action, $body, array( 'X-Admin-Token' => cli_secret( 'admin.token' ) ) );
}

function out( $data ): void {
	echo json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), "\n";
}

/** @return array{0:int,1:array<string,mixed>} */
function sell( string $departure, int $seats, string $agency, bool $confirm ): array {
	[ $status, $body ] = agency_call(
		$agency,
		'POST',
		'/v1/holds',
		array(
			'departure_id'     => $departure,
			'seats'            => $seats,
			'agency_reference' => strtoupper( substr( $agency, 0, 3 ) ) . '-' . bin2hex( random_bytes( 4 ) ),
			'ttl_seconds'      => 3600,
		)
	);
	if ( $confirm && in_array( $status, array( 200, 201 ), true ) ) {
		[ $status, $body ] = agency_call( $agency, 'POST', '/v1/holds/' . $body['hold']['id'] . '/confirm', array() );
	}
	return array( $status, $body );
}

$args    = array_slice( $argv, 1 );
$command = $args[0] ?? 'help';

switch ( $command ) {
	case 'status':
		[ , $state ] = sim_call( 'state' );
		$alloc       = array();
		foreach ( $state['allocations'] ?? array() as $row ) {
			$alloc[ $row['departure_id'] ][] = $row['code'] . ':' . $row['status'] . '=' . $row['seats'];
		}
		printf( "%-34s %-10s %-5s %4s %4s %4s %5s  %s\n", 'DEPARTURE', 'DATE', 'TIME', 'CAP', 'HELD', 'BOOK', 'FREE', 'ALLOCATIONS (agency:status=seats)' );
		foreach ( $state['departures'] ?? array() as $d ) {
			if ( isset( $args[1] ) && ! str_starts_with( $d['id'], $args[1] ) ) {
				continue;
			}
			$free = 'open' === $d['status'] ? $d['capacity'] - $d['held'] - $d['booked'] : 0;
			printf( "%-34s %-10s %-5s %4d %4d %4d %5s  %s\n", $d['id'], $d['start_date'], substr( $d['start_time'], 0, 5 ), $d['capacity'], $d['held'], $d['booked'], 'open' === $d['status'] ? (string) $free : 'CLOSED', implode( ', ', $alloc[ $d['id'] ] ?? array() ) );
		}
		break;
	case 'sell':
	case 'hold':
		[ $status, $body ] = sell( (string) ( $args[1] ?? '' ), (int) ( $args[2] ?? 1 ), (string) ( $args[3] ?? 'globetrotter' ), 'sell' === $command );
		out( array( 'status' => $status ) + $body );
		exit( $status < 300 ? 0 : 1 );
	case 'sell-out':
		[ , $state ] = sim_call( 'state' );
		foreach ( $state['departures'] ?? array() as $d ) {
			if ( $d['id'] === ( $args[1] ?? '' ) ) {
				$free = $d['capacity'] - $d['held'] - $d['booked'];
				if ( $free <= 0 ) {
					out( array( 'status' => 'already sold out' ) );
					exit( 0 );
				}
				[ $status, $body ] = sell( $d['id'], $free, (string) ( $args[2] ?? 'globetrotter' ), true );
				out( array( 'status' => $status, 'sold' => $free ) + $body );
				exit( $status < 300 ? 0 : 1 );
			}
		}
		fwrite( STDERR, "Unknown departure\n" );
		exit( 1 );
	case 'steal':
		// Our booking's supplier references start with its booking reference.
		$ref         = (string) ( $args[1] ?? '' );
		[ , $state ] = sim_call( 'state', array( 'reference_prefix' => $ref ) );
		$held        = array_values( array_filter( $state['holds'] ?? array(), static fn( $h ) => 'held' === $h['status'] ) );
		if ( ! $held ) {
			fwrite( STDERR, "No live supplier hold for {$ref}\n" );
			exit( 1 );
		}
		sim_call( 'expire', array( 'agency_reference' => $held[0]['agency_reference'] ) );
		[ , $state ] = sim_call( 'state' );
		foreach ( $state['departures'] as $d ) {
			if ( $d['id'] === $held[0]['departure_id'] ) {
				$free = $d['capacity'] - $d['held'] - $d['booked'];
				if ( $free > 0 ) {
					sell( $d['id'], $free, 'globetrotter', true );
				}
				out( array( 'expired_hold' => $held[0]['agency_reference'], 'departure' => $d['id'], 'sold_to_other_agency' => max( 0, $free ) ) );
			}
		}
		break;
	case 'faults':
		[ $status, $body ] = sim_call(
			'faults',
			array(
				'mode'  => (string) ( $args[1] ?? 'clear' ),
				'scope' => (string) ( $args[2] ?? 'all' ),
				'count' => (int) ( $args[3] ?? -1 ),
				'param' => (int) ( $args[4] ?? 6000 ),
			)
		);
		out( $body );
		break;
	case 'pings':
		out( sim_call( 'pings', array( 'enabled' => 'off' !== ( $args[1] ?? 'on' ) ) )[1] );
		break;
	case 'expire':
		out( sim_call( 'expire', array( 'id' => (string) ( $args[1] ?? '' ), 'agency_reference' => (string) ( $args[1] ?? '' ) ) )[1] );
		break;
	case 'capacity':
		out( sim_call( 'capacity', array( 'departure_id' => (string) ( $args[1] ?? '' ), 'capacity' => (int) ( $args[2] ?? 0 ) ) ) );
		break;
	case 'close':
		out( sim_call( 'close', array( 'departure_id' => (string) ( $args[1] ?? '' ) ) )[1] );
		break;
	case 'reset':
		out( sim_call( 'reset' )[1] );
		break;
	default:
		$doc = (string) file_get_contents( __FILE__ );
		preg_match( '#/\*\*(.*?)\*/#s', $doc, $m );
		echo preg_replace( '/^\s*\* ?/m', '', $m[1] ?? '' ), "\n";
}
