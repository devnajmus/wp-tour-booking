<?php
/**
 * Compares our bookings with the supplier's view of our reservations, the backstop for
 * anything the event-driven path missed. `wp tour-booking supplier-reconcile [--fix]`
 * and an hourly job (with fixes).
 *
 *   supplier_unreachable  the supplier could not be read: nothing else is checked
 *   supplier_orphan       the supplier holds seats for us that no live booking needs
 *                         (local booking expired/cancelled, an old reference, or no
 *                         booking at all) -> released
 *   supplier_missing      a booking holds seats here, but the supplier has nothing under its
 *                         reference -> placed again (re-hold / confirm), or refused
 *   unsettled             local and supplier state disagree and a retry is not scheduled
 *                         -> converged now
 *   seat_mismatch         different seat counts (reported only: needs a person)
 *   supplier_stuck        paid, not confirmed by the supplier for hours (reported; retried)
 *   supplier_hold_cap     a pending booking reached the supplier's maximum hold time
 *
 * Fixes only ever use the normal convergence path, so they are as safe as the events.
 *
 * @package TourBooking
 */

namespace TourBooking\Supplier;

use TourBooking\Bookings\Booking;
use TourBooking\Bookings\BookingRepository;
use TourBooking\Bookings\BookingService;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Support\Db;
use TourBooking\Tours\Departure;

defined( 'ABSPATH' ) || exit;

final class SupplierReconciler {

	/** An unknown supplier reservation younger than this may belong to a request in flight. */
	public const ORPHAN_GRACE = 600;

	public function __construct(
		private SupplierBookings $bookings,
		private BookingRepository $repository,
		private BookingService $service,
	) {}

	/**
	 * @return array{problems: array<int,array{type:string,ref:string,detail:string,fixed:bool}>, checked: int}
	 */
	public function check( bool $fix = false ): array {
		$problems = array();
		$pull     = $this->bookings->sync()->pull( true );
		$response = $this->bookings->api()->holds( array( 'status' => 'active' ) );
		if ( ! $pull['ok'] || ! $response->ok() ) {
			return array(
				'problems' => array(
					array(
						'type'   => 'supplier_unreachable',
						'ref'    => '',
						'detail' => $pull['error'] ?? $response->describe(),
						'fixed'  => false,
					),
				),
				'checked'  => 0,
			);
		}

		$now    = $this->clock();
		$active = array();
		foreach ( (array) ( $response->body['holds'] ?? array() ) as $hold ) {
			if ( is_array( $hold ) && isset( $hold['agency_reference'] ) ) {
				$active[ (string) $hold['agency_reference'] ] = $hold;
			}
		}

		// 1. Supplier reservations nobody needs.
		foreach ( $active as $reference => $hold ) {
			$booking = $this->booking_for_reference( $reference );
			$current = $booking && $booking->supplier_reference === $reference;
			$needed  = $current && $booking->status->holds_seats();
			if ( $needed ) {
				if ( (int) $hold['seats'] !== $booking->seats ) {
					$problems[] = $this->problem( 'seat_mismatch', $booking->booking_ref, sprintf( 'supplier %d seats, booking %d', (int) $hold['seats'], $booking->seats ), false );
				}
				continue;
			}
			$age = $now - (int) strtotime( (string) ( $hold['created_at'] ?? '' ) );
			if ( ! $booking && $age < self::ORPHAN_GRACE ) {
				continue; // Possibly a hold request still on its way back to us.
			}
			$detail = $booking
				? sprintf( '%s booking, reference %s (%s)', $booking->status->value, $reference, $hold['status'] )
				: sprintf( 'no booking for reference %s (%s)', $reference, $hold['status'] );
			$fixed  = false;
			if ( $fix ) {
				if ( $current ) {
					$this->bookings->store()->mark_due( $booking->id, $this->service->now_utc() );
					$fixed = 'busy' !== $this->bookings->converge( $booking->id );
				} elseif ( 'held' === $hold['status'] ) {
					$fixed = $this->bookings->api()->release( $reference, SupplierApi::TIMEOUT_BACKGROUND )->ok();
				} else {
					$fixed = $this->bookings->api()->cancel_hold( (string) $hold['id'], $reference, SupplierApi::TIMEOUT_BACKGROUND )->ok();
				}
			}
			$problems[] = $this->problem( 'supplier_orphan', $booking ? $booking->booking_ref : $reference, $detail, $fixed );
		}

		// 2. Our bookings against the supplier.
		$checked = 0;
		foreach ( $this->bookings->store()->linked_bookings() as $booking ) {
			++$checked;
			$at_supplier = '' !== $booking->supplier_reference && isset( $active[ $booking->supplier_reference ] );
			$holding     = $booking->status->holds_seats();
			$secured     = in_array( $booking->supplier_state, array( Booking::SUPPLIER_HELD, Booking::SUPPLIER_CONFIRMED ), true );

			if ( $holding && $secured && ! $at_supplier ) {
				$fixed = false;
				if ( $fix ) {
					// Gone at the supplier (expired, cancelled by it): start a new reference.
					$this->bookings->store()->update(
						$booking->id,
						array(
							'supplier_state'      => Booking::SUPPLIER_NONE,
							'supplier_generation' => min( 255, $booking->supplier_generation + 1 ),
							'supplier_reference'  => '',
						),
						$booking->supplier_state
					);
					$fixed = 'busy' !== $this->bookings->converge( $booking->id );
				}
				$problems[] = $this->problem( 'supplier_missing', $booking->booking_ref, sprintf( '%s booking, supplier state %s', $booking->status->value, $booking->supplier_state ), $fixed );
				continue;
			}

			$settled = $holding
				? ( Booking::SUPPLIER_CONFIRMED === $booking->supplier_state ) === ( BookingStatus::Confirmed === $booking->status ) && $secured
				: ! in_array( $booking->supplier_state, array( Booking::SUPPLIER_REQUESTED, Booking::SUPPLIER_HELD, Booking::SUPPLIER_CONFIRMED ), true );
			if ( ! $settled && ! ( $booking->supplier_next_attempt_at && $booking->supplier_next_attempt_at > $this->service->now_utc() ) ) {
				$fixed = false;
				if ( $fix ) {
					$outcome = $this->bookings->converge( $booking->id );
					$fixed   = in_array( $outcome, array( 'done', 'rejected' ), true );
				}
				$problems[] = $this->problem( 'unsettled', $booking->booking_ref, sprintf( '%s booking, supplier state %s', $booking->status->value, $booking->supplier_state ), $fixed );
			}

			if ( in_array( $booking->supplier_flag, array( 'supplier_stuck', 'supplier_hold_cap' ), true ) && $holding ) {
				$problems[] = $this->problem( $booking->supplier_flag, $booking->booking_ref, $booking->supplier_error, false );
			}
		}

		// 3. Local departures on a supplier tour that the supplier does not know (data from
		// before the tour was mapped, or added by hand): selling them would bypass the
		// supplier's inventory. --fix closes them for new sales; their bookings are kept as
		// they are (closing a departure never cancels bookings) and stay listed as
		// unlinked_bookings until a person rebooks or cancels them.
		foreach ( $this->unlinked_departures() as $row ) {
			$label = sprintf( '%s %s (tour #%d)', (string) $row->start_date, substr( (string) $row->start_time, 0, 5 ), (int) $row->tour_id );
			if ( Departure::STATUS_SCHEDULED === $row->status ) {
				$problems[] = $this->problem(
					'unlinked_departure',
					'#' . (int) $row->id,
					sprintf( '%s is on a supplier tour but not known to the supplier; fix closes it for new sales', $label ),
					$fix && $this->close_unlinked( (int) $row->id )
				);
			}
			if ( (int) $row->active > 0 ) {
				$problems[] = $this->problem(
					'unlinked_bookings',
					'#' . (int) $row->id,
					sprintf( '%d active booking(s) on %s are not reserved at the supplier: rebook them on a supplier date or cancel them', (int) $row->active, $label ),
					false
				);
			}
		}

		return array(
			'problems' => $problems,
			'checked'  => $checked,
		);
	}

