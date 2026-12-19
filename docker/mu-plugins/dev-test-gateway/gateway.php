<?php
/**
 * The local test gateway itself. Loaded ONLY by ../dev-test-gateway.php after its guard
 * (local/development environment AND WPTB_DEV_GATEWAY=1); never loaded on its own:
 * WordPress loads only top-level files from mu-plugins.
 *
 * @package TourBookingDev
 */

defined( 'ABSPATH' ) || exit;

const WPTB_DEV_GATEWAY_ID = 'wptb_test';

/** HMAC for the simulated webhook (keyed with the site's auth salt and the order key). */
function wptb_dev_gateway_signature( int $order_id, string $event ): string {
	$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
	$key   = $order ? $order->get_order_key() : '';
	return hash_hmac( 'sha256', $order_id . '|' . $event . '|' . $key, wp_salt( 'auth' ) );
}

/** Apply a simulated gateway event to an order (used by the webhook and the delayed card). */
function wptb_dev_gateway_apply_event( int $order_id, string $event ): bool {
	global $wpdb;
	// Like a real gateway's event handling: one event per order at a time, checked against the
	// stored order, so duplicate callbacks are recognised. Without this, every parallel "paid"
	// callback completes the payment again and WooCommerce e-mails the customer each time.
	// (The plugin does not rely on it: bookings are confirmed once either way.)
	$lock = 'wptb_dev_gateway_' . $order_id;
	if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
		return false;
	}
	try {
		$order = class_exists( \TourBooking\Commerce\OrderSync::class ) ? \TourBooking\Commerce\OrderSync::fresh_order( $order_id ) : wc_get_order( $order_id );
		if ( ! $order || WPTB_DEV_GATEWAY_ID !== $order->get_payment_method() ) {
			return false;
		}
		if ( 'paid' === $event ) {
			if ( $order->get_date_paid() ) {
				return true; // Already captured: a duplicate callback.
			}
			return (bool) $order->payment_complete( 'wptbtest_' . wp_generate_password( 12, false ) );
		}
		if ( 'failed' === $event ) {
			if ( $order->is_paid() || $order->get_date_paid() ) {
				return false;
			}
			return (bool) $order->update_status( 'failed', 'Test gateway: payment failed (simulated webhook).' );
		}
		return false;
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return;
		}

		final class WPTB_Dev_Test_Gateway extends WC_Payment_Gateway {

			public const CARD_OK      = '4242424242424242';
			public const CARD_DECLINE = '4000000000000002';
			public const CARD_DELAYED = '4000000000000341';

			public function __construct() {
				$this->id                 = WPTB_DEV_GATEWAY_ID;
				$this->method_title       = 'Test card (development only)';
				$this->method_description = 'Fake gateway for local development. Never use on a real site.';
				$this->has_fields         = true;
				$this->supports           = array( 'products', 'refunds' );
				$this->init_form_fields();
				$this->init_settings();
				$this->enabled     = $this->get_option( 'enabled', 'yes' );
				$this->title       = $this->get_option( 'title', 'Test card (development only)' );
				$this->description = 'No real money moves. Use 4242 4242 4242 4242 (success), 4000 0000 0000 0002 (declined) or 4000 0000 0000 0341 (confirmed later by a simulated webhook).';
				add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
			}

			public function init_form_fields() {
				$this->form_fields = array(
					'enabled' => array(
						'title'   => 'Enable',
						'type'    => 'checkbox',
						'label'   => 'Enable the development test gateway',
						'default' => 'yes',
					),
					'title'   => array(
						'title'   => 'Title',
						'type'    => 'text',
						'default' => 'Test card (development only)',
					),
				);
			}

			public function payment_fields() {
				echo '<p>' . esc_html( $this->description ) . '</p>';
				echo '<p class="form-row form-row-wide"><label for="wptb_test_card">Test card number</label>';
				echo '<input id="wptb_test_card" name="wptb_test_card" type="text" inputmode="numeric" autocomplete="off" value="" placeholder="4242 4242 4242 4242" class="input-text"></p>';
			}

			private static function card(): string {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce.
				$raw = isset( $_POST['wptb_test_card'] ) && is_scalar( $_POST['wptb_test_card'] ) ? (string) wp_unslash( $_POST['wptb_test_card'] ) : '';
				return preg_replace( '/\D/', '', $raw );
			}

			public function validate_fields() {
				if ( ! in_array( self::card(), array( self::CARD_OK, self::CARD_DECLINE, self::CARD_DELAYED ), true ) ) {
					wc_add_notice( 'Use one of the test card numbers shown.', 'error' );
					return false;
				}
				return true;
			}

			public function process_payment( $order_id ) {
				$order = wc_get_order( $order_id );
				$card  = self::card();

				if ( self::CARD_DECLINE === $card ) {
					$order->update_status( 'failed', 'Test gateway: card declined (4000 0000 0000 0002).' );
					wc_add_notice( 'Your card was declined (test card). You can try again.', 'error' );
					return array( 'result' => 'failure' );
				}

				if ( self::CARD_DELAYED === $card ) {
					$order->update_status( 'pending', 'Test gateway: awaiting confirmation (simulated asynchronous webhook).' );
					$delay = max( 1, (int) get_option( 'wptb_dev_gateway_delay', 60 ) );
					if ( function_exists( 'as_schedule_single_action' ) ) {
						as_schedule_single_action( time() + $delay, 'wptb_dev_gateway_webhook', array( (int) $order_id, 'paid' ), 'tour-booking-dev' );
					}
					if ( WC()->cart ) {
						WC()->cart->empty_cart();
					}
					return array(
						'result'   => 'success',
						'redirect' => $this->get_return_url( $order ),
					);
				}

				if ( self::CARD_OK !== $card ) {
					wc_add_notice( 'Use one of the test card numbers shown.', 'error' );
					return array( 'result' => 'failure' );
				}

				$order->payment_complete( 'wptbtest_' . wp_generate_password( 12, false ) );
				if ( WC()->cart ) {
					WC()->cart->empty_cart();
				}
				return array(
					'result'   => 'success',
					'redirect' => $this->get_return_url( $order ),
				);
			}

			public function process_refund( $order_id, $amount = null, $reason = '' ) {
				if ( get_option( 'wptb_dev_gateway_fail_refunds' ) ) {
					return new WP_Error( 'wptb_test_refund_failed', 'Test gateway: refunds are switched off (option wptb_dev_gateway_fail_refunds).' );
				}
				$order = wc_get_order( $order_id );
				if ( $order ) {
					$order->add_order_note( sprintf( 'Test gateway: refunded %s.', wc_price( (float) $amount, array( 'currency' => $order->get_currency() ) ) ) );
				}
				return true;
			}
		}

		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) {
				$gateways[] = 'WPTB_Dev_Test_Gateway';
				return $gateways;
			}
		);
	},
	11
);

