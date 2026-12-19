<?php
/**
 * Keeps the local departures of supplier-linked tours in step with the supplier.
 *
 *   - Every supplier response that concerns a departure carries its snapshot; it is
 *     applied straight away (apply()).
 *   - pull() reads the supplier's change feed from a cursor (versions only grow), applies
 *     every snapshot and stores the cursor. It runs every minute from the worker, and at
 *     once when the supplier pings us. Concurrent pulls coalesce: whoever holds the lock
 *     pulls, the others return - a ping during a pull is covered by that pull or the next.
 *   - A new supplier epoch (its store was reset) restarts the feed from zero and resets
 *     the stored versions, so a reset supplier can't be ignored as "older".
 *   - Departures of mapped products that we don't have yet are imported; an existing
 *     local departure in the same slot is linked instead (its seat-holding bookings are
 *     adopted: queued so the worker places them at the supplier).
 *
 * Tours are mapped to supplier products with the post meta `_wptb_supplier_product`.
 *
 * @package TourBooking
 */

namespace TourBooking\Supplier;

use TourBooking\Bookings\Booking;
use TourBooking\Bookings\BookingService;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Support\Db;
use TourBooking\Tours\DepartureRepository;

defined( 'ABSPATH' ) || exit;

final class AvailabilitySync {

	public const PRODUCT_META = '_wptb_supplier_product';
	public const OPTION       = 'wptb_supplier_sync';
	private const LOCK        = 'wptb_supplier_pull';
	private const PAGE        = 200;
	private const MAX_PAGES   = 25;

	/** @var array<string,int>|null product id => tour id */
	private ?array $products = null;

	public function __construct(
		private SupplierApi $api,
		private SupplierStore $store,
		private DepartureRepository $departures,
		private BookingService $bookings,
	) {}

	/**
	 * Apply the departure snapshot carried by a supplier response, if any.
	 */
	public function apply_from( SupplierResponse $response ): void {
		$snap = $response->departure();
		if ( $snap ) {
			$this->apply( $snap );
		}
	}

	/** @param array<string,mixed> $snap */
	public function apply( array $snap ): void {
		$state = $this->state();
		$epoch = (string) ( $snap['epoch'] ?? '' );
		if ( '' !== $state['epoch'] && '' !== $epoch && $epoch !== $state['epoch'] ) {
			// The supplier was reset: versions restarted. Let the next pull resynchronise
			// everything instead of mixing two version sequences.
			$this->save_state( array( 'resync' => 1 ) + $state );
			return;
		}
		$id = (string) ( $snap['id'] ?? '' );
		if ( '' === $id ) {
			return;
		}
		$local = $this->store->departure_id_for( $id );
		if ( null === $local ) {
			$local = $this->import( $snap );
		}
		if ( null === $local ) {
			return;
		}
		$before = $this->departures->find( $local );
		$this->store->apply_snapshot( $snap, $this->bookings->now_utc() );
		if ( $before && $before->is_scheduled() && 'open' !== ( $snap['status'] ?? '' ) ) {
			// The supplier closed the departure: every booking on it must be re-checked.
			foreach ( $this->store->holding_bookings_of( $local ) as $booking ) {
				$this->store->mark_due( $booking->id, $this->bookings->now_utc() );
			}
		}
	}

