<?php
/**
 * Bookings on supplier-linked departures: the ONE place that talks to the supplier about
 * a booking.
 *
 * Desired state. A booking's committed local status says what must exist at the supplier:
 *
 *     held / pending       a live supplier hold, outliving the local hold (+15 min)
 *     confirmed            a confirmed supplier booking
 *     expired / cancelled  nothing (the reference released, and closed for good)
 *
 * converge() compares that with supplier_state and makes the single next call to close
 * the gap, re-reading the booking before every step (up to a few steps per run). Every
 * call is idempotent (deterministic key per reference and action), every state change is
 * a compare-and-swap, and only the winner of a swap triggers side effects (e-mails,
 * refunds). A lease keeps one process per booking talking to the supplier at a time.
 * Because converge() works from state, not from events, anything missed - a crash between
 * a commit and a call, a lost response, a late payment - is found by the next run.
 *
 * Outcomes of a call:
 *   ok         record it, continue
 *   refused    definitive (sold out, closed, hold expired...): re-hold under a new
 *              reference when that can still help, otherwise refuse the booking
 *   transient  (timeout, 5xx, circuit open) retry later with the SAME key; never cancels
 *              or refunds anything. A paid booking stays confirmed ("confirming with the
 *              operator") and is flagged for a person after STUCK_AFTER.
 *
 * Inline (customer waiting): taking the hold (form / Pay now), extending it when the order
 * is placed, confirming it right after payment. Everything else - releases, cancellations,
 * extensions of pending bookings, adoption, retries - is queued for SupplierWorker.
 *
 * @package TourBooking
 */

namespace TourBooking\Supplier;

use TourBooking\Bookings\Booking;
use TourBooking\Bookings\BookingException;
use TourBooking\Bookings\BookingRepository;
use TourBooking\Bookings\BookingResult;
use TourBooking\Bookings\BookingService;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Bookings\PlacementGuard;
use TourBooking\Tours\Departure;
use TourBooking\Tours\DepartureRepository;

defined( 'ABSPATH' ) || exit;

final class SupplierBookings implements PlacementGuard {

	private const LEASE_SECONDS  = 30;
	private const STEPS          = 6;
	/** The supplier hold outlives the local hold by this much (covers sweep delay, late payment). */
	public const HOLD_MARGIN     = 900;
	/** Pending bookings (offline payment, Task 0 requests): hold length and renewal threshold. */
	public const PENDING_TTL     = 7200;
	public const PENDING_RENEW   = 1800;
	/** A paid booking the supplier has not confirmed after this long needs a person. */
	public const STUCK_AFTER     = 7200;
	private const BACKOFF        = array( 30, 60, 120, 300, 900, 1800 );
	private const BACKOFF_MAX    = 3600;
	private const MAX_GENERATION = 200;

	/** Refusal codes per call; anything else is treated as transient (fail safe). */
	private const CREATE_REFUSED = array( 'sold_out', 'departure_closed', 'departure_not_found' );

	/** @var callable(Booking):string|null Refunds a cancelled paid booking once; returns the refund state. */
	private $refunder = null;

	private int $inline_budget;
	private ?string $retry_at = null;

	public function __construct(
		private SupplierApi $api,
		private SupplierStore $store,
		private AvailabilitySync $sync,
		private BookingService $bookings,
		private BookingRepository $repository,
		private DepartureRepository $departures,
	) {
		// Supplier calls a single web request may make inline (after payment, an order can
		// confirm several bookings); the rest is queued. CLI (setup, operators) is unlimited.
		$this->inline_budget = ( defined( 'WP_CLI' ) && WP_CLI ) ? PHP_INT_MAX : 3;
	}

	/** @param callable(Booking):string|null $refunder */
	public function set_refunder( ?callable $refunder ): void {
		$this->refunder = $refunder;
	}

	public function api(): SupplierApi {
		return $this->api;
	}

	public function store(): SupplierStore {
		return $this->store;
	}

	public function sync(): AvailabilitySync {
		return $this->sync;
	}

	/* ---------------------------------------------------------------------------------
	 * Inline entry points.
	 * ------------------------------------------------------------------------------ */