	/**
	 * Converge every supplier-linked booking now (setup, operators). Cheap for settled ones:
	 * no supplier call is made when nothing needs doing.
	 *
	 * @return array<string,int> outcome => count
	 */
	public function converge_all(): array {
		$outcomes = array();
		foreach ( $this->bookings->store()->linked_bookings() as $booking ) {
			$outcome              = $this->bookings->converge( $booking->id );
			$outcomes[ $outcome ] = ( $outcomes[ $outcome ] ?? 0 ) + 1;
		}
		return $outcomes;
	}

	/**
	 * Upcoming departures of supplier-mapped tours without a supplier link: scheduled ones, and closed ones that still have active bookings.
	 *
	 * @return array<int,object{id:string,tour_id:string,start_date:string,start_time:string,status:string,active:string}>
	 */
	private function unlinked_departures(): array {
		$tours = array_values( array_unique( $this->bookings->sync()->product_tours() ) );
		if ( ! $tours ) {
			return array();
		}
		$wpdb     = Db::wpdb();
		$in       = implode( ',', array_fill( 0, count( $tours ), '%d' ) );
		$holding  = BookingStatus::seat_holding_values();
		$statuses = implode( ',', array_fill( 0, count( $holding ), '%s' ) );
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT d.id, d.tour_id, d.start_date, d.start_time, d.status,
				        (SELECT COUNT(*) FROM " . Db::table( 'bookings' ) . " b WHERE b.departure_id = d.id AND b.status IN ({$statuses})) AS active
				 FROM " . Db::table( 'departures' ) . " d
				 WHERE d.tour_id IN ({$in}) AND d.supplier_departure_id IS NULL AND d.start_date >= %s
				 HAVING d.status = %s OR active > 0
				 ORDER BY d.start_date, d.start_time",
				...array_merge( $holding, $tours, array( $this->service->rules()->today(), Departure::STATUS_SCHEDULED ) )
			) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	private function close_unlinked( int $departure_id ): bool {
		$wpdb = Db::wpdb();
		return 1 === Db::execute(
			$wpdb->prepare(
				"UPDATE " . Db::table( 'departures' ) . " SET status = %s, updated_at = %s WHERE id = %d AND supplier_departure_id IS NULL AND status = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Departure::STATUS_CANCELLED,
				current_time( 'mysql', true ),
				$departure_id,
				Departure::STATUS_SCHEDULED
			)
		);
	}

	/** Our supplier references are "{booking_ref}-{generation}". */
	private function booking_for_reference( string $reference ): ?Booking {
		if ( ! preg_match( '/^(TB-[A-Z0-9]{9})-\d+$/', $reference, $m ) ) {
			return null;
		}
		return $this->repository->find_by_ref( $m[1] );
	}

	private function clock(): int {
		return $this->service->rules()->clock()->now()->getTimestamp();
	}

	/** @return array{type:string,ref:string,detail:string,fixed:bool} */
	private function problem( string $type, string $ref, string $detail, bool $fixed ): array {
		return compact( 'type', 'ref', 'detail', 'fixed' );
	}
}
