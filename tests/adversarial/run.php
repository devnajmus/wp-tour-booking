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

/**
 * Requests in parallel, with cookies and headers.
 * Each spec: [ method, path, body (array = form, string = JSON), cookies (name => value), headers ].
 * Returns per spec: code, location, args (location query), body, cookies (Set-Cookie), headers.
 */
function req_parallel( array $specs ): array {
	global $base, $host;
	$mh      = curl_multi_init();
	$handles = array();
	$heads   = array();
	foreach ( $specs as $i => $spec ) {
		[ $method, $path ] = $spec;
		$body              = $spec[2] ?? array();
		$cookies           = $spec[3] ?? array();
		$headers           = array_merge( array( 'Host: ' . $host ), $spec[4] ?? array() );
		if ( is_string( $body ) ) {
			$headers[] = 'Content-Type: application/json';
		}
		if ( $cookies ) {
			$headers[] = 'Cookie: ' . implode( '; ', array_map( static fn( $k, $v ) => $k . '=' . $v, array_keys( $cookies ), $cookies ) );
		}
		$heads[ $i ] = array();
		$ch          = curl_init( $base . $path );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_HTTPHEADER     => $headers,
				CURLOPT_TIMEOUT        => 90,
				CURLOPT_HEADERFUNCTION => static function ( $ch, $line ) use ( &$heads, $i ) {
					$heads[ $i ][] = trim( $line );
					return strlen( $line );
				},
			)
		);
		if ( 'GET' !== $method ) {
			curl_setopt( $ch, CURLOPT_POSTFIELDS, is_string( $body ) ? $body : http_build_query( $body ) );
		}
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
		$set_cookies = array();
		$headers     = array();
		foreach ( $heads[ $i ] as $line ) {
			if ( preg_match( '/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $line, $m ) ) {
				$set_cookies[ $m[1] ] = $m[2];
			} elseif ( str_contains( $line, ':' ) ) {
				[ $name, $value ]                    = explode( ':', $line, 2 );
				$headers[ strtolower( trim( $name ) ) ] = trim( $value );
			}
		}
		$out[ $i ] = array(
			'code'     => (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ),
			'location' => $location,
			'args'     => $args,
			'body'     => (string) curl_multi_getcontent( $ch ),
			'cookies'  => $set_cookies,
			'headers'  => $headers,
		);
		curl_multi_remove_handle( $mh, $ch );
		curl_close( $ch );
	}
	curl_multi_close( $mh );
	return $out;
}

function req( string $method, string $path, $body = array(), array $cookies = array(), array $headers = array() ): array {
	return req_parallel( array( array( $method, $path, $body, $cookies, $headers ) ) )[0];
}

