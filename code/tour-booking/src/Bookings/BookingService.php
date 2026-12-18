<?php
/**
 * The booking workflow. This is the ONLY place where seats move.
 *
 * Guarantees:
 *  - create(): booking row + seat reservation commit together or not at all.
 *  - Duplicate submissions (same idempotency key) never create a second booking,
 *    even when they arrive concurrently; identical replays return the original.
 *  - confirm()/cancel() are compare-and-swap transitions: repeated or concurrent
 *    calls change state - and release inventory - at most once.
 *  - Side effects (e-mails, hooks) run only after commit and can never undo it.
 *
 * @package TourBooking
 */

namespace TourBooking\Bookings;

use TourBooking\Support\DatabaseException;
use TourBooking\Support\Transaction;
use TourBooking\Tours\DepartureRepository;
use TourBooking\Tours\DepartureRules;
use TourBooking\Tours\TourPostType;

defined( 'ABSPATH' ) || exit;

final class BookingService {

	private const MAX_ATTEMPTS = 3;
	private const REF_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

	public function __construct(
		private BookingRepository $bookings,
		private DepartureRepository $departures,
		private DepartureRules $rules,
		private Transaction $transaction,
	) {}

	public function rules(): DepartureRules {
		return $this->rules;
	}

	/**
	 * @throws BookingException|ValidationException
	 */
	public function create( BookingRequest $request ): BookingResult {
		// Replay of an already-committed submission: answer before re-validating, so a
		// double-click after the last seat sold still shows the customer their booking.
		$existing = $this->bookings->find_by_idempotency_key( $request->idempotency_key );
		if ( $existing ) {
			return $this->replay( $existing, $request );
		}

		$departure = $this->departures->find( $request->departure_id );
		if ( ! $departure || ! TourPostType::is_bookable_tour( $departure->tour_id ) || ! $this->rules->is_bookable( $departure ) ) {
			throw BookingException::not_bookable();
		}
		if ( $request->seats > TourPostType::max_per_booking( $departure->tour_id ) ) {
			throw new ValidationException( array( 'seats' => 'over_limit' ) );
		}
		if ( $request->seats > $departure->seats_left() ) {
			throw BookingException::sold_out(); // Early, friendly; the guarded UPDATE is authoritative.
		}

		$unit_cents = (int) round( (float) TourPostType::price( $departure->tour_id ) * 100 );
		$row        = array(
			'idempotency_key' => $request->idempotency_key,
			'request_hash'    => $request->fingerprint(),
			'departure_id'    => $departure->id,
			'tour_id'         => $departure->tour_id,
			'user_id'         => $request->user_id,
			'customer_name'   => $request->name,
			'customer_email'  => $request->email,
			'customer_phone'  => $request->phone,
			'seats'           => $request->seats,
			'unit_price'      => self::money( $unit_cents ),
			'total'           => self::money( $unit_cents * $request->seats ),
			'currency'        => self::currency(),
			'notes'           => $request->notes,
		);

		for ( $attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++ ) {
			$row['booking_ref'] = self::generate_ref();
			try {
				$booking = $this->transaction->run(
					function () use ( $row, $request, $departure ): Booking {
						$id = $this->bookings->insert( $row );

						if ( ! $this->departures->reserve_seats( $departure->id, $request->seats, $this->rules->cutoff_local() ) ) {
							$fresh = $this->departures->find( $departure->id );
							throw ( $fresh && $this->rules->is_bookable( $fresh ) )
								? BookingException::sold_out()
								: BookingException::not_bookable();
						}

						$booking = $this->bookings->find( $id );
						if ( ! $booking ) {
							throw new DatabaseException( 'Inserted booking could not be read back.' );
						}

						/**
						 * Last step inside the transaction. Throwing here rolls back the booking
						 * AND the seat reservation (used by T3 to place a supplier hold).
						 */
						do_action( 'wptb_booking_before_commit', $booking, $request );

						return $booking;
					}
				);
			} catch ( DatabaseException $e ) {
				if ( $e->is_duplicate_key( 'idempotency_key' ) ) {
					// A concurrent request with the same key committed first.
					$winner = $this->bookings->find_by_idempotency_key( $request->idempotency_key );
					if ( $winner ) {
						return $this->replay( $winner, $request );
					}
				}
				if ( ( $e->is_duplicate_key( 'booking_ref' ) || $e->is_retryable() ) && $attempt < self::MAX_ATTEMPTS ) {
					continue;
				}
				self::log( 'create failed: ' . $e->getMessage() );
				throw BookingException::storage_failure( $e );
			}

			$this->after_commit( 'wptb_booking_created', $booking );
			return new BookingResult( $booking, false );
		}

		throw BookingException::storage_failure( new \RuntimeException( 'Retries exhausted' ) );
	}

