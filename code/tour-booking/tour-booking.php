<?php
/**
 * Plugin Name:       Tour Booking
 * Description:       List tours with scheduled departures and take bookings, with overbooking protection.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            MD NAJMUS SHADAT
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       tour-booking
 * Domain Path:       /languages
 *
 * @package TourBooking
 */

defined( 'ABSPATH' ) || exit;

define( 'WPTB_VERSION', '0.1.0' );
define( 'WPTB_FILE', __FILE__ );
define( 'WPTB_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPTB_URL', plugin_dir_url( __FILE__ ) );

require_once WPTB_DIR . 'src/Autoloader.php';
\TourBooking\Autoloader::register( 'TourBooking\\', WPTB_DIR . 'src/' );

register_activation_hook( __FILE__, array( \TourBooking\Install\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \TourBooking\Install\Activator::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( \TourBooking\Plugin::instance(), 'boot' ) );
