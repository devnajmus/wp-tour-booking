<?php
/**
 * Background work of the supplier synchronisation (WP-Cron, run every minute by the
 * `cron` service):
 *   - pull the supplier's change feed (catches anything a lost ping missed);
 *   - converge every booking that is due (releases, cancellations, retries with backoff,
 *     extensions of pending holds, adopted bookings), within a time budget so seat-hold
 *     expiry and other jobs are never starved, and not at all while the circuit is open;
 *   - hourly: reconcile with the supplier (SupplierReconciler, with fixes).
 *
 * WP-Cron rather than Action Scheduler: it also runs when WooCommerce is off.
 *
 * @package TourBooking
 */

namespace TourBooking\Supplier;

use TourBooking\Bookings\BookingService;

defined( 'ABSPATH' ) || exit;

final class SupplierWorker {

	public const HOOK           = 'wptb_supplier_tick';
	public const RECONCILE_HOOK = 'wptb_supplier_reconcile';
	public const SCHEDULE       = 'wptb_every_minute';
	public const BUDGET         = 20.0;

	public function __construct(
		private SupplierBookings $bookings,
		private SupplierReconciler $reconciler,
		private BookingService $service,
	) {}

	public function register_hooks(): void {
		add_filter( 'cron_schedules', array( $this, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( self::RECONCILE_HOOK, array( $this, 'reconcile' ) );
		add_action( 'init', array( $this, 'schedule' ) );
	}

	/** @param array<string,array{interval:int,display:string}> $schedules */
	public function schedules( $schedules ) {
		$schedules                   = is_array( $schedules ) ? $schedules : array();
		$schedules[ self::SCHEDULE ] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => 'Every minute (tour booking supplier sync)',
		);
		return $schedules;
	}

	public function schedule(): void {
		if ( get_transient( 'wptb_supplier_scheduled' ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
		}
		if ( ! wp_next_scheduled( self::RECONCILE_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::RECONCILE_HOOK );
		}
		set_transient( 'wptb_supplier_scheduled', 1, 10 * MINUTE_IN_SECONDS );
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::RECONCILE_HOOK );
		delete_transient( 'wptb_supplier_scheduled' );
	}

	/** @return array{pull: array<string,mixed>, processed: int, outcomes: array<string,int>} */
	public function run(): array {
		$pull = $this->bookings->sync()->pull();
		return array( 'pull' => $pull ) + $this->process_due( self::BUDGET );
	}

	/**
	 * Converge due bookings until the queue is empty or the budget is spent.
	 *
	 * @return array{processed: int, outcomes: array<string,int>}
	 */
	public function process_due( float $budget = self::BUDGET, int $limit = 200 ): array {
		$deadline  = microtime( true ) + $budget;
		$outcomes  = array();
		$processed = 0;
		$seen      = array();
		while ( microtime( true ) < $deadline && $processed < $limit ) {
			if ( $this->bookings->api()->breaker()->is_open() ) {
				$outcomes['circuit_open'] = 1;
				break;
			}
			$ids = array_values( array_diff( $this->bookings->store()->due( $this->service->now_utc(), 25 ), $seen ) );
			if ( ! $ids ) {
				break;
			}
			foreach ( $ids as $id ) {
				if ( microtime( true ) >= $deadline ) {
					break 2;
				}
				$seen[]    = $id;
				$outcome   = $this->bookings->converge( $id );
				$outcomes[ $outcome ] = ( $outcomes[ $outcome ] ?? 0 ) + 1;
				++$processed;
			}
		}
		return array(
			'processed' => $processed,
			'outcomes'  => $outcomes,
		);
	}

	public function reconcile(): void {
		try {
			$report = $this->reconciler->check( true );
			if ( $report['problems'] ) {
				BookingService::log( sprintf( 'supplier reconcile: %d problem(s) found, fixes applied where safe', count( $report['problems'] ) ) );
			}
		} catch ( \Throwable $e ) {
			BookingService::log( 'supplier reconcile failed: ' . $e->getMessage() );
		}
	}
}
