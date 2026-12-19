<?php
/**
 * Activation / deactivation.
 *
 * @package TourBooking
 */

namespace TourBooking\Install;

use TourBooking\Tours\TourLookup;
use TourBooking\Tours\TourPostType;

defined( 'ABSPATH' ) || exit;

final class Activator {

	public const CAPABILITY = 'manage_tour_bookings';

	public static function activate(): void {
		Schema::install();
		self::grant_capabilities();
		TourLookup::schedule();

		// Register the CPT before flushing so its rewrite rules exist.
		( new TourPostType() )->register();
		flush_rewrite_rules();
	}

	public static function deactivate(): void {
		TourLookup::unschedule();
		\TourBooking\Commerce\HoldSweeper::unschedule();
		\TourBooking\Supplier\SupplierWorker::unschedule();
		flush_rewrite_rules();
	}

	public static function grant_capabilities(): void {
		/** Roles that may view and manage bookings (customer PII). */
		$roles = (array) apply_filters( 'wptb_booking_manager_roles', array( 'administrator' ) );
		foreach ( $roles as $role_name ) {
			$role = get_role( $role_name );
			if ( $role && ! $role->has_cap( self::CAPABILITY ) ) {
				$role->add_cap( self::CAPABILITY );
			}
		}
	}
}
