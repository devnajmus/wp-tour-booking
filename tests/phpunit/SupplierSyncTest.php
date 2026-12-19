<?php
/**
 * Task 3: supplier availability synchronisation, without WooCommerce (runs in every
 * configuration). The supplier is the mock supplier's own code, in-process.
 */

namespace TourBooking\Tests;

use TourBooking\Admin\TourDetailsMetaBox;
use TourBooking\Bookings\Booking;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Bookings\Reconciler;
use TourBooking\Install\Schema;
use TourBooking\Plugin;
use TourBooking\Supplier\AvailabilitySync;
use TourBooking\Supplier\PingController;
use TourBooking\Support\Db;
use TourBooking\Support\SystemClock;
use TourBooking\Tests\Support\SupplierFixtures;
use TourBooking\Tours\DepartureRules;

final class SupplierSyncTest extends TestCase {

	use SupplierFixtures;

	public function set_up(): void {
		parent::set_up();
		update_option( 'wptb_payments', '0' ); // Task 0 request flow (pending bookings).
		$this->start_supplier();
	}

	public function tear_down(): void {
		try {
			$this->stop_supplier();
		} finally {
			parent::tear_down();
		}
	}

	private function place( int $departure_id, int $seats = 2, array $overrides = array() ): Booking {
		$departure = $this->dep( $departure_id );
		return Plugin::instance()->bookings()->create( $this->request( $departure, array( 'seats' => (string) $seats ) + $overrides ) )->booking;
	}

	/* -- mirror ------------------------------------------------------------------------ */

	public function test_schema_1_3_0_adds_supplier_columns(): void {
		$this->assertSame( '1.3.0', Schema::VERSION );
		$wpdb = Db::wpdb();
		$dep  = $wpdb->get_col( 'SHOW COLUMNS FROM ' . Db::table( 'departures' ) ); // phpcs:ignore
		$bk   = $wpdb->get_col( 'SHOW COLUMNS FROM ' . Db::table( 'bookings' ) ); // phpcs:ignore
		foreach ( array( 'supplier_departure_id', 'supplier_available', 'supplier_held_by_us', 'supplier_version' ) as $column ) {
			$this->assertContains( $column, $dep );
		}
		foreach ( array( 'supplier_state', 'supplier_reference', 'supplier_generation', 'supplier_next_attempt_at', 'supplier_lease_until' ) as $column ) {
			$this->assertContains( $column, $bk );
		}
	}

	public function test_import_links_departure_and_capacity_is_what_we_can_sell(): void {
		[ $dep, $sid ] = $this->linked_departure( 10 );
		$this->assertTrue( $dep->is_linked() );
		$this->assertSame( 10, $dep->capacity );

		$this->supplier->rival( $sid, 3 ); // Another agency sells 3 seats.
		$this->module->sync()->pull();
		$dep = $this->dep( $dep->id );
		$this->assertSame( 7, $dep->capacity, 'capacity = seats still available to us' );
		$this->assertSame( 7, $dep->seats_left() );
	}

	public function test_sold_out_at_supplier_hides_the_departure_locally(): void {
		[ $dep, $sid ] = $this->linked_departure( 4 );
		$this->supplier->rival( $sid, 4 );
		$this->module->sync()->pull();
		$this->assertSame( 0, $this->dep( $dep->id )->seats_left() );
		$this->assertBookingError( 'sold_out', fn() => $this->place( $dep->id, 1 ) );
		$this->assertSame( 0, $this->supplier->sent( '/v1/holds', 'POST' ), 'no supplier call for a departure the mirror knows is full' );
	}

	public function test_older_snapshots_are_ignored_and_duplicates_harmless(): void {
		[ $dep, $sid ] = $this->linked_departure( 8 );
		$store = $this->module->bookings()->store();
		$now   = current_time( 'mysql', true );
		$base  = array( 'id' => $sid, 'capacity' => 8, 'held_by_you' => 0, 'status' => 'open' );
		$store->apply_snapshot( $base + array( 'available' => 5, 'version' => 1000 ), $now );
		$this->assertSame( 5, $this->dep( $dep->id )->capacity );
		$store->apply_snapshot( $base + array( 'available' => 8, 'version' => 999 ), $now ); // Arrives late.
		$this->assertSame( 5, $this->dep( $dep->id )->capacity, 'an older snapshot must not win' );
		$store->apply_snapshot( $base + array( 'available' => 5, 'version' => 1000 ), $now ); // Duplicate.
		$this->assertSame( 5, $this->dep( $dep->id )->capacity );
	}

