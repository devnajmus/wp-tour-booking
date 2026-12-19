<?php
/**
 * Mock tour supplier ("Atlas Excursions"): shared helpers.
 *
 * A stand-alone system, deliberately NOT WordPress: its own process, its own SQLite
 * store and its own credentials. Several agencies sell from the same inventory.
 *
 * Inventory invariant (per departure): held + booked <= capacity. Every change runs inside
 * BEGIN IMMEDIATE (SQLite's global write lock), so concurrent requests from any number of
 * agencies are serialised and the guarded UPDATE can never oversell.
 *
 * DEVELOPMENT MOCK ONLY. Not hardened for production use.
 */

declare(strict_types=1);

const SUP_SCHEMA_VERSION = 1;

function sup_env( string $name, string $default = '' ): string {
	$value = getenv( $name );
	return false === $value || '' === $value ? $default : $value;
}

function sup_data_dir(): string {
	return rtrim( sup_env( 'SUPPLIER_DATA', '/data' ), '/' );
}

function sup_db(): PDO {
	$pdo = $GLOBALS['sup_pdo'] ?? null;
	if ( $pdo instanceof PDO ) {
		return $pdo;
	}
	$pdo = new PDO( 'sqlite:' . sup_data_dir() . '/supplier.sqlite' );
	$GLOBALS['sup_pdo'] = $pdo;
	$pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
	$pdo->setAttribute( PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC );
	$pdo->exec( 'PRAGMA busy_timeout = 15000' );
	$pdo->exec( 'PRAGMA journal_mode = WAL' );
	$pdo->exec( 'PRAGMA synchronous = NORMAL' );
	$pdo->exec( 'PRAGMA foreign_keys = ON' );
	return $pdo;
}

/**
 * Run $work inside BEGIN IMMEDIATE (exclusive writer). Retries if the lock cannot be taken.
 *
 * @template T
 * @param callable():T $work
 * @return T
 */
function sup_tx( callable $work ) {
	$db = sup_db();
	for ( $attempt = 1; ; $attempt++ ) {
		try {
			$db->exec( 'BEGIN IMMEDIATE' );
			break;
		} catch ( PDOException $e ) {
			if ( $attempt >= 5 ) {
				throw $e;
			}
			usleep( 50000 * $attempt );
		}
	}
	try {
		$result = $work();
		$db->exec( 'COMMIT' );
		return $result;
	} catch ( Throwable $e ) {
		$db->exec( 'ROLLBACK' );
		throw $e;
	}
}

function sup_schema(): void {
	$db = sup_db();
	$db->exec(
		"CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT NOT NULL);
		CREATE TABLE IF NOT EXISTS agencies (
			id INTEGER PRIMARY KEY,
			code TEXT NOT NULL UNIQUE,
			name TEXT NOT NULL,
			key_hash TEXT NOT NULL UNIQUE,
			ping_url TEXT NOT NULL DEFAULT '',
			ping_secret TEXT NOT NULL DEFAULT '',
			ping_dirty INTEGER NOT NULL DEFAULT 0
		);
		CREATE TABLE IF NOT EXISTS products (id TEXT PRIMARY KEY, name TEXT NOT NULL);
		CREATE TABLE IF NOT EXISTS departures (
			id TEXT PRIMARY KEY,
			product_id TEXT NOT NULL REFERENCES products(id),
			start_date TEXT NOT NULL,
			start_time TEXT NOT NULL,
			capacity INTEGER NOT NULL CHECK (capacity >= 0),
			held INTEGER NOT NULL DEFAULT 0 CHECK (held >= 0),
			booked INTEGER NOT NULL DEFAULT 0 CHECK (booked >= 0),
			status TEXT NOT NULL DEFAULT 'open',
			version INTEGER NOT NULL,
			updated_at INTEGER NOT NULL,
			UNIQUE (product_id, start_date, start_time),
			CHECK (held + booked <= capacity)
		);
		CREATE INDEX IF NOT EXISTS departures_version ON departures (version);
		CREATE TABLE IF NOT EXISTS holds (
			id TEXT PRIMARY KEY,
			agency_id INTEGER NOT NULL REFERENCES agencies(id),
			departure_id TEXT REFERENCES departures(id),
			seats INTEGER NOT NULL,
			agency_reference TEXT NOT NULL,
			status TEXT NOT NULL,
			expires_at INTEGER NOT NULL,
			created_at INTEGER NOT NULL,
			updated_at INTEGER NOT NULL,
			UNIQUE (agency_id, agency_reference)
		);
		CREATE INDEX IF NOT EXISTS holds_expiry ON holds (status, expires_at);
		CREATE INDEX IF NOT EXISTS holds_departure ON holds (departure_id, status);
		CREATE TABLE IF NOT EXISTS idempotency (
			agency_id INTEGER NOT NULL,
			idem_key TEXT NOT NULL,
			request_hash TEXT NOT NULL,
			status INTEGER NOT NULL,
			body TEXT NOT NULL,
			created_at INTEGER NOT NULL,
			PRIMARY KEY (agency_id, idem_key)
		);
		CREATE TABLE IF NOT EXISTS faults (
			id INTEGER PRIMARY KEY,
			scope TEXT NOT NULL,
			mode TEXT NOT NULL,
			remaining INTEGER NOT NULL,
			param INTEGER NOT NULL DEFAULT 0
		);
		CREATE TABLE IF NOT EXISTS requests (
			id INTEGER PRIMARY KEY,
			at INTEGER NOT NULL,
			agency TEXT NOT NULL,
			method TEXT NOT NULL,
			route TEXT NOT NULL,
			status INTEGER NOT NULL,
			replayed INTEGER NOT NULL DEFAULT 0
		);"
	);
}

