/**
 * Tours block - editor UI. Plain wp.* globals, no build step.
 *
 * The preview is the real server output (ServerSideRender -> the same PHP that renders
 * the page), so editors see exactly the tours and availability visitors will see.
 * Settings live in the sidebar; problems that would make the block show nothing
 * (deleted destination, dates in the past, reversed ranges) are explained in the
 * editor only.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useMemo = wp.element.useMemo;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var C = wp.components;
	var useSelect = wp.data.useSelect;
	var ServerSideRender = wp.serverSideRender;

	var TERMS_QUERY = { per_page: -1, orderby: 'name', order: 'asc', _fields: 'id,name,parent', context: 'view' };
	var PRICE_RE = /^\d{1,8}(\.\d{1,2})?$/;

	/** Destinations as select options, parents before their children, indented. */
	function destinationOptions( terms ) {
		var byParent = {};
		var ids = {};
		terms.forEach( function ( t ) {
			ids[ t.id ] = true;
			( byParent[ t.parent ] = byParent[ t.parent ] || [] ).push( t );
		} );
		var out = [ { label: __( 'All destinations', 'tour-booking' ), value: '0' } ];
		function walk( parent, depth ) {
			( byParent[ parent ] || [] ).forEach( function ( t ) {
				out.push( { label: ' '.repeat( depth ) + t.name, value: String( t.id ) } );
				walk( t.id, depth + 1 );
			} );
		}
		walk( 0, 0 );
		// Orphans (parent not returned): top level.
		Object.keys( byParent ).forEach( function ( parent ) {
			if ( '0' !== parent && ! ids[ parent ] ) {
				byParent[ parent ].forEach( function ( t ) {
					out.push( { label: t.name, value: String( t.id ) } );
					walk( t.id, 1 );
				} );
			}
		} );
		return out;
	}

	/** Editor-only warnings: anything that silently empties or changes the result. */
	function warnings( a, terms, today ) {
		var list = [];
		if ( a.destination && terms && ! terms.some( function ( t ) { return t.id === a.destination; } ) ) {
			list.push( __( 'The chosen destination no longer exists, so this block shows no tours. Choose another destination.', 'tour-booking' ) );
		}
		if ( 'range' === a.dateMode ) {
			if ( ! a.dateFrom && ! a.dateTo ) {
				list.push( __( 'Choose a start and/or end date, or pick "Any upcoming date".', 'tour-booking' ) );
			}
			if ( a.dateFrom && a.dateTo && a.dateTo < a.dateFrom ) {
				list.push( __( 'The end date is before the start date; they will be swapped.', 'tour-booking' ) );
			}
			var end = a.dateTo && a.dateFrom && a.dateTo < a.dateFrom ? a.dateFrom : a.dateTo;
			if ( end && end < today ) {
				list.push( __( 'These dates have passed, so this block shows no tours. Set new dates or use "Departing within the next…", which never goes out of date.', 'tour-booking' ) );
			}
		}
		[ [ a.minPrice, __( 'Minimum price', 'tour-booking' ) ], [ a.maxPrice, __( 'Maximum price', 'tour-booking' ) ] ].forEach( function ( p ) {
			if ( p[ 0 ] && ! PRICE_RE.test( p[ 0 ] ) ) {
				/* translators: %s: field name */
				list.push( sprintf( __( '%s is not a valid amount and is ignored. Use a number such as 150.', 'tour-booking' ), p[ 1 ] ) );
			}
		} );
		if ( PRICE_RE.test( a.minPrice ) && PRICE_RE.test( a.maxPrice ) && parseFloat( a.maxPrice ) < parseFloat( a.minPrice ) ) {
			list.push( __( 'The maximum price is below the minimum; they will be swapped.', 'tour-booking' ) );
		}
		return list;
	}

	function Edit( props ) {
		var a = props.attributes;
		var set = props.setAttributes;
		var blockProps = useBlockProps();
		var today = wp.date.date( 'Y-m-d' ); // Site timezone, like the server.

		var terms = useSelect( function ( select ) {
			return select( 'core' ).getEntityRecords( 'taxonomy', 'wptb_destination', TERMS_QUERY );
		}, [] );
		var options = useMemo( function () {
			return terms ? destinationOptions( terms ) : null;
		}, [ terms ] );
		var notes = warnings( a, terms, today );
		var datesSet = 'any' !== a.dateMode;

		var filters = el(
			C.PanelBody,
			{ title: __( 'Which tours', 'tour-booking' ), initialOpen: true },
			options
				? el( C.SelectControl, {
					__nextHasNoMarginBottom: true,
					label: __( 'Destination', 'tour-booking' ),
					help: __( 'Includes the destinations inside it (a country includes its cities).', 'tour-booking' ),
					value: String( a.destination || 0 ),
					options: options,
					onChange: function ( v ) { set( { destination: parseInt( v, 10 ) || 0 } ); },
				} )
				: el( 'div', { className: 'wptb-block-loading' }, el( C.Spinner ), __( 'Loading destinations…', 'tour-booking' ) ),
			el( 'div', { style: { height: 16 } } ),
			el( C.SelectControl, {
				__nextHasNoMarginBottom: true,
				label: __( 'Departure dates', 'tour-booking' ),
				value: a.dateMode,
				options: [
					{ label: __( 'Any upcoming date', 'tour-booking' ), value: 'any' },
					{ label: __( 'Departing within the next…', 'tour-booking' ), value: 'next' },
					{ label: __( 'Between two dates', 'tour-booking' ), value: 'range' },
				],
				onChange: function ( v ) { set( { dateMode: v } ); },
			} ),
			'next' === a.dateMode && el( C.RangeControl, {
				__nextHasNoMarginBottom: true,
				label: __( 'Days ahead', 'tour-booking' ),
				help: __( 'Counts from today, so the block never goes out of date.', 'tour-booking' ),
				value: a.withinDays,
				min: 1,
				max: 365,
				onChange: function ( v ) { set( { withinDays: v || 30 } ); },
			} ),
			'range' === a.dateMode && el(
				'div',
				// Stacked: two date inputs side by side overflow the ~280px sidebar.
				{ style: { display: 'grid', gap: 12, marginTop: 12 } },
				el( C.TextControl, {
					__nextHasNoMarginBottom: true,
					type: 'date',
					label: __( 'From', 'tour-booking' ),
					min: today,
					value: a.dateFrom,
					onChange: function ( v ) { set( { dateFrom: v } ); },
				} ),
				el( C.TextControl, {
					__nextHasNoMarginBottom: true,
					type: 'date',
					label: __( 'To', 'tour-booking' ),
					min: a.dateFrom || today,
					value: a.dateTo,
					onChange: function ( v ) { set( { dateTo: v } ); },
				} )
			),
			el( 'div', { style: { height: 16 } } ),
			el( C.ToggleControl, {
				__nextHasNoMarginBottom: true,
				label: __( 'Only tours with seats available', 'tour-booking' ),
				help: datesSet
					? __( 'Always on with dates: a tour is shown only if a departure in those dates still has seats.', 'tour-booking' )
					: __( 'Hide tours whose upcoming departures are all sold out.', 'tour-booking' ),
				checked: datesSet || a.onlyAvailable,
				disabled: datesSet,
				onChange: function ( v ) { set( { onlyAvailable: v } ); },
			} ),
			el( 'div', { style: { height: 8 } } ),
			el(
				'fieldset',
				null,
				el( 'legend', { className: 'components-base-control__label', style: { marginBottom: 8, fontWeight: 500, fontSize: 11, textTransform: 'uppercase' } }, __( 'Price per person', 'tour-booking' ) ),
				el(
					'div',
					{ style: { display: 'grid', gridTemplateColumns: 'minmax(0, 1fr) minmax(0, 1fr)', gap: 8 } },
					el( C.TextControl, {
						__nextHasNoMarginBottom: true,
						type: 'number',
						min: 0,
						step: 1,
						label: __( 'Min', 'tour-booking' ),
						placeholder: __( 'Any', 'tour-booking' ),
						value: a.minPrice,
						onChange: function ( v ) { set( { minPrice: v } ); },
					} ),
					el( C.TextControl, {
						__nextHasNoMarginBottom: true,
						type: 'number',
						min: 0,
						step: 1,
						label: __( 'Max', 'tour-booking' ),
						placeholder: __( 'Any', 'tour-booking' ),
						value: a.maxPrice,
						onChange: function ( v ) { set( { maxPrice: v } ); },
					} )
				)
			)
		);

		var layout = el(
			C.PanelBody,
			{ title: __( 'Layout', 'tour-booking' ), initialOpen: true },
			el( C.RangeControl, {
				__nextHasNoMarginBottom: true,
				label: __( 'Number of tours', 'tour-booking' ),
				value: a.limit,
				min: 1,
				max: 24,
				onChange: function ( v ) { set( { limit: v || 6 } ); },
			} ),
			el( C.RangeControl, {
				__nextHasNoMarginBottom: true,
				label: __( 'Columns', 'tour-booking' ),
				help: __( 'On wide screens; cards reflow on smaller screens.', 'tour-booking' ),
				value: a.columns,
				min: 1,
				max: 4,
				onChange: function ( v ) { set( { columns: v || 3 } ); },
			} ),
			el( C.SelectControl, {
				__nextHasNoMarginBottom: true,
				label: __( 'Order', 'tour-booking' ),
				value: a.orderBy,
				options: [
					{ label: __( 'Recommended (tour order)', 'tour-booking' ), value: '' },
					{ label: __( 'Price: low to high', 'tour-booking' ), value: 'price_asc' },
					{ label: __( 'Price: high to low', 'tour-booking' ), value: 'price_desc' },
				],
				onChange: function ( v ) { set( { orderBy: v } ); },
			} ),
			el( 'div', { style: { height: 16 } } ),
			el( C.SelectControl, {
				__nextHasNoMarginBottom: true,
				label: __( 'Tour title heading level', 'tour-booking' ),
				help: __( 'Pick the level below the heading above this block, for accessible page structure.', 'tour-booking' ),
				value: String( a.headingLevel ),
				options: [ 2, 3, 4 ].map( function ( n ) { return { label: 'H' + n, value: String( n ) }; } ),
				onChange: function ( v ) { set( { headingLevel: parseInt( v, 10 ) } ); },
			} ),
			el( 'div', { style: { height: 16 } } ),
			el( C.ToggleControl, {
				__nextHasNoMarginBottom: true,
				label: __( 'Show "View all matching tours" link', 'tour-booking' ),
				help: __( 'Opens the tours page with the same search filled in.', 'tour-booking' ),
				checked: a.showViewAll,
				onChange: function ( v ) { set( { showViewAll: v } ); },
			} )
		);

		return el(
			Fragment,
			null,
			el( InspectorControls, null, filters, layout ),
			el(
				'div',
				blockProps,
				notes.length > 0 && el(
					'div',
					{ className: 'wptb-block-notices' },
					notes.map( function ( text, i ) {
						return el( C.Notice, { key: i, status: 'warning', isDismissible: false }, text );
					} )
				),
				el(
					C.Disabled,
					null,
					el( ServerSideRender, {
						block: 'tour-booking/tours',
						attributes: a,
						// The block's own wrapper is already rendered by the server; avoid a second one.
						skipBlockSupportAttributes: true,
					} )
				)
			)
		);
	}

	wp.blocks.registerBlockType( 'tour-booking/tours', {
		edit: Edit,
		save: function () {
			return null; // Dynamic block: rendered on the server.
		},
	} );
}( window.wp ) );