	/**
	 * pending -> confirmed. Confirming twice is a no-op; confirming a cancelled booking
	 * is refused (its seats were already released).
	 *
	 * @throws BookingException
	 */
	public function confirm( int $booking_id ): TransitionResult {
		$booking = $this->bookings->find( $booking_id ) ?? throw BookingException::not_found();

		if ( BookingStatus::Confirmed === $booking->status ) {
			return new TransitionResult( $booking, false );
		}
		if ( ! $booking->status->can_transition_to( BookingStatus::Confirmed ) ) {
			throw BookingException::invalid_transition( $booking->status, BookingStatus::Confirmed );
		}

		$changed = $this->with_retry(
			fn() => $this->transaction->run(
				fn() => $this->bookings->transition(
					$booking_id,
					BookingStatus::sources_of( BookingStatus::Confirmed ),
					BookingStatus::Confirmed,
					array( 'confirmed_at' => current_time( 'mysql', true ) )
				)
			)
		);

		$fresh = $this->bookings->find( $booking_id ) ?? throw BookingException::not_found();
		if ( ! $changed ) {
			// Lost a race: fine if someone else confirmed, an error if it was cancelled meanwhile.
			if ( BookingStatus::Confirmed === $fresh->status ) {
				return new TransitionResult( $fresh, false );
			}
			throw BookingException::invalid_transition( $fresh->status, BookingStatus::Confirmed );
		}

		$this->after_commit( 'wptb_booking_confirmed', $fresh );
		return new TransitionResult( $fresh, true );
	}

	/**
	 * pending|confirmed -> cancelled, releasing seats exactly once.
	 *
	 * @throws BookingException
	 */
	public function cancel( int $booking_id ): TransitionResult {
		$booking = $this->bookings->find( $booking_id ) ?? throw BookingException::not_found();

		if ( ! $booking->status->can_transition_to( BookingStatus::Cancelled ) ) {
			return new TransitionResult( $booking, false ); // Already cancelled: no-op, no release.
		}

		$changed = $this->with_retry(
			fn() => $this->transaction->run(
				function () use ( $booking ): bool {
					// Compare-and-swap: only the caller that flips the status releases seats.
					$won = $this->bookings->transition(
						$booking->id,
						BookingStatus::sources_of( BookingStatus::Cancelled ),
						BookingStatus::Cancelled,
						array( 'cancelled_at' => current_time( 'mysql', true ) )
					);
					if ( ! $won ) {
						return false;
					}
					if ( ! $this->departures->release_seats( $booking->departure_id, $booking->seats ) ) {
						// Counter would go negative: refuse and roll the status change back.
						self::log( sprintf( 'release refused for booking #%d (departure #%d)', $booking->id, $booking->departure_id ) );
						throw BookingException::inventory_integrity( $booking->id );
					}
					return true;
				}
			)
		);

		$fresh = $this->bookings->find( $booking_id ) ?? throw BookingException::not_found();
		if ( $changed ) {
			$this->after_commit( 'wptb_booking_cancelled', $fresh );
		}
		return new TransitionResult( $fresh, $changed );
	}

	public function find( int $booking_id ): ?Booking {
		return $this->bookings->find( $booking_id );
	}

	public function find_by_ref( string $ref ): ?Booking {
		return $this->bookings->find_by_ref( $ref );
	}

	private function replay( Booking $existing, BookingRequest $request ): BookingResult {
		if ( ! hash_equals( $existing->request_hash, $request->fingerprint() ) ) {
			// Never reveal someone else's booking to a request that doesn't match it.
			throw BookingException::duplicate_conflict();
		}
		return new BookingResult( $existing, true );
	}

	/**
	 * Retry a unit of work on deadlock / lock-wait timeout.
	 *
	 * @template T
	 * @param callable():T $work
	 * @return T
	 */
	private function with_retry( callable $work ) {
		for ( $attempt = 1; ; $attempt++ ) {
			try {
				return $work();
			} catch ( DatabaseException $e ) {
				if ( $e->is_retryable() && $attempt < self::MAX_ATTEMPTS ) {
					continue;
				}
				self::log( 'transition failed: ' . $e->getMessage() );
				throw BookingException::storage_failure( $e );
			}
		}
	}

	/** Post-commit side effects. A failing listener must never surface as a booking failure. */
	private function after_commit( string $hook, Booking $booking ): void {
		try {
			do_action( $hook, $booking );
		} catch ( \Throwable $e ) {
			self::log( "{$hook} listener failed: " . $e->getMessage() );
		}
	}

	public static function generate_ref(): string {
		$ref = 'TB-';
		$max = strlen( self::REF_ALPHABET ) - 1;
		for ( $i = 0; $i < 9; $i++ ) {
			$ref .= self::REF_ALPHABET[ random_int( 0, $max ) ];
		}
		return $ref;
	}

	public static function currency(): string {
		$currency = strtoupper( (string) apply_filters( 'wptb_currency', get_option( 'wptb_currency', 'USD' ) ) );
		return preg_match( '/^[A-Z]{3}$/', $currency ) ? $currency : 'USD';
	}

	private static function money( int $cents ): string {
		return number_format( $cents / 100, 2, '.', '' );
	}

	private static function log( string $message ): void {
		error_log( '[tour-booking] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		do_action( 'wptb_log', $message );
	}
}