	/**
	 * PlacementGuard: a booking was just placed (or a submission replayed). For a linked
	 * departure it stands only once the supplier holds the seats; otherwise the local
	 * booking is cancelled (seats released) and the customer told why.
	 */
	public function secure( BookingResult $result ): BookingResult {
		$booking = $result->booking;
		if ( ! $this->linked_departure( $booking ) ) {
			return $result;
		}
		if ( ! $booking->status->holds_seats() ) {
			if ( $result->replayed ) {
				$this->throw_for( $booking );
			}
			return $result;
		}
		if ( $this->secured( $booking ) ) {
			return $result;
		}

		$deadline = microtime( true ) + 2 * SupplierApi::TIMEOUT_INLINE + 1;
		for ( $try = 0; $try < 2; $try++ ) {
			$outcome = $this->converge( $booking->id, SupplierApi::TIMEOUT_INLINE );
			if ( 'busy' === $outcome ) {
				// The same submission is being secured by a parallel request (double click):
				// wait for its answer rather than sending a second one.
				while ( 'busy' === $outcome && microtime( true ) < $deadline ) {
					usleep( 200000 );
					$fresh = $this->repository->find( $booking->id );
					if ( ! $fresh || $this->secured( $fresh ) || ! $fresh->status->holds_seats() ) {
						break;
					}
					$outcome = $this->converge( $booking->id, SupplierApi::TIMEOUT_INLINE );
				}
			}
			$fresh = $this->repository->find( $booking->id ) ?? $booking;
			if ( $fresh->status->holds_seats() && $this->secured( $fresh ) ) {
				if ( ! $result->replayed && 'done' === $outcome ) {
					$this->after_commit( 'wptb_booking_supplier_held', $fresh );
				}
				return new BookingResult( $fresh, $result->replayed );
			}
			if ( ! $fresh->status->holds_seats() ) {
				$this->throw_for( $fresh );
			}
			if ( $this->api->breaker()->is_open() ) {
				break;
			}
		}

		// No answer we can trust. Give the seats back here, and release (and close) the
		// supplier reference in the background: if the hold was in fact created, it is
		// released; if the request is still in flight, the closed reference refuses it.
		$this->bookings->cancel( $booking->id, 'supplier_unavailable' );
		$this->store->mark_due( $booking->id, $this->bookings->now_utc() );
		throw BookingException::supplier_unavailable();
	}

	/**
	 * Place order (checkout): the local hold was just extended for the payment window; the
	 * supplier hold must cover it before any money moves. Returns a customer-facing
	 * problem, or null when the order may proceed.
	 */
	public function checkout_problem( $problem, $booking, string $line_name = '' ) {
		if ( null !== $problem || ! $booking instanceof Booking || ! $this->linked_departure( $booking ) ) {
			return $problem;
		}
		$this->converge( $booking->id, SupplierApi::TIMEOUT_INLINE );
		$fresh = $this->repository->find( $booking->id ) ?? $booking;
		if ( BookingStatus::Held === $fresh->status && Booking::SUPPLIER_HELD === $fresh->supplier_state && ! $this->needs_extend( $fresh ) ) {
			return null;
		}
		if ( ! $fresh->status->holds_seats() ) {
			/* translators: %s: tour and date */
			return sprintf( __( 'Sorry, the seats for %s were just sold by the tour operator, so they were removed from your order. Please choose another date.', 'tour-booking' ), $line_name );
		}
		// Unreachable or undecided: the seats stay held (until the hold runs out), the order
		// is not placed and no payment is taken. The worker keeps trying in the background.
		$this->store->mark_due( $booking->id, $this->bookings->now_utc() );
		return __( 'We could not reach the tour operator to secure your seats for payment. Your seats are still held - please try again in a minute. You have not been charged.', 'tour-booking' );
	}

