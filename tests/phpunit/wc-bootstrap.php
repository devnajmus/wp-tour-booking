<?php
/**
 * Loads WooCommerce into the PHPUnit run when WPTB_TEST_WC is "hpos" or "posts".
 *
 * WooCommerce is the exact pinned copy that docker/setup.sh installed into the shared
 * wp_data volume (ABSPATH of the test suite), so tests and the dev site run the same
 * version. Its tables and the HPOS tables are created before any test transaction
 * (DDL would implicitly commit a running transaction).
 */

$wptb_wc_mode = (string) getenv( 'WPTB_TEST_WC' );
if ( ! in_array( $wptb_wc_mode, array( 'hpos', 'posts' ), true ) ) {
	$wptb_wc_mode = '';
}
define( 'WPTB_TEST_WC', $wptb_wc_mode );

if ( '' === WPTB_TEST_WC ) {
	return;
}

tests_add_filter(
	'muplugins_loaded',
	static function () {
		$wc = WP_PLUGIN_DIR . '/woocommerce/woocommerce.php';
		if ( ! is_readable( $wc ) ) {
			fwrite( STDERR, "WooCommerce is not installed in the shared WordPress volume. Run ./bin/up.sh first.\n" );
			exit( 1 );
		}
		require $wc;
	},
	5 // Before the plugin (priority 10), as on a real site where both are active.
);

// Fake gateway for refund tests (success, or failure when WPTB_Unit_Gateway::$fail_refunds).
tests_add_filter(
	'plugins_loaded',
	static function () {
		require_once __DIR__ . '/support/UnitGateway.php';
	},
	0
);
tests_add_filter(
	'woocommerce_payment_gateways',
	static function ( $gateways ) {
		$gateways[] = 'WPTB_Unit_Gateway';
		return $gateways;
	}
);

tests_add_filter(
	'woocommerce_after_register_post_type',
	static function () {
		WC_Install::install();
		$GLOBALS['wp_roles'] = null; // Reload roles: the installer added shop roles/capabilities.
		wp_roles();

		$sync = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class );
		$sync->create_database_tables();
		update_option( 'woocommerce_feature_custom_order_tables_enabled', 'yes' );
		update_option( 'woocommerce_custom_orders_table_enabled', 'hpos' === WPTB_TEST_WC ? 'yes' : 'no' );
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		update_option( 'woocommerce_currency', 'USD' );
		update_option( 'woocommerce_calc_taxes', 'no' );
	},
	0 // Post types and Action Scheduler are ready; idempotent if WooCommerce already installed itself.
);

// PHPUnit has already sent output, so no cookie can be set: keep the WooCommerce session
// in memory only (the session handler still works for the rest of the request).
tests_add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );

// The suite swaps WooCommerce sessions between tests; customers loaded by earlier
// (now discarded) sessions would complain at shutdown that their session is gone.
tests_add_filter(
	'shutdown',
	static function () {
		global $wp_filter;
		foreach ( $wp_filter['shutdown']->callbacks[10] ?? array() as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof WC_Customer ) {
				remove_action( 'shutdown', $callback['function'], 10 );
			}
		}
	},
	0
);
