<?php
/**
 * Mock supplier HTTP API (router for `php -S`). JSON in, JSON out.
 *
 *   GET    /health
 *   GET    /v1/departures[?product=&changed_after=<version>&limit=]
 *   POST   /v1/holds                       {departure_id, seats, agency_reference, ttl_seconds}
 *   GET    /v1/holds[?agency_reference=&status=active]
 *   GET    /v1/holds/{id}
 *   POST   /v1/holds/{id}/extend           {ttl_seconds}
 *   POST   /v1/holds/{id}/confirm
 *   POST   /v1/holds/{id}/cancel           (confirmed -> cancelled, held -> released)
 *   POST   /v1/holds/release               {agency_reference} (release + tombstone, even if unknown)
 *   POST   /_sim/...                       development controls (X-Admin-Token)
 *
 * Authentication: `Authorization: Bearer <agency key>`. Every mutation requires an
 * `Idempotency-Key` header; a replay with the same key and body returns the stored response
 * (header Idempotent-Replayed: true), the same key with a different body is refused (422).
 * Every response that concerns a departure carries its snapshot for the calling agency.
 */

declare(strict_types=1);

require_once __DIR__ . "/lib.php";

if ( ! class_exists( "SupHttpError", false ) ) :
final class SupHttpError extends RuntimeException {
	/** @param array<string,mixed> $extra */
	public function __construct( public int $status, public string $error, string $message = '', public array $extra = array() ) {
		parent::__construct( '' !== $message ? $message : $error );
	}
}
endif;


function sup_request_json(): array {
	$raw = (string) $GLOBALS["sup_request"]["body"];
	if ( strlen( $raw ) > 16384 ) {
		throw new SupHttpError( 413, 'payload_too_large' );
	}
	if ( '' === trim( $raw ) ) {
		return array();
	}
	$data = json_decode( $raw, true );
	if ( ! is_array( $data ) ) {
		throw new SupHttpError( 400, 'invalid_json' );
	}
	return $data;
}

/** @return array<string,mixed> The calling agency. */
function sup_authenticate(): array {
	$header = (string) ( $GLOBALS["sup_request"]["headers"]["authorization"] ?? '' );
	if ( ! preg_match( '/^Bearer\s+([A-Za-z0-9]{16,128})$/', $header, $m ) ) {
		throw new SupHttpError( 401, 'unauthorized' );
	}
	$stmt = sup_db()->prepare( 'SELECT * FROM agencies WHERE key_hash = ?' );
	$stmt->execute( array( hash( 'sha256', $m[1] ) ) );
	$agency = $stmt->fetch();
	if ( ! $agency ) {
		throw new SupHttpError( 401, 'unauthorized' );
	}
	return $agency;
}

function sup_admin_check(): void {
	$file  = rtrim( sup_env( 'SUPPLIER_PRIVATE_SECRETS', '/secrets/sim' ), '/' ) . '/admin.token';
	$token = is_readable( $file ) ? trim( (string) file_get_contents( $file ) ) : '';
	$given = (string) ( $GLOBALS["sup_request"]["headers"]["x-admin-token"] ?? '' );
	if ( '' === $token || ! hash_equals( $token, $given ) ) {
		throw new SupHttpError( 401, 'unauthorized' );
	}
}

/**
 * Fault injection for one route group. Returns the mode to apply after processing
 * ("commit_then_drop"), or null. Modes applied before processing:
 *   down  -> 503 immediately, nothing processed
 *   error -> 500 immediately, nothing processed
 *   slow  -> sleep `param` ms, THEN process normally (a client with a shorter timeout gives
 *            up although the request succeeds: the ambiguous-timeout case)
 */
