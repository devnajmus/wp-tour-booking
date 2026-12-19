<?php
/**
 * WooCommerce integration (Task 2): entry point and switches.
 *
 * WooCommerce is a SOFT dependency. Without it the plugin works exactly as in Task 0/1
 * (booking requests confirmed by an admin). With it:
 *   - order synchronisation (payments, refunds, cancellations -> bookings) is always on,
 *     so orders that contain bookings stay consistent even if payments are later turned off;
 *   - the paid booking flow (tour page -> cart -> checkout) is on when the `wptb_payments`
 *     option is set (the Docker setup sets it).
 *
 * Every seat change still goes through BookingService; nothing here writes seat counters.
 *
 * @package TourBooking
 */

namespace TourBooking\Commerce;

use TourBooking\Bookings\BookingRepository;
use TourBooking\Bookings\BookingService;
use TourBooking\Tours\DepartureRepository;

defined( 'ABSPATH' ) || exit;

final class Integration {

	public const OPTION_PAYMENTS = 'wptb_payments';

	private CartBridge $cart;
	private OrderSync $orders;
	private HoldSweeper $sweeper;
	private AccountEndpoint $account;
	private CustomerCancellation $cancellation;

	public function __construct(
		private BookingService $bookings,
		private BookingRepository $repository,
		private DepartureRepository $departures,
	) {
		$this->cart         = new CartBridge( $bookings, $repository, $departures );
		$this->orders       = new OrderSync( $bookings, $repository, $this->cart );
		$this->sweeper      = new HoldSweeper( $bookings );
		$this->cancellation = new CustomerCancellation( $bookings, $repository, $departures );
		$this->account      = new AccountEndpoint( $repository, $departures, $this->cancellation, $this->cart );
	}

	/** WooCommerce is loaded (its functions can be called). */
	public static function woocommerce_active(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_order' );
	}

	/** The paid booking flow is on: tour pages send customers to the WooCommerce checkout. */
	public static function payments_enabled(): bool {
		return self::woocommerce_active() && in_array( (string) get_option( self::OPTION_PAYMENTS, '' ), array( '1', 'yes' ), true );
	}

	public function register_hooks(): void {
		add_action( 'before_woocommerce_init', array( self::class, 'declare_compatibility' ) );

		// Prices are booking snapshots in the shop currency, so both must agree.
		add_filter( 'wptb_currency', static fn( $currency ) => self::woocommerce_active() ? get_woocommerce_currency() : $currency );

		// Bookings only ever enter a cart in the shop's checkout flow: require an account
		// for those orders so every paid booking has an owner who can manage it.
		add_filter( 'woocommerce_checkout_registration_required', array( $this->cart, 'require_account' ) );

		// The only product is hidden, so the shop page would be empty: "Browse store" / "Return
		// to shop" links (empty cart, expired hold) lead to the tours instead.
		add_filter(
			'woocommerce_get_shop_page_permalink',
			static function ( $url ) {
				$tours = get_post_type_archive_link( \TourBooking\Tours\TourPostType::POST_TYPE );
				return $tours ? $tours : $url;
			}
		);
		add_filter( 'woocommerce_return_to_shop_redirect', static fn( $url ) => wc_get_page_permalink( 'shop' ) );

		// Checkout block: a failed payment's Store API response carries no cart, so the order
		// summary would keep showing the 15-minute hold time although placing the order
		// extended the hold. The script asks for a fresh cart through WooCommerce's documented
		// extension-update endpoint; this registers the (no-op) server side of that call.
		add_action(
			'woocommerce_init',
			static function () {
				if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
					woocommerce_store_api_register_update_callback(
						array(
							'namespace' => 'tour-booking',
							'callback'  => static function () {},
						)
					);
				}
			}
		);
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_checkout_refresh' ) );

		TourProduct::register_hooks();
		$this->cart->register_hooks();
		$this->orders->register_hooks();
		$this->sweeper->register_hooks();
		$this->account->register_hooks();
	}

	public static function enqueue_checkout_refresh(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url() ) {
			return;
		}
		// Depends on the Checkout block's own scripts: with the classic checkout shortcode they
		// are not registered, so WordPress skips this script too.
		wp_enqueue_script(
			'wptb-checkout-refresh',
			WPTB_URL . 'assets/checkout-refresh.js',
			array( 'wp-data', 'wc-blocks-checkout' ),
			\TourBooking\Frontend\Templates::asset_version( 'assets/checkout-refresh.js' ),
			array( 'in_footer' => true )
		);
	}

	/** HPOS and Cart/Checkout blocks: this plugin uses only WooCommerce's CRUD and Store API hooks. */
	public static function declare_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', WPTB_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', WPTB_FILE, true );
		}
	}

	public function cart(): CartBridge {
		return $this->cart;
	}

	public function orders(): OrderSync {
		return $this->orders;
	}

	public function sweeper(): HoldSweeper {
		return $this->sweeper;
	}

	public function cancellation(): CustomerCancellation {
		return $this->cancellation;
	}

	public function account(): AccountEndpoint {
		return $this->account;
	}

	public function reconciler(): OrderReconciler {
		return new OrderReconciler( $this->bookings, $this->orders );
	}
}
