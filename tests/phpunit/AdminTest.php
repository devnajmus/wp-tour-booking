<?php

namespace TourBooking\Tests;

use TourBooking\Admin\BookingsPage;
use TourBooking\Admin\TourDetailsMetaBox;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Install\Activator;
use TourBooking\Plugin;
use TourBooking\Support\SystemClock;
use TourBooking\Tours\DepartureRules;

final class AdminTest extends TestCase {

	private BookingsPage $page;
	private TourDetailsMetaBox $box;

	public function set_up(): void {
		parent::set_up();
		$this->page = new BookingsPage( Plugin::instance()->bookings(), $this->repository );
		$this->box  = new TourDetailsMetaBox( $this->departures, new DepartureRules( new SystemClock() ) );
	}

	private function as_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	private function with_nonce( array $post ): array {
		$_REQUEST['_wpnonce'] = wp_create_nonce( BookingsPage::NONCE_ACTION );
		return $post;
	}

	// ---- Bookings screen ------------------------------------------------------

	public function test_admin_role_has_capability_editor_does_not(): void {
		$this->assertTrue( get_role( 'administrator' )->has_cap( Activator::CAPABILITY ) );
		$this->assertFalse( get_role( 'editor' )->has_cap( Activator::CAPABILITY ) );
	}

	public function test_user_without_capability_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$departure = $this->make_departure( $this->make_tour() );
		$booking   = $this->service->create( $this->request( $departure ) )->booking;

