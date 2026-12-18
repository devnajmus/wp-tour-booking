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
use TourBooking\Tours\TourPostType;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	private static ?self $instance = null;

	private bool $booted = false;
	private DepartureRepository $departures;
	private BookingRepository $booking_repository;
	private DepartureRules $rules;
	private BookingService $bookings;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		$this->departures         = new DepartureRepository();
		$this->booking_repository = new BookingRepository();
		$this->rules              = new DepartureRules( new SystemClock() );
		$this->bookings           = new BookingService( $this->booking_repository, $this->departures, $this->rules, new Transaction() );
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
		}

		( new TourPostType() )->register_hooks();
		( new Mailer( $this->departures ) )->register_hooks();
		( new TourContent( $this->departures, $this->rules, $this->bookings ) )->register_hooks();
		( new TourCatalog( $this->departures, $this->rules ) )->register_hooks();
		( new TemplateLoader() )->register_hooks();
		( new BookingFormHandler( $this->bookings ) )->register_hooks();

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

	public function rules(): DepartureRules {
		return $this->rules;
	}

	public function reconciler(): Reconciler {
		return new Reconciler();
	}
}