/** Start WP-CLI `eval` processes without waiting; collect with procs_wait(). */
function procs_start( string $code, int $n ): array {
	$procs = array();
	for ( $i = 0; $i < $n; $i++ ) {
		$pipes   = array();
		$proc    = proc_open( array( 'wp', '--allow-root', '--path=/var/www/html', 'eval', $code ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
		$procs[] = array( $proc, $pipes );
	}
	return $procs;
}

function procs_wait( array $procs ): array {
	$out = array();
	foreach ( $procs as [ $proc, $pipes ] ) {
		$out[] = trim( stream_get_contents( $pipes[1] ) . ' ' . stream_get_contents( $pipes[2] ) );
		proc_close( $proc );
	}
	return $out;
}

/** A logged-in browser session for $user_id: cookies plus a way to mint that session's nonces. */
function session_for( int $user_id, bool $admin = false ): array {
	$expiration = time() + HOUR_IN_SECONDS;
	$token      = WP_Session_Tokens::get_instance( $user_id )->create( $expiration );
	$logged_in  = wp_generate_auth_cookie( $user_id, $expiration, 'logged_in', $token );
	$cookies    = array( LOGGED_IN_COOKIE => rawurlencode( $logged_in ) );
	if ( $admin ) {
		$cookies[ AUTH_COOKIE ] = rawurlencode( wp_generate_auth_cookie( $user_id, $expiration, 'auth', $token ) );
	}
	return array(
		'user'    => $user_id,
		'raw'     => $logged_in,
		'cookies' => $cookies,
	);
}

function nonce_for( array $session, string $action ): string {
	$_COOKIE[ LOGGED_IN_COOKIE ] = $session['raw']; // wp_create_nonce() binds to the session token.
	wp_set_current_user( $session['user'] );
	$nonce = wp_create_nonce( $action );
	unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	wp_set_current_user( 0 );
	return $nonce;
}

function path_of( string $url ): string {
	$query = (string) parse_url( $url, PHP_URL_QUERY );
	return (string) parse_url( $url, PHP_URL_PATH ) . ( '' !== $query ? '?' . $query : '' );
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
// Scenarios A-I exercise the Task 0 request flow (no payment); J switches payments on.
$previous_payments = get_option( 'wptb_payments', null );
update_option( 'wptb_payments', '0' );
$created_orders = array();
$created_users  = array();
$sup_tour_id    = 0;
$sup_sids       = array();
$sim            = null;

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

	// I. Tour search over HTTP ------------------------------------------------------------
	echo "\nI. tour search: hostile parameters and live availability\n";
	$archive = (string) wp_parse_url( get_post_type_archive_link( TourPostType::POST_TYPE ), PHP_URL_PATH );
	$fetch   = static function ( array $params ) use ( $archive ): array {
		global $base, $host;
		$ch = curl_init( $base . $archive . '?' . http_build_query( $params ) );
		curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => array( 'Host: ' . $host ), CURLOPT_TIMEOUT => 30 ) );
		$body = (string) curl_exec( $ch );
		$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		curl_close( $ch );
		return array( $code, $body );
	};
	$payload = '"><svg onload=alert(1)>';
	$hostile = array(
		'xss everywhere'    => array( 'tour_dest' => $payload, 'tour_from' => $payload, 'tour_to' => $payload, 'tour_min' => $payload, 'tour_max' => $payload, 'tour_sort' => $payload ),
		'arrays'            => array( 'tour_dest' => array( 'a', 'b' ), 'tour_from' => array( '2030-01-01' ), 'tour_min' => array( 1 ) ),
		'sql in every field' => array( 'tour_dest' => "x' OR '1'='1", 'tour_from' => "2030-01-01' OR 1=1 -- ", 'tour_max' => '1 OR 1=1', 'tour_sort' => 'price_asc; DROP TABLE x' ),
		'absurd values'     => array( 'tour_from' => '9999-99-99', 'tour_to' => '0000-00-00', 'tour_min' => '-5', 'tour_max' => '1e308', 'paged' => '999999' ),
		'huge input'        => array( 'tour_dest' => str_repeat( 'a', 3000 ), 'tour_min' => str_repeat( '9', 3000 ) ), // Under Apache's 8 KB request line, so PHP sees it.
	);
	foreach ( $hostile as $name => $params ) {
		[ $code, $body ] = $fetch( $params );
		$clean = ! str_contains( $body, '<svg onload' ) && ! preg_match( '/(Fatal error|Warning:|Notice:|Deprecated:|database error)/i', $body );
		check( "{$name}: answered without errors or reflected markup", in_array( $code, array( 200, 404 ), true ) && $clean, "HTTP {$code}" );
	}

	// A search for one day sees the tour, a concurrent sell-out removes it, a cancellation brings it back.
	$search_day = ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+45 days' )->format( 'Y-m-d' );
	$search_dep = $departures->create( $tour_id, $search_day, '11:00:00', 3 );
	$title      = get_the_title( $tour_id );
	$window     = array( 'tour_from' => $search_day, 'tour_to' => $search_day, 'tour_max' => '10' );
	[ , $body ] = $fetch( $window );
	check( 'tour with seats is found for its date', str_contains( $body, esc_html( $title ) ) );
	$responses = post_parallel( array_map( static fn() => form( $search_dep ), range( 1, 10 ) ) );
	check( '10 concurrent bookings fill exactly 3 seats', 3 === $seats( $search_dep ), fmt( outcome_counts( $responses ) ) );
	[ , $body ] = $fetch( $window );
	check( 'sold-out tour disappears from the same search immediately', ! str_contains( $body, esc_html( $title ) ) );
	$booking_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Db::table( 'bookings' ) . " WHERE departure_id = %d AND status IN ('pending','confirmed') ORDER BY id LIMIT 1", $search_dep ) );
	$plugin->bookings()->cancel( $booking_id );
	[ , $body ] = $fetch( $window );
	check( 'a cancellation puts it back in the results', str_contains( $body, esc_html( $title ) ) );
	check( 'search cards link to the searched departure', str_contains( $body, 'wptb_departure=' . $search_dep ) );

	// J. Payments (WooCommerce) -------------------------------------------------------------
	echo "\nJ. payments: holds, checkout, gateway callbacks, refunds and customer access\n";
	update_option( 'wptb_payments', '1' );
	$commerce = $plugin->commerce();
	if ( ! $commerce || ! \TourBooking\Commerce\Integration::payments_enabled() ) {
		throw new RuntimeException( 'WooCommerce integration is not active on this site; section J needs it.' );
	}
	$table      = Db::table( 'bookings' );
	$checkout   = (string) parse_url( wc_get_checkout_url(), PHP_URL_PATH );
	$to_pay     = static fn( array $r ): bool => 303 === $r['code'] && str_starts_with( (string) parse_url( $r['location'], PHP_URL_PATH ), $checkout );
	$booking_of = static fn( int $departure_id ): ?object => $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE departure_id = %d ORDER BY id LIMIT 1", $departure_id ) ); // phpcs:ignore
	$fresh      = static fn( int $id ) => $plugin->bookings()->find( $id );
	// This process caches orders, notes and queries in memory while other processes (HTTP
	// requests, workers) change them: read the stored state. Non-persistent cache, test only.
	$order      = static function ( int $id ): \WC_Order {
		wp_cache_flush();
		return \TourBooking\Commerce\OrderSync::fresh_order( $id );
	};
	$notes      = static function ( int $order_id, string $needle ): int {
		wp_cache_flush();
		return count( array_filter( wc_get_order_notes( array( 'order_id' => $order_id ) ), static fn( $n ) => str_contains( wp_strip_all_tags( $n->content ), $needle ) ) );
	};
	$mailpit    = static function ( string $subject ): int {
		$json = json_decode( (string) @file_get_contents( 'http://mailpit:8025/api/v1/search?query=' . rawurlencode( 'subject:"' . $subject . '"' ) ), true ); // phpcs:ignore
		return (int) ( $json['messages_count'] ?? -1 );
	};
	$mailpit_query = static function ( string $query ): int {
		$json = json_decode( (string) @file_get_contents( 'http://mailpit:8025/api/v1/search?query=' . rawurlencode( $query ) ), true ); // phpcs:ignore
		return (int) ( $json['messages_count'] ?? -1 );
	};
	$signed = static function ( int $order_id, string $event ): array {
		$key = (string) wc_get_order( $order_id )->get_order_key(); // Same HMAC as the dev gateway's webhook.
		return array( 'order_id' => $order_id, 'event' => $event, 'signature' => hash_hmac( 'sha256', $order_id . '|' . $event . '|' . $key, wp_salt( 'auth' ) ) );
	};
	$customer = static function ( string $tag ) use ( &$created_users ): int {
		$id = wp_insert_user( array( 'user_login' => 'adv_' . $tag . '_' . wp_generate_password( 6, false, false ), 'user_email' => 'adv.' . $tag . '.' . wp_generate_password( 6, false, false ) . '@example.com', 'user_pass' => wp_generate_password( 24 ), 'role' => 'customer', 'display_name' => 'Adversarial ' . $tag ) );
		$created_users[] = $id;
		return $id;
	};
	// What checkout does: hold, order with one booking line, then the real linking hook.
	$shop_order = static function ( int $departure_id, int $user_id, int $seats ) use ( $plugin, $commerce, &$created_orders ): array {
		$user    = get_userdata( $user_id );
		$booking = $plugin->bookings()->hold( \TourBooking\Bookings\BookingRequest::for_cart( array( 'idempotency_key' => wp_generate_uuid4(), 'departure_id' => (string) $departure_id, 'seats' => (string) $seats ), $user_id, 'adv' . wp_generate_password( 20, false, false ), $user->display_name, $user->user_email ) )->booking;
		$order   = wc_create_order( array( 'customer_id' => $user_id ) );
		$line    = new WC_Order_Item_Product();
		$line->set_product( wc_get_product( \TourBooking\Commerce\TourProduct::id() ) );
		$line->set_name( 'Adversarial ' . $booking->booking_ref );
		$line->set_quantity( 1 );
		$line->set_subtotal( $booking->total );
		$line->set_total( $booking->total );
		$line->add_meta_data( \TourBooking\Commerce\OrderSync::ITEM_META, $booking->id, true );
		$order->add_item( $line );
		$order->set_payment_method( 'wptb_test' );
		$order->set_billing_email( $user->user_email );
		$order->set_billing_first_name( 'Adversarial' );
		$order->calculate_totals( false );
		$order->save();
		$created_orders[] = $order->get_id();
		$commerce->orders()->link_order( $order );
		return array( $plugin->bookings()->find( $booking->id ), wc_get_order( $order->get_id() ) );
	};

	echo "\nJ1. 30 concurrent holds from 30 browser sessions for 5 seats\n";
	$dep       = $mk_dep( '13:00:00', 5 );
	$responses = req_parallel( array_map( static fn() => array( 'POST', '/wp-admin/admin-post.php', form( $dep ) ), range( 1, 30 ) ) );
	$sent      = count( array_filter( $responses, $to_pay ) );
	$sold_out  = count( array_filter( $responses, static fn( $r ) => 'sold_out' === ( $r['args']['wptb_error'] ?? '' ) ) );
	$held      = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE departure_id = %d AND status = 'held' AND expires_at IS NOT NULL", $dep ) ); // phpcs:ignore
	check( 'exactly 5 seats held by 5 bookings', 5 === $seats( $dep ) && 5 === $count( $dep ), 'seats=' . $seats( $dep ) . ' bookings=' . $count( $dep ) );
	check( 'all 5 are expiring holds (status held)', 5 === $held );
	check( '5 sent to checkout, 25 told sold out', 5 === $sent && 25 === $sold_out, "checkout={$sent} sold_out={$sold_out}" );

	echo "\nJ2. 20 identical submissions in one browser session\n";
	$dep   = $mk_dep( '14:00:00', 50 );
	$warm  = req( 'POST', '/wp-admin/admin-post.php', form( $mk_dep( '14:30:00', 50 ) ) );
	$jar   = array_filter( $warm['cookies'], static fn( $v, $k ) => str_starts_with( $k, 'wp_woocommerce_session_' ) || str_starts_with( $k, 'woocommerce_' ), ARRAY_FILTER_USE_BOTH );
	check( 'setup: the shop issued a session cookie', $to_pay( $warm ) && (bool) array_filter( array_keys( $jar ), static fn( $k ) => str_starts_with( $k, 'wp_woocommerce_session_' ) ) );
	$body      = form( $dep, array( 'seats' => '2' ) );
	$responses = req_parallel( array_fill( 0, 20, array( 'POST', '/wp-admin/admin-post.php', $body, $jar ) ) );
	$sent      = count( array_filter( $responses, $to_pay ) );
	check( 'exactly 1 booking, 2 seats', 1 === $count( $dep ) && 2 === $seats( $dep ), 'bookings=' . $count( $dep ) . ' seats=' . $seats( $dep ) );
	check( 'every submission lands on checkout', 20 === $sent, fmt( array_count_values( array_map( static fn( $r ) => $to_pay( $r ) ? 'checkout' : ( $r['args']['wptb_error'] ?? 'http_' . $r['code'] ), $responses ) ) ) );
	$ref   = (string) ( $booking_of( $dep )->booking_ref ?? '' );
	$cart  = req( 'GET', '/wp-json/wc/store/v1/cart', array(), $jar );
	$items = (array) ( json_decode( $cart['body'], true )['items'] ?? array() );
	$lines = array_values( array_filter( $items, static fn( $i ) => str_contains( (string) wp_json_encode( $i ), $ref ) ) );
	check( 'the cart holds that booking exactly once', '' !== $ref && 1 === count( $lines ), count( $items ) . ' cart line(s)' );

	echo "\nJ3. Store API tampering with that cart\n";
	$nonce   = $cart['headers']['nonce'] ?? '';
	$api     = array( 'Nonce: ' . $nonce );
	$add     = req( 'POST', '/wp-json/wc/store/v1/cart/add-item', (string) wp_json_encode( array( 'id' => \TourBooking\Commerce\TourProduct::id(), 'quantity' => 1 ) ), $jar, $api );
	check( 'adding the booking product directly is refused', $add['code'] >= 400, 'HTTP ' . $add['code'] );
	$key = (string) ( $lines[0]['key'] ?? '' );
	req( 'POST', '/wp-json/wc/store/v1/cart/update-item', (string) wp_json_encode( array( 'key' => $key, 'quantity' => 5 ) ), $jar, $api );
	req( 'GET', '/?add-to-cart=' . \TourBooking\Commerce\TourProduct::id(), array(), $jar );
	$after = (array) ( json_decode( req( 'GET', '/wp-json/wc/store/v1/cart', array(), $jar )['body'], true )['items'] ?? array() );
	$line  = array_values( array_filter( $after, static fn( $i ) => ( $i['key'] ?? '' ) === $key ) )[0] ?? array();
	$minor = (int) round( 20 * ( 10 ** (int) ( $line['totals']['currency_minor_unit'] ?? 2 ) ) ); // 2 seats x 10.00
	check( 'cart still has the same lines (nothing added)', count( $after ) === count( $items ), count( $after ) . ' line(s)' );
	check( 'quantity stays 1 and the price stays the booking total', 1 === (int) ( $line['quantity'] ?? 0 ) && $minor === (int) ( $line['totals']['line_total'] ?? -1 ), 'qty=' . ( $line['quantity'] ?? '?' ) . ' total=' . ( $line['totals']['line_total'] ?? '?' ) );

	echo "\nJ4. 10 parallel signed payment webhooks for one order\n";
	$dep       = $mk_dep( '15:00:00', 10 );
	[ $b, $o ] = $shop_order( $dep, $customer( 'payer' ), 2 );
	$responses = req_parallel( array_fill( 0, 10, array( 'POST', '/?wc-api=wptb_dev_gateway', $signed( $o->get_id(), 'paid' ) ) ) );
	$b         = $fresh( $b->id );
	check( 'all webhooks answered 200', 10 === count( array_filter( $responses, static fn( $r ) => 200 === $r['code'] ) ), implode( ',', array_unique( array_map( static fn( $r ) => $r['code'], $responses ) ) ) );
	check( 'booking confirmed, seats counted once', 'confirmed' === $b->status->value && 2 === $seats( $dep ), $b->status->value . ', seats=' . $seats( $dep ) );
	check( 'exactly one "confirmed (paid)" order note', 1 === $notes( $o->get_id(), 'confirmed (paid)' ), (string) $notes( $o->get_id(), 'confirmed (paid)' ) );
	check( 'order is paid', $order( $o->get_id() )->is_paid() );
	$processing_mails = $notes( $o->get_id(), 'Processing order' );
	check( 'customer e-mailed once by WooCommerce (duplicate callbacks recognised)', 1 === $processing_mails, "\"Processing order\" e-mails={$processing_mails}" );
	$forged = req( 'POST', '/?wc-api=wptb_dev_gateway', array_merge( $signed( $o->get_id(), 'failed' ), array( 'signature' => str_repeat( 'a', 64 ) ) ) );
	check( 'forged webhook refused, order unchanged', 200 !== $forged['code'] && $order( $o->get_id() )->is_paid(), 'HTTP ' . $forged['code'] );

	echo "\nJ5. hold sweeper racing the payment of a lapsed hold\n";
	[ $b, $o ] = $shop_order( $dep, $customer( 'racer' ), 3 );
	$wpdb->update( $table, array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 120 ) ), array( 'id' => $b->id ) );
	$procs     = procs_start( 'echo \TourBooking\Plugin::instance()->bookings()->expire_due( 500 );', 5 );
	$responses = req_parallel( array_fill( 0, 5, array( 'POST', '/?wc-api=wptb_dev_gateway', $signed( $o->get_id(), 'paid' ) ) ) );
	procs_wait( $procs );
	$b = $fresh( $b->id );
	check( 'paid booking ends confirmed (never expired for good)', 'confirmed' === $b->status->value, $b->status->value );
	check( 'seats: 2 + 3 held on the departure', 5 === $seats( $dep ), 'seats=' . $seats( $dep ) );
	check( 'order ends paid, not cancelled by the sweeper', $order( $o->get_id() )->is_paid(), $order( $o->get_id() )->get_status() );

	echo "\nJ6. late payment after the departure sold out\n";
	$dep       = $mk_dep( '16:00:00', 2 );
	$late_user = $customer( 'late' );
	[ $a, $oa ] = $shop_order( $dep, $late_user, 2 );
	$wpdb->update( $table, array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 120 ) ), array( 'id' => $a->id ) );
	$plugin->bookings()->expire_due( 500, $dep );
	$shop_order( $dep, $customer( 'taker' ), 2 ); // Someone else takes the 2 seats.
	$number    = $order( $oa->get_id() )->get_order_number();
	$responses = req_parallel( array_fill( 0, 10, array( 'POST', '/?wc-api=wptb_dev_gateway', $signed( $oa->get_id(), 'paid' ) ) ) );
	$a         = $fresh( $a->id );
	check( 'late booking stays expired, no overbooking', 'expired' === $a->status->value && 2 === $seats( $dep ), $a->status->value . ', seats=' . $seats( $dep ) );
	check( 'flagged for refund once (refund_state due)', 'due' === $a->refund_state, (string) $a->refund_state );
	check( 'order put on hold with one explanatory note', $order( $oa->get_id() )->has_status( 'on-hold' ) && 1 === $notes( $oa->get_id(), 'no longer available' ), $order( $oa->get_id() )->get_status() . ', notes=' . $notes( $oa->get_id(), 'no longer available' ) );
	$alerts = $mailpit( 'Action needed: paid order #' . $number . ' has no seats' );
	check( 'admin alerted exactly once', 1 === $alerts, "mails={$alerts}" );
	// Duplicates that bypass the gateway's own de-duplication: 5 processes call
	// payment_complete() at once (an on-hold order is payable again in WooCommerce).
	procs_wait( procs_start( 'wc_get_order( ' . $oa->get_id() . ' )->payment_complete( "adv-dup" );', 5 ) );
	$to         = 'to:"' . $a->customer_email . '"';
	$notices    = $mailpit_query( $to . ' subject:"We could not confirm your booking ' . $a->booking_ref . '"' );
	$processing = $mailpit_query( $to . ' subject:"order has been received"' );
	check( 'customer told once that a full refund is coming', 1 === $notices, "mails={$notices}" );
	check( 'customer never sent "order has been received" for it', 0 === $processing, "mails={$processing}" );
	check( 'still on hold, still one alert and one note', $order( $oa->get_id() )->has_status( 'on-hold' ) && 1 === $mailpit( 'Action needed: paid order #' . $number . ' has no seats' ) && 1 === $notes( $oa->get_id(), 'no longer available' ), $order( $oa->get_id() )->get_status() );
	$page = req( 'GET', path_of( \TourBooking\Commerce\AccountEndpoint::booking_url( $a->booking_ref ) ), array(), session_for( $late_user )['cookies'] );
	check( 'My Account shows the refund, never "not charged"', 200 === $page['code'] && str_contains( $page['body'], 'We received your payment' ) && str_contains( $page['body'], 'Refund due' ) && ! str_contains( $page['body'], 'not charged' ), 'HTTP ' . $page['code'] );

	echo "\nJ7. 10 parallel self-cancellations of one paid booking (HTTP, logged in)\n";
	$dep       = $mk_dep( '17:00:00', 10 );
	$owner     = $customer( 'owner' );
	[ $c, $oc ] = $shop_order( $dep, $owner, 3 );
	$order( $oc->get_id() )->payment_complete( 'adv-' . $oc->get_id() );
	$session   = session_for( $owner );
	$url       = path_of( \TourBooking\Commerce\AccountEndpoint::booking_url( $c->booking_ref ) );
	$cancel    = array( \TourBooking\Commerce\AccountEndpoint::ACTION_FIELD => 'cancel', '_wpnonce' => nonce_for( $session, \TourBooking\Commerce\AccountEndpoint::nonce_action( 'cancel', $c->id ) ) );
	$responses = req_parallel( array_fill( 0, 10, array( 'POST', $url, $cancel, $session['cookies'] ) ) );
	$c         = $fresh( $c->id );
	$refunds   = $order( $oc->get_id() )->get_refunds();
	check( 'every request answered 303 (POST/redirect/GET)', 10 === count( array_filter( $responses, static fn( $r ) => 303 === $r['code'] ) ) );
	check( 'cancelled once, seats released once', 'cancelled' === $c->status->value && 0 === $seats( $dep ), $c->status->value . ', seats=' . $seats( $dep ) );
	check( 'refunded exactly once', 1 === count( $refunds ) && 'done' === $c->refund_state, count( $refunds ) . ' refund(s), state=' . $c->refund_state );

	echo "\nJ8. access control on My Account > Bookings\n";
	[ $v, $ov ] = $shop_order( $dep, $owner, 1 );
	$order( $ov->get_id() )->payment_complete( 'adv-' . $ov->get_id() );
	$victim_url = path_of( \TourBooking\Commerce\AccountEndpoint::booking_url( $v->booking_ref ) );
	$intruder   = session_for( $customer( 'intruder' ) );
	$foreign    = req( 'GET', $victim_url, array(), $intruder['cookies'] );
	$missing    = req( 'GET', path_of( \TourBooking\Commerce\AccountEndpoint::booking_url( 'TB-ZZZZZZZZZ' ) ), array(), $intruder['cookies'] );
	check( "another customer's booking answers 404", 404 === $foreign['code'] && ! str_contains( $foreign['body'], 'Adversarial owner' ), 'HTTP ' . $foreign['code'] );
	check( 'same answer as a booking that does not exist (no oracle)', $missing['code'] === $foreign['code'] );
	$steal = array( \TourBooking\Commerce\AccountEndpoint::ACTION_FIELD => 'cancel', '_wpnonce' => nonce_for( $intruder, \TourBooking\Commerce\AccountEndpoint::nonce_action( 'cancel', $v->id ) ) );
	req( 'POST', $victim_url, $steal, $intruder['cookies'] );
	check( "intruder's valid-nonce cancel changes nothing", 'confirmed' === $fresh( $v->id )->status->value );
	$anon = req( 'GET', $victim_url );
	check( 'anonymous visitor gets the login form, no booking data', str_contains( $anon['body'], 'woocommerce-form-login' ) && ! str_contains( $anon['body'], 'Free cancellation' ) );
	$owner_session = session_for( $owner );
	req( 'POST', $victim_url, array( \TourBooking\Commerce\AccountEndpoint::ACTION_FIELD => 'cancel', '_wpnonce' => 'deadbeef00' ), $owner_session['cookies'] );
	req( 'POST', $victim_url, array( \TourBooking\Commerce\AccountEndpoint::ACTION_FIELD => 'cancel' ), $owner_session['cookies'] );
	$owner_nonce = nonce_for( $owner_session, \TourBooking\Commerce\AccountEndpoint::nonce_action( 'cancel', $v->id ) );
	req( 'GET', $victim_url . '?' . http_build_query( array( \TourBooking\Commerce\AccountEndpoint::ACTION_FIELD => 'cancel', '_wpnonce' => $owner_nonce ) ), array(), $owner_session['cookies'] );
	check( 'forged, missing-nonce and GET cancels by the owner change nothing', 'confirmed' === $fresh( $v->id )->status->value );
	check( 'owner still sees the booking', 200 === req( 'GET', $victim_url, array(), $owner_session['cookies'] )['code'] );

	echo "\nJ9. script injection through customer data\n";
	$xss = '<script>alert("wptb")</script>"><img src=x onerror=alert(2)>';
	$wpdb->update( $table, array( 'customer_name' => 'Eve ' . $xss, 'notes' => $xss ), array( 'id' => $v->id ) ); // Worst case: bypasses input sanitising.
	$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
	$admin  = session_for( (int) $admins[0], true );
	$list   = req( 'GET', '/wp-admin/edit.php?post_type=' . TourPostType::POST_TYPE . '&page=wptb-bookings&s=' . rawurlencode( $v->booking_ref ), array(), $admin['cookies'] );
	$mine   = req( 'GET', $victim_url, array(), $owner_session['cookies'] );
	check( 'admin bookings list renders it escaped', 200 === $list['code'] && str_contains( $list['body'], $v->booking_ref ) && ! str_contains( $list['body'], '<script>alert("wptb")' ) && ! str_contains( $list['body'], 'onerror=alert(2)>' ), 'HTTP ' . $list['code'] );
	check( 'My Account renders it escaped', 200 === $mine['code'] && ! str_contains( $mine['body'], '<script>alert("wptb")' ) && ! str_contains( $mine['body'], 'onerror=alert(2)>' ) );

	echo "\nJ10. booking/order consistency for everything above\n";
	$ours     = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT b.id FROM {$table} b JOIN " . Db::table( 'departures' ) . ' d ON d.id = b.departure_id WHERE d.tour_id = %d', $tour_id ) ) ); // phpcs:ignore
	$problems = array_filter( $commerce->reconciler()->problems(), static fn( $p ) => in_array( (int) $p['booking_id'], $ours, true ) );
	$expected = array_filter( $problems, static fn( $p ) => (int) $p['booking_id'] === $a->id );
	$other    = array_diff_key( $problems, $expected );
	check( 'only the late-paid booking is reported (refund due)', count( $expected ) >= 1 && ! $other, $other ? wp_json_encode( array_values( $other ) ) : count( $expected ) . ' expected report(s)' );
	update_option( 'wptb_payments', '0' );

	// K. Supplier synchronisation (Task 3) -----------------------------------------------------
	echo "\nK. supplier: shared inventory, failures, payment consistency, reconciliation\n";
	$module = $plugin->supplier();
	if ( ! $module ) {
		throw new RuntimeException( 'No supplier is configured on this site; section K needs it (SUPPLIER=1).' );
	}
	$sup_base   = rtrim( getenv( 'WPTB_SUPPLIER_BASE' ) ?: 'http://supplier:8080', '/' );
	$sim_secret = static fn( string $name ): string => trim( (string) @file_get_contents( '/run/wptb-supplier-sim/' . $name ) ); // phpcs:ignore
	$our_key    = trim( (string) @file_get_contents( '/run/wptb-supplier/agency.key' ) ); // phpcs:ignore
	/** Parallel HTTP to absolute URLs: each [url, method, body string|array, headers]. */
	$multi = static function ( array $specs ) use ( $host ): array {
		$mh = curl_multi_init();
		$hs = array();
		foreach ( $specs as $i => [ $url, $method, $body, $headers ] ) {
			$ch = curl_init( $url );
			curl_setopt_array( $ch, array( CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 90, CURLOPT_POSTFIELDS => is_array( $body ) ? http_build_query( $body ) : $body ) );
			curl_multi_add_handle( $mh, $ch );
			$hs[ $i ] = $ch;
		}
		do {
			$st = curl_multi_exec( $mh, $running );
			if ( $running ) {
				curl_multi_select( $mh, 1.0 );
			}
		} while ( $running && CURLM_OK === $st );
		$out = array();
		foreach ( $hs as $i => $ch ) {
			$location = (string) curl_getinfo( $ch, CURLINFO_REDIRECT_URL );
			parse_str( (string) parse_url( $location, PHP_URL_QUERY ), $args );
			$out[ $i ] = array( 'code' => (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ), 'body' => (string) curl_multi_getcontent( $ch ), 'args' => $args, 'location' => $location );
			curl_multi_remove_handle( $mh, $ch );
			curl_close( $ch );
		}
		curl_multi_close( $mh );
		return $out;
	};
	$sup = static function ( string $method, string $path, ?array $body = null, array $headers = array() ) use ( $multi, $sup_base ): array {
		$r = $multi( array( array( $sup_base . $path, $method, null === $body ? '' : (string) wp_json_encode( (object) $body ), array_merge( array( 'Content-Type: application/json' ), $headers ) ) ) )[0];
		return array( $r['code'], (array) json_decode( $r['body'], true ) );
	};
	$sim       = static fn( string $action, array $body = array() ): array => $sup( 'POST', '/_sim/' . $action, $body, array( 'X-Admin-Token: ' . $sim_secret( 'admin.token' ) ) );
	$agency_rq = static function ( string $agency, array $body, string $path = '/v1/holds' ) use ( $sup_base, $sim_secret, $our_key ): array {
		$key = 'little-compass' === $agency ? $our_key : $sim_secret( $agency . '.key' );
		return array( $sup_base . $path, 'POST', (string) wp_json_encode( (object) $body ), array( 'Content-Type: application/json', 'Authorization: Bearer ' . $key, 'Idempotency-Key: adv-' . wp_generate_password( 16, false, false ) ) );
	};
	$sup_dep   = static function ( string $sid ) use ( $sim ): array {
		[ , $state ] = $sim( 'state' );
		$row         = current( array_filter( $state['departures'] ?? array(), static fn( $d ) => $d['id'] === $sid ) ) ?: array();
		$ours        = 0;
		$total_alloc = 0;
		foreach ( $state['allocations'] ?? array() as $a ) {
			if ( $a['departure_id'] === $sid ) {
				$total_alloc += (int) $a['seats'];
				$ours        += 'little-compass' === $a['code'] ? (int) $a['seats'] : 0;
			}
		}
		return array( 'capacity' => (int) ( $row['capacity'] ?? 0 ), 'used' => (int) ( $row['held'] ?? 0 ) + (int) ( $row['booked'] ?? 0 ), 'ours' => $ours, 'alloc' => $total_alloc );
	};
	$reset_breaker = static fn() => delete_option( \TourBooking\Supplier\CircuitBreaker::OPTION );
	$product       = 'ADV-' . strtoupper( wp_generate_password( 6, false, false ) );
	$sup_tour_id   = wp_insert_post( array( 'post_type' => TourPostType::POST_TYPE, 'post_status' => 'publish', 'post_title' => 'Adversarial supplier tour ' . gmdate( 'His' ), 'meta_input' => array( TourPostType::META_PRICE => '20.00', TourPostType::META_MAX_PER_BOOKING => 10, \TourBooking\Supplier\AvailabilitySync::PRODUCT_META => $product ) ) );
	$sup_sids      = array();
	$mk_linked     = static function ( string $time, int $capacity ) use ( $sim, $product, $date, $module, &$sup_sids ): array {
		[ $code, $body ] = $sim( 'departure', array( 'product_id' => $product, 'start_date' => $date, 'start_time' => $time, 'capacity' => $capacity ) );
		$sid             = (string) ( $body['departure']['id'] ?? '' );
		$sup_sids[]      = $sid;
		$module->sync()->forget_products();
		$module->sync()->pull();
		return array( (int) $module->bookings()->store()->departure_id_for( $sid ), $sid );
	};
	$sup_form = static fn( int $dep, string $email, int $n = 1 ) => form( $dep, array( 'email' => $email, 'seats' => (string) $n ) );
	$worker   = static function () use ( $module, $wpdb, $sup_tour_id ): void {
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT b.id FROM ' . Db::table( 'bookings' ) . ' b JOIN ' . Db::table( 'departures' ) . ' d ON d.id = b.departure_id WHERE d.tour_id = %d', $sup_tour_id ) ); // phpcs:ignore
		foreach ( $ids as $id ) {
			$module->bookings()->store()->mark_due( (int) $id, current_time( 'mysql', true ) );
		}
		$module->worker()->process_due( 30.0 );
	};
	update_option( 'wptb_payments', '0' );
	$reset_breaker();
	$sim( 'faults', array( 'mode' => 'clear' ) );

	echo "K1. 30 of our customers and 5 other-agency API holds race for 8 shared seats\n";
	[ $k1, $k1_sid ] = $mk_linked( '08:00:00', 8 );
	check( 'supplier departure imported and linked (capacity = our share)', $k1 > 0 && 8 === $departures->find( $k1 )->capacity, 'departure #' . $k1 );
	$specs = array();
	foreach ( range( 1, 30 ) as $i ) {
		$specs[] = array( $base . '/wp-admin/admin-post.php', 'POST', $sup_form( $k1, "k1.{$i}@example.com" ), array( 'Host: ' . $host ) );
		if ( $i <= 5 ) { // Rivals can take at most 5 of the 8 seats, so both sides sell.
			$specs[] = $agency_rq( 0 === $i % 2 ? 'globetrotter' : 'wanderlust', array( 'departure_id' => $k1_sid, 'seats' => 1, 'agency_reference' => 'RIV-' . $i . '-' . wp_generate_password( 6, false, false ), 'ttl_seconds' => 3600 ) );
		}
	}
	$responses = $multi( $specs );
	$ours      = array_filter( $responses, static fn( $r ) => 303 === $r['code'] );
	$counts    = outcome_counts( $ours );
	$sd        = $sup_dep( $k1_sid );
	$booked    = $counts['booked'] ?? 0;
	check( 'supplier never oversold across agencies; the seats sold out', 8 === $sd['used'] && $sd['alloc'] <= 8, 'used=' . $sd['used'] . '/8, ours=' . $sd['ours'] );
	check( 'our confirmed requests == our seats at the supplier == local seats', $booked > 0 && $booked === $sd['ours'] && $sd['ours'] === $seats( $k1 ), "booked={$booked}, supplier={$sd['ours']}, local=" . $seats( $k1 ) );
	check( 'everyone else refused cleanly (sold out), nothing left half-booked', 30 === $booked + ( $counts['supplier_sold_out'] ?? 0 ) + ( $counts['sold_out'] ?? 0 ), fmt( $counts ) );
	$limbo = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Db::table( 'bookings' ) . " WHERE departure_id = %d AND status IN ('held','pending','confirmed') AND supplier_state <> 'held'", $k1 ) ); // phpcs:ignore
	check( 'every seat-holding booking has a live supplier hold', 0 === $limbo, "unsecured={$limbo}" );

	echo "\nK2. another agency sells the last seat while pings are off (our mirror is stale)\n";
	[ $k2, $k2_sid ] = $mk_linked( '09:30:00', 2 );
	$sim( 'pings', array( 'enabled' => false ) );
	sleep( 2 ); // Let a ping already on its way (for the new departure) arrive before the rival sale.
	$module->sync()->pull();
	$multi( array( $agency_rq( 'globetrotter', array( 'departure_id' => $k2_sid, 'seats' => 1, 'agency_reference' => 'RIV-K2-' . wp_generate_password( 6, false, false ) ) ) ) );
	check( 'mirror still shows 2 seats (stale, as intended for this test)', 2 === $departures->find( $k2 )->seats_left() );
	$r   = post_parallel( array( $sup_form( $k2, 'k2@example.com', 2 ) ) )[0];
	$k2b = $booking_of( $k2 );
	check( 'customer told "just sold", nothing booked', 'supplier_sold_out' === ( $r['args']['wptb_error'] ?? '' ), $r['args']['wptb_error'] ?? 'booked' );
	check( 'local booking cancelled, no seat leaked', $k2b && 'cancelled' === $k2b->status && 'supplier_sold_out' === $k2b->cancel_reason && 0 === $seats( $k2 ), $k2b ? $k2b->status . '/' . $k2b->cancel_reason : 'none' );
	check( 'mirror corrected from the refusal itself (1 seat left)', 1 === $departures->find( $k2 )->capacity, 'capacity=' . $departures->find( $k2 )->capacity );
	check( 'no e-mail for the refused attempt', 0 === $mailpit_query( 'to:"k2@example.com"' ) );
	$sim( 'pings', array( 'enabled' => true ) );

	echo "\nK3. supplier down: fail fast and closed, browsing keeps working, recovery\n";
	[ $k3, $k3_sid ] = $mk_linked( '10:30:00', 6 );
	$sim( 'faults', array( 'mode' => 'down', 'scope' => 'all' ) );
	$t0        = microtime( true );
	$responses = array();
	foreach ( range( 1, 5 ) as $i ) {
		$responses[] = post_parallel( array( $sup_form( $k3, "k3.{$i}@example.com" ) ) )[0];
	}
	$elapsed = microtime( true ) - $t0;
	check( 'all 5 attempts refused as "temporarily unavailable"', 5 === ( outcome_counts( $responses )['supplier_unavailable'] ?? 0 ), fmt( outcome_counts( $responses ) ) );
	check( 'no local seat held, nothing at the supplier', 0 === $seats( $k3 ) && 0 === $sup_dep( $k3_sid )['ours'] );
	wp_cache_flush(); // The breaker lives in an option other processes changed.
	check( 'circuit opened (later attempts did not wait for the supplier)', get_option( \TourBooking\Supplier\CircuitBreaker::OPTION )['open_until'] > time() && $elapsed < 20, sprintf( '%.1fs for 5 attempts', $elapsed ) );
	$page = req( 'GET', path_of( (string) get_permalink( $sup_tour_id ) ) );
	check( 'tour page still served from the mirror during the outage', 200 === $page['code'] && str_contains( $page['body'], 'wptb-booking' ), 'HTTP ' . $page['code'] );
	$sim( 'faults', array( 'mode' => 'clear' ) );
	$reset_breaker();
	$r = post_parallel( array( $sup_form( $k3, 'k3.ok@example.com' ) ) )[0];
	check( 'after recovery the next booking succeeds', isset( $r['args']['wptb_booking'] ) && 1 === $sup_dep( $k3_sid )['ours'], $r['args']['wptb_error'] ?? 'booked' );

	echo "\nK4. ambiguous failures: response lost after commit, and timeouts\n";
	[ $k4, $k4_sid ] = $mk_linked( '11:30:00', 6 );
	[ , $before ]    = $sim( 'requests' );
	$sim( 'faults', array( 'mode' => 'commit_then_drop', 'scope' => 'holds.create', 'count' => 1 ) );
	$r = post_parallel( array( $sup_form( $k4, 'k4@example.com', 2 ) ) )[0];
	[ , $log ] = $sim( 'requests', array( 'since' => $before['last_id'] ) );
	$creates   = array_filter( $log['requests'], static fn( $q ) => 'little-compass' === $q['agency'] && 'holds.create' === $q['route'] );
	$replayed  = array_sum( array_map( static fn( $q ) => (int) $q['n'], array_filter( $creates, static fn( $q ) => 1 === (int) $q['replayed'] ) ) );
	check( 'lost response retried with the same key -> booked', isset( $r['args']['wptb_booking'] ), $r['args']['wptb_error'] ?? 'booked' );
	check( 'exactly one supplier hold (the retry was a replay)', 2 === $sup_dep( $k4_sid )['ours'] && 2 === $seats( $k4 ) && 1 === $replayed, 'supplier=' . $sup_dep( $k4_sid )['ours'] . ", replayed={$replayed}" );
	$reset_breaker();
	$sim( 'faults', array( 'mode' => 'slow', 'scope' => 'holds.create', 'count' => 2, 'param' => 4500 ) );
	$r   = post_parallel( array( $sup_form( $k4, 'k4.slow@example.com', 3 ) ) )[0];
	$k4s = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'bookings' ) . " WHERE departure_id = %d AND customer_email = 'k4.slow@example.com'", $k4 ) ); // phpcs:ignore
	check( 'timeouts: customer told to retry, local booking cancelled', 'supplier_unavailable' === ( $r['args']['wptb_error'] ?? '' ) && $k4s && 'cancelled' === $k4s->status, $r['args']['wptb_error'] ?? 'booked' );
	sleep( 6 ); // Let the slow supplier requests finish committing (or be refused by the closed reference).
	$sim( 'faults', array( 'mode' => 'clear' ) );
	$reset_breaker();
	$worker();
	$k4s = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'bookings' ) . ' WHERE id = %d', $k4s->id ) ); // phpcs:ignore
	check( 'worker released whatever the timed-out request created', 'released' === $k4s->supplier_state && 2 === $sup_dep( $k4_sid )['ours'] && 2 === $seats( $k4 ), $k4s->supplier_state . ', supplier=' . $sup_dep( $k4_sid )['ours'] );

	echo "\nK5. paid while the supplier cannot confirm, then recovery\n";
	update_option( 'wptb_payments', '1' );
	$commerce = $plugin->commerce();
	[ $k5, $k5_sid ] = $mk_linked( '12:30:00', 4 );
	$k5_user  = $customer( 'k5' );
	[ $b5, $o5 ] = $shop_order( $k5, $k5_user, 2 );
	check( 'checkout extended the supplier hold beyond the payment window', 'held' === $b5->supplier_state && strtotime( $b5->supplier_hold_expires_at . ' UTC' ) >= strtotime( $b5->expires_at . ' UTC' ) + 600, $b5->supplier_hold_expires_at . ' vs ' . $b5->expires_at );
	$sim( 'faults', array( 'mode' => 'down', 'scope' => 'holds.confirm' ) );
	req_parallel( array_fill( 0, 3, array( 'POST', '/?wc-api=wptb_dev_gateway', $signed( $o5->get_id(), 'paid' ) ) ) );
	$b5 = $fresh( $b5->id );
	check( 'payment kept: booking confirmed locally, supplier confirmation pending', 'confirmed' === $b5->status->value && 'held' === $b5->supplier_state && 'none' === $b5->refund_state, $b5->status->value . '/' . $b5->supplier_state );
	check( 'never cancelled or refunded because of the outage', 0 === count( $order( $o5->get_id() )->get_refunds() ) && $order( $o5->get_id() )->is_paid() );
	$page = req( 'GET', path_of( \TourBooking\Commerce\AccountEndpoint::booking_url( $b5->booking_ref ) ), array(), session_for( $k5_user )['cookies'] );
	check( 'customer sees "confirming with the tour operator"', str_contains( $page['body'], 'confirming your seats with the tour operator' ) );
	check( 'no "Booking confirmed" e-mail yet', 0 === $mailpit( 'Booking confirmed: ' . $b5->booking_ref ) );
	$sim( 'faults', array( 'mode' => 'clear' ) );
	$reset_breaker();
	$worker();
	$worker();
	$b5 = $fresh( $b5->id );
	check( 'recovered: confirmed at the supplier', 'confirmed' === $b5->supplier_state && 2 === $sup_dep( $k5_sid )['ours'], $b5->supplier_state );
	check( 'exactly one "Booking confirmed" e-mail', 1 === $mailpit( 'Booking confirmed: ' . $b5->booking_ref ), 'mails=' . $mailpit( 'Booking confirmed: ' . $b5->booking_ref ) );

	echo "\nK6. paid, but our supplier hold lapsed and another agency took the seats\n";
	[ $k6, $k6_sid ] = $mk_linked( '13:30:00', 3 );
	$k6_user   = $customer( 'k6' );
	[ $b6, $o6 ] = $shop_order( $k6, $k6_user, 2 );
	$sim( 'expire', array( 'agency_reference' => $b6->supplier_reference ) );
	$multi( array( $agency_rq( 'wanderlust', array( 'departure_id' => $k6_sid, 'seats' => 3, 'agency_reference' => 'RIV-K6-' . wp_generate_password( 6, false, false ) ) ) ) );
	req_parallel( array_fill( 0, 5, array( 'POST', '/?wc-api=wptb_dev_gateway', $signed( $o6->get_id(), 'paid' ) ) ) );
	$b6      = $fresh( $b6->id );
	$refunds = $order( $o6->get_id() )->get_refunds();
	check( 'booking cancelled as refused by the supplier, seats released', 'cancelled' === $b6->status->value && 'supplier_rejected' === $b6->cancel_reason && 0 === $seats( $k6 ), $b6->status->value . '/' . $b6->cancel_reason );
	check( 'refunded automatically, exactly once', 1 === count( $refunds ) && 'done' === $b6->refund_state, count( $refunds ) . ' refund(s), ' . $b6->refund_state );
	check( 'customer told once (with the refund), admin alerted once', 1 === $mailpit( 'We could not confirm your booking ' . $b6->booking_ref ) && 1 === $mailpit( 'Action needed: supplier refused booking ' . $b6->booking_ref ) );
	check( 'no generic "Booking cancelled" e-mail', 0 === $mailpit( 'Booking cancelled: ' . $b6->booking_ref ) );
	check( 'supplier not oversold, nothing of ours left there', 3 === $sup_dep( $k6_sid )['used'] && 0 === $sup_dep( $k6_sid )['ours'] );

	echo "\nK7. pings: forged, stale and duplicated; reordered snapshots\n";
	$secret = defined( 'WPTB_SUPPLIER_PING_SECRET' ) ? WPTB_SUPPLIER_PING_SECRET : '';
	$ping   = static fn( string $sig ) => array( 'POST', '/?rest_route=/tour-booking/v1/supplier/ping', '', array(), array( 'X-Supplier-Signature: ' . $sig ) );
	$forged = req( ...$ping( \TourBooking\Supplier\PingController::sign( '', 'not-the-secret', time() ) ) );
	$stale  = req( ...$ping( \TourBooking\Supplier\PingController::sign( '', $secret, time() - 1000 ) ) );
	$storm  = req_parallel( array_fill( 0, 10, $ping( \TourBooking\Supplier\PingController::sign( '', $secret, time() ) ) ) );
	check( 'forged and stale signatures refused (401)', 401 === $forged['code'] && 401 === $stale['code'] );
	check( '10 duplicate valid pings all accepted (coalesced pulls)', 10 === count( array_filter( $storm, static fn( $r ) => 204 === $r['code'] ) ), implode( ',', array_column( $storm, 'code' ) ) );
	$snap = current( array_filter( $module->bookings()->api()->departures( array( 'product' => $product ) )->body['departures'] ?? array(), static fn( $d ) => $d['id'] === $k3_sid ) );
	$cap  = $departures->find( $k3 )->capacity;
	$old  = array_merge( $snap, array( 'version' => (int) $snap['version'] - 1, 'available' => 99 ) );
	$module->bookings()->store()->apply_snapshot( $old, current_time( 'mysql', true ) );
	$module->bookings()->store()->apply_snapshot( $snap, current_time( 'mysql', true ) );
	check( 'older snapshot ignored, duplicate harmless', $cap === $departures->find( $k3 )->capacity, "capacity {$cap} -> " . $departures->find( $k3 )->capacity );

	echo "\nK8. 10 parallel self-cancellations of a paid, supplier-confirmed booking\n";
	[ $k8, $k8_sid ] = $mk_linked( '14:30:00', 5 );
	$k8_user     = $customer( 'k8' );
	[ $b8, $o8 ] = $shop_order( $k8, $k8_user, 2 );
	req( 'POST', '/?wc-api=wptb_dev_gateway', $signed( $o8->get_id(), 'paid' ) );
	check( 'confirmed at the supplier right after payment', 'confirmed' === $fresh( $b8->id )->supplier_state, $fresh( $b8->id )->supplier_state );
	[ , $before ] = $sim( 'requests' );
	$session      = session_for( $k8_user );
	$cancel       = array( \TourBooking\Commerce\AccountEndpoint::ACTION_FIELD => 'cancel', '_wpnonce' => nonce_for( $session, \TourBooking\Commerce\AccountEndpoint::nonce_action( 'cancel', $b8->id ) ) );
	req_parallel( array_fill( 0, 10, array( 'POST', path_of( \TourBooking\Commerce\AccountEndpoint::booking_url( $b8->booking_ref ) ), $cancel, $session['cookies'] ) ) );
	$worker();
	$b8 = $fresh( $b8->id );
	[ , $log ] = $sim( 'requests', array( 'since' => $before['last_id'] ) );
	$cancels   = array_sum( array_map( static fn( $q ) => (int) $q['n'], array_filter( $log['requests'], static fn( $q ) => 'holds.cancel' === $q['route'] && 0 === (int) $q['replayed'] && 200 === (int) $q['status'] ) ) );
	check( 'one refund, one supplier cancellation, seats back everywhere', 1 === count( $order( $o8->get_id() )->get_refunds() ) && 1 === $cancels && 'released' === $b8->supplier_state && 0 === $sup_dep( $k8_sid )['ours'] && 0 === $seats( $k8 ), "cancels={$cancels}, state={$b8->supplier_state}" );

	echo "\nK9. reconciliation finds and repairs orphaned and missing supplier reservations\n";
	$orphan_ref = $b8->booking_ref . '-7'; // A stale reference of a cancelled booking.
	$multi( array( $agency_rq( 'little-compass', array( 'departure_id' => $k8_sid, 'seats' => 1, 'agency_reference' => $orphan_ref ) ) ) );
	$live = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'bookings' ) . " WHERE departure_id = %d AND customer_email = 'k3.ok@example.com'", $k3 ) ); // phpcs:ignore
	check( 'setup: the booking made after the K3 recovery holds supplier seats', $live && 'held' === $live->supplier_state, $live ? $live->supplier_state : 'none' );
	$sim( 'expire', array( 'agency_reference' => $live->supplier_reference ) );
	$ours_refs = static fn( array $problems ) => array_values( array_filter( $problems, static fn( $p ) => in_array( $p['ref'], array( $b8->booking_ref, $live->booking_ref ), true ) ) );
	$report    = $ours_refs( $module->reconciler()->check( false )['problems'] );
	$types     = array_column( $report, 'type' );
	check( 'orphan and missing reservation reported', in_array( 'supplier_orphan', $types, true ) && in_array( 'supplier_missing', $types, true ), implode( ',', $types ) );
	$module->reconciler()->check( true );
	$after = $ours_refs( $module->reconciler()->check( false )['problems'] );
	$live2 = $fresh( (int) $live->id );
	check( 'after --fix: orphan released, missing booking held again under a new reference', ! $after && 'held' === $live2->supplier_state && $live2->supplier_reference !== $live->supplier_reference && 0 === $sup_dep( $k8_sid )['ours'], $after ? wp_json_encode( $after ) : (string) $live2->supplier_reference );

	echo "\nK10. invariants across every supplier-linked departure used above\n";
	$worker();
	$bad = array();
	foreach ( $sup_sids as $sid ) {
		$local = $module->bookings()->store()->departure_id_for( $sid );
		$sd    = $sup_dep( $sid );
		if ( $sd['used'] > $sd['capacity'] || $sd['ours'] !== $seats( (int) $local ) ) {
			$bad[] = "{$sid}: used {$sd['used']}/{$sd['capacity']}, ours {$sd['ours']}, local " . $seats( (int) $local );
		}
	}
	check( 'supplier never oversold; our supplier seats == local seats everywhere', ! $bad, $bad ? implode( '; ', $bad ) : count( $sup_sids ) . ' departures' );
	update_option( 'wptb_payments', '0' );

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
	foreach ( array_unique( $created_orders ) as $order_id ) {
		$order = wc_get_order( $order_id );
		if ( $order ) {
			foreach ( $order->get_refunds() as $refund ) {
				$refund->delete( true );
			}
			$order->delete( true );
		}
	}
	if ( $created_users ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $created_users as $user_id ) {
			wp_delete_user( $user_id );
		}
	}
	null === $previous_payments ? delete_option( 'wptb_payments' ) : update_option( 'wptb_payments', $previous_payments );
	$dep_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::table( 'departures' ) . ' WHERE tour_id = %d', $tour_id ) );
	if ( $dep_ids ) {
		$in = implode( ',', array_map( 'intval', $dep_ids ) );
		$wpdb->query( 'DELETE FROM ' . Db::table( 'bookings' ) . " WHERE departure_id IN ({$in})" ); // phpcs:ignore
		$wpdb->query( 'DELETE FROM ' . Db::table( 'departures' ) . " WHERE id IN ({$in})" ); // phpcs:ignore
	}
	wp_delete_post( $tour_id, true );
	if ( $sup_tour_id ) {
		// Section K: close the throw-away supplier departures (releases every hold on them)
		// and remove the local tour, departures and bookings it created.
		foreach ( $sup_sids as $sid ) {
			if ( $sim ) {
				$sim( 'close', array( 'departure_id' => $sid ) );
			}
		}
		if ( $sim ) {
			$sim( 'faults', array( 'mode' => 'clear' ) );
			$sim( 'pings', array( 'enabled' => true ) );
		}
		delete_option( \TourBooking\Supplier\CircuitBreaker::OPTION );
		$dep_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Db::table( 'departures' ) . ' WHERE tour_id = %d', $sup_tour_id ) );
		if ( $dep_ids ) {
			$in = implode( ',', array_map( 'intval', $dep_ids ) );
			$wpdb->query( 'DELETE FROM ' . Db::table( 'bookings' ) . " WHERE departure_id IN ({$in})" ); // phpcs:ignore
			$wpdb->query( 'DELETE FROM ' . Db::table( 'departures' ) . " WHERE id IN ({$in})" ); // phpcs:ignore
		}
		wp_delete_post( $sup_tour_id, true );
	}
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_wptb\\_rl\\_%' OR option_name LIKE '\\_transient\\_timeout\\_wptb\\_rl\\_%'" ); // phpcs:ignore
	null === $previous_rate_limit ? delete_option( 'wptb_rate_limit' ) : update_option( 'wptb_rate_limit', $previous_rate_limit );
}

$passed = count( array_filter( $results ) );
printf( "\n%s: %d/%d checks passed\n", 0 === $exit ? 'OK' : 'FAILED', $passed, count( $results ) );
exit( $exit );