	/** After a payment (or an admin confirmation): confirm at the supplier, inline if allowed. */
	public function on_confirmed( Booking $booking ): void {
		if ( ! $this->linked_departure( $booking ) ) {
			return;
		}
		if ( $this->inline_budget > 0 ) {
			--$this->inline_budget;
			$this->converge( $booking->id, SupplierApi::TIMEOUT_INLINE );
			return;
		}
		$this->store->mark_due( $booking->id, $this->bookings->now_utc() );
	}

	/** Any other change (cancelled, expired, awaiting payment, created): queue it. */
	public function queue( Booking $booking ): void {
		if ( ! $this->linked_departure( $booking ) ) {
			return;
		}
		$this->store->mark_due( $booking->id, $this->bookings->now_utc() );
		if ( ! $booking->status->holds_seats() ) {
			$this->store->refresh_capacity( $booking->departure_id );
		}
	}

	/** Cart line validity: a linked hold counts only while the supplier holds it. */
	public function hold_lost( $lost, $booking ) {
		if ( $lost || ! $booking instanceof Booking || ! $this->linked_departure( $booking ) ) {
			return $lost;
		}
		return Booking::SUPPLIER_HELD !== $booking->supplier_state;
	}

	/** E-mails about linked bookings wait for the supplier's answer (see Mailer). */
	public function defer_email( $defer, $booking, $event = '' ) {
		if ( $defer || ! $booking instanceof Booking ) {
			return $defer;
		}
		return null !== $this->linked_departure( $booking );
	}

	/* ---------------------------------------------------------------------------------
	 * Convergence.
	 * ------------------------------------------------------------------------------ */

	/**
	 * Move the supplier side of one booking towards its desired state.
	 *
	 * @return string done | retry | rejected | busy | skip
	 */
	public function converge( int $booking_id, float $timeout = SupplierApi::TIMEOUT_BACKGROUND ): string {
		$now = $this->bookings->now_utc();
		if ( ! $this->store->claim_lease( $booking_id, $now, self::utc( $this->now() + self::LEASE_SECONDS ) ) ) {
			return 'busy';
		}
		$status_seen = null;
		$next        = null;
		try {
			for ( $step = 0; $step < self::STEPS; $step++ ) {
				$booking = $this->repository->find( $booking_id );
				if ( ! $booking ) {
					return 'skip';
				}
				$status_seen = $booking->status->value;
				$departure   = $this->linked_departure( $booking );
				if ( ! $departure ) {
					return 'skip';
				}
				$this->retry_at = null;
				$result         = $this->step( $booking, $departure, $timeout );
				if ( 'continue' === $result ) {
					continue;
				}
				$fresh       = $this->repository->find( $booking_id ) ?? $booking;
				$status_seen = $fresh->status->value;
				if ( 'retry' === $result ) {
					$next = $this->retry_at;
					return 'retry';
				}
				if ( 'rejected' === $result ) {
					return 'rejected';
				}
				$next = $this->next_check( $fresh );
				return 'done';
			}
			$next = $now; // Still moving after several steps: look again soon.
			return 'retry';
		} finally {
			if ( null !== $status_seen ) {
				$this->store->finish( $booking_id, $status_seen, $next, $this->bookings->now_utc() );
			} else {
				$this->store->finish( $booking_id, '', null, $this->bookings->now_utc() );
			}
		}
	}