	public function test_capacity_never_drops_below_seats_we_already_hold_locally(): void {
		[ $dep ] = $this->linked_departure( 6 );
		$booking = $this->place( $dep->id, 3 );
		$this->assertSame( 3, $this->seats_reserved( $dep->id ) );
		// A snapshot taken before our hold arrives (held_by_you 0, available 0).
		$this->module->bookings()->store()->apply_snapshot(
			array( 'id' => $dep->supplier_departure_id, 'capacity' => 6, 'available' => 0, 'held_by_you' => 0, 'status' => 'open', 'version' => PHP_INT_MAX >> 1 ),
			current_time( 'mysql', true )
		);
		$this->assertSame( 3, $this->dep( $dep->id )->capacity, 'GREATEST(seats_reserved, ...) keeps the CHECK constraint valid' );
		$this->assertSame( BookingStatus::Pending, $this->booking( $booking->id )->status );
	}

	public function test_supplier_reset_new_epoch_triggers_a_full_resync(): void {
		[ $dep, $sid ] = $this->linked_departure( 5 );
		$this->module->sync()->apply( array( 'id' => $sid, 'epoch' => 'another-epoch', 'capacity' => 1, 'available' => 1, 'held_by_you' => 0, 'status' => 'open', 'version' => 1 ) );
		$this->assertSame( 5, $this->dep( $dep->id )->capacity, 'a snapshot from another epoch is not mixed in' );
		$this->assertNotEmpty( $this->module->sync()->state()['resync'] );
		$this->module->sync()->pull();
		$this->assertEmpty( $this->module->sync()->state()['resync'] ?? null );
	}

	/* -- placing a booking ------------------------------------------------------------- */

	public function test_booking_on_linked_departure_is_held_at_the_supplier_first(): void {
		[ $dep, $sid ] = $this->linked_departure( 6 );
		$booking       = $this->place( $dep->id, 2 );
		$this->assertSame( Booking::SUPPLIER_HELD, $booking->supplier_state );
		$this->assertSame( $booking->booking_ref . '-0', $booking->supplier_reference );
		$this->assertSame( 2, $this->supplier->ours( $sid ) );
		$this->assertSame( 1, $this->mails_with( 'Booking request received: ' . $booking->booking_ref ), 'request e-mail sent once, after the supplier held the seats' );
	}

	public function test_replayed_submission_sends_one_supplier_hold(): void {
		[ $dep, $sid ] = $this->linked_departure( 6 );
		$request       = $this->request( $dep, array( 'seats' => '2' ) );
		$first         = Plugin::instance()->bookings()->create( $request );
		$again         = Plugin::instance()->bookings()->create( $request );
		$this->assertTrue( $again->replayed );
		$this->assertSame( $first->booking->id, $again->booking->id );
		$this->assertSame( 1, $this->supplier->sent( '/v1/holds', 'POST' ) );
		$this->assertSame( 2, $this->supplier->ours( $sid ) );
	}

	public function test_stale_mirror_another_agency_sold_the_seats_customer_told_and_nothing_leaks(): void {
		[ $dep, $sid ] = $this->linked_departure( 3 );
		$this->supplier->rival( $sid, 2 ); // Our mirror still says 3 seats.
		$this->assertBookingError( 'supplier_sold_out', fn() => $this->place( $dep->id, 2 ) );
		$booking = $this->repository->find( (int) Db::wpdb()->get_var( 'SELECT MAX(id) FROM ' . Db::table( 'bookings' ) ) ); // phpcs:ignore
		$this->assertSame( BookingStatus::Cancelled, $booking->status );
		$this->assertSame( 'supplier_sold_out', $booking->cancel_reason );
		$this->assertSame( Booking::SUPPLIER_REJECTED, $booking->supplier_state, 'the refusal is recorded (compare-and-set on the state just written)' );
		$this->assertSame( 0, $this->seats_reserved( $dep->id ) );
		$this->assertSame( 1, $this->dep( $dep->id )->capacity, 'the refusal itself corrected the mirror' );
		$this->assertSame( array(), $this->mails, 'no e-mail at all for a refused attempt' );
	}