function sup_meta( string $key, ?string $default = null ): ?string {
	$stmt = sup_db()->prepare( 'SELECT v FROM meta WHERE k = ?' );
	$stmt->execute( array( $key ) );
	$value = $stmt->fetchColumn();
	return false === $value ? $default : (string) $value;
}

function sup_set_meta( string $key, string $value ): void {
	sup_db()->prepare( 'INSERT INTO meta (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v' )->execute( array( $key, $value ) );
}

/** Next value of the supplier-wide version sequence. Call inside sup_tx(). */
function sup_next_version(): int {
	$db = sup_db();
	$db->exec( "UPDATE meta SET v = CAST(v AS INTEGER) + 1 WHERE k = 'seq'" );
	return (int) sup_meta( 'seq', '0' );
}

/** A departure changed: new version, and every agency is due a "something changed" ping. */
function sup_touch_departure( string $departure_id ): int {
	$version = sup_next_version();
	sup_db()->prepare( 'UPDATE departures SET version = ?, updated_at = ? WHERE id = ?' )->execute( array( $version, time(), $departure_id ) );
	sup_db()->exec( 'UPDATE agencies SET ping_dirty = 1' );
	return $version;
}

/**
 * Expire lapsed holds (all departures, or one). Call inside sup_tx().
 *
 * @return int Holds expired.
 */
function sup_expire_lapsed( ?string $departure_id = null ): int {
	$db  = sup_db();
	$sql = "SELECT id, departure_id, seats FROM holds WHERE status = 'held' AND expires_at <= ?";
	$arg = array( time() );
	if ( null !== $departure_id ) {
		$sql  .= ' AND departure_id = ?';
		$arg[] = $departure_id;
	}
	$stmt = $db->prepare( $sql );
	$stmt->execute( $arg );
	$rows = $stmt->fetchAll();
	foreach ( $rows as $row ) {
		$db->prepare( "UPDATE holds SET status = 'expired', updated_at = ? WHERE id = ? AND status = 'held'" )->execute( array( time(), $row['id'] ) );
		$db->prepare( 'UPDATE departures SET held = held - ? WHERE id = ? AND held >= ?' )->execute( array( $row['seats'], $row['departure_id'], $row['seats'] ) );
		sup_touch_departure( $row['departure_id'] );
	}
	return count( $rows );
}

/** @return array<string,mixed>|null */
function sup_departure( string $id ): ?array {
	$stmt = sup_db()->prepare( 'SELECT * FROM departures WHERE id = ?' );
	$stmt->execute( array( $id ) );
	$row = $stmt->fetch();
	return $row ?: null;
}

/**
 * The departure as one agency sees it. available and held_by_you come from the same
 * moment (one read), so a client can compute "seats I could sell" = held_by_you + available.
 *
 * @param array<string,mixed> $dep
 * @return array<string,mixed>
 */
