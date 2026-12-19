<?php
/**
 * Plugin Name: Dev – Test card payment gateway
 * Description: LOCAL DEVELOPMENT ONLY. A fake WooCommerce gateway for demonstrating and
 *              testing the tour-booking payment flow without real credentials or network
 *              access. Not part of the tour-booking plugin: it lives in docker/mu-plugins
 *              and is mounted by docker-compose only.
 *
 * It refuses to load unless BOTH are true:
 *   - wp_get_environment_type() is 'local' or 'development', and
 *   - the environment variable WPTB_DEV_GATEWAY is '1' (set only in docker-compose.yml).
 *
 * Test cards (any expiry/CVC are ignored; there is no card form beyond the number):
 *   4242 4242 4242 4242  payment succeeds immediately
 *   4000 0000 0000 0002  card declined: the order becomes "failed" (retry is possible)
 *   4000 0000 0000 0341  delayed confirmation: the order stays "pending payment" and a
 *                        simulated webhook marks it paid after `wptb_dev_gateway_delay`
 *                        seconds (default 60) via Action Scheduler
 * Refunds succeed, unless the option `wptb_dev_gateway_fail_refunds` is 1 (to demo a
 * failed automatic refund).
 *
 * Simulated webhook endpoint (signed): POST /?wc-api=wptb_dev_gateway
 *   order_id, event=paid|failed, signature=wptb_dev_gateway_signature(order_id, event)
 *
 * @package TourBookingDev
 */

defined( 'ABSPATH' ) || exit;

if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || '1' !== getenv( 'WPTB_DEV_GATEWAY' ) ) {
	return;
}

// Everything else lives in a separate file, so nothing of it exists unless the guard passed
// (PHP declares a file's top-level functions at compile time, even after an early return).
require __DIR__ . '/dev-test-gateway/gateway.php';