function sup_apply_fault( string $route ): ?string {
	$fault = sup_tx(
		function () use ( $route ) {
			$db   = sup_db();
			$stmt = $db->prepare( "SELECT * FROM faults WHERE (scope = 'all' OR scope = ? OR ? LIKE scope || '.%') AND remaining != 0 ORDER BY id DESC LIMIT 1" );
			$stmt->execute( array( $route, $route ) );
			$fault = $stmt->fetch();
			if ( $fault && (int) $fault['remaining'] > 0 ) {
				$db->prepare( 'UPDATE faults SET remaining = remaining - 1 WHERE id = ?' )->execute( array( $fault['id'] ) );
			}
			return $fault ?: null;
		}
	);
	if ( ! $fault ) {
		return null;
	}
	switch ( $fault['mode'] ) {
		case 'down':
			throw new SupHttpError( 503, 'unavailable', 'Supplier temporarily unavailable (simulated).' );
		case 'error':
			throw new SupHttpError( 500, 'internal_error', 'Simulated failure.' );
		case 'slow':
			usleep( max( 0, (int) $fault['param'] ) * 1000 );
			return null;
		case 'commit_then_drop':
			return 'commit_then_drop';
	}
	return null;
}

function sup_log_request( string $agency, string $method, string $route, int $status, bool $replayed ): void {
	try {
		sup_db()->prepare( 'INSERT INTO requests (at, agency, method, route, status, replayed) VALUES (?, ?, ?, ?, ?, ?)' )
			->execute( array( time(), $agency, $method, $route, $status, $replayed ? 1 : 0 ) );
	} catch ( Throwable $e ) {
		error_log( 'request log failed: ' . $e->getMessage() );
	}
}

/**
 * Idempotent mutation: the stored response for this agency + key, or run $work and store
 * its definitive (2xx/4xx) response in the same transaction.
 *
 * @param callable():array{0:int,1:array<string,mixed>} $work
 * @return array{0:int,1:array<string,mixed>,2:bool} status, body, replayed
 */
function sup_idempotent( array $agency, string $route, array $input, callable $work ): array {
	$key = (string) ( $GLOBALS["sup_request"]["headers"]["idempotency-key"] ?? '' );
	if ( ! preg_match( '/^[A-Za-z0-9._:\-]{8,128}$/', $key ) ) {
		throw new SupHttpError( 400, 'idempotency_key_required' );
	}
	$hash = hash( 'sha256', $route . '|' . json_encode( $input ) );
	return sup_tx(
		function () use ( $agency, $key, $hash, $work ) {
			$db   = sup_db();
			$stmt = $db->prepare( 'SELECT * FROM idempotency WHERE agency_id = ? AND idem_key = ?' );
			$stmt->execute( array( $agency['id'], $key ) );
			$stored = $stmt->fetch();
			if ( $stored ) {
				if ( ! hash_equals( $stored['request_hash'], $hash ) ) {
					throw new SupHttpError( 422, 'idempotency_conflict', 'This Idempotency-Key was used for a different request.' );
				}
				return array( (int) $stored['status'], json_decode( $stored['body'], true ), true );
			}
			try {
				[ $status, $body ] = $work();
			} catch ( SupHttpError $e ) {
				if ( $e->status >= 500 ) {
					throw $e;
				}
				$status = $e->status;
				$body   = array( 'error' => $e->error, 'message' => $e->getMessage() ) + $e->extra;
			}
			$db->prepare( 'INSERT INTO idempotency (agency_id, idem_key, request_hash, status, body, created_at) VALUES (?, ?, ?, ?, ?, ?)' )
				->execute( array( $agency['id'], $key, $hash, $status, json_encode( $body ), time() ) );
			return array( $status, $body, false );
		}
	);
}

/** @return array<string,mixed> */
function sup_load_hold( array $agency, string $id ): array {
	$stmt = sup_db()->prepare( 'SELECT * FROM holds WHERE id = ? AND agency_id = ?' );
	$stmt->execute( array( $id, $agency['id'] ) );
	$hold = $stmt->fetch();
	if ( ! $hold ) {
		throw new SupHttpError( 404, 'not_found' );
	}
	return $hold;
}

function sup_departure_payload( array $agency, string $departure_id ): array {
	$dep = sup_departure( $departure_id );
	return $dep ? array( 'departure' => sup_snapshot( $dep, (int) $agency['id'] ) ) : array();
}

function sup_ttl_from( array $input ): int {
	$ttl = (int) ( $input['ttl_seconds'] ?? 900 );
	return max( 60, min( sup_max_hold_seconds(), $ttl ) );
}

