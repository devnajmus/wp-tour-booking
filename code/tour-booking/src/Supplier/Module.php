<?php
/**
 * Task 3 wiring: supplier availability synchronisation.
 *
 * Active only when a supplier is configured - the constants WPTB_SUPPLIER_URL,
 * WPTB_SUPPLIER_KEY and WPTB_SUPPLIER_PING_SECRET (the Docker setup defines them from
 * the credentials the mock supplier issues) - or when a test injects a client. Without
 * it, and for tours not mapped to a supplier product, everything behaves as in Tasks 0-2.
 *
 * @package TourBooking
 */

namespace TourBooking\Supplier;

use TourBooking\Bookings\Booking;
use TourBooking\Bookings\BookingRepository;
use TourBooking\Bookings\BookingService;
use TourBooking\Commerce\Integration;
use TourBooking\Tours\DepartureRepository;

defined( 'ABSPATH' ) || exit;

final class Module {

	private SupplierBookings $bookings;
	private AvailabilitySync $sync;
	private SupplierReconciler $reconciler;
	private SupplierWorker $worker;
	private ?PingController $ping = null;

	public static function configured(): bool {
		return defined( 'WPTB_SUPPLIER_URL' ) && defined( 'WPTB_SUPPLIER_KEY' )
			&& '' !== (string) constant( 'WPTB_SUPPLIER_URL' ) && '' !== (string) constant( 'WPTB_SUPPLIER_KEY' );
	}

	public static function http_client(): SupplierClient {
		return new HttpSupplierClient( (string) constant( 'WPTB_SUPPLIER_URL' ), (string) constant( 'WPTB_SUPPLIER_KEY' ) );
	}

	public static function ping_secret(): string {
		return defined( 'WPTB_SUPPLIER_PING_SECRET' ) ? (string) constant( 'WPTB_SUPPLIER_PING_SECRET' ) : '';
	}

	public function __construct(
		SupplierClient $client,
		private BookingService $service,
		BookingRepository $repository,
		DepartureRepository $departures,
		?Integration $commerce,
		string $ping_secret = '',
	) {
		$clock            = $service->rules()->clock();
		$api              = new SupplierApi( $client, new CircuitBreaker( static fn() => $clock->now()->getTimestamp() ) );
		$store            = new SupplierStore();
		$this->sync       = new AvailabilitySync( $api, $store, $departures, $service );
		$this->bookings   = new SupplierBookings( $api, $store, $this->sync, $service, $repository, $departures );
		$this->reconciler = new SupplierReconciler( $this->bookings, $repository, $service );
		$this->worker     = new SupplierWorker( $this->bookings, $this->reconciler, $service );
		if ( '' !== $ping_secret ) {
			$this->ping = new PingController( $this->sync, $ping_secret );
		}
		if ( $commerce ) {
			$cancellation = $commerce->cancellation();
			$this->bookings->set_refunder( static fn( Booking $booking ) => $cancellation->refund_once( $booking, 'supplier' ) );
		}
	}

	public function register_hooks(): void {
		$this->service->set_placement_guard( $this->bookings );

		add_action( 'wptb_booking_confirmed', array( $this->bookings, 'on_confirmed' ), 5 );
		add_action( 'wptb_booking_created', array( $this->bookings, 'queue' ), 5 );
		add_action( 'wptb_booking_cancelled', array( $this->bookings, 'queue' ), 5 );
		add_action( 'wptb_booking_expired', array( $this->bookings, 'queue' ), 5 );
		add_action( 'wptb_booking_awaiting_payment', array( $this->bookings, 'queue' ), 5 );
		add_filter( 'wptb_checkout_hold_problem', array( $this->bookings, 'checkout_problem' ), 10, 3 );
		add_filter( 'wptb_hold_lost_externally', array( $this->bookings, 'hold_lost' ), 10, 2 );
		add_filter( 'wptb_defer_booking_email', array( $this->bookings, 'defer_email' ), 10, 3 );
		add_filter( 'wptb_departure_supplier_managed', array( $this, 'is_managed' ), 10, 2 );
		add_filter( 'wptb_tour_supplier_managed', array( $this, 'sells_tour' ), 10, 2 );

		$this->worker->register_hooks();
		$this->ping?->register_hooks();
	}

	/** Undo register_hooks() (tests switch the supplier on and off). */
	public function unregister_hooks(): void {
		$this->service->set_placement_guard( null );
		remove_action( 'wptb_booking_confirmed', array( $this->bookings, 'on_confirmed' ), 5 );
		remove_action( 'wptb_booking_created', array( $this->bookings, 'queue' ), 5 );
		remove_action( 'wptb_booking_cancelled', array( $this->bookings, 'queue' ), 5 );
		remove_action( 'wptb_booking_expired', array( $this->bookings, 'queue' ), 5 );
		remove_action( 'wptb_booking_awaiting_payment', array( $this->bookings, 'queue' ), 5 );
		remove_filter( 'wptb_checkout_hold_problem', array( $this->bookings, 'checkout_problem' ), 10 );
		remove_filter( 'wptb_hold_lost_externally', array( $this->bookings, 'hold_lost' ), 10 );
		remove_filter( 'wptb_defer_booking_email', array( $this->bookings, 'defer_email' ), 10 );
		remove_filter( 'wptb_tour_supplier_managed', array( $this, 'sells_tour' ), 10 );
		remove_filter( 'wptb_departure_supplier_managed', array( $this, 'is_managed' ), 10 );
		remove_action( SupplierWorker::HOOK, array( $this->worker, 'run' ) );
		remove_action( SupplierWorker::RECONCILE_HOOK, array( $this->worker, 'reconcile' ) );
	}

	/** @param bool $managed */
	public function is_managed( $managed, $departure ) {
		return $managed || ( $departure instanceof \TourBooking\Tours\Departure && $departure->is_linked() );
	}

	/**
	 * Is this tour sold from the supplier's inventory (mapped to a supplier product)? Used for
	 * customer-facing texts: such bookings are confirmed by the supplier after payment.
	 *
	 * @param bool $managed
	 */
	public function sells_tour( $managed, $tour_id ): bool {
		return (bool) $managed || in_array( (int) $tour_id, $this->sync->product_tours(), true );
	}

	public function bookings(): SupplierBookings {
		return $this->bookings;
	}

	public function sync(): AvailabilitySync {
		return $this->sync;
	}

	public function reconciler(): SupplierReconciler {
		return $this->reconciler;
	}

	public function worker(): SupplierWorker {
		return $this->worker;
	}
}