	public function test_supplier_unreachable_fails_closed_and_releases_in_the_background(): void {
		[ $dep, $sid ] = $this->linked_departure( 6 );
		$this->supplier->fail_next( 'lost', 2 ); // Both attempts reach the supplier; both answers are lost.
		$this->assertBookingError( 'supplier_unavailable', fn() => $this->place( $dep->id, 2 ) );
		$booking = $this->repository->find( (int) Db::wpdb()->get_var( 'SELECT MAX(id) FROM ' . Db::table( 'bookings' ) ) ); // phpcs:ignore
		$this->assertSame( 'supplier_unavailable', $booking->cancel_reason );
		$this->assertSame( 0, $this->seats_reserved( $dep->id ), 'no local seat kept' );
		$this->assertSame( 2, $this->supplier->ours( $sid ), 'the supplier did create the hold (one, thanks to the idempotency key)' );
		$this->assertNotNull( $booking->supplier_next_attempt_at, 'queued for the worker' );

		$this->run_worker();
		$this->assertSame( Booking::SUPPLIER_RELEASED, $this->booking( $booking->id )->supplier_state );
		$this->assertSame( 0, $this->supplier->ours( $sid ) );
		$this->assertSame( 'released', $this->supplier->hold_status( $booking->supplier_reference ) );
		$this->assertSame( array(), $this->mails );
	}

	public function test_circuit_breaker_opens_after_repeated_failures(): void {
		[ $dep ] = $this->linked_departure( 6 );
		$this->supplier->fail_next( 'down', 50 );
		$this->assertBookingError( 'supplier_unavailable', fn() => $this->place( $dep->id, 1 ) );
		$this->assertBookingError( 'supplier_unavailable', fn() => $this->place( $dep->id, 1 ) );
		$sent = count( $this->supplier->log );
		$this->assertTrue( $this->module->bookings()->api()->breaker()->is_open() );
		$this->assertBookingError( 'supplier_unavailable', fn() => $this->place( $dep->id, 1 ) );
		$this->assertSame( $sent, count( $this->supplier->log ), 'open circuit: no further supplier calls' );
		$this->assertSame( 0, $this->seats_reserved( $dep->id ) );
	}

	public function test_temporary_failures_never_cancel_a_held_booking(): void {
		[ $dep, $sid ] = $this->linked_departure( 6 );
		$booking       = $this->place( $dep->id, 2 );
		Db::wpdb()->update( Db::table( 'bookings' ), array( 'supplier_hold_expires_at' => gmdate( 'Y-m-d H:i:s', time() + 60 ) ), array( 'id' => $booking->id ) );
		$this->supplier->fail_next( 'down', 10 );
		$this->run_worker();
		$after = $this->booking( $booking->id );
		$this->assertSame( BookingStatus::Pending, $after->status, 'an outage is not a refusal' );
		$this->assertSame( Booking::SUPPLIER_HELD, $after->supplier_state );
		$this->assertGreaterThan( 0, $after->supplier_attempts );
		$this->assertGreaterThan( current_time( 'mysql', true ), $after->supplier_next_attempt_at, 'retried later with backoff' );
		$this->assertSame( 2, $this->supplier->ours( $sid ) );
	}

	/* -- later changes go through the worker -------------------------------------------- */

	public function test_cancel_and_expiry_release_through_the_worker_never_inline(): void {
		[ $dep, $sid ] = $this->linked_departure( 6 );
		$a             = $this->place( $dep->id, 2 );
		$b             = Plugin::instance()->bookings()->hold( $this->request( $dep, array( 'seats' => '1' ) ) )->booking;
		$this->assertSame( 3, $this->supplier->ours( $sid ) );
		$calls = count( $this->supplier->log );

		Plugin::instance()->bookings()->cancel( $a->id );
		Db::wpdb()->update( Db::table( 'bookings' ), array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'id' => $b->id ) );
		Plugin::instance()->bookings()->expire_due( 100, $dep->id );
		$this->assertSame( $calls, count( $this->supplier->log ), 'cancel and expiry make no supplier call themselves' );
		$this->assertSame( 0, $this->seats_reserved( $dep->id ) );