/* -------------------------------------------------------------------------------------
 * Handlers.
 * ---------------------------------------------------------------------------------- */

function sup_create_hold( array $agency, array $input ): array {
	$departure_id = (string) ( $input['departure_id'] ?? '' );
	$seats        = (int) ( $input['seats'] ?? 0 );
	$reference    = (string) ( $input['agency_reference'] ?? '' );
	if ( '' === $departure_id || $seats < 1 || $seats > 50 || ! preg_match( '/^[A-Za-z0-9._\-]{3,64}$/', $reference ) ) {
		throw new SupHttpError( 422, 'invalid_request' );
	}
	$db = sup_db();
	sup_expire_lapsed( $departure_id );

	$stmt = $db->prepare( 'SELECT * FROM holds WHERE agency_id = ? AND agency_reference = ?' );
	$stmt->execute( array( $agency['id'], $reference ) );
	$existing = $stmt->fetch();
	if ( $existing ) {
		if ( in_array( $existing['status'], array( 'held', 'confirmed' ), true ) && $existing['departure_id'] === $departure_id && (int) $existing['seats'] === $seats ) {
			return array( 200, array( 'hold' => sup_hold_view( $existing ) ) + sup_departure_payload( $agency, $departure_id ) );
		}
		// A released/expired/cancelled reference is a tombstone: never reused.
		throw new SupHttpError( 410, 'reference_closed', 'This agency reference was released and cannot be held again.', sup_departure_payload( $agency, $departure_id ) );
	}

	$dep = sup_departure( $departure_id );
	if ( ! $dep ) {
		throw new SupHttpError( 404, 'departure_not_found' );
	}
	if ( 'open' !== $dep['status'] ) {
		throw new SupHttpError( 422, 'departure_closed', 'This departure is closed.', sup_departure_payload( $agency, $departure_id ) );
	}
	$take = $db->prepare( "UPDATE departures SET held = held + ? WHERE id = ? AND status = 'open' AND capacity - held - booked >= CAST(? AS INTEGER)" );
	$take->execute( array( $seats, $departure_id, $seats ) );
	if ( 1 !== $take->rowCount() ) {
		throw new SupHttpError( 409, 'sold_out', 'Not enough seats left.', sup_departure_payload( $agency, $departure_id ) );
	}
	$now  = time();
	$hold = array(
		'id'               => sup_random_id( 'H-' ),
		'agency_id'        => $agency['id'],
		'departure_id'     => $departure_id,
		'seats'            => $seats,
		'agency_reference' => $reference,
		'status'           => 'held',
		'expires_at'       => $now + sup_ttl_from( $input ),
		'created_at'       => $now,
		'updated_at'       => $now,
	);
	$db->prepare( 'INSERT INTO holds (id, agency_id, departure_id, seats, agency_reference, status, expires_at, created_at, updated_at) VALUES (:id, :agency_id, :departure_id, :seats, :agency_reference, :status, :expires_at, :created_at, :updated_at)' )->execute( $hold );
	sup_touch_departure( $departure_id );
	return array( 201, array( 'hold' => sup_hold_view( $hold ) ) + sup_departure_payload( $agency, $departure_id ) );
}

function sup_extend_hold( array $agency, string $id, array $input ): array {
	$hold = sup_load_hold( $agency, $id );
	sup_expire_lapsed( (string) $hold['departure_id'] );
	$hold = sup_load_hold( $agency, $id );
	if ( 'confirmed' === $hold['status'] ) {
		return array( 200, array( 'hold' => sup_hold_view( $hold ) ) + sup_departure_payload( $agency, (string) $hold['departure_id'] ) );
	}
	if ( 'held' !== $hold['status'] ) {
		throw new SupHttpError( 410, 'hold_expired', 'The hold is no longer active.', sup_departure_payload( $agency, (string) $hold['departure_id'] ) );
	}
	$cap     = (int) $hold['created_at'] + sup_max_hold_seconds();
	// An absolute expiry (unix time) keeps retried requests byte-identical (same idempotency hash).
	$wanted  = isset( $input['expires_at'] ) ? (int) $input['expires_at'] : time() + sup_ttl_from( $input );
	$expires = min( $cap, max( (int) $hold['expires_at'], $wanted ) );
	sup_db()->prepare( 'UPDATE holds SET expires_at = ?, updated_at = ? WHERE id = ?' )->execute( array( $expires, time(), $id ) );
	$hold['expires_at'] = $expires;
	return array( 200, array( 'hold' => sup_hold_view( $hold ), 'capped' => $wanted > $cap ) + sup_departure_payload( $agency, (string) $hold['departure_id'] ) );
}

