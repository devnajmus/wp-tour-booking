<?php
/**
 * A customer cancels their own booking from My Account.
 *
 * Policy (agreed for Task 2):
 *  - an unpaid hold or a pending booking can always be cancelled;
 *  - a paid (confirmed) booking can be cancelled until `wptb_customer_cancel_cutoff_hours`
 *    (default 48) before departure, site timezone, with a FULL automatic refund.
 *
 * Money safety:
 *  - the cancellation is BookingService's compare-and-swap, so of any number of
 *    concurrent requests exactly one cancels (and releases seats);
 *  - only that winner may refund, and it must also win claim_refund() (refund_state
 *    none -> requested), so a booking is never refunded twice;
 *  - if the gateway refund fails, the booking STAYS cancelled (seats are not re-held),
 *    refund_state becomes `failed`, the order gets a note and the admin an e-mail.
 *
 * Ownership is checked by the caller (AccountEndpoint) AND here: user_id must match.
 *
 * @package TourBooking
 */

namespace TourBooking\Commerce;

use TourBooking\Bookings\Booking;
use TourBooking\Bookings\BookingException;
use TourBooking\Bookings\BookingRepository;
use TourBooking\Bookings\BookingService;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Tours\DepartureRepository;

defined( 'ABSPATH' ) || exit;

final class CustomerCancellation {

	public const DEFAULT_CUTOFF_HOURS = 48;

	public function __construct(
		private BookingService $bookings,
		private BookingRepository $repository,
		private DepartureRepository $departures,
	) {}

	public function cutoff_hours(): int {
		return max( 0, (int) apply_filters( 'wptb_customer_cancel_cutoff_hours', (int) get_option( 'wptb_customer_cancel_cutoff_hours', self::DEFAULT_CUTOFF_HOURS ) ) );
	}

	/** @return string|null Why the customer may not cancel, or null if they may. */
	public function refusal( Booking $booking ): ?string {
		if ( in_array( $booking->status, array( BookingStatus::Held, BookingStatus::Pending ), true ) ) {
			return null;
		}
		if ( BookingStatus::Confirmed !== $booking->status ) {
			return 'not_cancellable';
		}
		$departure = $this->departures->find( $booking->departure_id );
		if ( ! $departure ) {
			return 'not_cancellable';
		}
		$deadline = $departure->starts_at()->modify( '-' . $this->cutoff_hours() . ' hours' );
		return $this->bookings->rules()->clock()->now() < $deadline ? null : 'too_late';
	}

	/** Latest moment (site timezone) a confirmed booking can be cancelled by the customer. */
	public function deadline( Booking $booking ): ?\DateTimeImmutable {
		$departure = $this->departures->find( $booking->departure_id );
		return $departure ? $departure->starts_at()->modify( '-' . $this->cutoff_hours() . ' hours' ) : null;
	}

	/**
	 * @return array{status:string, reason?:string, refund?:string}
	 *         status: cancelled | refused | noop
	 * @throws BookingException not_found when the booking is not this user's.
	 */
	public function cancel_for_customer( int $booking_id, int $user_id ): array {
		$booking = $this->repository->find( $booking_id );
		if ( ! $booking || $user_id <= 0 || $booking->user_id !== $user_id ) {
			throw BookingException::not_found();
		}
		$refusal = $this->refusal( $booking );
		if ( null !== $refusal ) {
			return array(
				'status' => BookingStatus::Cancelled === $booking->status ? 'noop' : 'refused',
				'reason' => $refusal,
			);
		}

		$was_paid = BookingStatus::Confirmed === $booking->status && null !== $booking->order_id;
		$result   = $this->bookings->cancel( $booking->id, 'customer' );
		if ( ! $result->changed ) {
			return array( 'status' => 'noop' ); // Someone else (a parallel request) cancelled it first.
		}
		if ( ! $was_paid ) {
			return array( 'status' => 'cancelled' );
		}
		return array(
			'status' => 'cancelled',
			'refund' => $this->refund_once( $result->booking ),
		);
	}

