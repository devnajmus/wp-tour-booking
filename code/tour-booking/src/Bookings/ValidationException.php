<?php
/**
 * Invalid booking input. Holds per-field error codes.
 *
 * @package TourBooking
 */

namespace TourBooking\Bookings;

defined( 'ABSPATH' ) || exit;

final class ValidationException extends BookingException {

	/** @param array<string,string> $errors field => error code */
	public function __construct( private array $errors ) {
		parent::__construct( self::VALIDATION, 'Invalid booking details: ' . implode( ', ', array_keys( $errors ) ) );
	}

	/** @return array<string,string> */
	public function errors(): array {
		return $this->errors;
	}
}