function sup_confirm_hold( array $agency, string $id ): array {
	$hold = sup_load_hold( $agency, $id );
	sup_expire_lapsed( (string) $hold['departure_id'] );
	$hold = sup_load_hold( $agency, $id );
	$dep  = sup_departure( (string) $hold['departure_id'] );
	if ( 'confirmed' === $hold['status'] ) {
		return array( 200, array( 'hold' => sup_hold_view( $hold ) ) + sup_departure_payload( $agency, (string) $hold['departure_id'] ) );
	}
	if ( 'held' !== $hold['status'] ) {
		throw new SupHttpError( 410, 'hold_expired', 'The hold is no longer active.', sup_departure_payload( $agency, (string) $hold['departure_id'] ) );
	}
	if ( ! $dep || 'open' !== $dep['status'] ) {
		throw new SupHttpError( 422, 'departure_closed', 'This departure is closed.', sup_departure_payload( $agency, (string) $hold['departure_id'] ) );
	}
	$db = sup_db();
	$db->prepare( "UPDATE holds SET status = 'confirmed', updated_at = ? WHERE id = ? AND status = 'held'" )->execute( array( time(), $id ) );
	$db->prepare( 'UPDATE departures SET held = held - ?, booked = booked + ? WHERE id = ?' )->execute( array( $hold['seats'], $hold['seats'], $hold['departure_id'] ) );
	sup_touch_departure( (string) $hold['departure_id'] );
	$hold['status'] = 'confirmed';
	return array( 200, array( 'hold' => sup_hold_view( $hold ) ) + sup_departure_payload( $agency, (string) $hold['departure_id'] ) );
}

/** Give the seats of a hold or confirmed booking back. Idempotent. */
function sup_close_hold( array $hold, string $to ): array {
	$db = sup_db();
	if ( in_array( $hold['status'], array( 'held', 'confirmed' ), true ) ) {
		$column = 'held' === $hold['status'] ? 'held' : 'booked';
		$db->prepare( 'UPDATE holds SET status = ?, updated_at = ? WHERE id = ?' )->execute( array( 'confirmed' === $hold['status'] ? 'cancelled' : $to, time(), $hold['id'] ) );
		$db->prepare( "UPDATE departures SET {$column} = {$column} - ? WHERE id = ? AND {$column} >= ?" )->execute( array( $hold['seats'], $hold['departure_id'], $hold['seats'] ) );
		sup_touch_departure( (string) $hold['departure_id'] );
		$stmt = $db->prepare( 'SELECT * FROM holds WHERE id = ?' );
		$stmt->execute( array( $hold['id'] ) );
		$hold = $stmt->fetch();
	}
	return $hold;
}

function sup_cancel_hold( array $agency, string $id ): array {
	$hold = sup_close_hold( sup_load_hold( $agency, $id ), 'released' );
	return array( 200, array( 'hold' => sup_hold_view( $hold ) ) + sup_departure_payload( $agency, (string) $hold['departure_id'] ) );
}

