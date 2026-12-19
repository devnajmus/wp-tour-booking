/**
 * Checkout block: after a failed checkout (a declined card), refresh the cart so the order
 * summary shows the seat hold as it is now. Placing the order extended the hold, but the
 * Store API's failure response carries no cart, so the summary would keep the old time.
 *
 * Uses WooCommerce's documented extensionCartUpdate() (server side: the "tour-booking"
 * update callback registered in Commerce\Integration). No build step: wp.data and
 * wc.blocksCheckout globals, declared as script dependencies.
 */
( function () {
	'use strict';
	var data = window.wp && window.wp.data;
	var blocksCheckout = window.wc && window.wc.blocksCheckout;
	if ( ! data || ! blocksCheckout || 'function' !== typeof blocksCheckout.extensionCartUpdate ) {
		return;
	}

	var wasProcessing = false;
	data.subscribe( function () {
		var checkout = data.select( 'wc/store/checkout' );
		if ( ! checkout || 'function' !== typeof checkout.hasError ) {
			return;
		}
		var processing = checkout.isBeforeProcessing() || checkout.isProcessing() || checkout.isAfterProcessing();
		if ( processing ) {
			wasProcessing = true;
			return;
		}
		if ( wasProcessing ) {
			wasProcessing = false;
			if ( checkout.hasError() ) {
				blocksCheckout.extensionCartUpdate( { namespace: 'tour-booking', data: {} } ).catch( function () {} );
			}
		}
	} );
} )();
