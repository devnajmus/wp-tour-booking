<?php
/**
 * Composition root: builds the services once and registers hooks.
 *
 * @package TourBooking
 */

namespace TourBooking;

use TourBooking\Admin\BookingsPage;
use TourBooking\Admin\TourDetailsMetaBox;
use TourBooking\Bookings\BookingRepository;
use TourBooking\Bookings\BookingService;
use TourBooking\Bookings\Reconciler;
use TourBooking\Commerce\Integration;
use TourBooking\Frontend\Blocks;
use TourBooking\Frontend\BookingFormHandler;
use TourBooking\Frontend\TemplateLoader;
use TourBooking\Frontend\TourCatalog;
use TourBooking\Frontend\TourContent;
use TourBooking\Install\Activator;
use TourBooking\Install\Schema;
use TourBooking\Notifications\Mailer;
use TourBooking\Support\SystemClock;
use TourBooking\Support\Transaction;
use TourBooking\Tours\DepartureRepository;
use TourBooking\Tours\DepartureRules;
use TourBooking\Tours\TourLookup;
use TourBooking\Tours\TourPostType;
use TourBooking\Tours\TourSearch;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?self $instance = null;

	private bool $booted = false;
	private DepartureRepository $departures;
	private BookingRepository $booking_repository;
	private DepartureRules $rules;
	private BookingService $bookings;
	private TourSearch $search;
	private TourLookup $lookup;
	private ?Integration $commerce = null;
	private ?Supplier\Module $supplier = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		$this->departures         = new DepartureRepository();
		$this->booking_repository = new BookingRepository();
		$this->rules              = new DepartureRules( new SystemClock() );
		$this->bookings           = new BookingService( $this->booking_repository, $this->departures, $this->rules, new Transaction() );
		$this->lookup             = new TourLookup();
		$this->search             = new TourSearch( $this->departures, $this->rules, $this->lookup );
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		load_plugin_textdomain( 'tour-booking', false, dirname( plugin_basename( WPTB_FILE ) ) . '/languages' );

		if ( get_option( Schema::OPTION ) !== Schema::VERSION ) {
			Schema::install();
			Activator::grant_capabilities();
			TourLookup::schedule();
		}

		( new TourPostType() )->register_hooks();
		$this->search->register_hooks();
		$this->lookup->register_hooks();
		( new Mailer( $this->departures ) )->register_hooks();
		( new TourContent( $this->departures, $this->rules, $this->bookings ) )->register_hooks();
		$catalog = new TourCatalog( $this->departures, $this->rules, $this->search );
		$catalog->register_hooks();
		( new Blocks( $catalog, $this->search, $this->rules ) )->register_hooks();
		( new TemplateLoader() )->register_hooks();
		// Task 2: WooCommerce payments and My Account bookings (soft dependency).
		if ( Integration::woocommerce_active() ) {
			$this->commerce = new Integration( $this->bookings, $this->booking_repository, $this->departures );
			$this->commerce->register_hooks();
		}

		( new BookingFormHandler( $this->bookings, $this->commerce?->cart() ) )->register_hooks();

		// Task 3: supplier availability synchronisation (only when a supplier is configured).
		if ( Supplier\Module::configured() ) {
			$this->use_supplier( Supplier\Module::http_client(), Supplier\Module::ping_secret() );
		}

		if ( is_admin() ) {
			( new TourDetailsMetaBox( $this->departures, $this->rules ) )->register_hooks();
			( new BookingsPage( $this->bookings, $this->booking_repository ) )->register_hooks();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'tour-booking', new Cli\Commands( $this ) );
		}
	}

	public function bookings(): BookingService {
		return $this->bookings;
	}

	public function departures(): DepartureRepository {
		return $this->departures;
	}

	public function booking_repository(): BookingRepository {
		return $this->booking_repository;
	}

	public function lookup(): TourLookup {
		return $this->lookup;
	}

	public function search(): TourSearch {
		return $this->search;
	}

	public function rules(): DepartureRules {
		return $this->rules;
	}

	/** The WooCommerce integration, or null when WooCommerce is not active. */
	public function commerce(): ?Integration {
		return $this->commerce;
	}

	/**
	 * Switch the supplier synchronisation on with the given client (tests inject one).
	 * Replaces a previous supplier module, if any.
	 */
	public function use_supplier( Supplier\SupplierClient $client, string $ping_secret = '' ): Supplier\Module {
		$this->supplier?->unregister_hooks();
		$this->supplier = new Supplier\Module( $client, $this->bookings, $this->booking_repository, $this->departures, $this->commerce, $ping_secret );
		$this->supplier->register_hooks();
		return $this->supplier;
	}

	public function disable_supplier(): void {
		$this->supplier?->unregister_hooks();
		$this->supplier = null;
	}

	/** The supplier synchronisation, or null when no supplier is configured. */
	public function supplier(): ?Supplier\Module {
		return $this->supplier;
	}

	public function reconciler(): Reconciler {
		return new Reconciler();
	}
}
