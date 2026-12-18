<?php
/**
 * Uninstall. Bookings are business records, so data is only removed when the site
 * owner opted in with:  wp option update wptb_delete_data_on_uninstall 1
 *
 * @package TourBooking
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! get_option( 'wptb_delete_data_on_uninstall' ) ) {
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
\TourBooking\Autoloader::register( 'TourBooking\\', __DIR__ . '/src/' );

global $wpdb;

$wptb_tour_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", 'wptb_tour' ) );
foreach ( $wptb_tour_ids as $wptb_tour_id ) {
	wp_delete_post( (int) $wptb_tour_id, true );
}

$wptb_term_ids = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", 'wptb_destination' ) );
foreach ( $wptb_term_ids as $wptb_term_id ) {
	wp_delete_term( (int) $wptb_term_id, 'wptb_destination' );
}

\TourBooking\Install\Schema::drop();

foreach ( array( 'wptb_delete_data_on_uninstall', 'wptb_currency', 'wptb_rate_limit', 'wptb_lookup_needs_rebuild' ) as $wptb_option ) {
	delete_option( $wptb_option );
}

wp_clear_scheduled_hook( 'wptb_lookup_rebuild' );

foreach ( wp_roles()->role_objects as $wptb_role ) {
	$wptb_role->remove_cap( 'manage_tour_bookings' );
}
