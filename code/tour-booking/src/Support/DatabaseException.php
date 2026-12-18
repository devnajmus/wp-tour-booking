<?php
/**
 * A $wpdb operation failed. Carries the MySQL error number so callers can react to
 * duplicate keys (1062), deadlocks (1213) or lock wait timeouts (1205).
 *
 * @package TourBooking
 */

namespace TourBooking\Support;

defined( 'ABSPATH' ) || exit;

class DatabaseException extends \RuntimeException {

	public const DUPLICATE_KEY     = 1062;
	public const DEADLOCK          = 1213;
	public const LOCK_WAIT_TIMEOUT = 1205;

	public function __construct( string $message, private int $errno = 0, private string $key_name = '' ) {
		parent::__construct( $message, $errno );
	}

	public function errno(): int {
		return $this->errno;
	}

	/** Name of the violated unique key for duplicate-key errors, '' otherwise. */
	public function key_name(): string {
		return $this->key_name;
	}

	public function is_duplicate_key( string $key = '' ): bool {
		return self::DUPLICATE_KEY === $this->errno && ( '' === $key || $key === $this->key_name );
	}

	public function is_retryable(): bool {
		return in_array( $this->errno, array( self::DEADLOCK, self::LOCK_WAIT_TIMEOUT ), true );
	}
}
