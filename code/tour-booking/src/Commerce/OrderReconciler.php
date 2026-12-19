<?php
/**
 * Safety net for booking <-> order consistency (`wp tour-booking reconcile`).
 *
 * Finds what the event handlers should have prevented, e.g. after a crash between a
 * payment and our hook, a database outage, or orders edited by other code:
 *   - paid_unconfirmed:   order paid, booking still held/pending (fix: confirm it)
 *   - paid_without_seats: order paid or flagged, booking expired/cancelled without refund
 *                         (report only: a human refunds or rebooks)
 *   - holding_closed:     booking holds seats but its order is cancelled/refunded/gone
 *                         (fix: cancel the booking, releasing the seats)
 *   - overdue_hold:       hold lapsed more than 2 minutes ago (sweeper not running?)
 *                         (fix: expire it)
 *   - refund_failed:      an automatic refund failed or never finished (report only)
 *   - refund_due:         paid after its seats were lost (report only)
 *
 * @package TourBooking
 */

namespace TourBooking\Commerce;

use TourBooking\Bookings\Booking;
use TourBooking\Bookings\BookingService;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Support\Db;

defined( 'ABSPATH' ) || exit;

final class OrderReconciler {

	public function __construct(
		private BookingService $bookings,
		private OrderSync $orders,
	) {}

	/** @return array<int,array{booking_id:int,booking_ref:string,order_id:int,problem:string,detail:string}> */
	public function problems(): array {
		$wpdb     = Db::wpdb();
		$table    = Db::table( 'bookings' );
		$rows     = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table}
				 WHERE ( order_id IS NOT NULL AND status IN (%s, %s, %s, %s, %s) )
				    OR refund_state IN (%s, %s, %s)
				    OR ( status = %s AND expires_at <= %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				BookingStatus::Held->value,
				BookingStatus::Pending->value,
				BookingStatus::Confirmed->value,
				BookingStatus::Expired->value,
				BookingStatus::Cancelled->value,
				Booking::REFUND_FAILED,
				Booking::REFUND_REQUESTED,
				Booking::REFUND_DUE,
				BookingStatus::Held->value,
				gmdate( 'Y-m-d H:i:s', strtotime( $this->bookings->now_utc() . ' UTC' ) - 120 )
			)
		);
		$problems = array();
		$overdue  = gmdate( 'Y-m-d H:i:s', strtotime( $this->bookings->now_utc() . ' UTC' ) - 120 );

		foreach ( $rows ?: array() as $row ) {
			$booking = Booking::from_row( $row );
			$order   = $booking->order_id ? wc_get_order( $booking->order_id ) : null;
			$add     = static function ( string $problem, string $detail ) use ( &$problems, $booking ): void {
				$problems[] = array(
					'booking_id'  => $booking->id,
					'booking_ref' => $booking->booking_ref,
					'order_id'    => (int) $booking->order_id,
					'problem'     => $problem,
					'detail'      => $detail,
				);
			};

			if ( Booking::REFUND_DUE === $booking->refund_state ) {
				$add( 'refund_due', 'paid after its seats were lost: refund or rebook, then refund the order' );
			} elseif ( in_array( $booking->refund_state, array( Booking::REFUND_FAILED, Booking::REFUND_REQUESTED ), true ) ) {
				$add( 'refund_failed', 'refund ' . $booking->refund_state . ': refund manually and mark it done' );
			}
			if ( BookingStatus::Held === $booking->status && null !== $booking->expires_at && $booking->expires_at <= $overdue && ! ( $order && $order->is_paid() ) ) {
				$add( 'overdue_hold', 'hold expired at ' . $booking->expires_at . ' UTC' );
			}
			if ( ! $booking->order_id ) {
				continue;
			}
			$paid = $order && ( $order->is_paid() || ! empty( $order->get_meta( OrderSync::UNAVAILABLE_META ) ) );

			if ( $order && $order->is_paid() && in_array( $booking->status, array( BookingStatus::Held, BookingStatus::Pending ), true ) ) {
				$add( 'paid_unconfirmed', 'order ' . $order->get_status() . ', booking ' . $booking->status->value );
			} elseif ( $paid && in_array( $booking->status, array( BookingStatus::Expired, BookingStatus::Cancelled ), true ) && Booking::REFUND_NONE === $booking->refund_state && (float) $order->get_total_refunded() + 0.005 < (float) $order->get_total() ) {
				$add( 'paid_without_seats', 'order ' . $order->get_status() . ', booking ' . $booking->status->value . ': refund or rebook' );
			} elseif ( $booking->status->holds_seats() && ( ! $order || $order->has_status( array( 'cancelled', 'refunded', 'trash' ) ) ) ) {
				$add( 'holding_closed', $order ? 'order ' . $order->get_status() : 'order missing' );
			}
		}
		return $problems;
	}

	/**
	 * Fix what can be fixed safely; the rest stays reported.
	 *
	 * @return array{fixed:int, reported:int}
	 */
	public function fix(): array {
		$fixed    = 0;
		$reported = 0;
		foreach ( $this->problems() as $problem ) {
			try {
				switch ( $problem['problem'] ) {
					case 'paid_unconfirmed':
						$order = wc_get_order( $problem['order_id'] );
						if ( $order ) {
							$this->orders->pay_order( $order );
							++$fixed;
						}
						break;
					case 'holding_closed':
						if ( $this->bookings->cancel( $problem['booking_id'], 'order_cancelled' )->changed ) {
							++$fixed;
						}
						break;
					case 'overdue_hold':
						if ( $this->bookings->expire( $problem['booking_id'] ) ) {
							++$fixed;
						}
						break;
					default:
						++$reported;
				}
			} catch ( \Throwable $e ) {
				++$reported;
				BookingService::log( 'reconcile fix failed for booking #' . $problem['booking_id'] . ': ' . $e->getMessage() );
			}
		}
		return array(
			'fixed'    => $fixed,
			'reported' => $reported,
		);
	}
}
