<?php
/**
 * Expected business failures of the booking workflow. Each carries a stable
 * machine-readable code, mapped to a user-facing message by the UI layers.
 *
 * @package TourBooking
 */

namespace TourBooking\Bookings;

defined( 'ABSPATH' ) || exit;

class BookingException extends \RuntimeException {

	public const NOT_FOUND           = 'not_found';
	public const NOT_BOOKABLE        = 'not_bookable';
	public const SOLD_OUT            = 'sold_out';
	public const DUPLICATE_CONFLICT  = 'duplicate_conflict';
	public const INVALID_TRANSITION  = 'invalid_transition';
	public const INVENTORY_INTEGRITY = 'inventory_integrity';
	public const STORAGE_FAILURE     = 'storage_failure';
	public const VALIDATION          = 'validation';
	/** Task 3: the supplier refused the seats (another agency took them, or the departure closed). */
	public const SUPPLIER_SOLD_OUT = 'supplier_sold_out';
	/** Task 3: the supplier could not be reached or did not answer in time. Nothing is held. */
	public const SUPPLIER_UNAVAILABLE = 'supplier_unavailable';

	public function __construct( private string $error_code, string $message = '', ?\Throwable $previous = null ) {
		parent::__construct( '' !== $message ? $message : $error_code, 0, $previous );
	}

	public function error_code(): string {
		return $this->error_code;
	}

	public static function not_found(): self {
		return new self( self::NOT_FOUND, 'Booking not found.' );
	}

	public static function not_bookable(): self {
		return new self( self::NOT_BOOKABLE, 'This departure can no longer be booked.' );
	}

	public static function sold_out(): self {
		return new self( self::SOLD_OUT, 'Not enough seats left on this departure.' );
	}

	public static function duplicate_conflict(): self {
		return new self( self::DUPLICATE_CONFLICT, 'This form was already used for a different booking.' );
	}

	public static function invalid_transition( BookingStatus $from, BookingStatus $to ): self {
		return new self( self::INVALID_TRANSITION, sprintf( 'Cannot change a %s booking to %s.', $from->value, $to->value ) );
	}

	public static function inventory_integrity( int $booking_id ): self {
		return new self(
			self::INVENTORY_INTEGRITY,
			sprintf( 'Seat counter for booking #%d is inconsistent; nothing was changed. Run `wp tour-booking reconcile`.', $booking_id )
		);
	}

	public static function supplier_sold_out(): self {
		return new self( self::SUPPLIER_SOLD_OUT, 'The tour operator has no seats left for this departure.' );
	}

	public static function supplier_unavailable(): self {
		return new self( self::SUPPLIER_UNAVAILABLE, 'The tour operator could not be reached. Nothing was booked.' );
	}

	public static function storage_failure( \Throwable $previous ): self {
		return new self( self::STORAGE_FAILURE, 'The booking could not be saved. Please try again.', $previous );
	}
}
