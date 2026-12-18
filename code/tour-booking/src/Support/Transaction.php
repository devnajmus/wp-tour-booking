<?php
/**
 * All-or-nothing unit of work on InnoDB tables.
 *
 * run() commits only if the callback returns normally; any Throwable (including a
 * DatabaseException from a failed statement) rolls everything back and is rethrown.
 * If PHP dies mid-transaction the connection closes and InnoDB rolls back on its own.
 *
 * Savepoint mode: the WordPress PHPUnit suite wraps every test in its own transaction.
 * A nested START TRANSACTION would implicitly COMMIT it, so under tests (filter
 * `wptb_transaction_use_savepoints`) and for nested calls we use SAVEPOINTs instead.
 *
 * @package TourBooking
 */

namespace TourBooking\Support;

defined( 'ABSPATH' ) || exit;

final class Transaction {

	private int $depth = 0;

	/**
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 * @throws \Throwable Whatever the callback threw, after rolling back.
	 */
	public function run( callable $callback ) {
		$savepoint = $this->depth > 0 || (bool) apply_filters( 'wptb_transaction_use_savepoints', false );
		$name      = 'wptb_sp_' . $this->depth;

		Db::execute( $savepoint ? "SAVEPOINT {$name}" : 'START TRANSACTION' );
		++$this->depth;

		try {
			$result = $callback();
		} catch ( \Throwable $e ) {
			--$this->depth;
			$this->rollback( $savepoint, $name );
			throw $e;
		}

		--$this->depth;
		try {
			Db::execute( $savepoint ? "RELEASE SAVEPOINT {$name}" : 'COMMIT' );
		} catch ( DatabaseException $e ) {
			$this->rollback( $savepoint, $name );
			throw $e;
		}

		return $result;
	}

	private function rollback( bool $savepoint, string $name ): void {
		try {
			Db::execute( $savepoint ? "ROLLBACK TO SAVEPOINT {$name}" : 'ROLLBACK' );
		} catch ( DatabaseException $e ) {
			// The original error is more useful to the caller; just record this one.
			error_log( '[tour-booking] rollback failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}
	}
}
