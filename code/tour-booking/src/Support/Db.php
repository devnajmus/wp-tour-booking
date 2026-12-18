<?php
/**
 * Thin, exception-throwing wrapper around $wpdb.
 *
 * $wpdb signals failure by returning false and setting last_error; it never throws.
 * Integrity-critical code must not silently continue after a failed statement, so
 * every write goes through here and failures become DatabaseException (with errno).
 *
 * @package TourBooking
 */

namespace TourBooking\Support;

defined( 'ABSPATH' ) || exit;

final class Db {

	public static function wpdb(): \wpdb {
		global $wpdb;
		return $wpdb;
	}

	public static function table( string $name ): string {
		return self::wpdb()->prefix . 'wptb_' . $name;
	}

	/**
	 * Execute an already-prepared write statement.
	 *
	 * @return int Number of affected rows.
	 * @throws DatabaseException On failure.
	 */
	public static function execute( string $sql ): int {
		$wpdb     = self::wpdb();
		$previous = $wpdb->suppress_errors( true );
		$result   = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- callers pass prepared SQL.
		$errno    = self::last_errno();
		$error    = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $previous );

		if ( false === $result ) {
			throw self::exception( $error, $errno );
		}
		return (int) $result;
	}

	/**
	 * Insert a row and return its auto-increment id.
	 *
	 * @param array<string,mixed> $data
	 * @param string[]            $formats
	 * @throws DatabaseException On failure (including duplicate keys).
	 */
	public static function insert( string $table, array $data, array $formats ): int {
		$wpdb     = self::wpdb();
		$previous = $wpdb->suppress_errors( true );
		$result   = $wpdb->insert( $table, $data, $formats );
		$errno    = self::last_errno();
		$error    = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $previous );

		if ( false === $result ) {
			throw self::exception( '' !== $error ? $error : 'Insert failed (value rejected by wpdb)', $errno );
		}
		return (int) $wpdb->insert_id;
	}

	private static function last_errno(): int {
		$dbh = self::wpdb()->dbh;
		return $dbh instanceof \mysqli ? (int) mysqli_errno( $dbh ) : 0;
	}

	private static function exception( string $error, int $errno ): DatabaseException {
		$key = '';
		if ( preg_match( "/Duplicate entry .* for key '(?:[^'.]+\\.)?([^']+)'/", $error, $m ) ) {
			$errno = DatabaseException::DUPLICATE_KEY;
			$key   = $m[1];
		} elseif ( 0 === $errno && false !== stripos( $error, 'Deadlock found' ) ) {
			$errno = DatabaseException::DEADLOCK;
		}
		return new DatabaseException( '' !== $error ? $error : 'Database error', $errno, $key );
	}
}