	/** @return string|null null when converged; continue | retry | rejected */
	private function step( Booking $b, Departure $departure, float $timeout ): ?string {
		$state = $b->supplier_state;
		switch ( self::target( $b ) ) {
			case 'release':
				if ( Booking::SUPPLIER_NONE === $state ) {
					// Nothing was ever sent under the current reference.
					$this->store->update( $b->id, array( 'supplier_state' => Booking::SUPPLIER_RELEASED ), Booking::SUPPLIER_NONE );
					return null;
				}
				if ( in_array( $state, array( Booking::SUPPLIER_REQUESTED, Booking::SUPPLIER_HELD ), true ) ) {
					return $this->release( $b, $timeout );
				}
				if ( Booking::SUPPLIER_CONFIRMED === $state ) {
					return $this->cancel( $b, $timeout );
				}
				return null; // released / rejected

			case 'hold':
				switch ( $state ) {
					case Booking::SUPPLIER_NONE:
					case Booking::SUPPLIER_REQUESTED:
						return $this->create( $b, $departure, $timeout );
					case Booking::SUPPLIER_HELD:
						return $this->needs_extend( $b ) ? $this->extend( $b, $timeout ) : null;
					case Booking::SUPPLIER_RELEASED:
						return $this->new_generation( $b );
					case Booking::SUPPLIER_REJECTED:
						return $this->refuse( $b, $b->supplier_error ?: 'rejected' );
				}
				return null;

			case 'confirm':
				switch ( $state ) {
					case Booking::SUPPLIER_CONFIRMED:
						return null;
					case Booking::SUPPLIER_HELD:
						return $this->confirm( $b, $timeout );
					case Booking::SUPPLIER_NONE:
					case Booking::SUPPLIER_REQUESTED:
						return $this->create( $b, $departure, $timeout );
					case Booking::SUPPLIER_RELEASED:
						return $this->new_generation( $b );
					case Booking::SUPPLIER_REJECTED:
						return $this->refuse( $b, $b->supplier_error ?: 'rejected' );
				}
				return null;
		}
		return null;
	}

	/** held|pending -> hold, confirmed -> confirm, anything else -> release. */
	public static function target( Booking $b ): string {
		return match ( $b->status ) {
			BookingStatus::Held, BookingStatus::Pending => 'hold',
			BookingStatus::Confirmed => 'confirm',
			default => 'release',
		};
	}

	private function create( Booking $b, Departure $departure, float $timeout ): string {
		$reference = '' !== $b->supplier_reference ? $b->supplier_reference : $b->booking_ref . '-' . $b->supplier_generation;
		if ( Booking::SUPPLIER_NONE === $b->supplier_state ) {
			// Record the intent BEFORE asking: from here on an unknown outcome is visible.
			if ( ! $this->store->update(
				$b->id,
				array(
					'supplier_state'     => Booking::SUPPLIER_REQUESTED,
					'supplier_reference' => $reference,
				),
				Booking::SUPPLIER_NONE
			) ) {
				return 'continue';
			}
			// Later compare-and-set updates (refuse, new_generation) must expect the state we
			// just wrote, not the one this step started from.
			$b = $this->repository->find( $b->id ) ?? $b;
		}
		$response = $this->api->create_hold( (string) $departure->supplier_departure_id, $b->seats, $reference, $timeout );
		$this->sync->apply_from( $response );

		if ( $response->ok() && $response->hold() ) {
			$hold      = $response->hold();
			$confirmed = 'confirmed' === ( $hold['status'] ?? '' );
			$this->store->update(
				$b->id,
				array(
					'supplier_state'           => $confirmed ? Booking::SUPPLIER_CONFIRMED : Booking::SUPPLIER_HELD,
					'supplier_hold_id'         => substr( (string) ( $hold['id'] ?? '' ), 0, 40 ),
					'supplier_hold_expires_at' => self::utc_from_iso( (string) ( $hold['expires_at'] ?? '' ) ),
					'supplier_attempts'        => 0,
					'supplier_error'           => '',
				),
				Booking::SUPPLIER_REQUESTED
			);
			return 'continue';
		}
		if ( $response->refused() ) {
			if ( 'reference_closed' === $response->error() ) {
				// This reference was released earlier (an abandoned attempt): use a new one.
				return $this->new_generation( $b );
			}
			if ( in_array( $response->error(), self::CREATE_REFUSED, true ) ) {
				return $this->refuse( $b, $response->error() );
			}
		}
		return $this->transient( $b, $response );
	}