		$this->run_worker();
		$this->assertSame( Booking::SUPPLIER_RELEASED, $this->booking( $a->id )->supplier_state );
		$this->assertSame( Booking::SUPPLIER_RELEASED, $this->booking( $b->id )->supplier_state );
		$this->assertSame( 0, $this->supplier->ours( $sid ) );
		$this->assertSame( 6, $this->dep( $dep->id )->capacity );
	}

	public function test_pending_request_keeps_its_supplier_hold_alive_until_the_cap(): void {
		putenv( 'SUPPLIER_MAX_HOLD_SECONDS=3600' );
		[ $dep ] = $this->linked_departure( 6 );
		$booking = $this->place( $dep->id, 2 );
		// The supplier hold is about to run out.
		Db::wpdb()->update( Db::table( 'bookings' ), array( 'supplier_hold_expires_at' => gmdate( 'Y-m-d H:i:s', time() + 120 ) ), array( 'id' => $booking->id ) );
		$this->run_worker();
		$after = $this->booking( $booking->id );
		$this->assertSame( Booking::SUPPLIER_HELD, $after->supplier_state );
		$this->assertSame( 'supplier_hold_cap', $after->supplier_flag, 'the supplier would not extend beyond its maximum' );
		$this->assertGreaterThan( gmdate( 'Y-m-d H:i:s', time() + 1800 ), $after->supplier_hold_expires_at );
		$this->assertSame( 1, $this->mails_with( 'Action needed: booking ' . $booking->booking_ref ), 'an admin is told once' );
		$this->run_worker();
		$this->assertSame( 1, $this->mails_with( 'Action needed: booking ' . $booking->booking_ref ) );
	}

	public function test_admin_confirmation_waits_for_the_supplier_before_the_confirmation_email(): void {
		[ $dep, $sid ] = $this->linked_departure( 6 );
		$booking       = $this->place( $dep->id, 2 );
		$this->supplier->fail_next( 'down', 1 );
		Plugin::instance()->bookings()->confirm( $booking->id );
		$this->assertSame( 0, $this->mails_with( 'Booking confirmed: ' ), 'not confirmed by the supplier yet' );
		$this->run_worker();
		$this->assertSame( Booking::SUPPLIER_CONFIRMED, $this->booking( $booking->id )->supplier_state );
		$this->assertSame( 'confirmed', $this->supplier->hold_status( $booking->supplier_reference ) );
		$this->assertSame( 1, $this->mails_with( 'Booking confirmed: ' . $booking->booking_ref ) );
		$this->run_worker();
		$this->assertSame( 1, $this->mails_with( 'Booking confirmed: ' . $booking->booking_ref ), 'never twice' );
	}

	/* -- reconciliation, admin, pings, unlinked tours -------------------------------------- */

	public function test_reconciler_reports_and_fixes_orphans_and_missing_holds(): void {
		[ $dep, $sid ] = $this->linked_departure( 8 );
		$keep          = $this->place( $dep->id, 2 );
		$gone          = $this->place( $dep->id, 1 );
		Plugin::instance()->bookings()->cancel( $gone->id ); // Not released yet: an orphan.
		$this->supplier->sim( 'expire', array( 'agency_reference' => $keep->supplier_reference ) ); // Lapsed: missing.

		$types = array_column( $this->module->reconciler()->check( false )['problems'], 'type' );
		$this->assertContains( 'supplier_orphan', $types );
		$this->assertContains( 'supplier_missing', $types );

		$this->module->reconciler()->check( true );
		$this->assertSame( array(), $this->module->reconciler()->check( false )['problems'] );
		$kept = $this->booking( $keep->id );
		$this->assertSame( Booking::SUPPLIER_HELD, $kept->supplier_state );
		$this->assertSame( $keep->booking_ref . '-1', $kept->supplier_reference, 're-held under a new reference' );
		$this->assertSame( 2, $this->supplier->ours( $sid ) );
	}

	public function test_reconciler_closes_local_departures_the_supplier_does_not_know_and_keeps_their_bookings(): void {
		// A tour with departures and a booking from before it was sold from the supplier.
		$tour    = $this->make_tour( array( 'post_title' => 'Mapped later' ) );
		$old     = $this->make_departure( $tour, 6, 4 );
		$spare   = $this->make_departure( $tour, 6, 9 );
		$booking = $this->place( $old->id, 2 );
		update_post_meta( $tour, AvailabilitySync::PRODUCT_META, $this->product );
		$this->module->sync()->forget_products();

		$report = $this->module->reconciler()->check( false )['problems'];
		$this->assertEqualsCanonicalizing( array( 'unlinked_departure', 'unlinked_departure', 'unlinked_bookings' ), array_column( $report, 'type' ) );
		$this->assertSame( 'scheduled', $this->dep( $old->id )->status, 'a report changes nothing' );

		$fixed = $this->module->reconciler()->check( true )['problems'];
		$this->assertSame( 'cancelled', $this->dep( $old->id )->status, 'closed for new sales' );
		$this->assertSame( 'cancelled', $this->dep( $spare->id )->status );
		$this->assertSame( $booking->status, $this->booking( $booking->id )->status, 'the booking is never touched' );
		$this->assertSame( 2, $this->dep( $old->id )->seats_reserved );
		$this->assertFalse( array_column( $fixed, 'fixed', 'type' )['unlinked_bookings'], 'bookings need a person' );

		// Still listed until a person deals with it; the empty departure is no longer reported.
		$this->assertSame( array( 'unlinked_bookings' ), array_column( $this->module->reconciler()->check( false )['problems'], 'type' ) );
		Plugin::instance()->bookings()->cancel( $booking->id );
		$this->assertSame( array(), $this->module->reconciler()->check( false )['problems'] );
	}

	public function test_counter_reconciler_rederives_linked_capacity(): void {
		[ $dep ] = $this->linked_departure( 6 );
		$this->place( $dep->id, 2 );
		Db::wpdb()->update( Db::table( 'departures' ), array( 'seats_reserved' => 5 ), array( 'id' => $dep->id ) ); // Drift.
		( new Reconciler() )->fix();
		$fixed = $this->dep( $dep->id );
		$this->assertSame( 2, $fixed->seats_reserved );
		$this->assertSame( 6, $fixed->capacity );
	}

	public function test_meta_box_refuses_capacity_status_and_delete_on_linked_departures(): void {
		[ $dep ] = $this->linked_departure( 6 );
		$box     = new TourDetailsMetaBox( $this->departures, new DepartureRules( new SystemClock() ) );
		foreach ( array( array( 'capacity' => '20' ), array( 'status' => 'cancelled' ), array( 'delete' => '1' ) ) as $row ) {
			$notices = $box->apply( $this->linked_tour(), array( 'wptb_dep' => array( $dep->id => $row ) ) );
			$this->assertSame( 'warning', $notices[0]['type'] ?? '' );
		}
		$after = $this->dep( $dep->id );
		$this->assertSame( 6, $after->capacity );
		$this->assertSame( 'scheduled', $after->status );
	}

	public function test_ping_signature_is_verified(): void {
		$secret     = $this->supplier->ping_secret();
		$controller = new PingController( $this->module->sync(), $secret );
		$request    = static function ( string $signature, string $body = '' ): \WP_REST_Request {
			$r = new \WP_REST_Request( 'POST', '/tour-booking/v1/supplier/ping' );
			$r->set_header( 'X-Supplier-Signature', $signature );
			$r->set_body( $body );
			return $r;
		};
		$this->assertTrue( $controller->verify( $request( PingController::sign( '', $secret, time() ) ) ) );
		$this->assertInstanceOf( \WP_Error::class, $controller->verify( $request( '' ) ) );
		$this->assertInstanceOf( \WP_Error::class, $controller->verify( $request( PingController::sign( '', 'wrong', time() ) ) ) );
		$this->assertInstanceOf( \WP_Error::class, $controller->verify( $request( PingController::sign( '', $secret, time() - 1000 ) ) ), 'stale' );
		$big = str_repeat( 'x', 4096 );
		$this->assertInstanceOf( \WP_Error::class, $controller->verify( $request( PingController::sign( $big, $secret, time() ), $big ) ), 'oversized' );
		$this->assertSame( 204, $controller->handle( $request( PingController::sign( '', $secret, time() ) ) )->get_status() );
	}

	public function test_tour_page_explains_requests_for_supplier_and_agency_tours_without_payments(): void {
		$this->linked_departure( 6 );
		$supplier_tour = $this->tour_page( $this->linked_tour() );
		$this->assertStringContainsString( 'Your seats are held with our partner tour operator as soon as you send the request. Our team then confirms the booking by e-mail. No payment is taken online.', $supplier_tour );
		$this->assertStringNotContainsString( 'pay securely online', $supplier_tour );

		$local = $this->make_tour( array( 'post_title' => 'Our own walk' ) );
		$this->make_departure( $local, 4 );
		$agency_tour = $this->tour_page( $local );
		$this->assertStringContainsString( 'Your seats are held as soon as you send the request. Our team then confirms the booking by e-mail. No payment is taken online.', $agency_tour );
		$this->assertStringNotContainsString( 'partner tour operator', $agency_tour );
		$this->assertStringNotContainsString( 'pay securely online', $agency_tour );
	}

	public function test_unlinked_tours_behave_as_before_with_the_supplier_on(): void {
		$tour    = $this->make_tour();
		$dep     = $this->make_departure( $tour, 3 );
		$booking = Plugin::instance()->bookings()->create( $this->request( $dep ) )->booking;
		$this->assertSame( BookingStatus::Pending, $booking->status );
		$this->assertSame( Booking::SUPPLIER_NONE, $booking->supplier_state );
		$this->assertSame( array(), $this->supplier->log, 'no supplier traffic for an agency-operated tour' );
		$this->assertSame( 1, $this->mails_with( 'Booking request received: ' . $booking->booking_ref ) );
		Plugin::instance()->bookings()->cancel( $booking->id );
		$this->assertSame( array(), $this->supplier->log );
	}
}
