<?php

namespace TourBooking\Tests;

use TourBooking\Bookings\Reconciler;
use TourBooking\Cli\Seeder;
use TourBooking\Plugin;
use TourBooking\Support\Db;

final class ReconcilerAndSeederTest extends TestCase {

	public function test_reconcile_detects_and_fixes_drift(): void {
		$departure = $this->make_departure( $this->make_tour(), 10 );
		$this->service->create( $this->request( $departure, array( 'seats' => '3' ) ) );
		$cancelled = $this->service->create( $this->request( $departure, array( 'seats' => '2' ) ) )->booking;
		$this->service->cancel( $cancelled->id );

		$reconciler = new Reconciler();
		$this->assertSame( array(), $reconciler->drift(), 'consistent after normal operations' );

		Db::execute( Db::wpdb()->prepare( 'UPDATE ' . Db::table( 'departures' ) . ' SET seats_reserved = 7 WHERE id = %d', $departure->id ) );
		$drift = $reconciler->drift();
		$this->assertCount( 1, $drift );
		$this->assertSame( 7, $drift[0]['recorded'] );
		$this->assertSame( 3, $drift[0]['actual'], 'cancelled bookings do not count' );

		$this->assertSame( array( $departure->id ), $reconciler->fix()['fixed'] );
		$this->assertSame( 3, $this->seats_reserved( $departure->id ) );
		$this->assertSame( array(), $reconciler->drift() );
	}

	public function test_reconcile_reports_overbooking_without_touching_it(): void {
		$departure = $this->make_departure( $this->make_tour(), 4 );
		$this->service->create( $this->request( $departure, array( 'seats' => '4' ) ) );
		// Capacity lowered behind the application's back (bypassing its guards).
		Db::execute( Db::wpdb()->prepare( 'UPDATE ' . Db::table( 'departures' ) . ' SET seats_reserved = 0, capacity = 2 WHERE id = %d', $departure->id ) );

		$result = ( new Reconciler() )->fix();
		$this->assertSame( array( $departure->id ), $result['overbooked'] );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );
	}

	public function test_seeding_fixtures_twice_is_idempotent_and_consistent(): void {
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/tours.json' ), true );
		$seeder  = new Seeder( Plugin::instance() );

		$first  = $seeder->seed( $fixture );
		$second = ( new Seeder( Plugin::instance() ) )->seed( $fixture );

		$this->assertSame( 10, $first['tours'] );
		$this->assertSame( count( $fixture['bookings'] ), $first['bookings'] );
		$this->assertSame( 0, $second['tours'] + $second['departures'] + $second['bookings'] + $second['customers'] + $second['orders'] );
		// With WooCommerce the demo customers and orders are seeded too (and skipped on the re-run).
		$shop_orders = Plugin::instance()->commerce() ? count( $fixture['orders'] ) : 0;
		$this->assertSame( $shop_orders, $first['orders'] );
		$this->assertSame( $shop_orders ? count( $fixture['customers'] ) : 0, $first['customers'] );
		$this->assertSame( count( $fixture['bookings'] ) + $shop_orders, $second['skipped'] );
		$this->assertSame( array(), ( new Reconciler() )->drift(), 'seeded counters match bookings' );
		$this->assertCount( 0, $this->mails, 'seeding sends no e-mails' );
	}
}
