<?php
/**
 * PHPUnit bootstrap: loads the WordPress test suite with the plugin active and the
 * real schema installed (real InnoDB tables, so transactions/locks behave for real).
 *
 * The WP test case wraps every test in a transaction and rolls it back. Our own
 * Transaction class therefore runs in SAVEPOINT mode under tests; otherwise its
 * START TRANSACTION would implicitly commit the test's transaction.
 */

$wptb_root      = dirname( __DIR__, 2 );
$wptb_tests_dir = getenv( 'WP_TESTS_DIR' ) ?: $wptb_root . '/vendor/wp-phpunit/wp-phpunit';

if ( ! getenv( 'WP_PHPUNIT__TESTS_CONFIG' ) || ! is_readable( getenv( 'WP_PHPUNIT__TESTS_CONFIG' ) ) ) {
	putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' );
}

require_once $wptb_root . '/vendor/yoast/phpunit-polyfills/phpunitpolyfills-autoload.php';
require_once $wptb_tests_dir . '/includes/functions.php';
require_once __DIR__ . '/wc-bootstrap.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $wptb_root ) {
		// Prefer the copy mounted inside WP_PLUGIN_DIR so plugin URLs resolve normally.
		$mounted = WP_PLUGIN_DIR . '/tour-booking/tour-booking.php';
		require is_readable( $mounted ) ? $mounted : $wptb_root . '/code/tour-booking/tour-booking.php';
	}
);

tests_add_filter( 'wptb_transaction_use_savepoints', '__return_true' );

// Install schema + capabilities once, before any test transaction starts
// (DDL would implicitly commit a running transaction).
tests_add_filter(
	'init',
	static function () {
		\TourBooking\Install\Schema::install();
		\TourBooking\Install\Activator::grant_capabilities();
	},
	0
);

require $wptb_tests_dir . '/includes/bootstrap.php';
require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/WooTestCase.php';
require_once __DIR__ . '/support/InProcessSupplier.php';
require_once __DIR__ . '/support/SupplierFixtures.php';