	private function extend( Booking $b, float $timeout ): string {
		$until    = $this->desired_expiry( $b );
		$response = $this->api->extend_hold( (string) $b->supplier_hold_id, $b->supplier_reference, $until, $timeout );
		$this->sync->apply_from( $response );
		if ( $response->ok() && $response->hold() ) {
			$capped = ! empty( $response->body['capped'] );
			$fields = array(
				'supplier_hold_expires_at' => self::utc_from_iso( (string) ( $response->hold()['expires_at'] ?? '' ) ),
				'supplier_attempts'        => 0,
				'supplier_error'           => '',
			);
			if ( $capped ) {
				$fields['supplier_flag'] = 'supplier_hold_cap';
			}
			$this->store->update( $b->id, $fields, Booking::SUPPLIER_HELD );
			if ( $capped && 'supplier_hold_cap' !== $b->supplier_flag ) {
				$this->alert( $b, 'supplier_hold_cap' );
			}
			return $capped ? 'capped' : 'continue'; // Capped: as far as the supplier allows.
		}
		if ( $response->refused() && in_array( $response->error(), array( 'hold_expired', 'not_found' ), true ) ) {
			return $this->new_generation( $b ); // Lapsed at the supplier: hold again, if seats remain.
		}
		return $this->transient( $b, $response );
	}

	private function confirm( Booking $b, float $timeout ): string {
		$response = $this->api->confirm_hold( (string) $b->supplier_hold_id, $b->supplier_reference, $timeout );
		$this->sync->apply_from( $response );
		if ( $response->ok() ) {
			$won = $this->store->update(
				$b->id,
				array(
					'supplier_state'    => Booking::SUPPLIER_CONFIRMED,
					'supplier_attempts' => 0,
					'supplier_error'    => '',
					'supplier_flag'     => '',
				),
				Booking::SUPPLIER_HELD
			);
			if ( $won && 'adopted' !== $b->supplier_flag ) {
				$fresh = $this->repository->find( $b->id );
				if ( $fresh && BookingStatus::Confirmed === $fresh->status ) {
					$this->after_commit( 'wptb_booking_supplier_confirmed', $fresh );
				}
			}
			return 'continue';
		}
		if ( $response->refused() ) {
			if ( in_array( $response->error(), array( 'hold_expired', 'not_found' ), true ) ) {
				return $this->new_generation( $b ); // Hold lapsed (e.g. during an outage): re-hold, then confirm.
			}
			if ( 'departure_closed' === $response->error() ) {
				return $this->refuse( $b, 'departure_closed' );
			}
		}
		return $this->transient( $b, $response );
	}

	private function release( Booking $b, float $timeout ): string {
		$response = $this->api->release( $b->supplier_reference, $timeout );
		$this->sync->apply_from( $response );
		if ( $response->ok() ) {
			$this->store->update( $b->id, self::settled( Booking::SUPPLIER_RELEASED ), $b->supplier_state );
			return 'continue';
		}
		if ( $response->refused() && 'confirmed' === $response->error() ) {
			// It was confirmed after all (a confirm whose response was lost): cancel instead.
			$hold = $response->hold();
			$this->store->update(
				$b->id,
				array(
					'supplier_state'   => Booking::SUPPLIER_CONFIRMED,
					'supplier_hold_id' => $hold ? substr( (string) ( $hold['id'] ?? '' ), 0, 40 ) : $b->supplier_hold_id,
				),
				$b->supplier_state
			);
			return 'continue';
		}
		return $this->transient( $b, $response );
	}

	private function cancel( Booking $b, float $timeout ): string {
		$response = $this->api->cancel_hold( (string) $b->supplier_hold_id, $b->supplier_reference, $timeout );
		$this->sync->apply_from( $response );
		if ( $response->ok() || ( $response->refused() && 'not_found' === $response->error() ) ) {
			$this->store->update( $b->id, self::settled( Booking::SUPPLIER_RELEASED ), Booking::SUPPLIER_CONFIRMED );
			return 'continue';
		}
		return $this->transient( $b, $response );
	}

	/** Start over under a fresh reference (the old one is dead or closed at the supplier). */
	private function new_generation( Booking $b ): string {
		if ( $b->supplier_generation >= self::MAX_GENERATION ) {
			return $this->transient( $b, SupplierResponse::no_response( 'too many re-holds' ) );
		}
		$this->store->update(
			$b->id,
			array(
				'supplier_state'           => Booking::SUPPLIER_NONE,
				'supplier_generation'      => $b->supplier_generation + 1,
				'supplier_reference'       => '',
				'supplier_hold_expires_at' => null,
			),
			$b->supplier_state
		);
		return 'continue';
	}

