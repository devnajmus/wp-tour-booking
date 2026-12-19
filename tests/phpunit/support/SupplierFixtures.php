<?php
/**
 * Task 3 test fixtures: the plugin wired to an in-process mock supplier, plus helpers to
 * create supplier-linked tours and departures and to inspect both sides.
 */

namespace TourBooking\Tests\Support;

use TourBooking\Bookings\Booking;
use TourBooking\Frontend\TourContent;
use TourBooking\Plugin;
use TourBooking\Supplier\AvailabilitySync;
use TourBooking\Supplier\CircuitBreaker;
use TourBooking\Supplier\Module;
use TourBooking\Support\Db;
use TourBooking\Support\SystemClock;
use TourBooking\Tours\DepartureRules;
use TourBooking\Tours\Departure;

trait SupplierFixtures {

	protected InProcessSupplier $supplier;
	protected Module $module;
	protected string $product = 'TEST-PRODUCT';
	protected int $linked_tour = 0;

	protected function start_supplier(): void {
		delete_option( CircuitBreaker::OPTION );
		delete_option( 'wptb_supplier_sync' );
		$this->supplier = new InProcessSupplier();
		$this->module   = Plugin::instance()->use_supplier( $this->supplier, $this->supplier->ping_secret() );
	}

	protected function stop_supplier(): void {
		Plugin::instance()->disable_supplier();
		$this->supplier->destroy();
		putenv( 'SUPPLIER_MAX_HOLD_SECONDS' );
	}

	/** A tour mapped to the test product (created once per test). */
	protected function linked_tour(): int {
		if ( ! $this->linked_tour ) {
			$this->linked_tour = $this->make_tour( array( 'post_title' => 'Supplier tour' ) );
			update_post_meta( $this->linked_tour, AvailabilitySync::PRODUCT_META, $this->product );
			$this->module->sync()->forget_products();
		}
		return $this->linked_tour;
	}

	/**
	 * A supplier departure, imported and linked locally.
	 *
	 * @return array{0: Departure, 1: string} local departure, supplier departure id
	 */
	protected function linked_departure( int $capacity = 6, int $days = 5, string $time = '10:00:00' ): array {
		$this->linked_tour();
		$date = ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( "+{$days} days" )->format( 'Y-m-d' );
		$sid  = $this->supplier->departure( $this->product, $date, $time, $capacity );
		$this->module->sync()->pull();
		$local = $this->module->bookings()->store()->departure_id_for( $sid );
		$this->assertNotNull( $local, 'supplier departure was not imported' );
		return array( $this->departures->find( $local ), $sid );
	}

	/** The tour page as a visitor sees it (details, "How booking works", booking form). */
	protected function tour_page( int $tour_id ): string {
		return ( new TourContent( $this->departures, new DepartureRules( new SystemClock() ), Plugin::instance()->bookings() ) )->render( $tour_id );
	}

	protected function dep( int $id ): Departure {
		return $this->departures->find( $id );
	}

	protected function booking( int $id ): Booking {
		return $this->repository->find( $id );
	}

	/** Make every booking due now and let the worker process them (as WP-Cron would). */
	protected function run_worker(): array {
		$wpdb = Db::wpdb();
		$wpdb->query( 'UPDATE ' . Db::table( 'bookings' ) . " SET supplier_next_attempt_at = '2000-01-01 00:00:00', supplier_lease_until = NULL WHERE supplier_state <> 'none' OR supplier_next_attempt_at IS NOT NULL" ); // phpcs:ignore
		return $this->module->worker()->process_due( 30.0 );
	}

	protected function mails_with( string $needle ): int {
		return count( array_filter( $this->mails, static fn( $m ) => str_contains( $m['subject'], $needle ) ) );
	}
}
