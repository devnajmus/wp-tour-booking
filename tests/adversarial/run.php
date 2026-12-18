<?php
/**
 * Adversarial suite: real HTTP requests and real concurrency against the running dev site.
 *
 *   ./bin/adversarial.sh            (runs inside the `phpunit` container)
 *
 * Unlike PHPUnit (single connection, wrapped in a transaction), every request here is
 * a separate PHP process with its own DB connection, so races are genuine.
 * Creates a throw-away tour, attacks it, verifies invariants, then removes it.
 * Exit code: 0 = all scenarios passed.
 */

// ---- bootstrap WordPress (CLI) -------------------------------------------------
$_SERVER['HTTP_HOST']   = getenv( 'WPTB_HTTP_HOST' ) ?: 'localhost:8080';
$_SERVER['REQUEST_URI'] = '/';
define( 'WP_USE_THEMES', false );
require '/var/www/html/wp-load.php';

use TourBooking\Plugin;
use TourBooking\Reconciler;
use TourBooking\Support\Db;
use TourBooking\Tours\TourPostType;

$base = rtrim( getenv( 'WPTB_HTTP_BASE' ) ?: 'http://wordpress', '/' );
$host = getenv( 'WPTB_HTTP_HOST' ) ?: 'localhost:8080';

$results = array();
function check( string $name, bool $ok, string $detail = '' ): void {
	global $results;
	$results[] = $ok;
	printf( "  %s %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail ? "  ({$detail})" : '' );
}

/** POST many forms concurrently; returns [ ['code'=>int,'location'=>string,'args'=>array], ... ]. */
function post_parallel( array $bodies ): array {
	global $base, $host;
	$mh      = curl_multi_init();
	$handles = array();
	foreach ( $bodies as $i => $body ) {
		$ch = curl_init( $base . '/wp-admin/admin-post.php' );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => http_build_query( $body ),
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_HTTPHEADER     => array( 'Host: ' . $host ),
				CURLOPT_TIMEOUT        => 60,
			)
		);
		curl_multi_add_handle( $mh, $ch );
		$handles[ $i ] = $ch;
	}
	do {
		$status = curl_multi_exec( $mh, $running );
		if ( $running ) {
			curl_multi_select( $mh, 1.0 );
		}
	} while ( $running && CURLM_OK === $status );

	$out = array();
	foreach ( $handles as $i => $ch ) {
		$location = (string) curl_getinfo( $ch, CURLINFO_REDIRECT_URL );
		parse_str( (string) parse_url( $location, PHP_URL_QUERY ), $args );
		$out[ $i ] = array(
			'code'     => (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ),
			'location' => $location,
			'args'     => $args,
		);
		curl_multi_remove_handle( $mh, $ch );
		curl_close( $ch );
	}
	curl_multi_close( $mh );
	return $out;
}

function http_get( string $path ): string {
	global $base, $host;
	$ch = curl_init( $base . $path );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER     => array( 'Host: ' . $host ),
			CURLOPT_TIMEOUT        => 30,
		)
	);
	$body = (string) curl_exec( $ch );
	curl_close( $ch );
	return $body;
}

function outcome_counts( array $responses ): array {
	$counts = array();
	foreach ( $responses as $r ) {
		$key            = isset( $r['args']['wptb_booking'] ) ? 'booked' : ( $r['args']['wptb_error'] ?? ( 'http_' . $r['code'] ) );
		$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
	}
	ksort( $counts );
	return $counts;
}

function fmt( array $counts ): string {
	return implode( ', ', array_map( static fn( $k, $v ) => "{$k}={$v}", array_keys( $counts ), $counts ) );
}

function form( int $departure_id, array $overrides = array() ): array {
	wp_set_current_user( 0 ); // Same nonce a guest browser would receive.
	return array_merge(
		array(
			'action'          => 'wptb_book',
			'_wptb_nonce'     => wp_create_nonce( 'wptb_book' ),
			'idempotency_key' => wp_generate_uuid4(),
			'departure_id'    => (string) $departure_id,
			'seats'           => '1',
			'name'            => 'Adversarial Tester',
			'email'           => 'adversarial@example.com',
		),
		$overrides
	);
}

$plugin     = Plugin::instance();
$departures = $plugin->departures();
$wpdb       = Db::wpdb();
$seats      = static fn( int $id ): int => $departures->find( $id )->seats_reserved;
$count      = static fn( int $departure_id ): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::table( 'bookings' ) . ' WHERE departure_id = %d', $departure_id ) );

// ---- fixtures -----------------------------------------------------------------------
$previous_rate_limit = get_option( 'wptb_rate_limit', null );
update_option( 'wptb_rate_limit', 0 ); // Concurrency scenarios come from one IP; rate limiting is tested separately.

$tour_id = wp_insert_post(
	array(
		'post_type'   => TourPostType::POST_TYPE,
		'post_status' => 'publish',
		'post_title'  => 'Adversarial test tour ' . gmdate( 'His' ),
		'meta_input'  => array(
			TourPostType::META_PRICE           => '10.00',
			TourPostType::META_MAX_PER_BOOKING => 50,
		),
	)
);
$date   = ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+30 days' )->format( 'Y-m-d' );
$mk_dep = static fn( string $time, int $capacity ): int => $departures->create( $tour_id, $date, $time, $capacity );