/** Release by reference. If nothing was ever held under it, store a tombstone. */
function sup_release_reference( array $agency, array $input ): array {
	$reference = (string) ( $input['agency_reference'] ?? '' );
	if ( ! preg_match( '/^[A-Za-z0-9._\-]{3,64}$/', $reference ) ) {
		throw new SupHttpError( 422, 'invalid_request' );
	}
	$db   = sup_db();
	$stmt = $db->prepare( 'SELECT * FROM holds WHERE agency_id = ? AND agency_reference = ?' );
	$stmt->execute( array( $agency['id'], $reference ) );
	$hold = $stmt->fetch();
	if ( ! $hold ) {
		$now = time();
		$db->prepare( "INSERT INTO holds (id, agency_id, departure_id, seats, agency_reference, status, expires_at, created_at, updated_at) VALUES (?, ?, NULL, 0, ?, 'released', ?, ?, ?)" )
			->execute( array( sup_random_id( 'T-' ), $agency['id'], $reference, $now, $now, $now ) );
		return array( 200, array( 'released' => true, 'tombstone' => true ) );
	}
	if ( 'confirmed' === $hold['status'] ) {
		throw new SupHttpError( 409, 'confirmed', 'A confirmed booking must be cancelled, not released.', array( 'hold' => sup_hold_view( $hold ) ) );
	}
	$hold = sup_close_hold( $hold, 'released' );
	return array( 200, array( 'released' => true, 'hold' => sup_hold_view( $hold ) ) + ( $hold['departure_id'] ? sup_departure_payload( $agency, (string) $hold['departure_id'] ) : array() ) );
}

function sup_list_departures( array $agency ): array {
	$db     = sup_db();
	$where  = array( '1=1' );
	$params = array();
	if ( isset( $GLOBALS["sup_request"]["query"]['product'] ) && is_string( $GLOBALS["sup_request"]["query"]['product'] ) && '' !== $GLOBALS["sup_request"]["query"]['product'] ) {
		$where[]  = 'product_id = ?';
		$params[] = $GLOBALS["sup_request"]["query"]['product'];
	}
	$after = isset( $GLOBALS["sup_request"]["query"]['changed_after'] ) && is_string( $GLOBALS["sup_request"]["query"]['changed_after'] ) ? max( 0, (int) $GLOBALS["sup_request"]["query"]['changed_after'] ) : null;
	if ( null !== $after ) {
		$where[]  = 'version > ?';
		$params[] = $after;
	}
	$limit = isset( $GLOBALS["sup_request"]["query"]['limit'] ) ? max( 1, min( 500, (int) $GLOBALS["sup_request"]["query"]['limit'] ) ) : 500;
	$stmt  = $db->prepare( 'SELECT * FROM departures WHERE ' . implode( ' AND ', $where ) . ' ORDER BY version, id LIMIT ' . ( $limit + 1 ) );
	$stmt->execute( $params );
	$rows = $stmt->fetchAll();
	$more = count( $rows ) > $limit;
	$rows = array_slice( $rows, 0, $limit );
	$out  = array_map( static fn( $d ) => sup_snapshot( $d, (int) $agency['id'] ), $rows );
	return array(
		200,
		array(
			'epoch'       => sup_meta( 'epoch', '' ),
			'departures'  => $out,
			'next_cursor' => $out ? end( $out )['version'] : ( $after ?? 0 ),
			'has_more'    => $more,
		),
	);
}

function sup_list_holds( array $agency ): array {
	$where  = array( 'agency_id = ?' );
	$params = array( $agency['id'] );
	if ( isset( $GLOBALS["sup_request"]["query"]['agency_reference'] ) && is_string( $GLOBALS["sup_request"]["query"]['agency_reference'] ) ) {
		$where[]  = 'agency_reference = ?';
		$params[] = $GLOBALS["sup_request"]["query"]['agency_reference'];
	}
	if ( isset( $GLOBALS["sup_request"]["query"]['reference_prefix'] ) && is_string( $GLOBALS["sup_request"]["query"]['reference_prefix'] ) && '' !== $GLOBALS["sup_request"]["query"]['reference_prefix'] ) {
		$where[]  = 'agency_reference LIKE ?';
		$params[] = str_replace( array( '%', '_' ), array( '\%', '\_' ), $GLOBALS["sup_request"]["query"]['reference_prefix'] ) . '%';
	}
	if ( isset( $GLOBALS["sup_request"]["query"]['status'] ) && 'active' === $GLOBALS["sup_request"]["query"]['status'] ) {
		$where[] = "status IN ('held', 'confirmed')";
	}
	$sql = 'SELECT * FROM holds WHERE ' . implode( ' AND ', $where ) . ' ORDER BY created_at, id LIMIT 2000';
	$sql = str_replace( 'LIKE ?', "LIKE ? ESCAPE '\\'", $sql );
	$stmt = sup_db()->prepare( $sql );
	$stmt->execute( $params );
	return array( 200, array( 'holds' => array_map( 'sup_hold_view', $stmt->fetchAll() ) ) );
}

