/**
 * Booking form enhancements (no dependencies). Everything here is convenience only:
 * the server re-validates seats, availability and limits, and rejects duplicate
 * submissions through the idempotency key's UNIQUE index.
 *
 * - Travellers selector follows the chosen departure: 1..min(seats left, max per booking).
 * - Live price summary (unit price x travellers).
 * - Submit button disabled after the first submit (double-click guard).
 */
( function () {
	'use strict';

	function parse( json, fallback ) {
		try {
			return JSON.parse( json || '' ) || fallback;
		} catch ( e ) {
			return fallback;
		}
	}

	function formatMoney( amount, money ) {
		// Same rules as Format::money( ..., compact: true ): whole amounts without ".00".
		var parts = amount.toFixed( 2 ).split( '.' );
		var whole = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, money.thousands );
		var number = parts[ 1 ] === '00' ? whole : whole + money.decimal + parts[ 1 ];
		return money.symbol ? money.symbol + number : number + ' ' + money.code;
	}

	function sprintf( template ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return template.replace( /%(?:(\d)\$)?[sd]/g, function ( match, position ) {
			return String( position ? args[ position - 1 ] : args[ i++ ] );
		} );
	}

	function enhance( form ) {
		var select = form.querySelector( 'select[name="seats"]' );
		var help = form.querySelector( '#wptb-seats-help' );
		var line = form.querySelector( '.wptb-summary__line' );
		var subtotal = form.querySelector( '.wptb-summary__subtotal' );
		var amount = form.querySelector( '.wptb-summary__amount' );
		var unit = parseFloat( form.dataset.unitPrice || '0' );
		var maxPerBooking = parseInt( form.dataset.maxPerBooking || '1', 10 );
		var money = parse( form.dataset.money, { symbol: '', code: '', decimal: '.', thousands: ',' } );
		var i18n = parse( form.dataset.i18n, {} );

		function selectedDeparture() {
			return form.querySelector( 'input[name="departure_id"]:checked' );
		}

		function updateSeats() {
			var radio = selectedDeparture();
			if ( ! select || ! radio ) {
				return;
			}
			var left = parseInt( radio.dataset.seatsLeft || '0', 10 );
			var max = Math.max( 1, Math.min( left, maxPerBooking ) );
			var current = Math.min( parseInt( select.value || '1', 10 ), max );

			select.innerHTML = '';
			for ( var n = 1; n <= max; n++ ) {
				select.add( new Option( String( n ), String( n ), n === current, n === current ) );
			}
			if ( help && i18n.limited && i18n.max ) {
				help.textContent = left < maxPerBooking ? sprintf( i18n.limited, left ) : sprintf( i18n.max, maxPerBooking );
			}
		}

		function updateSummary() {
			if ( ! select || ! amount ) {
				return;
			}
			var seats = parseInt( select.value || '1', 10 );
			var total = formatMoney( unit * seats, money );
			if ( line && i18n.line ) {
				line.textContent = sprintf( i18n.line, formatMoney( unit, money ), seats + ' ' + ( seats === 1 ? i18n.one : i18n.many ) );
			}
			if ( subtotal ) {
				subtotal.textContent = total;
			}
			amount.textContent = total;
		}

		form.addEventListener( 'change', function ( event ) {
			if ( event.target.name === 'departure_id' ) {
				updateSeats();
			}
			if ( event.target.name === 'departure_id' || event.target.name === 'seats' ) {
				updateSummary();
			}
		} );

		form.addEventListener( 'submit', function () {
			var button = form.querySelector( '.wptb-submit' );
			if ( button ) {
				// Defer so the button's own value is still submitted.
				setTimeout( function () {
					button.disabled = true;
				}, 0 );
			}
		} );

		updateSeats();
		updateSummary();
	}

	document.querySelectorAll( '.wptb-form' ).forEach( enhance );

	// Re-enable when the page is restored from the back/forward cache.
	window.addEventListener( 'pageshow', function ( event ) {
		if ( event.persisted ) {
			document.querySelectorAll( '.wptb-submit' ).forEach( function ( b ) {
				b.disabled = false;
			} );
		}
	} );

	// Bring the result of a submission into view (and to screen readers' attention).
	// After the browser has jumped to #wptb-booking (it runs after this script).
	window.addEventListener( 'load', function () {
		var notice = document.querySelector( '.wptb-booking .wptb-notice' );
		if ( notice && window.location.hash === '#wptb-booking' ) {
			notice.focus( { preventScroll: true } );
		}
	} );
} )();
