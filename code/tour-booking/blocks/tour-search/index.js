/**
 * Tour search block - editor UI. Plain wp.* globals, no build step.
 *
 * Renders the same search form as the tours archive (server-rendered preview); the
 * form submits to the tours page, so it can sit anywhere: a home page hero, a sidebar,
 * a destination landing page.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var __ = wp.i18n.__;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var C = wp.components;
	var ServerSideRender = wp.serverSideRender;

	function Edit( props ) {
		var a = props.attributes;
		var set = props.setAttributes;

		var settings = el(
			C.PanelBody,
			{ title: __( 'Search fields', 'tour-booking' ), initialOpen: true },
			el( 'p', { className: 'components-base-control__help', style: { marginTop: 0 } }, __( 'Destination is always shown. Results open on the tours page.', 'tour-booking' ) ),
			el( C.ToggleControl, {
				__nextHasNoMarginBottom: true,
				label: __( 'Departure dates', 'tour-booking' ),
				checked: a.showDates,
				onChange: function ( v ) { set( { showDates: v } ); },
			} ),
			el( C.ToggleControl, {
				__nextHasNoMarginBottom: true,
				label: __( 'Price range', 'tour-booking' ),
				checked: a.showPrice,
				onChange: function ( v ) { set( { showPrice: v } ); },
			} ),
			el( C.ToggleControl, {
				__nextHasNoMarginBottom: true,
				label: __( 'Sort order', 'tour-booking' ),
				checked: a.showSort,
				onChange: function ( v ) { set( { showSort: v } ); },
			} )
		);

		var appearance = el(
			C.PanelBody,
			{ title: __( 'Appearance', 'tour-booking' ), initialOpen: true },
			el( C.SelectControl, {
				__nextHasNoMarginBottom: true,
				label: __( 'Layout', 'tour-booking' ),
				help: __( 'Use "Stacked" in narrow places such as a sidebar or column.', 'tour-booking' ),
				value: a.layout,
				options: [
					{ label: __( 'Horizontal bar', 'tour-booking' ), value: 'bar' },
					{ label: __( 'Stacked', 'tour-booking' ), value: 'stacked' },
				],
				onChange: function ( v ) { set( { layout: v } ); },
			} ),
			el( 'div', { style: { height: 16 } } ),
			el( C.TextControl, {
				__nextHasNoMarginBottom: true,
				label: __( 'Button text', 'tour-booking' ),
				placeholder: __( 'Search tours', 'tour-booking' ),
				value: a.buttonText,
				onChange: function ( v ) { set( { buttonText: v } ); },
			} )
		);

		return el(
			Fragment,
			null,
			el( InspectorControls, null, settings, appearance ),
			el(
				'div',
				useBlockProps(),
				el(
					C.Disabled,
					null,
					el( ServerSideRender, { block: 'tour-booking/tour-search', attributes: a, skipBlockSupportAttributes: true } )
				)
			)
		);
	}

	wp.blocks.registerBlockType( 'tour-booking/tour-search', {
		edit: Edit,
		save: function () {
			return null; // Dynamic block: rendered on the server.
		},
	} );
}( window.wp ) );
