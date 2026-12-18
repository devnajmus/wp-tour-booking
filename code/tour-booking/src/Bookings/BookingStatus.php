<?php
/**
 * Booking lifecycle.
 *
 *   pending ──► confirmed
 *      │            │
 *      └──► cancelled ◄┘      (cancelled is terminal)
 *
 * pending and confirmed hold seats; cancelled does not.
 *
 * @package TourBooking
 */

namespace TourBooking\Bookings;

defined( 'ABSPATH' ) || exit;

enum BookingStatus: string {

	case Pending   = 'pending';
	case Confirmed = 'confirmed';
	case Cancelled = 'cancelled';

	/** @return BookingStatus[] */
	public function allowed_next(): array {
		return match ( $this ) {
			self::Pending   => array( self::Confirmed, self::Cancelled ),
			self::Confirmed => array( self::Cancelled ),
			self::Cancelled => array(),
		};
	}

	public function can_transition_to( self $to ): bool {
		return in_array( $to, $this->allowed_next(), true );
	}

	public function holds_seats(): bool {
		return self::Cancelled !== $this;
	}

	/** @return string[] Statuses from which $to is reachable (used in compare-and-swap UPDATEs). */
	public static function sources_of( self $to ): array {
		$sources = array();
		foreach ( self::cases() as $case ) {
			if ( $case->can_transition_to( $to ) ) {
				$sources[] = $case->value;
			}
		}
		return $sources;
	}

	/** @return string[] */
	public static function seat_holding_values(): array {
		return array( self::Pending->value, self::Confirmed->value );
	}

	public function label(): string {
		return match ( $this ) {
			self::Pending   => __( 'Pending', 'tour-booking' ),
			self::Confirmed => __( 'Confirmed', 'tour-booking' ),
			self::Cancelled => __( 'Cancelled', 'tour-booking' ),
		};
	}
}
