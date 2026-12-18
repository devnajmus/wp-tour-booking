<?php
/**
 * Gutenberg blocks:
 *
 * - tour-booking/tours        a grid of tour cards, filtered by destination, departure
 *                             window, price and availability, chosen by the editor.
 * - tour-booking/tour-search  the visitor search form; submits to the tours archive.
 *
 * Both are DYNAMIC blocks (render_callback): availability changes with every booking,
 * so saved markup would be stale at once, and server rendering means template changes
 * never cause "invalid block" errors. They reuse the archive's code: SearchCriteria
 * (validation), TourSearch (query) and TourCatalog (cards, form). The editor shows the
 * same PHP output through ServerSideRender. Editor scripts use the wp.* globals with
 * no build step (blocks/<name>/index.js + index.asset.php).
 *
 * Attributes are validated against block.json by WordPress, then clamped again here,
 * because post content (and therefore block attributes) can be edited by hand.
 *
 * @package TourBooking
 */

namespace TourBooking\Frontend;

use TourBooking\Tours\DepartureRules;
use TourBooking\Tours\SearchCriteria;
use TourBooking\Tours\TourPostType;
use TourBooking\Tours\TourSearch;

defined( 'ABSPATH' ) || exit;

final class Blocks {

	public const TOURS  = 'tour-booking/tours';
	public const SEARCH = 'tour-booking/tour-search';

	public const MAX_TOURS = 24;

	public function __construct(
		private TourCatalog $catalog,
		private TourSearch $search,
		private DepartureRules $rules,
	) {}

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register' ) );
	}

	public function register(): void {
		TourCatalog::register_assets();
		wp_register_style( 'wptb-block-editor', WPTB_URL . 'blocks/editor.css', array(), Templates::asset_version( 'blocks/editor.css' ) );

		$tours  = register_block_type( WPTB_DIR . 'blocks/tours', array( 'render_callback' => array( $this, 'render_tours' ) ) );
		$search = register_block_type( WPTB_DIR . 'blocks/tour-search', array( 'render_callback' => array( $this, 'render_search' ) ) );

		foreach ( array( $tours, $search ) as $type ) {
			if ( $type instanceof \WP_Block_Type ) {
				foreach ( $type->editor_script_handles as $handle ) {
					wp_set_script_translations( $handle, 'tour-booking', WPTB_DIR . 'languages' );
				}
			}
		}
	}

	/**
	 * Block attributes => search. Pure function of the attributes and "today" (site
	 * timezone), so the same block shows the same tours in the editor and on the site.
	 *
	 * @param array<string,mixed> $attrs
	 */
	public static function tours_criteria( array $attrs, DepartureRules $rules ): SearchCriteria {
		$input = array(
			'destination' => max( 0, (int) ( $attrs['destination'] ?? 0 ) ),
			'min_price'   => is_scalar( $attrs['minPrice'] ?? '' ) ? (string) ( $attrs['minPrice'] ?? '' ) : '',
			'max_price'   => is_scalar( $attrs['maxPrice'] ?? '' ) ? (string) ( $attrs['maxPrice'] ?? '' ) : '',
			'sort'        => in_array( $attrs['orderBy'] ?? '', array( SearchCriteria::SORT_PRICE_ASC, SearchCriteria::SORT_PRICE_DESC ), true ) ? $attrs['orderBy'] : '',
			'available'   => ! empty( $attrs['onlyAvailable'] ),
		);

		switch ( $attrs['dateMode'] ?? 'any' ) {
			case 'next':
				$days           = max( 1, min( 365, (int) ( $attrs['withinDays'] ?? 30 ) ) );
				$today          = $rules->today();
				$input['from']  = $today;
				$input['to']    = ( new \DateTimeImmutable( $today, wp_timezone() ) )->modify( "+{$days} days" )->format( 'Y-m-d' );
				break;
			case 'range':
				$from          = $attrs['dateFrom'] ?? '';
				$to            = $attrs['dateTo'] ?? '';
				$input['from'] = is_string( $from ) ? $from : '';
				$input['to']   = is_string( $to ) ? $to : '';
				break;
		}

		return SearchCriteria::from_array( $input, $rules );
	}

	/** @param array<string,mixed> $attrs */
	public function render_tours( $attrs, $content = '', $block = null ): string {
		$attrs    = is_array( $attrs ) ? $attrs : array();
		$criteria = self::tours_criteria( $attrs, $this->rules );
		$limit    = max( 1, min( self::MAX_TOURS, (int) ( $attrs['limit'] ?? 6 ) ) );
		$columns  = max( 1, min( 4, (int) ( $attrs['columns'] ?? 3 ) ) );
		$heading  = max( 2, min( 4, (int) ( $attrs['headingLevel'] ?? 3 ) ) );

		$query = $this->search->query( $criteria, $limit );
		$grid  = $this->catalog->render_grid(
			$query->posts,
			$heading,
			$criteria,
			array(
				'columns'       => $columns,
				'empty_message' => $criteria->is_filtered()
					? __( 'No tours match these settings at the moment.', 'tour-booking' )
					: __( 'No tours found.', 'tour-booking' ),
			)
		);

		$more = '';
		if ( ! empty( $attrs['showViewAll'] ) && $query->posts ) {
			$params = $criteria->to_params();
			if ( $criteria->available_only && ! $criteria->has_dates() ) {
				// "Available from today" is how the archive expresses "only with seats".
				$params[ SearchCriteria::PARAM_FROM ] = $this->rules->today();
			}
			$more = sprintf(
				'<p class="wptb wptb-tours-block__more"><a class="wptb-button" href="%s">%s</a></p>',
				esc_url( add_query_arg( $params, (string) get_post_type_archive_link( TourPostType::POST_TYPE ) ) ),
				esc_html__( 'View all matching tours', 'tour-booking' )
			);
		}

		return sprintf( '<div %s>%s%s</div>', get_block_wrapper_attributes( array( 'class' => 'wptb-tours-block' ) ), $grid, $more );
	}

	/** @param array<string,mixed> $attrs */
	public function render_search( $attrs, $content = '', $block = null ): string {
		$attrs = is_array( $attrs ) ? $attrs : array();

		// On the tours archive the form reflects the current search.
		$params = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only.
		$values = ( is_post_type_archive( TourPostType::POST_TYPE ) && SearchCriteria::request_has_search( $params ) )
			? SearchCriteria::from_request( $params, $this->rules )
			: SearchCriteria::none();

		$button = $attrs['buttonText'] ?? '';
		$button = is_string( $button ) ? trim( wp_strip_all_tags( $button ) ) : '';
		$form   = $this->catalog->search_form(
			$values,
			array(
				'show_dates' => (bool) ( $attrs['showDates'] ?? true ),
				'show_price' => (bool) ( $attrs['showPrice'] ?? true ),
				'show_sort'  => (bool) ( $attrs['showSort'] ?? false ),
				'layout'     => 'stacked' === ( $attrs['layout'] ?? 'bar' ) ? 'stacked' : 'bar',
				'button'     => '' !== $button ? mb_substr( $button, 0, 60 ) : __( 'Search tours', 'tour-booking' ),
			)
		);
		return sprintf( '<div %s>%s</div>', get_block_wrapper_attributes( array( 'class' => 'wptb-search-block' ) ), $form );
	}
}
