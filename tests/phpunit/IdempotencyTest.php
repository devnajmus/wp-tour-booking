<?php

namespace TourBooking\Tests;

use TourBooking\Bookings\BookingException;
use TourBooking\Support\Db;

final class IdempotencyTest extends TestCase {

	public function test_identical_resubmission_returns_original_booking_once(): void {
		$departure = $this->make_departure( $this->make_tour(), 10 );
		$key       = wp_generate_uuid4();
		$created   = 0;
		add_action(
			'wptb_booking_created',
			static function () use ( &$created ) {
				++$created;
			}
		);

		$first  = $this->service->create( $this->request( $departure, array( 'idempotency_key' => $key ) ) );
		$second = $this->service->create( $this->request( $departure, array( 'idempotency_key' => $key ) ) );

		$this->assertFalse( $first->replayed );
		$this->assertTrue( $second->replayed );
		$this->assertSame( $first->booking->booking_ref, $second->booking->booking_ref );
		$this->assertSame( 1, $this->booking_count() );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ), 'seats counted once' );
		$this->assertSame( 1, $created, 'created hook (and e-mails) fired once' );
		$this->assertCount( 2, $this->mails );
	}

	public function test_key_case_is_normalised(): void {
		$departure = $this->make_departure( $this->make_tour(), 10 );
		$key       = wp_generate_uuid4();
		$this->service->create( $this->request( $departure, array( 'idempotency_key' => $key ) ) );
		$this->assertTrue( $this->service->create( $this->request( $departure, array( 'idempotency_key' => strtoupper( $key ) ) ) )->replayed );
		$this->assertSame( 1, $this->booking_count() );
	}

	public function test_same_key_with_different_payload_is_a_conflict_and_leaks_nothing(): void {
		$departure = $this->make_departure( $this->make_tour(), 10 );
		$key       = wp_generate_uuid4();
		$original  = $this->service->create( $this->request( $departure, array( 'idempotency_key' => $key ) ) )->booking;

		foreach ( array( array( 'seats' => '3' ), array( 'email' => 'attacker@example.com' ) ) as $change ) {
			try {
				$this->service->create( $this->request( $departure, array_merge( array( 'idempotency_key' => $key ), $change ) ) );
				$this->fail( 'Expected conflict' );
			} catch ( BookingException $e ) {
				$this->assertSame( BookingException::DUPLICATE_CONFLICT, $e->error_code() );
				$this->assertStringNotContainsString( $original->booking_ref, $e->getMessage() );
			}
		}

		$this->assertSame( 1, $this->booking_count() );
		$this->assertSame( 2, $this->repository->find( $original->id )->seats );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
	}

	public function test_replay_still_works_after_departure_sold_out(): void {
		$departure = $this->make_departure( $this->make_tour(), 2 );
		$key       = wp_generate_uuid4();
		$first     = $this->service->create( $this->request( $departure, array( 'idempotency_key' => $key ) ) );

		// Departure is now full; a double-click must still show the customer their booking.
		$again = $this->service->create( $this->request( $departure, array( 'idempotency_key' => $key ) ) );
		$this->assertTrue( $again->replayed );
		$this->assertSame( $first->booking->id, $again->booking->id );
	}

	/**
	 * Concurrent duplicate: the early lookup misses (the other request has not committed
	 * yet) and the UNIQUE index rejects our INSERT. We must roll back and replay the winner.
	 */
	public function test_unique_index_race_falls_back_to_replay(): void {
		$departure = $this->make_departure( $this->make_tour(), 10 );
		$request   = $this->request( $departure );
		$winner    = $this->service->create( $request )->booking;
		$seats     = $this->seats_reserved( $departure->id );

		// Blind the early lookup once, as if the winner had not committed yet.
		$blinded = false;
		add_filter(
			'query',
			static function ( $q ) use ( &$blinded ) {
				if ( ! $blinded && str_contains( $q, 'WHERE idempotency_key =' ) ) {
					$blinded = true;
					return $q . ' AND 1 = 0';
				}
				return $q;
			}
		);

		$result = $this->service->create( $request );

		$this->assertTrue( $blinded, 'early lookup was bypassed' );
		$this->assertTrue( $result->replayed );
		$this->assertSame( $winner->id, $result->booking->id );
		$this->assertSame( 1, $this->booking_count() );
		$this->assertSame( $seats, $this->seats_reserved( $departure->id ), 'loser rolled back its seat reservation' );
	}

	public function test_database_rejects_duplicate_key_directly(): void {
		$departure = $this->make_departure( $this->make_tour(), 10 );
		$booking   = $this->service->create( $this->request( $departure ) )->booking;

		$wpdb = Db::wpdb();
		$wpdb->suppress_errors( true );
		$copy = (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Db::table( 'bookings' ) . ' WHERE id = %d', $booking->id ) );
		unset( $copy['id'] );
		$copy['booking_ref'] = 'TB-DIFFERENT';
		$this->assertFalse( $wpdb->insert( Db::table( 'bookings' ), $copy ) );
		$wpdb->suppress_errors( false );
	}
}
