<?php
/**
 * The booking workflow. This is the ONLY place where seats move.
 *
 * Guarantees:
 *  - create()/hold(): booking row + seat reservation commit together or not at all.
 *  - Duplicate submissions (same idempotency key) never create a second booking,
 *    even when they arrive concurrently; identical replays return the original.
 *  - Every status change is a compare-and-swap transition: repeated or concurrent
 *    calls change state - and move inventory - at most once.
 *  - Side effects (e-mails, hooks, WooCommerce order updates) run only after commit and
 *    can never undo it.
 *
 * Task 2 adds the paid flow: hold() (seats held while the customer pays), mark_paid(),
 * expire() for holds that ran out, and a late payment that may reinstate an expired
 * hold only if its seats can still be re-reserved. Nothing here knows about
 * WooCommerce; the Commerce layer calls these methods.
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

	public const DEFAULT_HOLD_MINUTES          = 15;
	public const DEFAULT_CHECKOUT_HOLD_MINUTES = 60;

	/** Task 3: secures a newly placed booking with an external inventory owner (the supplier). */
	private ?PlacementGuard $guard = null;

	public function __construct(
		private BookingRepository $bookings,
		private DepartureRepository $departures,
		private DepartureRules $rules,
		private Transaction $transaction,
	) {}

	public function set_placement_guard( ?PlacementGuard $guard ): void {
		$this->guard = $guard;
	}

	public function rules(): DepartureRules {
		return $this->rules;
	}

	public function repository(): BookingRepository {
		return $this->bookings;
	}

	/**
	 * Task 0 booking request: created `pending`, holding seats until an admin decides.
	 *
	 * @throws BookingException|ValidationException
	 */
	public function create( BookingRequest $request ): BookingResult {
		return $this->place( $request, BookingStatus::Pending, null );
	}

	/**
	 * Paid flow (Task 2): created `held`, holding seats until expires_at while the customer
	 * pays. A hold that is not paid in time is released by expire().
	 *
	 * @throws BookingException|ValidationException
	 */
	public function hold( BookingRequest $request, ?int $minutes = null ): BookingResult {
		return $this->place( $request, BookingStatus::Held, $this->utc_after_minutes( $minutes ?? $this->hold_minutes() ) );
	}

	/**
	 * Wraps place_once() with targeted lazy expiry: if the departure looks sold out, holds
	 * on it that have already lapsed are released first and the booking is retried once.
	 * Stale holds therefore never turn a real customer away, even when cron is late.
	 */
	private function place( BookingRequest $request, BookingStatus $status, ?string $expires_at ): BookingResult {
		try {
			$result = $this->place_once( $request, $status, $expires_at );
		} catch ( BookingException $e ) {
			if ( BookingException::SOLD_OUT !== $e->error_code() || 0 === $this->expire_due( 50, $request->departure_id ) ) {
				throw $e;
			}
			$result = $this->place_once( $request, $status, $expires_at );
		}
		// Task 3: for a supplier-linked departure the local seats are only a mirror; the
		// booking stands only once the supplier holds the seats too (the guard throws and
		// cancels the local booking otherwise). Runs after the local commit, never inside it.
		return $this->guard ? $this->guard->secure( $result ) : $result;
	}

	private function place_once( BookingRequest $request, BookingStatus $status, ?string $expires_at ): BookingResult {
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
			'status'          => $status,
			'expires_at'      => $expires_at,
			'owner_token'     => $request->owner_token,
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
	 * Admin decision: pending -> confirmed. Confirming twice is a no-op; confirming a
	 * cancelled booking is refused (its seats were already released). An unpaid `held`
	 * booking cannot be confirmed by hand: it is confirmed by its payment (mark_paid()).
	 *
	 * @throws BookingException
	 */
	public function confirm( int $booking_id ): TransitionResult {
		$booking = $this->bookings->find( $booking_id ) ?? throw BookingException::not_found();

		if ( BookingStatus::Confirmed === $booking->status ) {
			return new TransitionResult( $booking, false );
		}
		if ( BookingStatus::Pending !== $booking->status ) {
			throw BookingException::invalid_transition( $booking->status, BookingStatus::Confirmed );
		}

		$changed = $this->with_retry(
			fn() => $this->transaction->run(
				fn() => $this->bookings->transition(
					$booking_id,
					array( BookingStatus::Pending->value ),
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
	 * The booking was paid for. Idempotent: duplicate or out-of-order payment events
	 * confirm it once (and send one e-mail).
	 *   - held | pending -> confirmed: the seats are already held.
	 *   - expired -> confirmed: a late payment. Allowed only if the seats can be
	 *     re-reserved right now, in the same transaction (guarded UPDATE).
	 *   - cancelled: refused.
	 *
	 * @throws BookingException sold_out / not_bookable when a late payment cannot get its
	 *         seats back; invalid_transition for a cancelled booking.
	 */
	public function mark_paid( int $booking_id ): TransitionResult {
		$booking = $this->bookings->find( $booking_id ) ?? throw BookingException::not_found();
		if ( BookingStatus::Confirmed === $booking->status ) {
			return new TransitionResult( $booking, false );
		}
		if ( BookingStatus::Cancelled === $booking->status ) {
			throw BookingException::invalid_transition( $booking->status, BookingStatus::Confirmed );
		}

		$now     = current_time( 'mysql', true );
		$changed = false;
		if ( $booking->status->holds_seats() ) {
			$changed = $this->with_retry(
				fn() => $this->transaction->run(
					fn() => $this->bookings->transition(
						$booking_id,
						array( BookingStatus::Held->value, BookingStatus::Pending->value ),
						BookingStatus::Confirmed,
						array(
							'confirmed_at' => $now,
							'paid_at'      => $now,
						)
					)
				)
			);
		}

		if ( ! $changed ) {
			$fresh = $this->bookings->find( $booking_id ) ?? throw BookingException::not_found();
			if ( BookingStatus::Confirmed === $fresh->status ) {
				return new TransitionResult( $fresh, false );
			}
			if ( BookingStatus::Expired !== $fresh->status ) {
				throw BookingException::invalid_transition( $fresh->status, BookingStatus::Confirmed );
			}
			// Expired (possibly a moment ago, by the sweeper): try to get the seats back.
			$changed = $this->with_retry(
				fn() => $this->transaction->run(
					function () use ( $fresh, $now ): bool {
						$won = $this->bookings->transition(
							$fresh->id,
							array( BookingStatus::Expired->value ),
							BookingStatus::Confirmed,
							array(
								'confirmed_at'  => $now,
								'paid_at'       => $now,
								'cancel_reason' => '',
							)
						);
						if ( ! $won ) {
							return false;
						}
						if ( ! $this->departures->reserve_seats( $fresh->departure_id, $fresh->seats, $this->rules->cutoff_local() ) ) {
							$departure = $this->departures->find( $fresh->departure_id );
							throw ( $departure && $this->rules->is_bookable( $departure ) )
								? BookingException::sold_out()
								: BookingException::not_bookable();
						}
						return true;
					}
				)
			);
			if ( ! $changed ) {
				$latest = $this->bookings->find( $booking_id ) ?? throw BookingException::not_found();
				if ( BookingStatus::Confirmed === $latest->status ) {
					return new TransitionResult( $latest, false );
				}
				throw BookingException::invalid_transition( $latest->status, BookingStatus::Confirmed );
			}
		}

		$fresh = $this->bookings->find( $booking_id ) ?? throw BookingException::not_found();
		$this->after_commit( 'wptb_booking_confirmed', $fresh );
		return new TransitionResult( $fresh, true );
	}

	/**
	 * held -> pending: the order is waiting for an offline payment (e.g. bank transfer).
	 * The booking stops expiring and waits for an admin, as in Task 0.
	 */
	public function mark_awaiting_payment( int $booking_id ): TransitionResult {
		$changed = $this->with_retry(
			fn() => $this->transaction->run(
				fn() => $this->bookings->transition( $booking_id, array( BookingStatus::Held->value ), BookingStatus::Pending )
			)
		);
		$fresh = $this->bookings->find( $booking_id ) ?? throw BookingException::not_found();
		if ( $changed ) {
			$this->after_commit( 'wptb_booking_awaiting_payment', $fresh );
		}
		return new TransitionResult( $fresh, $changed );
	}

	/**
	 * Release a hold whose time has run out: held -> expired, seats released exactly once.
	 * A no-op if the hold has not lapsed yet or the booking was paid meanwhile.
	 *
	 * @throws BookingException inventory_integrity if the counter would go negative.
	 */
	public function expire( int $booking_id ): bool {
		$booking = $this->bookings->find( $booking_id );
		if ( ! $booking || ! $booking->hold_lapsed( $this->now_utc() ) ) {
			return false;
		}
		$now     = $this->now_utc();
		$changed = $this->with_retry(
			fn() => $this->transaction->run(
				function () use ( $booking, $now ): bool {
					if ( ! $this->bookings->expire_if_lapsed( $booking->id, $now ) ) {
						return false;
					}
					if ( ! $this->departures->release_seats( $booking->departure_id, $booking->seats ) ) {
						self::log( sprintf( 'release refused for expiring booking #%d (departure #%d)', $booking->id, $booking->departure_id ) );
						throw BookingException::inventory_integrity( $booking->id );
					}
					return true;
				}
			)
		);
		if ( $changed ) {
			$fresh = $this->bookings->find( $booking_id );
			if ( $fresh ) {
				$this->after_commit( 'wptb_booking_expired', $fresh );
			}
		}
		return $changed;
	}

	/**
	 * Expire every lapsed hold (optionally on one departure). Listeners of
	 * `wptb_skip_hold_expiry` may veto a booking - the WooCommerce layer does so when the
	 * order was in fact paid, and confirms it instead (self-healing a missed payment hook).
	 *
	 * @return int Holds released.
	 */
	public function expire_due( int $limit = 100, ?int $departure_id = null ): int {
		$released = 0;
		foreach ( $this->bookings->due_holds( $this->now_utc(), $limit, $departure_id ) as $booking ) {
			try {
				if ( apply_filters( 'wptb_skip_hold_expiry', false, $booking ) ) {
					continue;
				}
				if ( $this->expire( $booking->id ) ) {
					++$released;
				}
			} catch ( \Throwable $e ) {
				self::log( sprintf( 'expiring booking #%d failed: %s', $booking->id, $e->getMessage() ) );
			}
		}
		return $released;
	}

	/**
	 * held|pending|confirmed -> cancelled, releasing seats exactly once.
	 *
	 * @param string $reason customer | admin | removed | order_cancelled | refunded | ...
	 * @throws BookingException
	 */
	public function cancel( int $booking_id, string $reason = 'admin' ): TransitionResult {
		$booking = $this->bookings->find( $booking_id ) ?? throw BookingException::not_found();

		if ( ! $booking->status->can_transition_to( BookingStatus::Cancelled ) ) {
			return new TransitionResult( $booking, false ); // Already cancelled or expired: no-op, no release.
		}
		$reason = substr( sanitize_key( $reason ), 0, 20 );

		$changed = $this->with_retry(
			fn() => $this->transaction->run(
				function () use ( $booking, $reason ): bool {
					// Compare-and-swap: only the caller that flips the status releases seats.
					$won = $this->bookings->transition(
						$booking->id,
						BookingStatus::sources_of( BookingStatus::Cancelled ),
						BookingStatus::Cancelled,
						array(
							'cancelled_at'  => current_time( 'mysql', true ),
							'cancel_reason' => $reason,
						)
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

	/**
	 * Link a live hold to an order and extend it for the payment step.
	 *
	 * @param int $previous_order_id An unpaid order the booking may be moved away from.
	 */
	public function attach_order( int $booking_id, int $order_id, int $order_item_id, int $previous_order_id = 0 ): bool {
		return $this->with_retry(
			fn() => $this->bookings->attach_order(
				$booking_id,
				$order_id,
				$order_item_id,
				$this->utc_after_minutes( $this->checkout_hold_minutes() ),
				$this->now_utc(),
				$previous_order_id
			)
		);
	}

	public function find( int $booking_id ): ?Booking {
		return $this->bookings->find( $booking_id );
	}

	public function find_by_ref( string $ref ): ?Booking {
		return $this->bookings->find_by_ref( $ref );
	}

	/** Minutes a new hold lasts (cart). Option `wptb_hold_minutes`, filter of the same name. */
	public function hold_minutes(): int {
		return max( 1, (int) apply_filters( 'wptb_hold_minutes', (int) get_option( 'wptb_hold_minutes', self::DEFAULT_HOLD_MINUTES ) ) );
	}

	/** Minutes a hold lasts once its order is placed (payment step, retries). */
	public function checkout_hold_minutes(): int {
		return max( 1, (int) apply_filters( 'wptb_checkout_hold_minutes', (int) get_option( 'wptb_checkout_hold_minutes', self::DEFAULT_CHECKOUT_HOLD_MINUTES ) ) );
	}

	/** "Now" in UTC from the injected clock, 'Y-m-d H:i:s' (matches the UTC datetime columns). */
	public function now_utc(): string {
		return $this->rules->clock()->now()->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	private function utc_after_minutes( int $minutes ): string {
		return $this->rules->clock()->now()->setTimezone( new \DateTimeZone( 'UTC' ) )->modify( '+' . $minutes . ' minutes' )->format( 'Y-m-d H:i:s' );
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

	public static function log( string $message ): void {
		error_log( '[tour-booking] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		do_action( 'wptb_log', $message );
	}
}
