<?php
/**
 * Validated booking input. Construction via from_input() guarantees every field is
 * well-formed; business rules (seats left, tour limits, cutoff) live in BookingService.
 *
 * Oversized or malformed values are rejected, never silently truncated.
 *
 * @package TourBooking
 */

namespace TourBooking\Bookings;

use TourBooking\Tours\TourPostType;

defined( 'ABSPATH' ) || exit;

final class BookingRequest {

	public const MAX_NAME  = 190;
	public const MAX_EMAIL = 190;
	public const MAX_PHONE = 40;
	public const MAX_NOTES = 1000;

	private const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

	private function __construct(
		public readonly int $departure_id,
		public readonly int $seats,
		public readonly string $name,
		public readonly string $email,
		public readonly string $phone,
		public readonly string $notes,
		public readonly string $idempotency_key,
		public readonly ?int $user_id,
		public readonly string $owner_token = '',
	) {}

	/**
	 * Request for a paid booking that goes through the WooCommerce cart (Task 2). Only the
	 * departure and travellers come from the form; contact details are collected at
	 * checkout. The owner token (the shopper's session, or account) replaces the e-mail in
	 * the fingerprint, so an idempotency key replayed from another session is a conflict.
	 *
	 * @param array<string,mixed> $input Unslashed input.
	 * @throws ValidationException
	 */
	public static function for_cart( array $input, ?int $user_id, string $owner_token, string $name = '', string $email = '' ): self {
		$errors = array();
		$str    = static function ( string $key ) use ( $input ): ?string {
			if ( ! array_key_exists( $key, $input ) ) {
				return '';
			}
			return is_scalar( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : null;
		};

		$key = $str( 'idempotency_key' );
		$key = null === $key ? '' : strtolower( $key );
		if ( ! preg_match( self::UUID_V4, $key ) ) {
			$errors['idempotency_key'] = 'invalid';
		}
		$departure = $str( 'departure_id' );
		if ( null === $departure || ! ctype_digit( $departure ) || (int) $departure < 1 ) {
			$errors['departure_id'] = 'required';
		}
		$seats = $str( 'seats' );
		if ( null === $seats || ! ctype_digit( $seats ) || (int) $seats < 1 || (int) $seats > TourPostType::HARD_MAX_PER_BOOKING ) {
			$errors['seats'] = 'invalid';
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{8,64}$/', $owner_token ) ) {
			$errors['owner'] = 'invalid';
		}
		if ( $errors ) {
			throw new ValidationException( $errors );
		}

		$email = sanitize_email( $email );
		return new self(
			(int) $departure,
			(int) $seats,
			mb_substr( sanitize_text_field( $name ), 0, self::MAX_NAME ),
			is_email( $email ) ? strtolower( $email ) : '',
			'',
			'',
			$key,
			$user_id && $user_id > 0 ? $user_id : null,
			$owner_token,
		);
	}

	/**
	 * @param array<string,mixed> $input Unslashed input (e.g. wp_unslash( $_POST )).
	 * @throws ValidationException
	 */
	public static function from_input( array $input, ?int $user_id = null ): self {
		$errors = array();
		$str    = static function ( string $key ) use ( $input ): ?string {
			if ( ! array_key_exists( $key, $input ) ) {
				return '';
			}
			// Arrays / objects where a scalar is expected (e.g. name[]=x) are malformed.
			return is_scalar( $input[ $key ] ) ? trim( (string) $input[ $key ] ) : null;
		};

		$key = $str( 'idempotency_key' );
		$key = null === $key ? '' : strtolower( $key );
		if ( ! preg_match( self::UUID_V4, $key ) ) {
			$errors['idempotency_key'] = 'invalid';
		}

		$departure = $str( 'departure_id' );
		if ( null === $departure || ! ctype_digit( $departure ) || (int) $departure < 1 ) {
			$errors['departure_id'] = 'required';
		}

		$seats = $str( 'seats' );
		if ( null === $seats || ! ctype_digit( $seats ) || (int) $seats < 1 || (int) $seats > TourPostType::HARD_MAX_PER_BOOKING ) {
			$errors['seats'] = 'invalid';
		}

		$name_raw = $str( 'name' );
		$name     = null === $name_raw ? '' : sanitize_text_field( $name_raw );
		if ( null === $name_raw || mb_strlen( $name_raw ) > self::MAX_NAME ) {
			$errors['name'] = 'too_long';
		} elseif ( mb_strlen( $name ) < 2 ) {
			$errors['name'] = 'required';
		}

		$email_raw = $str( 'email' );
		$email     = null === $email_raw ? '' : sanitize_email( $email_raw );
		if ( null === $email_raw || mb_strlen( $email_raw ) > self::MAX_EMAIL || ! is_email( $email ) || $email !== $email_raw ) {
			$errors['email'] = 'invalid';
		}

		$phone = $str( 'phone' );
		if ( null === $phone || mb_strlen( $phone ) > self::MAX_PHONE || ! preg_match( '/^[0-9+().\-\s]*$/', $phone ) ) {
			$errors['phone'] = 'invalid';
		}

		$notes_raw = $str( 'notes' );
		if ( null === $notes_raw || mb_strlen( $notes_raw ) > self::MAX_NOTES ) {
			$errors['notes'] = 'too_long';
		}

		if ( $errors ) {
			throw new ValidationException( $errors );
		}

		return new self(
			(int) $departure,
			(int) $seats,
			$name,
			strtolower( $email ),
			(string) $phone,
			sanitize_textarea_field( (string) $notes_raw ),
			$key,
			$user_id && $user_id > 0 ? $user_id : null,
		);
	}

	/**
	 * Fingerprint of what is being booked. An idempotency key may only be replayed
	 * with the same fingerprint; otherwise it is a conflict.
	 */
	public function fingerprint(): string {
		if ( '' !== $this->owner_token ) {
			return hash( 'sha256', $this->departure_id . '|' . $this->seats . '|owner:' . $this->owner_token );
		}
		return hash( 'sha256', $this->departure_id . '|' . $this->seats . '|' . $this->email );
	}
}