		$this->expectException( \WPDieException::class );
		try {
			$this->page->process_actions( $this->with_nonce( array( 'wptb_row_action' => 'cancel:' . $booking->id ) ) );
		} finally {
			$this->assertSame( BookingStatus::Pending, $this->repository->find( $booking->id )->status );
		}
	}

	public function test_missing_nonce_is_refused(): void {
		$this->as_admin();
		$departure = $this->make_departure( $this->make_tour() );
		$booking   = $this->service->create( $this->request( $departure ) )->booking;
		unset( $_REQUEST['_wpnonce'] );

		$this->expectException( \WPDieException::class );
		try {
			$this->page->process_actions( array( 'wptb_row_action' => 'cancel:' . $booking->id ) );
		} finally {
			$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
		}
	}

	public function test_get_request_never_changes_state(): void {
		$this->as_admin();
		$departure = $this->make_departure( $this->make_tour() );
		$booking   = $this->service->create( $this->request( $departure ) )->booking;

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST                     = array( 'wptb_row_action' => 'cancel:' . $booking->id );
		$this->page->handle_post(); // Returns early for GET (no redirect/exit).
		$_POST = array();

		$this->assertSame( BookingStatus::Pending, $this->repository->find( $booking->id )->status );
	}

	public function test_row_action_cancel_then_repeat_is_noop(): void {
		$this->as_admin();
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$booking   = $this->service->create( $this->request( $departure, array( 'seats' => '3' ) ) )->booking;

		$first  = $this->page->process_actions( $this->with_nonce( array( 'wptb_row_action' => 'cancel:' . $booking->id ) ) );
		$second = $this->page->process_actions( $this->with_nonce( array( 'wptb_row_action' => 'cancel:' . $booking->id ) ) );

		$this->assertSame( 1, $first['wptb_changed'] );
		$this->assertSame( 0, $second['wptb_changed'] );
		$this->assertSame( 1, $second['wptb_noop'] );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );
	}

	public function test_bulk_cancel_with_duplicate_ids_releases_each_once(): void {
		$this->as_admin();
		$departure = $this->make_departure( $this->make_tour(), 10 );
		$a         = $this->service->create( $this->request( $departure, array( 'seats' => '2' ) ) )->booking;
		$b         = $this->service->create( $this->request( $departure, array( 'seats' => '3' ) ) )->booking;
		$keep      = $this->service->create( $this->request( $departure, array( 'seats' => '1' ) ) )->booking;

		$result = $this->page->process_actions(
			$this->with_nonce(
				array(
					'action'  => 'cancel',
					'booking' => array( (string) $a->id, (string) $b->id, (string) $a->id, (string) $b->id, 'x', '-5' ),
				)
			)
		);

		$this->assertSame( 2, $result['wptb_changed'] );
		$this->assertSame( 1, $this->seats_reserved( $departure->id ) );
		$this->assertSame( BookingStatus::Pending, $this->repository->find( $keep->id )->status );
	}

	public function test_bulk_confirm_reports_failures_for_cancelled(): void {
		$this->as_admin();
		$departure = $this->make_departure( $this->make_tour(), 10 );
		$ok        = $this->service->create( $this->request( $departure ) )->booking;
		$cancelled = $this->service->create( $this->request( $departure ) )->booking;
		$this->service->cancel( $cancelled->id );

		$result = $this->page->process_actions( $this->with_nonce( array( 'action' => 'confirm', 'booking' => array( $ok->id, $cancelled->id ) ) ) );

		$this->assertSame( 1, $result['wptb_changed'] );
		$this->assertSame( 1, $result['wptb_failed'] );
		$this->assertSame( BookingStatus::Cancelled, $this->repository->find( $cancelled->id )->status );
	}

	public function test_unknown_action_does_nothing(): void {
		$this->as_admin();
		$departure = $this->make_departure( $this->make_tour() );
		$booking   = $this->service->create( $this->request( $departure ) )->booking;

		$result = $this->page->process_actions( $this->with_nonce( array( 'action' => 'delete', 'booking' => array( $booking->id ), 'wptb_row_action' => 'drop:' . $booking->id ) ) );

		$this->assertSame( 'none', $result['wptb_done'] );
		$this->assertSame( BookingStatus::Pending, $this->repository->find( $booking->id )->status );
	}

	public function test_list_search_escapes_like_wildcards(): void {
		$departure = $this->make_departure( $this->make_tour() );
		$this->service->create( $this->request( $departure, array( 'email' => 'alice@example.com' ) ) );
		$this->service->create( $this->request( $departure, array( 'email' => 'bob@example.com' ) ) );

		$this->assertSame( 2, $this->repository->search( array( 'search' => 'example' ) )['total'] );
		$this->assertSame( 0, $this->repository->search( array( 'search' => '%' ) )['total'], '% is literal, not a wildcard' );
		$this->assertSame( 1, $this->repository->search( array( 'search' => 'alice' ) )['total'] );
		// An unknown/injected status is ignored (whitelisted via the enum), not interpolated.
		$this->assertSame( 2, $this->repository->search( array( 'status' => "pending' OR '1'='1" ) )['total'] );
		$this->assertSame( 0, $this->repository->search( array( 'status' => 'cancelled' ) )['total'] );
	}

	// ---- Tour meta box (inventory protection) ------------------------------------

	public function test_capacity_cannot_drop_below_reserved_seats(): void {
		$tour      = $this->make_tour();
		$departure = $this->make_departure( $tour, 10 );
		$this->service->create( $this->request( $departure, array( 'seats' => '4' ) ) );

		$notices = $this->box->apply( $tour, array( 'wptb_dep' => array( $departure->id => array( 'capacity' => '3' ) ) ) );
		$this->assertSame( 10, $this->departures->find( $departure->id )->capacity );
		$this->assertSame( 'error', $notices[0]['type'] );

		$this->box->apply( $tour, array( 'wptb_dep' => array( $departure->id => array( 'capacity' => '4' ) ) ) );
		$this->assertSame( 4, $this->departures->find( $departure->id )->capacity, 'equal to reserved is fine' );
	}

	public function test_departure_with_bookings_cannot_be_deleted(): void {
		$tour      = $this->make_tour();
		$booked    = $this->make_departure( $tour, 10, 3 );
		$cancelled = $this->make_departure( $tour, 10, 4 );
		$empty     = $this->make_departure( $tour, 10, 5 );
		$this->service->create( $this->request( $booked ) );
		$this->service->cancel( $this->service->create( $this->request( $cancelled ) )->booking->id );

		$this->box->apply(
			$tour,
			array(
				'wptb_dep' => array(
					$booked->id    => array( 'delete' => '1' ),
					$cancelled->id => array( 'delete' => '1' ),
					$empty->id     => array( 'delete' => '1' ),
				),
			)
		);

		$this->assertNotNull( $this->departures->find( $booked->id ) );
		$this->assertNotNull( $this->departures->find( $cancelled->id ), 'cancelled bookings are still records' );
		$this->assertNull( $this->departures->find( $empty->id ) );
	}

	public function test_departure_of_another_tour_is_never_touched(): void {
		$mine    = $this->make_tour();
		$foreign = $this->make_departure( $this->make_tour(), 10 );

		$notices = $this->box->apply( $mine, array( 'wptb_dep' => array( $foreign->id => array( 'capacity' => '1', 'delete' => '1' ) ) ) );

		$this->assertSame( 10, $this->departures->find( $foreign->id )->capacity );
		$this->assertStringContainsString( 'does not belong', $notices[0]['message'] );
	}

	public function test_resubmitting_new_departure_rows_is_idempotent(): void {
		$tour  = $this->make_tour();
		$date  = ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+10 days' )->format( 'Y-m-d' );
		$input = array( 'wptb_new' => array( array( 'date' => $date, 'time' => '09:30', 'capacity' => '8' ) ) );

		$this->box->apply( $tour, $input );
		$this->box->apply( $tour, $input ); // e.g. block editor saving the meta box twice.

		$this->assertCount( 1, $this->departures->for_tour( $tour ) );
	}

	public function test_invalid_new_rows_are_skipped(): void {
		$tour  = $this->make_tour();
		$later = ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+10 days' )->format( 'Y-m-d' );

		$this->box->apply(
			$tour,
			array(
				'wptb_new' => array(
					array( 'date' => '2027-02-30', 'time' => '09:00', 'capacity' => '5' ),
					array( 'date' => $later, 'time' => '25:00', 'capacity' => '5' ),
					array( 'date' => $later, 'time' => '09:00', 'capacity' => '0' ),
					array( 'date' => $later, 'time' => '09:00', 'capacity' => '100000' ),
					array( 'date' => "{$later}' OR 1=1", 'time' => '09:00', 'capacity' => '5' ),
				),
			)
		);
		$this->assertCount( 0, $this->departures->for_tour( $tour ) );
	}

	public function test_meta_is_sanitised(): void {
		$tour = $this->make_tour();
		$this->box->apply(
			$tour,
			array(
				'wptb_price'           => '-20',
				'wptb_max_per_booking' => '5000',
				'wptb_meeting_point'   => '<b>Pier 4</b>',
			)
		);
		$this->assertSame( '0.00', get_post_meta( $tour, '_wptb_price', true ) );
		$this->assertSame( '50', (string) get_post_meta( $tour, '_wptb_max_per_booking', true ) );
		$this->assertSame( 'Pier 4', get_post_meta( $tour, '_wptb_meeting_point', true ) );
	}
}