$exit = 1;
try {
	echo "Adversarial suite against {$base} (Host: {$host})\n\n";

	// A. Overbooking under concurrency ------------------------------------------------
	echo "A. 50 concurrent bookings (unique keys) for a 5-seat departure\n";
	$dep       = $mk_dep( '09:00:00', 5 );
	$responses = post_parallel( array_map( static fn() => form( $dep ), range( 1, 50 ) ) );
	$counts    = outcome_counts( $responses );
	check( 'exactly 5 seats reserved', 5 === $seats( $dep ), 'seats_reserved=' . $seats( $dep ) );
	check( 'exactly 5 bookings stored', 5 === $count( $dep ), 'bookings=' . $count( $dep ) );
	check( 'every request answered with 303', count( array_filter( $responses, static fn( $r ) => 303 === $r['code'] ) ) === 50, fmt( $counts ) );
	check( '5 booked, rest sold out', 5 === ( $counts['booked'] ?? 0 ) && 45 === ( $counts['sold_out'] ?? 0 ), fmt( $counts ) );

	// B. Duplicate submission storm -----------------------------------------------------
	echo "\nB. 20 concurrent identical submissions (same idempotency key)\n";
	$dep       = $mk_dep( '10:00:00', 50 );
	$body      = form( $dep, array( 'seats' => '2' ) );
	$responses = post_parallel( array_fill( 0, 20, $body ) );
	$counts    = outcome_counts( $responses );
	$refs      = array_unique( array_filter( array_map( static fn( $r ) => $r['args']['wptb_booking'] ?? null, $responses ) ) );
	check( 'exactly 1 booking stored', 1 === $count( $dep ), 'bookings=' . $count( $dep ) );
	check( 'seats counted once', 2 === $seats( $dep ), 'seats_reserved=' . $seats( $dep ) );
	check( 'all successful responses show the same reference', 1 === count( $refs ), fmt( $counts ) );
	check( 'no request created a second booking or failed hard', ( $counts['booked'] ?? 0 ) + ( $counts['storage_failure'] ?? 0 ) === 20 && ( $counts['booked'] ?? 0 ) >= 1, fmt( $counts ) );

	echo "\nB2. same key replayed with a different payload\n";
	$responses = post_parallel( array( array_merge( $body, array( 'seats' => '5' ) ) ) );
	check( 'rejected as duplicate_conflict', 'duplicate_conflict' === ( $responses[0]['args']['wptb_error'] ?? '' ) );
	check( 'original booking untouched', 1 === $count( $dep ) && 2 === $seats( $dep ) );

	// C. Concurrent cancellations -------------------------------------------------------
	echo "\nC. 10 concurrent cancellations of one booking (separate processes)\n";
	$dep   = $mk_dep( '11:00:00', 10 );
	post_parallel( array( form( $dep, array( 'seats' => '2' ) ) ) );
	$victim_ref = post_parallel( array( form( $dep, array( 'seats' => '3' ) ) ) )[0]['args']['wptb_booking'] ?? '';
	$victim     = $plugin->bookings()->find_by_ref( $victim_ref );
	check( 'setup: 5 seats reserved', 5 === $seats( $dep ) && null !== $victim );

	$code  = sprintf( 'echo \TourBooking\Plugin::instance()->bookings()->cancel( %d )->changed ? "changed" : "noop";', $victim ? $victim->id : 0 );
	$procs      = array();
	$pipes_list = array();
	for ( $i = 0; $i < 10; $i++ ) {
		$procs[] = proc_open(
			array( 'wp', '--allow-root', '--path=/var/www/html', 'eval', $code ),
			array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
			$pipes_list[ $i ]
		);
	}
	$outputs = array();
	foreach ( $procs as $i => $proc ) {
		$outputs[] = trim( stream_get_contents( $pipes_list[ $i ][1] ) );
		stream_get_contents( $pipes_list[ $i ][2] );
		proc_close( $proc );
	}
	$changed = count( array_filter( $outputs, static fn( $o ) => str_ends_with( $o, 'changed' ) ) );
	$labels  = array_map( static fn( $o ) => str_ends_with( $o, 'changed' ) ? 'changed' : ( str_ends_with( $o, 'noop' ) ? 'noop' : 'error' ), $outputs );
	check( 'exactly one process changed the booking', 1 === $changed, fmt( array_count_values( $labels ) ) );
	check( 'seats released exactly once', 2 === $seats( $dep ), 'seats_reserved=' . $seats( $dep ) );

	// D. CSRF / method / honeypot -------------------------------------------------------
	echo "\nD. request forgery and method checks\n";
	$dep = $mk_dep( '12:00:00', 10 );
	$r   = post_parallel(
		array(
			'no_nonce'  => array_diff_key( form( $dep ), array( '_wptb_nonce' => 1 ) ),
			'bad_nonce' => form( $dep, array( '_wptb_nonce' => 'deadbeef00' ) ),
			'honeypot'  => form( $dep, array( 'wptb_website' => 'http://spam.example' ) ),
		)
	);
	check( 'missing nonce rejected', 'expired' === ( $r['no_nonce']['args']['wptb_error'] ?? '' ) );
	check( 'forged nonce rejected', 'expired' === ( $r['bad_nonce']['args']['wptb_error'] ?? '' ) );
	check( 'honeypot rejected', 'rejected' === ( $r['honeypot']['args']['wptb_error'] ?? '' ) );
	http_get( '/wp-admin/admin-post.php?' . http_build_query( form( $dep ) ) );
	check( 'GET to the booking endpoint creates nothing', 0 === $count( $dep ) );

	// E. Stored XSS ---------------------------------------------------------------------
	echo "\nE. script injection through the booking form\n";
	$payload = '<script>alert("xss")</script>';
	$r       = post_parallel( array( form( $dep, array( 'name' => 'Eve ' . $payload, 'notes' => $payload . '<img src=x onerror=alert(1)>' ) ) ) )[0];
	$page    = http_get( (string) parse_url( $r['location'], PHP_URL_PATH ) . '?' . parse_url( $r['location'], PHP_URL_QUERY ) );
	$stored  = $plugin->bookings()->find_by_ref( $r['args']['wptb_booking'] ?? '' );
	check( 'booking accepted with markup stripped', null !== $stored && ! str_contains( $stored->customer_name . $stored->notes, '<' ) );
	check( 'confirmation page contains no injected script', '' !== $page && ! str_contains( $page, $payload ) && ! str_contains( $page, 'onerror=alert' ) );

	// F. Oversized / malformed input --------------------------------------------------
	echo "\nF. malformed input\n";
	$r = post_parallel(
		array(
			'huge_name'   => form( $dep, array( 'name' => str_repeat( 'A', 5000 ) ) ),
			'array_seats' => form( $dep, array( 'seats' => array( '1', '2' ) ) ),
			'neg_seats'   => form( $dep, array( 'seats' => '-3' ) ),
			'sql_dep'     => form( $dep, array( 'departure_id' => $dep . ' OR 1=1' ) ),
			'bad_key'     => form( $dep, array( 'idempotency_key' => "x' OR '1'='1" ) ),
		)
	);
	foreach ( $r as $name => $resp ) {
		check( "{$name} rejected as validation error", 'validation' === ( $resp['args']['wptb_error'] ?? '' ), $resp['args']['wptb_fields'] ?? '' );
	}
	check( 'no booking created by malformed input', 1 === $count( $dep ), 'only the XSS-test booking exists' );

	// G. Rate limiting ------------------------------------------------------------------
	echo "\nG. rate limiting (limit 3 per 10 minutes per IP)\n";
	update_option( 'wptb_rate_limit', 3 );
	$outcomes = array();
	for ( $i = 0; $i < 5; $i++ ) {
		$outcomes[] = post_parallel( array( form( $dep ) ) )[0]['args']['wptb_error'] ?? 'booked';
	}
	check( 'requests beyond the limit are refused', array( 'booked', 'booked', 'booked', 'rate_limited', 'rate_limited' ) === $outcomes, implode( ',', $outcomes ) );
	update_option( 'wptb_rate_limit', 0 );

	// H. Global invariant -----------------------------------------------------------------
	echo "\nH. inventory invariant after all attacks\n";
	$drift = ( new \TourBooking\Bookings\Reconciler() )->drift();
	check( 'every seat counter equals its seat-holding bookings', array() === $drift, $drift ? wp_json_encode( $drift ) : 'no drift' );

	$exit = in_array( false, $results, true ) ? 1 : 0;
} catch ( \Throwable $e ) {
	echo "\nERROR: " . $e->getMessage() . "\n";
	$exit = 1;
} finally {
	// ---- cleanup: only what this run created --------------------------------------------
	$dep_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::table( 'departures' ) . ' WHERE tour_id = %d', $tour_id ) );
	if ( $dep_ids ) {
		$in = implode( ',', array_map( 'intval', $dep_ids ) );
		$wpdb->query( 'DELETE FROM ' . Db::table( 'bookings' ) . " WHERE departure_id IN ({$in})" ); // phpcs:ignore
		$wpdb->query( 'DELETE FROM ' . Db::table( 'departures' ) . " WHERE id IN ({$in})" ); // phpcs:ignore
	}
	wp_delete_post( $tour_id, true );
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_wptb\\_rl\\_%' OR option_name LIKE '\\_transient\\_timeout\\_wptb\\_rl\\_%'" ); // phpcs:ignore
	null === $previous_rate_limit ? delete_option( 'wptb_rate_limit' ) : update_option( 'wptb_rate_limit', $previous_rate_limit );
}

$passed = count( array_filter( $results ) );
printf( "\n%s: %d/%d checks passed\n", 0 === $exit ? 'OK' : 'FAILED', $passed, count( $results ) );
exit( $exit );
