<?php
/**
 * Fail fast while the supplier is down: after FAILURES transient failures within WINDOW
 * seconds the circuit opens for OPEN_FOR seconds, and every supplier call (customer
 * requests and the background worker alike) is answered locally as "unavailable" instead
 * of making a customer wait for another timeout. When it closes, the next call is the probe.
 *
 * Shared through a (non-autoloaded) option. Updates are best effort - two processes may
 * both record a failure - which only changes WHEN the circuit opens, never correctness:
 * an open circuit is always treated as a transient failure (retry later), never as a
 * refusal, so it can not cancel or refund anything.
 *
 * @package TourBooking
 */

namespace TourBooking\Supplier;

defined( 'ABSPATH' ) || exit;

final class CircuitBreaker {

	public const OPTION   = 'wptb_supplier_breaker';
	public const FAILURES = 3;
	public const WINDOW   = 60;
	public const OPEN_FOR = 30;

	/** @param callable():int $now Unix time. */
	public function __construct( private $now ) {}

	public function is_open(): bool {
		$state = $this->state();
		return $state['open_until'] > ( $this->now )();
	}

	public function record_success(): void {
		$state = $this->state();
		if ( $state['failures'] || $state['open_until'] ) {
			update_option( self::OPTION, array( 'failures' => array(), 'open_until' => 0 ), false );
		}
	}

	public function record_failure(): void {
		$now      = ( $this->now )();
		$state    = $this->state();
		$failures = array_values( array_filter( $state['failures'], static fn( $t ) => $t > $now - self::WINDOW ) );
		$failures[] = $now;
		$open_until = $state['open_until'];
		if ( count( $failures ) >= self::FAILURES ) {
			$open_until = $now + self::OPEN_FOR;
			$failures   = array();
		}
		update_option( self::OPTION, array( 'failures' => $failures, 'open_until' => $open_until ), false );
	}

	public function reset(): void {
		delete_option( self::OPTION );
	}

	/** @return array{failures: int[], open_until: int} */
	private function state(): array {
		wp_cache_delete( self::OPTION, 'options' ); // Another process may have changed it.
		$state = get_option( self::OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		return array(
			'failures'   => array_map( 'intval', (array) ( $state['failures'] ?? array() ) ),
			'open_until' => (int) ( $state['open_until'] ?? 0 ),
		);
	}
}