	/**
	 * Read the supplier's change feed and apply it.
	 *
	 * @param bool $full Start from the beginning (reconcile, setup) instead of the cursor.
	 * @return array{ok: bool, applied: int, skipped?: bool, error?: string}
	 */
	public function pull( bool $full = false ): array {
		$wpdb = Db::wpdb();
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::LOCK ) ) ) {
			return array(
				'ok'      => true,
				'applied' => 0,
				'skipped' => true,
			);
		}
		try {
			return $this->pull_locked( $full );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::LOCK ) );
		}
	}

	private function pull_locked( bool $full ): array {
		$state   = $this->state();
		$full    = $full || ! empty( $state['resync'] );
		$cursor  = $full ? 0 : $state['cursor'];
		$applied = 0;
		$reset   = false;
		for ( $page = 0; $page < self::MAX_PAGES; $page++ ) {
			$response = $this->api->departures(
				array(
					'changed_after' => $cursor,
					'limit'         => self::PAGE,
				)
			);
			if ( ! $response->ok() ) {
				return array(
					'ok'      => false,
					'applied' => $applied,
					'error'   => $response->describe(),
				);
			}
			$epoch = (string) ( $response->body['epoch'] ?? '' );
			if ( $epoch !== $state['epoch'] ) {
				$known          = '' !== $state['epoch'];
				$state['epoch'] = $epoch;
				$this->save_state( array( 'epoch' => $epoch ) );
				if ( $known ) {
					BookingService::log( 'supplier epoch changed: full resynchronisation' );
					$this->store->reset_versions();
					if ( ! $reset && $cursor > 0 ) {
						$reset  = true;
						$cursor = 0;
						continue; // Re-read the feed from the start of the new sequence.
					}
				}
			}
			foreach ( (array) ( $response->body['departures'] ?? array() ) as $snap ) {
				if ( is_array( $snap ) ) {
					$this->apply_with_epoch( $snap, $state['epoch'] );
					++$applied;
				}
			}
			$cursor = max( $cursor, (int) ( $response->body['next_cursor'] ?? $cursor ) );
			if ( empty( $response->body['has_more'] ) ) {
				break;
			}
		}
		$this->save_state(
			array(
				'epoch'     => $state['epoch'],
				'cursor'    => $cursor,
				'pulled_at' => $this->bookings->now_utc(),
				'resync'    => 0,
			)
		);
		return array(
			'ok'      => true,
			'applied' => $applied,
		);
	}

	/** apply(), with the epoch already established by the enclosing pull. */
	private function apply_with_epoch( array $snap, string $epoch ): void {
		$snap['epoch'] = $epoch;
		$state         = $this->state();
		if ( $state['epoch'] !== $epoch ) {
			$this->save_state( array( 'epoch' => $epoch ) + $state );
		}
		$this->apply( $snap );
	}

	/**
	 * Create or link the local departure for a supplier departure of a mapped product.
	 *
	 * @param array<string,mixed> $snap
	 * @return int|null Local departure id.
	 */
	private function import( array $snap ): ?int {
		$tour_id = $this->product_tours()[ (string) ( $snap['product_id'] ?? '' ) ] ?? 0;
		$date    = (string) ( $snap['start_date'] ?? '' );
		$time    = (string) ( $snap['start_time'] ?? '' );
		if ( ! $tour_id || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! preg_match( '/^\d{2}:\d{2}(:\d{2})?$/', $time ) ) {
			return null;
		}
		$time  = strlen( $time ) === 5 ? $time . ':00' : $time;
		$today = $this->bookings->rules()->clock()->now()->setTimezone( wp_timezone() )->format( 'Y-m-d' );
		if ( $date < $today ) {
			return null; // Nothing to sell; don't clutter the tour with past departures.
		}

		$existing = $this->departures->find_slot( $tour_id, $date, $time );
		if ( $existing ) {
			if ( $existing->is_linked() ) {
				return null; // Linked to a different supplier departure: leave it to an operator.
			}
			if ( ! $this->store->link( $existing->id, (string) $snap['id'] ) ) {
				return $this->store->departure_id_for( (string) $snap['id'] );
			}
			$this->adopt( $existing->id );
			return $existing->id;
		}

		try {
			$id = $this->departures->create( $tour_id, $date, $time, min( 65535, max( 0, (int) ( $snap['held_by_you'] ?? 0 ) + (int) ( $snap['available'] ?? 0 ) ) ) );
		} catch ( \Throwable $e ) {
			// Lost a race with a concurrent import of the same slot.
			$id = $this->departures->find_slot( $tour_id, $date, $time )?->id;
			if ( ! $id ) {
				return null;
			}
		}
		$this->store->link( $id, (string) $snap['id'] );
		return $this->store->departure_id_for( (string) $snap['id'] );
	}

	/**
	 * A departure that already had bookings is now sold from the supplier: queue its
	 * seat-holding bookings so the worker places them at the supplier. Confirmed ones are
	 * marked so confirming them there doesn't send the customer a second "confirmed" e-mail.
	 */
	public function adopt( int $departure_id ): int {
		$adopted = 0;
		foreach ( $this->store->holding_bookings_of( $departure_id ) as $booking ) {
			if ( Booking::SUPPLIER_NONE !== $booking->supplier_state ) {
				continue;
			}
			if ( BookingStatus::Confirmed === $booking->status ) {
				$this->store->update( $booking->id, array( 'supplier_flag' => 'adopted' ), Booking::SUPPLIER_NONE );
			}
			$this->store->mark_due( $booking->id, $this->bookings->now_utc() );
			++$adopted;
		}
		$this->store->refresh_capacity( $departure_id );
		return $adopted;
	}

	/** @return array<string,int> supplier product id => tour id */
	public function product_tours(): array {
		if ( null === $this->products ) {
			$wpdb           = Db::wpdb();
			$rows           = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT pm.meta_value AS product, pm.post_id AS tour FROM {$wpdb->postmeta} pm
					 JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					 WHERE pm.meta_key = %s AND pm.meta_value <> '' AND p.post_status <> 'trash'",
					self::PRODUCT_META
				)
			);
			$this->products = array();
			foreach ( $rows ?: array() as $row ) {
				$this->products[ (string) $row->product ] = (int) $row->tour;
			}
		}
		return $this->products;
	}

	public function forget_products(): void {
		$this->products = null;
	}

	/** @return array{epoch: string, cursor: int, pulled_at: string, resync: int} */
	public function state(): array {
		wp_cache_delete( self::OPTION, 'options' );
		$state = get_option( self::OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		return array(
			'epoch'     => (string) ( $state['epoch'] ?? '' ),
			'cursor'    => (int) ( $state['cursor'] ?? 0 ),
			'pulled_at' => (string) ( $state['pulled_at'] ?? '' ),
			'resync'    => (int) ( $state['resync'] ?? 0 ),
		);
	}

	/** @param array<string,mixed> $state */
	private function save_state( array $state ): void {
		update_option( self::OPTION, array_merge( $this->state(), $state ), false );
	}
}