	/**
	 * The supplier definitively refused the seats.
	 *   held (cart)     -> cancelled (supplier_sold_out): the checkout shows it; no e-mail.
	 *   pending         -> cancelled: never held -> supplier_sold_out (shown on screen);
	 *                      held before -> supplier_rejected + e-mail.
	 *   confirmed/paid  -> cancelled (supplier_rejected), automatic full refund (once),
	 *                      one customer e-mail and one admin alert.
	 */
	private function refuse( Booking $b, string $why ): string {
		$this->store->update(
			$b->id,
			array(
				'supplier_state' => Booking::SUPPLIER_REJECTED,
				'supplier_error' => substr( $why, 0, 190 ),
			),
			$b->supplier_state
		);
		$fresh = $this->repository->find( $b->id ) ?? $b;
		if ( ! $fresh->status->holds_seats() ) {
			return 'rejected';
		}
		$was_paid = BookingStatus::Confirmed === $fresh->status;
		$reason   = ( BookingStatus::Held === $fresh->status || ( BookingStatus::Pending === $fresh->status && null === $fresh->supplier_hold_id ) )
			? 'supplier_sold_out'
			: 'supplier_rejected';
		try {
			$result = $this->bookings->cancel( $fresh->id, $reason );
		} catch ( \Throwable $e ) {
			BookingService::log( sprintf( 'cancelling refused booking %s failed: %s', $fresh->booking_ref, $e->getMessage() ) );
			$this->retry_at = self::utc( $this->now() + self::BACKOFF[0] );
			return 'retry';
		}
		if ( ! $result->changed || 'supplier_rejected' !== $reason ) {
			return 'rejected';
		}
		$refund = Booking::REFUND_NONE;
		if ( $was_paid && $fresh->paid_at && $fresh->order_id && $this->refunder ) {
			try {
				$refund = (string) ( $this->refunder )( $result->booking );
			} catch ( \Throwable $e ) {
				BookingService::log( sprintf( 'refund for refused booking %s failed: %s', $fresh->booking_ref, $e->getMessage() ) );
				$refund = Booking::REFUND_FAILED;
			}
		}
		$final = $this->repository->find( $fresh->id ) ?? $result->booking;
		try {
			do_action( 'wptb_booking_supplier_rejected', $final, $refund, $why );
		} catch ( \Throwable $e ) {
			BookingService::log( 'wptb_booking_supplier_rejected listener failed: ' . $e->getMessage() );
		}
		return 'rejected';
	}

	/** Record a transient failure and schedule the retry (same key, backoff with jitter). */
	private function transient( Booking $b, SupplierResponse $response ): string {
		$attempts = $b->supplier_attempts + 1;
		$delay    = self::BACKOFF[ min( $attempts - 1, count( self::BACKOFF ) - 1 ) ];
		if ( $attempts > count( self::BACKOFF ) ) {
			$delay = self::BACKOFF_MAX;
		}
		$delay  = max( $delay, $response->retry_after );
		$delay  = (int) round( $delay * ( 0.9 + mt_rand( 0, 200 ) / 1000 ) );
		$fields = array(
			'supplier_attempts' => min( 65535, $attempts ),
			'supplier_error'    => substr( $response->describe(), 0, 190 ),
		);
		$stuck  = BookingStatus::Confirmed === $b->status
			&& Booking::SUPPLIER_CONFIRMED !== $b->supplier_state
			&& strtotime( ( $b->paid_at ?? $b->confirmed_at ?? $b->updated_at ) . ' UTC' ) < $this->now() - self::STUCK_AFTER;
		if ( $stuck && 'supplier_stuck' !== $b->supplier_flag ) {
			$fields['supplier_flag'] = 'supplier_stuck';
		}
		$this->store->update( $b->id, $fields );
		if ( $stuck && 'supplier_stuck' !== $b->supplier_flag ) {
			$this->alert( $b, 'supplier_stuck' );
		}
		$this->retry_at = self::utc( $this->now() + $delay );
		return 'retry';
	}

