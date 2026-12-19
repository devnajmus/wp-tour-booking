<?php
/**
 * Releases seat holds that were not paid in time.
 *
 * Expiry never depends on one mechanism alone:
 *  1. this recurring Action Scheduler job (every minute; needs a working WP-Cron or a
 *     system cron - the Docker setup runs a `cron` sidecar because WP-Cron's loopback
 *     request cannot reach the site from inside the container);
 *  2. `wp tour-booking expire-holds` for operators and scripts;
 *  3. lazy expiry in BookingService: a booking that finds its departure "sold out"
 *     first releases lapsed holds on it, and checkout/order-pay expire lapsed holds.
 *
 * Before releasing a hold whose order was in fact paid, OrderSync::veto_expiry()
 * confirms the booking instead (a missed payment hook heals itself here).
 *
 * @package TourBooking
 */

namespace TourBooking\Commerce;

use TourBooking\Bookings\BookingService;

defined( 'ABSPATH' ) || exit;

final class HoldSweeper {

	public const HOOK     = 'wptb_expire_holds';
	public const GROUP    = 'tour-booking';
	public const INTERVAL = 60;

	public function __construct(
		private BookingService $bookings,
	) {}

	public function register_hooks(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'action_scheduler_init', array( $this, 'schedule' ) );
	}

	/** Make sure the recurring job exists (checked at most every 10 minutes per site). */
	public function schedule(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || get_transient( 'wptb_sweeper_checked' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::HOOK, array(), self::GROUP ) ) {
			as_schedule_recurring_action( time() + self::INTERVAL, self::INTERVAL, self::HOOK, array(), self::GROUP, true );
		}
		set_transient( 'wptb_sweeper_checked', 1, 10 * MINUTE_IN_SECONDS );
	}

	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
		}
		delete_transient( 'wptb_sweeper_checked' );
	}

	/** @return int Holds released. */
	public function run( int $limit = 500 ): int {
		return $this->bookings->expire_due( $limit );
	}
}