function sup_snapshot( array $dep, int $agency_id ): array {
	$stmt = sup_db()->prepare( "SELECT COALESCE(SUM(seats), 0) FROM holds WHERE departure_id = ? AND agency_id = ? AND status IN ('held', 'confirmed')" );
	$stmt->execute( array( $dep['id'], $agency_id ) );
	$open = 'open' === $dep['status'];
	return array(
		'id'          => $dep['id'],
		'product_id'  => $dep['product_id'],
		'start_date'  => $dep['start_date'],
		'start_time'  => $dep['start_time'],
		'capacity'    => (int) $dep['capacity'],
		'available'   => $open ? max( 0, (int) $dep['capacity'] - (int) $dep['held'] - (int) $dep['booked'] ) : 0,
		'held_by_you' => (int) $stmt->fetchColumn(),
		'status'      => $dep['status'],
		'version'     => (int) $dep['version'],
		'epoch'       => sup_meta( 'epoch', '' ),
	);
}

/** @param array<string,mixed> $hold */
function sup_hold_view( array $hold ): array {
	return array(
		'id'               => $hold['id'],
		'agency_reference' => $hold['agency_reference'],
		'departure_id'     => $hold['departure_id'],
		'seats'            => (int) $hold['seats'],
		'status'           => $hold['status'],
		'expires_at'       => gmdate( 'Y-m-d\TH:i:s\Z', (int) $hold['expires_at'] ),
		'created_at'       => gmdate( 'Y-m-d\TH:i:s\Z', (int) $hold['created_at'] ),
	);
}

function sup_random_id( string $prefix ): string {
	return $prefix . strtoupper( bin2hex( random_bytes( 6 ) ) );
}

function sup_max_hold_seconds(): int {
	return max( 60, (int) sup_env( 'SUPPLIER_MAX_HOLD_SECONDS', (string) ( 72 * 3600 ) ) );
}

/* -------------------------------------------------------------------------------------
 * Initialisation: schema, credentials, seed data. Idempotent.
 * ---------------------------------------------------------------------------------- */

/** Write a credential file once (0640, group www-data) and return its value. */
function sup_secret_file( string $path, int $bytes = 24 ): string {
	if ( is_readable( $path ) ) {
		$value = trim( (string) file_get_contents( $path ) );
		if ( '' !== $value ) {
			return $value;
		}
	}
	$dir = dirname( $path );
	if ( ! is_dir( $dir ) ) {
		mkdir( $dir, 0750, true );
	}
	$value = bin2hex( random_bytes( $bytes ) );
	file_put_contents( $path, $value . "\n" );
	chmod( $path, 0640 );
	@chown( $path, 33 ); // phpcs:ignore
	@chgrp( $path, 33 ); // phpcs:ignore
	return $value;
}

/**
 * Agencies and their credentials. Our agency's key and ping secret go to the shared
 * volume (read by WordPress); rival agency keys and the admin token stay private to the
 * supplier and the test runner.
 */
function sup_init_agencies(): void {
	$shared  = rtrim( sup_env( 'SUPPLIER_SHARED_SECRETS', '/secrets/agency' ), '/' );
	$private = rtrim( sup_env( 'SUPPLIER_PRIVATE_SECRETS', '/secrets/sim' ), '/' );

	$agencies = array(
		array( 'little-compass', 'Little Compass Tours (this site)', $shared . '/agency.key', sup_env( 'AGENCY_PING_URL' ), $shared . '/ping.secret' ),
		array( 'globetrotter', 'Globetrotter Travel (rival agency)', $private . '/globetrotter.key', '', '' ),
		array( 'wanderlust', 'Wanderlust Holidays (rival agency)', $private . '/wanderlust.key', '', '' ),
	);
	foreach ( $agencies as [ $code, $name, $key_file, $ping_url, $ping_file ] ) {
		$key    = sup_secret_file( $key_file );
		$secret = '' !== $ping_file ? sup_secret_file( $ping_file ) : '';
		sup_db()->prepare(
			'INSERT INTO agencies (code, name, key_hash, ping_url, ping_secret) VALUES (?, ?, ?, ?, ?)
			 ON CONFLICT(code) DO UPDATE SET name = excluded.name, key_hash = excluded.key_hash, ping_url = excluded.ping_url, ping_secret = excluded.ping_secret'
		)->execute( array( $code, $name, hash( 'sha256', $key ), $ping_url, $secret ) );
	}
	sup_secret_file( $private . '/admin.token' );
	// The shared directory is read by uid 33 (www-data) in the WordPress containers.
	@chgrp( $shared, 33 ); // phpcs:ignore
	@chmod( $shared, 0750 ); // phpcs:ignore
}

function sup_agency_id( string $code ): int {
	$stmt = sup_db()->prepare( 'SELECT id FROM agencies WHERE code = ?' );
	$stmt->execute( array( $code ) );
	return (int) $stmt->fetchColumn();
}

