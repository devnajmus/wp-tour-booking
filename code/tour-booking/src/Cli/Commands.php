<?php
/**
 * WP-CLI commands: `wp tour-booking <seed|reconcile|expire-holds|wc-setup>`.
 *
 * @package TourBooking
 */

namespace TourBooking\Cli;

use TourBooking\Plugin;

defined( 'ABSPATH' ) || exit;

final class Commands {

	public function __construct( private Plugin $plugin ) {}

	/**
	 * Load demo tours, departures and bookings from a JSON fixture (idempotent).
	 *
	 * ## OPTIONS
	 *
	 * [--file=<path>]
	 * : Fixture file. Default: fixtures/tours.json next to the plugin's repository.
	 *
	 * [--reset]
	 * : Delete ALL tours, destinations, departures and bookings first.
	 *
	 * [--yes]
	 * : Skip the --reset confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp tour-booking seed --file=/fixtures/tours.json
	 *
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function seed( array $args, array $assoc ): void {
		$file = $assoc['file'] ?? dirname( WPTB_DIR, 3 ) . '/fixtures/tours.json';
		if ( ! is_readable( $file ) ) {
			\WP_CLI::error( "Fixture file not readable: {$file}" );
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_array( $data ) ) {
			\WP_CLI::error( 'Fixture is not valid JSON: ' . json_last_error_msg() );
		}

		$seeder = new Seeder( $this->plugin );
		if ( isset( $assoc['reset'] ) ) {
			\WP_CLI::confirm( 'Delete ALL tours, destinations, departures and bookings?', $assoc );
			$seeder->reset();
			\WP_CLI::log( 'Existing plugin data deleted.' );
		}

		$stats = $seeder->seed( $data, dirname( $file ) );
		\WP_CLI::success(
			sprintf(
				'Seeded: %d destinations, %d tours, %d departures, %d bookings, %d images, %d customers, %d orders (%d existing skipped).',
				$stats['destinations'],
				$stats['tours'],
				$stats['departures'],
				$stats['bookings'],
				$stats['images'],
				$stats['customers'],
				$stats['orders'],
				$stats['skipped']
			)
		);
	}

	/**
	 * Check every departure's seat counter against its seat-holding bookings, and the
	 * search price lookup table against the tours' prices.
	 *
	 * ## OPTIONS
	 *
	 * [--fix]
	 * : Correct drifting counters (overbooked departures are only reported) and rebuild
	 * the price lookup table if it drifted.
	 *
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function reconcile( array $args, array $assoc ): void {
		$this->reconcile_lookup( isset( $assoc['fix'] ) );
		$this->reconcile_orders( isset( $assoc['fix'] ) );

		$reconciler = $this->plugin->reconciler();
		$drift      = $reconciler->drift();

		if ( ! $drift ) {
			\WP_CLI::success( 'All seat counters are consistent.' );
			return;
		}

		\WP_CLI\Utils\format_items( 'table', $drift, array( 'departure_id', 'recorded', 'actual', 'capacity' ) );

		if ( ! isset( $assoc['fix'] ) ) {
			\WP_CLI::warning( sprintf( '%d departure(s) drift. Re-run with --fix to correct them.', count( $drift ) ) );
			return;
		}

		$result = $reconciler->fix();
		if ( $result['overbooked'] ) {
			\WP_CLI::warning( 'Overbooked (not changed, needs review): ' . implode( ', ', $result['overbooked'] ) );
		}
		\WP_CLI::success( sprintf( 'Fixed %d departure(s).', count( $result['fixed'] ) ) );
	}

	/**
	 * Release seat holds that were not paid in time (the same job the scheduler runs every
	 * minute). Paid orders whose booking was never confirmed are confirmed instead.
	 *
	 * @subcommand expire-holds
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function expire_holds( array $args, array $assoc ): void {
		$released = $this->plugin->bookings()->expire_due( 1000 );
		\WP_CLI::success( sprintf( 'Released %d expired seat hold(s).', $released ) );
	}

	/**
	 * Prepare the WooCommerce integration: create the hidden booking product and flush
	 * rewrite rules (My Account > Bookings). Idempotent; used by the Docker setup.
	 *
	 * @subcommand wc-setup
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function wc_setup( array $args, array $assoc ): void {
		if ( ! $this->plugin->commerce() ) {
			\WP_CLI::error( 'WooCommerce is not active.' );
		}
		$product_id = \TourBooking\Commerce\TourProduct::id();
		flush_rewrite_rules( false );
		\WP_CLI::success( sprintf( 'WooCommerce integration ready (booking product #%d).', $product_id ) );
	}

	private function reconcile_orders( bool $fix ): void {
		$commerce = $this->plugin->commerce();
		if ( ! $commerce ) {
			return;
		}
		$reconciler = $commerce->reconciler();
		$problems   = $reconciler->problems();
		if ( ! $problems ) {
			\WP_CLI::success( 'Bookings and WooCommerce orders are consistent.' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $problems, array( 'booking_id', 'booking_ref', 'order_id', 'problem', 'detail' ) );
		if ( ! $fix ) {
			\WP_CLI::warning( sprintf( '%d booking/order problem(s). Re-run with --fix to repair what can be repaired safely.', count( $problems ) ) );
			return;
		}
		$result = $reconciler->fix();
		\WP_CLI::success( sprintf( 'Fixed %d booking/order problem(s); %d need a person (refunds).', $result['fixed'], $result['reported'] ) );
	}

	private function reconcile_lookup( bool $fix ): void {
		$lookup = $this->plugin->lookup();
		$drift  = $lookup->drift();
		if ( ! $drift ) {
			\WP_CLI::success( 'The search price lookup table matches every tour price.' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $drift, array( 'tour_id', 'recorded', 'actual' ) );
		if ( ! $fix ) {
			\WP_CLI::warning( sprintf( '%d tour price(s) drift in the search lookup table. Re-run with --fix to rebuild it.', count( $drift ) ) );
			return;
		}
		$lookup->rebuild();
		\WP_CLI::success( sprintf( 'Rebuilt the search price lookup table (%d tour(s) corrected).', count( $drift ) ) );
	}
}
