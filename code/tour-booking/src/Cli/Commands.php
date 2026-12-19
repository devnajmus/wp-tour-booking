<?php
/**
 * WP-CLI commands: `wp tour-booking <seed|reconcile|expire-holds|wc-setup|supplier-*>`.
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
	/* ---------------------------------------------------------------------------------
	 * Task 3: supplier synchronisation.
	 * ------------------------------------------------------------------------------ */

	private function supplier(): \TourBooking\Supplier\Module {
		$module = $this->plugin->supplier();
		if ( ! $module ) {
			\WP_CLI::error( 'No supplier is configured (WPTB_SUPPLIER_URL / WPTB_SUPPLIER_KEY are not defined).' );
		}
		return $module;
	}

	/**
	 * Map tours to supplier products (from the fixture's supplier.products), then import and
	 * link their departures. Departures that already exist in the same slot are linked and
	 * their bookings adopted (placed at the supplier by the worker, or now with --converge).
	 *
	 * ## OPTIONS
	 *
	 * [--file=<path>]
	 * : Fixture with a supplier.products list. Default: fixtures/tours.json.
	 *
	 * [--converge]
	 * : Place adopted bookings at the supplier now instead of leaving them to the worker.
	 *
	 * @subcommand supplier-setup
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function supplier_setup( array $args, array $assoc ): void {
		$module = $this->supplier();
		$file   = $assoc['file'] ?? dirname( WPTB_DIR, 3 ) . '/fixtures/tours.json';
		$data   = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_array( $data ) ) {
			\WP_CLI::error( "Fixture not readable or not JSON: {$file}" );
		}
		$mapped = 0;
		foreach ( Seeder::supplier_products( $data ) as $slug => $product ) {
			$tour = get_page_by_path( $slug, OBJECT, \TourBooking\Tours\TourPostType::POST_TYPE );
			if ( $tour ) {
				update_post_meta( $tour->ID, \TourBooking\Supplier\AvailabilitySync::PRODUCT_META, $product );
				++$mapped;
			}
		}
		$module->sync()->forget_products();
		$result = $module->sync()->pull( true );
		if ( ! $result['ok'] ) {
			\WP_CLI::error( 'Supplier sync failed: ' . ( $result['error'] ?? '' ) );
		}
		\WP_CLI::log( sprintf( 'Mapped %d tour(s); applied %d supplier departure snapshot(s).', $mapped, $result['applied'] ) );
		if ( isset( $assoc['converge'] ) ) {
			$outcomes = $module->reconciler()->converge_all();
			\WP_CLI::log( 'Converged bookings: ' . wp_json_encode( $outcomes ) );
		}
		\WP_CLI::success( 'Supplier setup complete.' );
	}

	/**
	 * Pull the supplier's availability changes now (the worker does this every minute).
	 *
	 * ## OPTIONS
	 *
	 * [--full]
	 * : Re-read everything instead of the changes since the last pull.
	 *
	 * @subcommand supplier-sync
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function supplier_sync( array $args, array $assoc ): void {
		$result = $this->supplier()->sync()->pull( isset( $assoc['full'] ) );
		if ( ! $result['ok'] ) {
			\WP_CLI::error( 'Supplier sync failed: ' . ( $result['error'] ?? '' ) );
		}
		\WP_CLI::success( ! empty( $result['skipped'] ) ? 'Another pull is running; skipped.' : sprintf( 'Applied %d departure snapshot(s).', $result['applied'] ) );
	}

	/**
	 * Run the supplier worker once: pull changes and converge every booking that is due.
	 *
	 * @subcommand supplier-worker
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function supplier_worker( array $args, array $assoc ): void {
		$result = $this->supplier()->worker()->run();
		\WP_CLI::success( sprintf( 'Processed %d booking(s): %s', $result['processed'], wp_json_encode( $result['outcomes'] ) ) );
	}

	/**
	 * Compare our bookings with the supplier's reservations (see SupplierReconciler).
	 *
	 * ## OPTIONS
	 *
	 * [--fix]
	 * : Release orphaned supplier reservations, re-place missing ones, converge unsettled bookings.
	 *
	 * [--converge-all]
	 * : First converge every supplier-linked booking (used by the Docker setup).
	 *
	 * @subcommand supplier-reconcile
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function supplier_reconcile( array $args, array $assoc ): void {
		$module = $this->supplier();
		if ( isset( $assoc['converge-all'] ) ) {
			\WP_CLI::log( 'Converged: ' . wp_json_encode( $module->reconciler()->converge_all() ) );
		}
		$report = $module->reconciler()->check( isset( $assoc['fix'] ) );
		if ( ! $report['problems'] ) {
			\WP_CLI::success( sprintf( 'Bookings and supplier reservations are consistent (%d linked booking(s) checked).', $report['checked'] ) );
			return;
		}
		\WP_CLI\Utils\format_items(
			'table',
			array_map( static fn( $p ) => array_merge( $p, array( 'fixed' => $p['fixed'] ? 'yes' : 'no' ) ), $report['problems'] ),
			array( 'type', 'ref', 'detail', 'fixed' )
		);
		$open = array_filter( $report['problems'], static fn( $p ) => ! $p['fixed'] );
		if ( $open ) {
			\WP_CLI::warning( sprintf( '%d supplier problem(s) open%s.', count( $open ), isset( $assoc['fix'] ) ? '' : '; re-run with --fix to repair what can be repaired safely' ) );
			return;
		}
		\WP_CLI::success( sprintf( 'Fixed %d supplier problem(s).', count( $report['problems'] ) ) );
	}

	/**
	 * Show supplier-linked departures (local mirror vs. last supplier snapshot), the
	 * circuit breaker and the worker queue.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, json or csv. Default: table.
	 *
	 * @subcommand supplier-status
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function supplier_status( array $args, array $assoc ): void {
		$module = $this->supplier();
		$rows   = array();
		foreach ( $module->bookings()->store()->linked_departures() as $d ) {
			$rows[] = array(
				'departure'   => $d->id,
				'tour'        => get_the_title( (int) $d->tour_id ),
				'starts'      => $d->start_date . ' ' . substr( (string) $d->start_time, 0, 5 ),
				'supplier_id' => $d->supplier_departure_id,
				'capacity'    => $d->capacity,
				'reserved'    => $d->seats_reserved,
				'sup_free'    => $d->supplier_available,
				'sup_ours'    => $d->supplier_held_by_us,
				'status'      => $d->status,
				'synced'      => $d->supplier_synced_at,
			);
		}
		\WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array_keys( $rows[0] ?? array( 'departure' => 0 ) ) );
		$state = $module->sync()->state();
		$due   = count( $module->bookings()->store()->due( $this->plugin->bookings()->now_utc(), 1000 ) );
		\WP_CLI::log( sprintf( 'Epoch %s, cursor %d, last pull %s. Circuit %s. %d booking(s) due for the worker.', $state['epoch'] ?: '-', $state['cursor'], $state['pulled_at'] ?: 'never', $module->bookings()->api()->breaker()->is_open() ? 'OPEN' : 'closed', $due ) );
	}
}
