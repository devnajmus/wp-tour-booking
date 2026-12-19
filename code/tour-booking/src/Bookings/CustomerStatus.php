<?php
/**
 * What a customer is told about a booking: one place for the status label and the
 * explanation, used by My Account (list and detail) and the order pages, so they never
 * contradict the booking's payment and refund state.
 *
 * The one case the plain booking status gets wrong is "paid without seats": the hold
 * expired, the payment arrived anyway and the departure had sold out. The booking is
 * `expired` (no seats), but the customer WAS charged and is owed (or has had) a refund.
 *
 * @package TourBooking
 */

namespace TourBooking\Bookings;

use TourBooking\Support\Format;

defined( 'ABSPATH' ) || exit;

final class CustomerStatus {

	/** The customer paid, but the booking has no seats: a refund is owed or was made. */
	public static function paid_without_seats( Booking $booking ): bool {
		return BookingStatus::Expired === $booking->status && Booking::REFUND_NONE !== $booking->refund_state;
	}

	/**
	 * Task 3: paid (or confirmed by us), but the tour operator has not confirmed the seats yet.
	 * Only bookings that were handed to a supplier have a supplier state other than 'none'.
	 */
	public static function awaiting_supplier( Booking $booking ): bool {
		return BookingStatus::Confirmed === $booking->status
			&& Booking::SUPPLIER_NONE !== $booking->supplier_state
			&& Booking::SUPPLIER_CONFIRMED !== $booking->supplier_state;
	}

	public static function label( Booking $booking ): string {
		if ( self::paid_without_seats( $booking ) ) {
			return Booking::REFUND_DONE === $booking->refund_state ? __( 'Refunded', 'tour-booking' ) : __( 'Refund due', 'tour-booking' );
		}
		if ( self::awaiting_supplier( $booking ) ) {
			return __( 'Confirming', 'tour-booking' );
		}
		return $booking->status->label();
	}

	/** CSS modifier for the status pill. */
	public static function css_class( Booking $booking ): string {
		if ( self::awaiting_supplier( $booking ) ) {
			return 'pending';
		}
		return self::paid_without_seats( $booking ) ? 'refund' : $booking->status->value;
	}

	/**
	 * The explanation shown with the booking, or null when the label says it all.
	 *
	 * @return array{type: string, text: string}|null type is info|success|error
	 */
	public static function message( Booking $booking ): ?array {
		$amount = Format::money( $booking->total, $booking->currency );
		if ( self::awaiting_supplier( $booking ) ) {
			return array(
				'type' => 'info',
				'text' => $booking->paid_at
					? __( 'Payment received - we are confirming your seats with the tour operator. You will get an e-mail as soon as they are confirmed.', 'tour-booking' )
					: __( 'We are confirming your seats with the tour operator. You will get an e-mail as soon as they are confirmed.', 'tour-booking' ),
			);
		}
		switch ( $booking->status ) {
			case BookingStatus::Held:
				if ( ! $booking->expires_at ) {
					return null;
				}
				return array(
					'type' => 'info',
					/* translators: %s: date and time */
					'text' => sprintf( __( 'Awaiting payment. Your seats are held until %s; after that they are released.', 'tour-booking' ), (string) get_date_from_gmt( $booking->expires_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ),
				);
			case BookingStatus::Pending:
				return array(
					'type' => 'info',
					'text' => __( 'Your seats are held while we wait for your payment to arrive.', 'tour-booking' ),
				);
			case BookingStatus::Expired:
				if ( Booking::REFUND_DONE === $booking->refund_state ) {
					return array(
						'type' => 'info',
						/* translators: %s: amount */
						'text' => sprintf( __( 'Your payment arrived after your seat hold had expired, and the departure had sold out in the meantime, so we could not confirm these seats. Your payment of %s was refunded to your original payment method.', 'tour-booking' ), $amount ),
					);
				}
				if ( self::paid_without_seats( $booking ) ) {
					return array(
						'type' => 'error',
						/* translators: %s: amount */
						'text' => sprintf( __( 'We received your payment, but it arrived after your seat hold had expired, and the departure had sold out in the meantime, so we could not confirm these seats. You will get a full refund of %s; our team is handling it and will contact you.', 'tour-booking' ), $amount ),
					);
				}
				return array(
					'type' => 'error',
					'text' => __( 'This seat hold expired before payment, so the seats were released. You were not charged.', 'tour-booking' ),
				);
			case BookingStatus::Cancelled:
				$text = 'supplier_rejected' === $booking->cancel_reason
					? __( 'The tour operator could not confirm these seats, so this booking was cancelled.', 'tour-booking' )
					: __( 'This booking was cancelled.', 'tour-booking' );
				if ( Booking::REFUND_DONE === $booking->refund_state ) {
					$text .= ' ' . __( 'A refund was issued to your original payment method.', 'tour-booking' );
				} elseif ( in_array( $booking->refund_state, array( Booking::REFUND_FAILED, Booking::REFUND_REQUESTED, Booking::REFUND_DUE ), true ) ) {
					$text .= ' ' . __( 'Your refund is being processed by our team.', 'tour-booking' );
				}
				return array(
					'type' => 'error',
					'text' => $text,
				);
			default:
				return null;
		}
	}
}
