/**
 * LOCAL DEVELOPMENT ONLY: registers the fake "Test card" gateway with the Checkout block.
 * No build step: uses the wc.wcBlocksRegistry / wp.element globals.
 */
( function () {
	'use strict';
	var registry = window.wc && window.wc.wcBlocksRegistry;
	var settings = window.wc && window.wc.wcSettings;
	var el = window.wp && window.wp.element;
	if ( ! registry || ! el ) {
		return;
	}
	var data = ( settings && settings.getPaymentMethodData && settings.getPaymentMethodData( 'wptb_test' ) ) || {};
	var h = el.createElement;

	function Content( props ) {
		var state = el.useState( '' );
		var card = state[ 0 ];
		var setCard = state[ 1 ];
		var setup = props.eventRegistration.onPaymentSetup;
		var types = props.emitResponse.responseTypes;

		el.useEffect( function () {
			return setup( function () {
				var digits = String( card ).replace( /\D/g, '' );
				if ( ! /^(4242424242424242|4000000000000002|4000000000000341)$/.test( digits ) ) {
					return { type: types.ERROR, message: 'Use one of the test card numbers shown.' };
				}
				return { type: types.SUCCESS, meta: { paymentMethodData: { wptb_test_card: digits } } };
			} );
		}, [ setup, card, types ] );

		return h( 'div', { className: 'wptb-test-gateway' },
			h( 'p', null, data.description || '' ),
			h( 'label', { htmlFor: 'wptb-test-card', style: { display: 'block', fontWeight: 600, marginBottom: '4px' } }, 'Test card number' ),
			h( 'input', {
				id: 'wptb-test-card',
				type: 'text',
				inputMode: 'numeric',
				autoComplete: 'off',
				value: card,
				placeholder: '4242 4242 4242 4242',
				onChange: function ( e ) { setCard( e.target.value ); },
				style: { width: '100%', padding: '10px', fontSize: '16px' }
			} )
		);
	}

	var label = h( 'span', null, data.title || 'Test card (development only)' );
	registry.registerPaymentMethod( {
		name: 'wptb_test',
		label: label,
		ariaLabel: data.title || 'Test card (development only)',
		content: h( Content ),
		edit: h( 'p', null, data.description || '' ),
		canMakePayment: function () { return true; },
		supports: { features: data.supports || [ 'products' ] }
	} );
} )();