// Delayed confirmation of card 4000 0000 0000 0341.
add_action( 'wptb_dev_gateway_webhook', 'wptb_dev_gateway_apply_event', 10, 2 );

// Simulated webhook over HTTP (signed), so tests can send real duplicate/concurrent callbacks.
add_action(
	'woocommerce_api_wptb_dev_gateway',
	static function () {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- authenticated by HMAC signature.
		$order_id  = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$event     = isset( $_POST['event'] ) ? sanitize_key( wp_unslash( $_POST['event'] ) ) : '';
		$signature = isset( $_POST['signature'] ) ? sanitize_text_field( wp_unslash( $_POST['signature'] ) ) : '';
		// phpcs:enable
		if ( ! $order_id || ! in_array( $event, array( 'paid', 'failed' ), true ) || ! hash_equals( wptb_dev_gateway_signature( $order_id, $event ), $signature ) ) {
			wp_send_json( array( 'ok' => false ), 403 );
		}
		wp_send_json( array( 'ok' => wptb_dev_gateway_apply_event( $order_id, $event ) ), 200 );
	}
);

// Checkout block support (no build step: plain wc.* / wp.* globals).
add_action(
	'woocommerce_blocks_payment_method_type_registration',
	static function ( $registry ) {
		if ( ! class_exists( \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class ) ) {
			return;
		}

		final class WPTB_Dev_Test_Gateway_Blocks extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {

			protected $name = WPTB_DEV_GATEWAY_ID;

			public function initialize() {
				$this->settings = get_option( 'woocommerce_' . WPTB_DEV_GATEWAY_ID . '_settings', array() );
			}

			public function is_active() {
				return 'no' !== ( $this->settings['enabled'] ?? 'yes' );
			}

			public function get_payment_method_script_handles() {
				wp_register_script(
					'wptb-dev-test-gateway',
					WPMU_PLUGIN_URL . '/dev-test-gateway/blocks.js',
					array( 'wc-blocks-registry', 'wp-element' ),
					(string) filemtime( WPMU_PLUGIN_DIR . '/dev-test-gateway/blocks.js' ),
					true
				);
				return array( 'wptb-dev-test-gateway' );
			}

			public function get_payment_method_data() {
				return array(
					'title'       => $this->settings['title'] ?? 'Test card (development only)',
					'description' => 'No real money moves. 4242 4242 4242 4242 succeeds, 4000 0000 0000 0002 is declined, 4000 0000 0000 0341 is paid about a minute later by a simulated webhook.',
					'supports'    => array( 'products', 'refunds' ),
				);
			}
		}

		$registry->register( new WPTB_Dev_Test_Gateway_Blocks() );
	}
);
