<?php
/**
 * WP-CLI commands: `wp tour-booking <seed|reconcile>`.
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
				'Seeded: %d destinations, %d tours, %d departures, %d bookings, %d images (%d existing skipped).',
				$stats['destinations'],
				$stats['tours'],
				$stats['departures'],
				$stats['bookings'],
				$stats['images'],
				$stats['skipped']
			)
		);
	}

	/**
	 * Check every departure's seat counter against its seat-holding bookings.
	 *
	 * ## OPTIONS
	 *
	 * [--fix]
	 * : Correct drifting counters (overbooked departures are only reported).
	 *
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function reconcile( array $args, array $assoc ): void {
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
}