	/**
	 * Refund a cancelled paid booking exactly once (compare-and-swap on refund_state).
	 *
	 * @param string $why Who or what cancelled it, for the refund reason and notes:
	 *                    'customer' (self-cancel) or 'supplier' (the tour operator refused).
	 * @return string The booking's refund state afterwards (done | failed | requested).
	 */
	public function refund_once( Booking $booking, string $why = 'customer' ): string {
		if ( ! $this->repository->claim_refund( $booking->id ) ) {
			$fresh = $this->repository->find( $booking->id );
			return $fresh ? $fresh->refund_state : Booking::REFUND_FAILED;
		}

		$order = $booking->order_id ? wc_get_order( $booking->order_id ) : null;
		if ( ! $order ) {
			return $this->refund_failed( $booking, null, 'order not found', $why );
		}

		$item     = $booking->order_item_id ? $order->get_item( $booking->order_item_id ) : null;
		$line     = $item ? (float) $item->get_total() - (float) $order->get_total_refunded_for_item( $booking->order_item_id ) : (float) $booking->total;
		$amount   = min( $line, (float) $booking->total, (float) $order->get_remaining_refund_amount() );
		$amount   = round( max( 0.0, $amount ), wc_get_price_decimals() );
		if ( $amount <= 0 ) {
			$this->repository->set_refund_state( $booking->id, Booking::REFUND_DONE, null, Booking::REFUND_REQUESTED );
			return Booking::REFUND_DONE;
		}

		$args = array(
			'amount'         => wc_format_decimal( $amount, wc_get_price_decimals() ),
			/* translators: %s: booking reference */
			'reason'         => 'supplier' === $why
				/* translators: %s: booking reference */
				? sprintf( __( 'Booking %s could not be confirmed by the tour operator', 'tour-booking' ), $booking->booking_ref )
				/* translators: %s: booking reference */
				: sprintf( __( 'Booking %s cancelled by the customer', 'tour-booking' ), $booking->booking_ref ),
			'order_id'       => $order->get_id(),
			'refund_payment' => true,
			'restock_items'  => false,
		);
		if ( $item ) {
			$args['line_items'] = array(
				$booking->order_item_id => array(
					'qty'          => 1,
					'refund_total' => wc_format_decimal( $amount, wc_get_price_decimals() ),
				),
			);
		}

		try {
			$refund = wc_create_refund( $args );
		} catch ( \Throwable $e ) {
			$refund = new \WP_Error( 'wptb_refund_exception', $e->getMessage() );
		}
		if ( is_wp_error( $refund ) ) {
			return $this->refund_failed( $booking, $order, $refund->get_error_message(), $why );
		}

		$this->repository->set_refund_state( $booking->id, Booking::REFUND_DONE, (int) $refund->get_id(), Booking::REFUND_REQUESTED );
		return Booking::REFUND_DONE;
	}

	private function refund_failed( Booking $booking, ?\WC_Order $order, string $error, string $why = 'customer' ): string {
		$this->repository->set_refund_state( $booking->id, Booking::REFUND_FAILED, null, Booking::REFUND_REQUESTED );
		$message = sprintf(
			'supplier' === $why
				/* translators: 1: booking reference, 2: amount, 3: error */
				? __( 'Booking %1$s could not be confirmed by the tour operator and was cancelled, but the automatic refund of %2$s failed: %3$s. Refund the customer manually.', 'tour-booking' )
				/* translators: 1: booking reference, 2: amount, 3: error */
				: __( 'Booking %1$s was cancelled by the customer, but the automatic refund of %2$s failed: %3$s. Refund the customer manually.', 'tour-booking' ),
			$booking->booking_ref,
			\TourBooking\Support\Format::money( $booking->total, $booking->currency ),
			rtrim( trim( $error ), '. ' ) // Gateway messages often end in a full stop; the sentence adds its own.
		);
		if ( $order ) {
			$order->add_order_note( $message );
		}
		BookingService::log( 'refund failed: ' . $message );
		if ( apply_filters( 'wptb_send_emails', true ) ) {
			wp_mail(
				(string) get_option( 'admin_email' ),
				/* translators: %s: booking reference */
				sprintf( __( 'Action needed: refund failed for booking %s', 'tour-booking' ), $booking->booking_ref ),
				$message . ( $order ? "\n\n" . $order->get_edit_order_url() : '' )
			);
		}
		return Booking::REFUND_FAILED;
	}
}