/* -------------------------------------------------------------------------------------
 * Development controls (/_sim/*): not part of the supplier's agency API.
 * ---------------------------------------------------------------------------------- */

function sup_sim( string $action, array $input ): array {
	sup_admin_check();
	$db = sup_db();
	switch ( $action ) {
		case 'faults':
			return sup_tx(
				function () use ( $db, $input ) {
					$mode = (string) ( $input['mode'] ?? 'clear' );
					if ( 'clear' === $mode ) {
						$db->exec( 'DELETE FROM faults' );
						return array( 200, array( 'faults' => 'cleared' ) );
					}
					if ( ! in_array( $mode, array( 'down', 'error', 'slow', 'commit_then_drop' ), true ) ) {
						throw new SupHttpError( 422, 'invalid_mode' );
					}
					$scope = (string) ( $input['scope'] ?? 'all' );
					$db->prepare( 'INSERT INTO faults (scope, mode, remaining, param) VALUES (?, ?, ?, ?)' )
						->execute( array( $scope, $mode, (int) ( $input['count'] ?? -1 ), (int) ( $input['param'] ?? 6000 ) ) );
					return array( 200, array( 'fault' => compact( 'mode', 'scope' ) ) );
				}
			);
		case 'pings':
			sup_set_meta( 'pings', empty( $input['enabled'] ) ? '0' : '1' );
			return array( 200, array( 'pings' => sup_meta( 'pings' ) ) );
		case 'expire':
			// Force a hold (by id or agency reference) past its expiry, then let expiry run.
			return sup_tx(
				function () use ( $db, $input ) {
					$stmt = $db->prepare( "UPDATE holds SET expires_at = ? WHERE status = 'held' AND (id = ? OR agency_reference = ?)" );
					$stmt->execute( array( time() - 1, (string) ( $input['id'] ?? '' ), (string) ( $input['agency_reference'] ?? '' ) ) );
					$changed = $stmt->rowCount();
					sup_expire_lapsed();
					return array( 200, array( 'expired' => $changed ) );
				}
			);
		case 'capacity':
			return sup_tx(
				function () use ( $db, $input ) {
					$stmt = $db->prepare( 'UPDATE departures SET capacity = ? WHERE id = ? AND held + booked <= CAST(? AS INTEGER)' );
					$stmt->execute( array( (int) $input['capacity'], (string) $input['departure_id'], (int) $input['capacity'] ) );
					if ( 1 !== $stmt->rowCount() ) {
						throw new SupHttpError( 409, 'below_allocated' );
					}
					sup_touch_departure( (string) $input['departure_id'] );
					return array( 200, array( 'ok' => true ) );
				}
			);
		case 'close':
			return sup_tx(
				function () use ( $db, $input ) {
					$id = (string) ( $input['departure_id'] ?? '' );
					$db->prepare( "UPDATE departures SET status = 'closed' WHERE id = ?" )->execute( array( $id ) );
					$stmt = $db->prepare( "SELECT * FROM holds WHERE departure_id = ? AND status IN ('held','confirmed')" );
					$stmt->execute( array( $id ) );
					foreach ( $stmt->fetchAll() as $hold ) {
						sup_close_hold( $hold, 'cancelled' );
					}
					sup_touch_departure( $id );
					return array( 200, array( 'closed' => $id ) );
				}
			);
		case 'departure':
			// Test fixture: a product + departure of its own, so tests never touch demo inventory.
			return sup_tx(
				function () use ( $db, $input ) {
					$product = (string) ( $input['product_id'] ?? '' );
					$date    = (string) ( $input['start_date'] ?? '' );
					$time    = (string) ( $input['start_time'] ?? '' );
					if ( ! preg_match( '/^[A-Z0-9\-]{3,40}$/', $product ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! preg_match( '/^\d{2}:\d{2}:\d{2}$/', $time ) ) {
						throw new SupHttpError( 422, 'invalid_request' );
					}
					$db->prepare( 'INSERT OR IGNORE INTO products (id, name) VALUES (?, ?)' )->execute( array( $product, (string) ( $input['name'] ?? $product ) ) );
					$id = $product . '-' . str_replace( '-', '', $date ) . '-' . substr( str_replace( ':', '', $time ), 0, 4 );
					$db->prepare( "INSERT INTO departures (id, product_id, start_date, start_time, capacity, held, booked, status, version, updated_at) VALUES (?, ?, ?, ?, ?, 0, 0, 'open', 0, ?)" )
						->execute( array( $id, $product, $date, $time, max( 0, (int) ( $input['capacity'] ?? 0 ) ), time() ) );
					sup_touch_departure( $id );
					return array( 201, array( 'departure' => sup_departure( $id ) ) );
				}
			);
		case 'requests':
			$since = (int) ( $input['since'] ?? 0 );
			$stmt  = $db->prepare( 'SELECT agency, method, route, status, replayed, COUNT(*) AS n FROM requests WHERE id > ? GROUP BY agency, method, route, status, replayed' );
			$stmt->execute( array( $since ) );
			$max = (int) $db->query( 'SELECT COALESCE(MAX(id), 0) FROM requests' )->fetchColumn();
			return array( 200, array( 'requests' => $stmt->fetchAll(), 'last_id' => $max ) );
		case 'state':
			// Read-only view for tests and the demo: departures with per-agency allocation.
			$deps   = $db->query( 'SELECT * FROM departures ORDER BY start_date, start_time, id' )->fetchAll();
			$alloc  = $db->query( "SELECT h.departure_id, a.code, h.status, SUM(h.seats) AS seats, COUNT(*) AS n FROM holds h JOIN agencies a ON a.id = h.agency_id WHERE h.status IN ('held','confirmed') GROUP BY h.departure_id, a.code, h.status" )->fetchAll();
			$holds  = isset( $input['reference_prefix'] ) ? ( function () use ( $db, $input ) {
				$stmt = $db->prepare( "SELECT h.*, a.code AS agency FROM holds h JOIN agencies a ON a.id = h.agency_id WHERE h.agency_reference LIKE ? ESCAPE '\\' ORDER BY h.created_at" );
				$stmt->execute( array( str_replace( array( '%', '_' ), array( '\%', '\_' ), (string) $input['reference_prefix'] ) . '%' ) );
				return $stmt->fetchAll();
			} )() : array();
			return array( 200, array( 'epoch' => sup_meta( 'epoch' ), 'departures' => $deps, 'allocations' => $alloc, 'holds' => $holds ) );
		case 'reset':
			$db->exec( 'DELETE FROM idempotency; DELETE FROM holds; DELETE FROM departures; DELETE FROM products; DELETE FROM faults; DELETE FROM requests; DELETE FROM meta' );
			$result = sup_init( sup_env( 'SUPPLIER_FIXTURE', '/fixtures/tours.json' ) );
			return array( 200, array( 'reset' => $result, 'epoch' => sup_meta( 'epoch' ) ) );
	}
	throw new SupHttpError( 404, 'not_found' );
}


/* -------------------------------------------------------------------------------------
 * Dispatch: one request in, one response out. Used by index.php (HTTP) and, in-process,
 * by the plugin's PHPUnit suite, so tests exercise this exact code.
 * ---------------------------------------------------------------------------------- */

/**
 * @param array<string,string> $headers Lower-case header names.
 * @return array{0:int,1:array<string,mixed>,2:array<string,string>} status, body, headers
 */
function sup_dispatch( string $method, string $uri, array $headers, string $raw_body ): array {
	$path  = rtrim( (string) parse_url( $uri, PHP_URL_PATH ), '/' ) ?: '/';
	$query = array();
	parse_str( (string) parse_url( $uri, PHP_URL_QUERY ), $query );
	$GLOBALS['sup_request'] = array(
		'headers' => array_change_key_case( $headers, CASE_LOWER ),
		'query'   => $query,
		'body'    => $raw_body,
	);
	$agency = null;
	$route  = 'unknown';
	$after  = null;
	$replay = false;

	try {
		if ( '/health' === $path ) {
			sup_db()->query( 'SELECT 1' );
			return array( 200, array( 'ok' => true, 'epoch' => sup_meta( 'epoch' ), 'seeded' => null !== sup_meta( 'seeded' ) ), array() );
		}
		if ( str_starts_with( $path, '/_sim/' ) ) {
			[ $status, $body ] = sup_sim( substr( $path, 6 ), 'POST' === $method ? sup_request_json() : $query );
			return array( $status, $body, array() );
		}

		$agency = sup_authenticate();
		$input  = in_array( $method, array( 'POST', 'DELETE' ), true ) ? sup_request_json() : array();

		if ( 'GET' === $method && '/v1/departures' === $path ) {
			$route = 'departures.list';
			$after = sup_apply_fault( $route );
			sup_tx( fn() => sup_expire_lapsed() );
			[ $status, $body ] = sup_list_departures( $agency );
		} elseif ( 'GET' === $method && '/v1/holds' === $path ) {
			$route = 'holds.list';
			$after = sup_apply_fault( $route );
			sup_tx( fn() => sup_expire_lapsed() );
			[ $status, $body ] = sup_list_holds( $agency );
		} elseif ( 'GET' === $method && preg_match( '#^/v1/holds/([A-Z0-9\-]+)$#', $path, $m ) ) {
			$route = 'holds.get';
			$after = sup_apply_fault( $route );
			$hold  = sup_load_hold( $agency, $m[1] );
			if ( $hold['departure_id'] ) {
				sup_tx( fn() => sup_expire_lapsed( (string) $hold['departure_id'] ) );
			}
			$hold              = sup_load_hold( $agency, $m[1] );
			[ $status, $body ] = array( 200, array( 'hold' => sup_hold_view( $hold ) ) + ( $hold['departure_id'] ? sup_departure_payload( $agency, (string) $hold['departure_id'] ) : array() ) );
		} elseif ( 'POST' === $method && '/v1/holds' === $path ) {
			$route                      = 'holds.create';
			$after                      = sup_apply_fault( $route );
			[ $status, $body, $replay ] = sup_idempotent( $agency, $route, $input, fn() => sup_create_hold( $agency, $input ) );
		} elseif ( 'POST' === $method && '/v1/holds/release' === $path ) {
			$route                      = 'holds.release';
			$after                      = sup_apply_fault( $route );
			[ $status, $body, $replay ] = sup_idempotent( $agency, $route, $input, fn() => sup_release_reference( $agency, $input ) );
		} elseif ( 'POST' === $method && preg_match( '#^/v1/holds/([A-Z0-9\-]+)/(extend|confirm|cancel)$#', $path, $m ) ) {
			$route                      = 'holds.' . $m[2];
			$after                      = sup_apply_fault( $route );
			$id                         = $m[1];
			$action                     = $m[2];
			[ $status, $body, $replay ] = sup_idempotent(
				$agency,
				$route . ':' . $id,
				$input,
				fn() => match ( $action ) {
					'extend'  => sup_extend_hold( $agency, $id, $input ),
					'confirm' => sup_confirm_hold( $agency, $id ),
					'cancel'  => sup_cancel_hold( $agency, $id ),
				}
			);
		} else {
			throw new SupHttpError( 404, 'not_found' );
		}

		if ( 'commit_then_drop' === $after ) {
			// The work above is committed, but the client never learns it: a gateway error.
			sup_log_request( (string) $agency['code'], $method, $route, 502, $replay );
			return array( 502, array( 'error' => 'bad_gateway', 'message' => 'Simulated: response lost after commit.' ), array() );
		}
		sup_log_request( (string) $agency['code'], $method, $route, $status, $replay );
		return array( $status, $body, $replay ? array( 'Idempotent-Replayed' => 'true' ) : array() );
	} catch ( SupHttpError $e ) {
		if ( $agency ) {
			sup_log_request( (string) $agency['code'], $method, $route, $e->status, false );
		}
		return array( $e->status, array( 'error' => $e->error, 'message' => $e->getMessage() ) + $e->extra, array() );
	} catch ( Throwable $e ) {
		error_log( '[supplier] ' . $e->getMessage() );
		return array( 500, array( 'error' => 'internal_error' ), array() );
	}
}
