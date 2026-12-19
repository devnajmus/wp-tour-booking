<?php
/**
 * Booking lifecycle.
 *
 *            paid (seats already held)
 *   held ─────────────────────────────► confirmed ──► cancelled (terminal)
 *    │  └─ offline payment ─► pending ─────┘   ▲            ▲
 *    │                          └──────────────┼────────────┘
 *    ├─ hold expired ─► expired ──(late payment, seats re-reserved)──┘
 *    └─ removed / order cancelled ─► cancelled
 *
 * held, pending and confirmed hold seats; expired and cancelled do not.
 *   - held:    in a cart or checkout, awaiting payment, with an expiry time (Task 2).
 *   - pending: awaiting a manual decision (Task 0 requests, offline payments).
 *   - expired: the hold ran out and its seats were released. Not terminal: a payment that
 *              arrives late may still confirm it, but only if the seats can be re-reserved.
 *   - cancelled is terminal.
 *
 * @package TourBooking
 */

namespace TourBooking\Bookings;

defined( 'ABSPATH' ) || exit;

enum BookingStatus: string {

	case Held      = 'held';
	case Pending   = 'pending';
	case Confirmed = 'confirmed';
	case Expired   = 'expired';
	case Cancelled = 'cancelled';

	/** @return BookingStatus[] */
	public function allowed_next(): array {
		return match ( $this ) {
			self::Held      => array( self::Confirmed, self::Pending, self::Expired, self::Cancelled ),
			self::Pending   => array( self::Confirmed, self::Cancelled ),
			self::Confirmed => array( self::Cancelled ),
			self::Expired   => array( self::Confirmed ),
			self::Cancelled => array(),
		};
	}

	public function can_transition_to( self $to ): bool {
		return in_array( $to, $this->allowed_next(), true );
	}

	public function holds_seats(): bool {
		return in_array( $this, array( self::Held, self::Pending, self::Confirmed ), true );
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
		$values = array();
		foreach ( self::cases() as $case ) {
			if ( $case->holds_seats() ) {
				$values[] = $case->value;
			}
		}
		return $values;
	}

	public function label(): string {
		return match ( $this ) {
			self::Held      => __( 'Awaiting payment', 'tour-booking' ),
			self::Pending   => __( 'Pending', 'tour-booking' ),
			self::Confirmed => __( 'Confirmed', 'tour-booking' ),
			self::Expired   => __( 'Expired', 'tour-booking' ),
			self::Cancelled => __( 'Cancelled', 'tour-booking' ),
		};
	}
}