/**
 * Products, departures and other agencies' sales, from the same fixture file WordPress
 * seeds from (relative day offsets, so both sides agree on dates). Runs only once per
 * database (meta 'seeded'); `reset` wipes the database and seeds again.
 */
function sup_seed( string $fixture ): string {
	if ( null !== sup_meta( 'seeded' ) ) {
		return 'already seeded';
	}
	$data = is_readable( $fixture ) ? json_decode( (string) file_get_contents( $fixture ), true ) : null;
	if ( ! is_array( $data ) || empty( $data['supplier']['products'] ) ) {
		return 'no supplier fixture';
	}
	$tours = array();
	foreach ( $data['tours'] as $tour ) {
		$tours[ $tour['slug'] ] = $tour;
	}
	$today  = new DateTimeImmutable( 'today', new DateTimeZone( sup_env( 'SUPPLIER_TIMEZONE', 'UTC' ) ) );
	$counts = array( 'products' => 0, 'departures' => 0, 'sales' => 0 );

	sup_tx(
		function () use ( $data, $tours, $today, &$counts ) {
			$db  = sup_db();
			$ids = array(); // "slug#index" => departure id
			foreach ( $data['supplier']['products'] as $product ) {
				$tour = $tours[ $product['tour'] ] ?? null;
				if ( ! $tour ) {
					continue;
				}
				$db->prepare( 'INSERT OR IGNORE INTO products (id, name) VALUES (?, ?)' )->execute( array( $product['id'], $tour['title'] ) );
				++$counts['products'];
				foreach ( $tour['departures'] as $index => $departure ) {
					$date = $today->modify( '+' . (int) $departure['offset_days'] . ' days' )->format( 'Y-m-d' );
					$time = substr( (string) $departure['time'], 0, 5 );
					$id   = $product['id'] . '-' . str_replace( '-', '', $date ) . '-' . str_replace( ':', '', $time );
					$db->prepare( 'INSERT OR IGNORE INTO departures (id, product_id, start_date, start_time, capacity, version, updated_at) VALUES (?, ?, ?, ?, ?, 0, ?)' )
						->execute( array( $id, $product['id'], $date, $time . ':00', (int) $departure['capacity'], time() ) );
					sup_touch_departure( $id );
					$ids[ $product['tour'] . '#' . $index ] = $id;
					++$counts['departures'];
				}
			}
			foreach ( (array) ( $data['supplier']['other_agency_sales'] ?? array() ) as $i => $sale ) {
				$departure_id = $ids[ $sale['tour'] . '#' . (int) $sale['departure'] ] ?? null;
				$agency_id    = sup_agency_id( (string) $sale['agency'] );
				if ( ! $departure_id || ! $agency_id ) {
					continue;
				}
				$seats     = (int) $sale['seats'];
				$confirmed = 'held' !== ( $sale['status'] ?? 'confirmed' );
				$column    = $confirmed ? 'booked' : 'held';
				$stmt      = $db->prepare( "UPDATE departures SET {$column} = {$column} + ? WHERE id = ? AND capacity - held - booked >= CAST(? AS INTEGER)" );
				$stmt->execute( array( $seats, $departure_id, $seats ) );
				if ( 1 !== $stmt->rowCount() ) {
					continue;
				}
				$now = time();
				$db->prepare( 'INSERT INTO holds (id, agency_id, departure_id, seats, agency_reference, status, expires_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)' )
					->execute( array( sup_random_id( 'R-' ), $agency_id, $departure_id, $seats, 'SEED-' . $i, $confirmed ? 'confirmed' : 'held', $now + sup_max_hold_seconds(), $now, $now ) );
				sup_touch_departure( $departure_id );
				++$counts['sales'];
			}
			sup_set_meta( 'seeded', gmdate( 'c' ) );
		}
	);
	return sprintf( '%d products, %d departures, %d other-agency sales', $counts['products'], $counts['departures'], $counts['sales'] );
}

function sup_init( string $fixture ): string {
	sup_schema();
	sup_tx(
		function () {
			if ( null === sup_meta( 'epoch' ) ) {
				sup_set_meta( 'epoch', bin2hex( random_bytes( 8 ) ) );
				sup_set_meta( 'seq', '0' );
				sup_set_meta( 'schema', (string) SUP_SCHEMA_VERSION );
				sup_set_meta( 'pings', '1' );
			}
		}
	);
	sup_init_agencies();
	return sup_seed( $fixture );
}
