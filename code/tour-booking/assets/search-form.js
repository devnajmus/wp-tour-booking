/**
 * Tour search form, progressive enhancement only (the form works without it):
 * - "To" cannot be set before "From" (native min, kept in step).
 * - Empty fields are left out of the URL, so a search for one thing reads
 *   /tours/?tour_dest=portugal instead of a row of empty parameters.
 * The server validates everything again (SearchCriteria).
 */
( function () {
	'use strict';

	function enhance( form ) {
		var from = form.querySelector( '[data-wptb-from]' );
		var to = form.querySelector( '[data-wptb-to]' );

		if ( from && to ) {
			var today = from.getAttribute( 'min' ) || '';
			from.addEventListener( 'change', function () {
				to.min = from.value || today;
				if ( to.value && from.value && to.value < from.value ) {
					to.value = from.value;
				}
			} );
		}

		form.addEventListener( 'submit', function () {
			Array.prototype.forEach.call( form.elements, function ( field ) {
				if ( field.name && '' === field.value ) {
					field.disabled = true; // Disabled fields are not submitted.
				}
			} );
			// Re-enable after the browser has collected the data (back/forward cache).
			window.setTimeout( function () {
				Array.prototype.forEach.call( form.elements, function ( field ) {
					field.disabled = false;
				} );
			}, 0 );
		} );
	}

	function init() {
		Array.prototype.forEach.call( document.querySelectorAll( 'form[data-wptb-search]' ), enhance );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
