<?php
/**
 * Task 2 booking lifecycle at the service level (no WooCommerce needed), the schema
 * upgrade, and a static guard that the order code stays HPOS-safe.
 */

namespace TourBooking\Tests;

use TourBooking\Bookings\BookingRequest;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Install\Schema;
use TourBooking\Support\Db;

final class LifecycleTest extends TestCase {

	private function cart_request( $departure, array $overrides = array() ): BookingRequest {
		return BookingRequest::for_cart(
			array_merge(
				array(
					'idempotency_key' => wp_generate_uuid4(),
					'departure_id'    => (string) $departure->id,
					'seats'           => '2',
				),
				$overrides
			),
			null,
			$overrides['token'] ?? 'tok_ABCDEFGH12345678'
		);
	}

	private function lapse( int $booking_id ): void {
		Db::wpdb()->update( Db::table( 'bookings' ), array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'id' => $booking_id ) );
	}

	public function test_state_machine_for_the_paid_flow(): void {
		$this->assertTrue( BookingStatus::Held->can_transition_to( BookingStatus::Confirmed ) );
		$this->assertTrue( BookingStatus::Held->can_transition_to( BookingStatus::Expired ) );
		$this->assertTrue( BookingStatus::Held->can_transition_to( BookingStatus::Pending ) );
		$this->assertTrue( BookingStatus::Expired->can_transition_to( BookingStatus::Confirmed ) );
		$this->assertFalse( BookingStatus::Expired->can_transition_to( BookingStatus::Cancelled ) );
		$this->assertFalse( BookingStatus::Confirmed->can_transition_to( BookingStatus::Held ) );
		$this->assertFalse( BookingStatus::Cancelled->can_transition_to( BookingStatus::Confirmed ) );
		$this->assertSame( array( 'held', 'pending', 'confirmed' ), BookingStatus::seat_holding_values() );
	}

	public function test_expire_releases_once_and_only_after_the_hold_lapsed(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$booking   = $this->service->hold( $this->cart_request( $departure ) )->booking;

		$this->assertFalse( $this->service->expire( $booking->id ), 'Not lapsed yet.' );
		$this->lapse( $booking->id );
		$this->assertTrue( $this->service->expire( $booking->id ) );
		$this->assertFalse( $this->service->expire( $booking->id ) );
		$this->assertSame( 0, $this->seats_reserved( $departure->id ) );
		$this->assertSame( 'expired', $this->repository->find( $booking->id )->cancel_reason );
		$this->assertCount( 0, $this->mails, 'Holds and expiries send no e-mails.' );
	}

	public function test_mark_paid_is_idempotent_and_refuses_cancelled_bookings(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$booking   = $this->service->hold( $this->cart_request( $departure ) )->booking;

		$this->assertTrue( $this->service->mark_paid( $booking->id )->changed );
		$this->assertFalse( $this->service->mark_paid( $booking->id )->changed );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );

		$other = $this->service->hold( $this->cart_request( $departure ) )->booking;
		$this->service->cancel( $other->id, 'customer' );
		$this->assertBookingError( 'invalid_transition', fn() => $this->service->mark_paid( $other->id ) );
	}

	public function test_a_paid_hold_cannot_be_confirmed_by_the_admin_button(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$booking   = $this->service->hold( $this->cart_request( $departure ) )->booking;
		$this->assertBookingError( 'invalid_transition', fn() => $this->service->confirm( $booking->id ) );
	}

	public function test_late_payment_reinstates_only_while_seats_exist(): void {
		$departure = $this->make_departure( $this->make_tour(), 2 );
		$booking   = $this->service->hold( $this->cart_request( $departure ) )->booking;
		$this->lapse( $booking->id );
		$this->service->expire( $booking->id );

		$this->service->create( $this->request( $departure, array( 'seats' => '1' ) ) );
		$this->assertBookingError( 'sold_out', fn() => $this->service->mark_paid( $booking->id ) );
		$this->assertSame( BookingStatus::Expired, $this->repository->find( $booking->id )->status );
		$this->assertSame( 1, $this->seats_reserved( $departure->id ), 'Failed reinstatement rolled back.' );
	}

	public function test_only_one_of_two_racing_transitions_wins(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$booking   = $this->service->hold( $this->cart_request( $departure ) )->booking;
		$this->lapse( $booking->id );

		// Payment and sweeper "at the same time": the stale view of the sweeper loses.
		$this->service->mark_paid( $booking->id );
		$this->assertFalse( $this->repository->expire_if_lapsed( $booking->id, gmdate( 'Y-m-d H:i:s' ) ) );
		$this->assertFalse( $this->service->expire( $booking->id ) );
		$this->assertSame( BookingStatus::Confirmed, $this->repository->find( $booking->id )->status );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
	}

	public function test_cart_fingerprint_is_bound_to_the_owner_token(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$key       = wp_generate_uuid4();
		$this->service->hold( $this->cart_request( $departure, array( 'idempotency_key' => $key ) ) );
		$this->assertBookingError(
			'duplicate_conflict',
			fn() => $this->service->hold( $this->cart_request( $departure, array( 'idempotency_key' => $key, 'token' => 'tok_SOMEONEELSE9999' ) ) )
		);
	}

	public function test_schema_upgrade_from_1_1_0_adds_the_payment_columns(): void {
		$wpdb    = Db::wpdb();
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . Db::table( 'bookings' ) ); // phpcs:ignore
		foreach ( array( 'order_id', 'order_item_id', 'expires_at', 'paid_at', 'cancel_reason', 'refund_state', 'refund_id', 'owner_token' ) as $column ) {
			$this->assertContains( $column, $columns );
		}
		$indexes = wp_list_pluck( $wpdb->get_results( 'SHOW INDEX FROM ' . Db::table( 'bookings' ) ), 'Key_name' ); // phpcs:ignore
		$this->assertContains( 'order_id', $indexes );
		$this->assertContains( 'status_expires', $indexes );
		$this->assertTrue( version_compare( Schema::VERSION, '1.2.0', '>=' ), 'later schemas keep the Task 2 columns' );
	}

	/**
	 * HPOS safety: order data must only be touched through WooCommerce's CRUD API. Fails if
	 * src/Commerce queries posts storage for orders (post functions fed an order variable,
	 * shop_order post types, WP_Query, or the posts/postmeta tables).
	 */
	public function test_order_code_never_uses_posts_storage(): void {
		$post_functions = array( 'get_post_meta', 'update_post_meta', 'add_post_meta', 'delete_post_meta', 'get_post', 'get_post_status', 'wp_update_post', 'wp_delete_post', 'wp_trash_post', 'get_post_field' );
		$violations     = array();
		foreach ( glob( WPTB_DIR . 'src/Commerce/*.php' ) as $file ) {
			$tokens = token_get_all( (string) file_get_contents( $file ) );
			$count  = count( $tokens );
			for ( $i = 0; $i < $count; $i++ ) {
				$token = $tokens[ $i ];
				if ( ! is_array( $token ) ) {
					continue;
				}
				[ $id, $text, $line ] = $token;
				$where                = basename( $file ) . ':' . $line;
				if ( T_CONSTANT_ENCAPSED_STRING === $id && preg_match( '/shop_order|postmeta/', $text ) ) {
					$violations[] = "{$where} {$text}";
				}
				if ( T_STRING === $id && 'WP_Query' === $text ) {
					$violations[] = "{$where} WP_Query";
				}
				if ( T_STRING === $id && in_array( $text, array( 'posts', 'postmeta' ), true ) && isset( $tokens[ $i - 1 ] ) && is_array( $tokens[ $i - 1 ] ) && T_OBJECT_OPERATOR === $tokens[ $i - 1 ][0] ) {
					$violations[] = "{$where} ->{$text}";
				}
				if ( T_STRING === $id && in_array( strtolower( $text ), $post_functions, true ) ) {
					// Collect the call's argument tokens and look for an order variable.
					$depth = 0;
					$args  = '';
					for ( $j = $i + 1; $j < $count; $j++ ) {
						$t = is_array( $tokens[ $j ] ) ? $tokens[ $j ][1] : $tokens[ $j ];
						$depth += ( '(' === $t ) - ( ')' === $t );
						$args  .= $t;
						if ( 0 === $depth && ')' === $t ) {
							break;
						}
					}
					if ( preg_match( '/\$\w*order|order_id/i', $args ) ) {
						$violations[] = "{$where} {$text}{$args}";
					}
				}
			}
		}
		$this->assertSame( array(), $violations, 'Use the WooCommerce CRUD API for orders: ' . implode( '; ', $violations ) );
	}
}