	/** When the worker should look at a converged booking again (null: only on events). */
	private function next_check( Booking $b ): ?string {
		if ( BookingStatus::Pending === $b->status && Booking::SUPPLIER_HELD === $b->supplier_state && $b->supplier_hold_expires_at ) {
			$expires = strtotime( $b->supplier_hold_expires_at . ' UTC' );
			$when    = 'supplier_hold_cap' === $b->supplier_flag ? $expires + 60 : $expires - self::PENDING_RENEW;
			return self::utc( max( $this->now() + 60, $when ) );
		}
		if ( BookingStatus::Held === $b->status && Booking::SUPPLIER_HELD === $b->supplier_state && $b->expires_at ) {
			// Normally an event (paid, expired) comes first; this is only a safety net.
			return self::utc( max( $this->now() + 60, strtotime( $b->expires_at . ' UTC' ) + 120 ) );
		}
		return null;
	}

	private function needs_extend( Booking $b ): bool {
		if ( ! $b->supplier_hold_expires_at ) {
			return true;
		}
		$expires = strtotime( $b->supplier_hold_expires_at . ' UTC' );
		if ( 'supplier_hold_cap' === $b->supplier_flag && $expires > $this->now() ) {
			return false; // The supplier won't extend further; a person was alerted.
		}
		return match ( $b->status ) {
			BookingStatus::Held    => $expires < $this->desired_expiry( $b ) - 60,
			BookingStatus::Pending => $expires < $this->now() + self::PENDING_RENEW,
			default                => false,
		};
	}

	/** Unix time the supplier hold should last until. */
	private function desired_expiry( Booking $b ): int {
		if ( BookingStatus::Held === $b->status && $b->expires_at ) {
			return strtotime( $b->expires_at . ' UTC' ) + self::HOLD_MARGIN;
		}
		// Rounded up to 5 minutes so retries within that window reuse the same idempotency key.
		return (int) ( ceil( ( $this->now() + self::PENDING_TTL ) / 300 ) * 300 );
	}

	/* ---------------------------------------------------------------------------------
	 * Helpers.
	 * ------------------------------------------------------------------------------ */

	/** The booking's departure if it is supplier-linked, else null. */
	public function linked_departure( Booking $booking ): ?Departure {
		$departure = $this->departures->find( $booking->departure_id );
		return $departure && $departure->is_linked() ? $departure : null;
	}

	private function secured( Booking $b ): bool {
		return in_array( $b->supplier_state, array( Booking::SUPPLIER_HELD, Booking::SUPPLIER_CONFIRMED ), true );
	}

	/** @throws BookingException */
	private function throw_for( Booking $b ): never {
		if ( 'supplier_unavailable' === $b->cancel_reason ) {
			throw BookingException::supplier_unavailable();
		}
		if ( str_starts_with( $b->cancel_reason, 'supplier_' ) ) {
			throw BookingException::supplier_sold_out();
		}
		throw BookingException::not_bookable();
	}

	/** @return array<string,scalar> */
	private static function settled( string $state ): array {
		return array(
			'supplier_state'    => $state,
			'supplier_attempts' => 0,
			'supplier_error'    => '',
			'supplier_flag'     => '',
		);
	}

	private function alert( Booking $b, string $kind ): void {
		$fresh = $this->repository->find( $b->id ) ?? $b;
		try {
			do_action( 'wptb_supplier_alert', $fresh, $kind );
		} catch ( \Throwable $e ) {
			BookingService::log( 'wptb_supplier_alert listener failed: ' . $e->getMessage() );
		}
	}

	private function after_commit( string $hook, Booking $booking ): void {
		try {
			do_action( $hook, $booking );
		} catch ( \Throwable $e ) {
			BookingService::log( "{$hook} listener failed: " . $e->getMessage() );
		}
	}

	private function now(): int {
		return $this->bookings->rules()->clock()->now()->getTimestamp();
	}

	public static function utc( int $timestamp ): string {
		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	private static function utc_from_iso( string $iso ): ?string {
		$ts = strtotime( $iso );
		return false === $ts ? null : self::utc( $ts );
	}
}
