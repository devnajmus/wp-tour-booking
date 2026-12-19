<?php
/**
 * Minimal gateway for the PHPUnit suite: payments are driven by the tests themselves
 * (payment_complete(), update_status()); refunds succeed unless $fail_refunds is set.
 */

if ( class_exists( 'WC_Payment_Gateway' ) && ! class_exists( 'WPTB_Unit_Gateway' ) ) {
	final class WPTB_Unit_Gateway extends WC_Payment_Gateway {

		public static bool $fail_refunds = false;
		public static int $refund_calls  = 0;

		public function __construct() {
			$this->id                 = 'wptb_unit';
			$this->method_title       = 'Unit test gateway';
			$this->title              = 'Unit test gateway';
			$this->enabled            = 'yes';
			$this->supports           = array( 'products', 'refunds' );
		}

		public function process_payment( $order_id ) {
			return array( 'result' => 'success' );
		}

		public function process_refund( $order_id, $amount = null, $reason = '' ) {
			++self::$refund_calls;
			return self::$fail_refunds ? new WP_Error( 'unit_refund_failed', 'Gateway said no' ) : true;
		}
	}
}
