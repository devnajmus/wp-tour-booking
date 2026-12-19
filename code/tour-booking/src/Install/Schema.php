<?php
/**
 * Custom tables, schema versioning and upgrades.
 *
 * Tables are explicitly InnoDB: bookings depend on transactions and row locks.
 * Later tasks add columns by bumping VERSION; dbDelta() applies the difference.
 *
 * 1.1.0 (Task 1): adds wptb_tour_lookup (indexed tour prices for search) and fills it
 * from post meta; rebuild() is idempotent, so re-running an upgrade is harmless.
 *
 * 1.2.0 (Task 2): booking columns for WooCommerce payment and seat holds (order link,
 * hold expiry, payment time, cancel reason, refund state, cart owner). All NULL or
 * defaulted for existing rows, so Task 0 bookings keep their meaning.
 *
 * 1.3.0 (Task 3): supplier synchronisation. Departures get the supplier's id, its last
 * snapshot (capacity, available, held by us, status, version) and sync time; bookings get
 * their supplier reservation state (reference, hold id and expiry, retry schedule, lease,
 * last error, flag). All NULL or defaulted: unlinked tours and existing rows keep their
 * meaning, and nothing changes until a supplier is configured.
 *
 * @package TourBooking
 */

namespace TourBooking\Install;

use TourBooking\Support\Db;
use TourBooking\Tours\TourLookup;

defined( 'ABSPATH' ) || exit;

final class Schema {

	public const VERSION        = '1.3.0';
	public const OPTION         = 'wptb_db_version';
	public const CHECK_CAPACITY = 'wptb_seats_within_capacity';

	public static function maybe_upgrade(): void {
		if ( get_option( self::OPTION ) !== self::VERSION ) {
			self::install();
		}
	}

	public static function install(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( self::table_sql() );
		self::ensure_capacity_check();
		( new TourLookup() )->rebuild();

		update_option( self::OPTION, self::VERSION, true );
	}

	/** @return string[] */
	public static function table_sql(): array {
		$collate    = Db::wpdb()->get_charset_collate();
		$departures = Db::table( 'departures' );
		$bookings   = Db::table( 'bookings' );
		$lookup     = TourLookup::table();

		// dbDelta format rules: one column per line, two spaces after PRIMARY KEY, KEY not INDEX.
		return array(
			"CREATE TABLE {$departures} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  tour_id bigint(20) unsigned NOT NULL,
  start_date date NOT NULL,
  start_time time NOT NULL DEFAULT '09:00:00',
  capacity smallint(5) unsigned NOT NULL,
  seats_reserved smallint(5) unsigned NOT NULL DEFAULT 0,
  status varchar(20) NOT NULL DEFAULT 'scheduled',
  supplier_departure_id varchar(64) DEFAULT NULL,
  supplier_capacity smallint(5) unsigned DEFAULT NULL,
  supplier_available smallint(5) unsigned DEFAULT NULL,
  supplier_held_by_us smallint(5) unsigned DEFAULT NULL,
  supplier_status varchar(20) DEFAULT NULL,
  supplier_version bigint(20) unsigned NOT NULL DEFAULT 0,
  supplier_synced_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY tour_slot (tour_id,start_date,start_time),
  UNIQUE KEY supplier_departure (supplier_departure_id),
  KEY start_date_status (start_date,status)
) ENGINE=InnoDB {$collate};",
			"CREATE TABLE {$bookings} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  booking_ref char(12) NOT NULL,
  idempotency_key char(36) NOT NULL,
  request_hash char(64) NOT NULL,
  departure_id bigint(20) unsigned NOT NULL,
  tour_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  customer_name varchar(190) NOT NULL,
  customer_email varchar(190) NOT NULL,
  customer_phone varchar(40) NOT NULL DEFAULT '',
  seats smallint(5) unsigned NOT NULL,
  unit_price decimal(10,2) NOT NULL,
  total decimal(10,2) NOT NULL,
  currency char(3) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  notes text NULL,
  confirmed_at datetime DEFAULT NULL,
  cancelled_at datetime DEFAULT NULL,
  order_id bigint(20) unsigned DEFAULT NULL,
  order_item_id bigint(20) unsigned DEFAULT NULL,
  expires_at datetime DEFAULT NULL,
  paid_at datetime DEFAULT NULL,
  cancel_reason varchar(20) NOT NULL DEFAULT '',
  refund_state varchar(10) NOT NULL DEFAULT 'none',
  refund_id bigint(20) unsigned DEFAULT NULL,
  owner_token varchar(64) NOT NULL DEFAULT '',
  supplier_state varchar(12) NOT NULL DEFAULT 'none',
  supplier_reference varchar(40) NOT NULL DEFAULT '',
  supplier_generation tinyint(3) unsigned NOT NULL DEFAULT 0,
  supplier_hold_id varchar(40) DEFAULT NULL,
  supplier_hold_expires_at datetime DEFAULT NULL,
  supplier_attempts smallint(5) unsigned NOT NULL DEFAULT 0,
  supplier_next_attempt_at datetime DEFAULT NULL,
  supplier_lease_until datetime DEFAULT NULL,
  supplier_error varchar(190) NOT NULL DEFAULT '',
  supplier_flag varchar(20) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY booking_ref (booking_ref),
  UNIQUE KEY idempotency_key (idempotency_key),
  KEY departure_status (departure_id,status),
  KEY user_id (user_id),
  KEY customer_email (customer_email),
  KEY order_id (order_id),
  KEY status_expires (status,expires_at),
  KEY supplier_due (supplier_next_attempt_at)
) ENGINE=InnoDB {$collate};",
			"CREATE TABLE {$lookup} (
  tour_id bigint(20) unsigned NOT NULL,
  price decimal(10,2) NOT NULL,
  PRIMARY KEY  (tour_id),
  KEY price (price)
) ENGINE=InnoDB {$collate};",
		);
	}

	/**
	 * Database-level backstop: seats_reserved may never exceed capacity.
	 * dbDelta cannot manage CHECK constraints, so it is added separately.
	 * Application code never relies on it (WordPress runs MySQL in non-strict mode,
	 * so every seat change is guarded in its own WHERE clause).
	 */
	private static function ensure_capacity_check(): void {
		$wpdb  = Db::wpdb();
		$table = Db::table( 'departures' );

		$exists = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
				 WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = %s AND CONSTRAINT_NAME = %s',
				$table,
				self::CHECK_CAPACITY
			)
		);
		if ( $exists > 0 ) {
			return;
		}

		try {
			Db::execute( "ALTER TABLE {$table} ADD CONSTRAINT " . self::CHECK_CAPACITY . ' CHECK (seats_reserved <= capacity)' );
		} catch ( \TourBooking\Support\DatabaseException $e ) {
			// Older MySQL versions parse but ignore CHECK; nothing else to do.
			error_log( '[tour-booking] could not add CHECK constraint: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}

	/** Used by uninstall.php only. */
	public static function drop(): void {
		Db::execute( 'DROP TABLE IF EXISTS ' . Db::table( 'bookings' ) );
		Db::execute( 'DROP TABLE IF EXISTS ' . Db::table( 'departures' ) );
		Db::execute( 'DROP TABLE IF EXISTS ' . TourLookup::table() );
		delete_option( TourLookup::REBUILD_FLAG );
		delete_option( self::OPTION );
	}
}
