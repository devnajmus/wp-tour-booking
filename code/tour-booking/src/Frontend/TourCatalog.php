<?php
/**
 * Tour listings: the tours archive (with the search form), destination archives,
 * the [tour_booking_tours] shortcode and the card grid the blocks reuse.
 *
 * Searching goes through Tours\TourSearch; the archive applies it to its main query, so
 * WordPress keeps handling pagination and counts. Departures for all listed tours are
 * loaded in one query, thumbnails are primed in one query.
 *
 * @package TourBooking
 */

namespace TourBooking\Frontend;

use TourBooking\Bookings\BookingService;
use TourBooking\Support\Format;
use TourBooking\Tours\DepartureRepository;
use TourBooking\Tours\DepartureRules;
use TourBooking\Tours\SearchCriteria;
use TourBooking\Tours\TourPostType;
use TourBooking\Tours\TourSearch;

defined( 'ABSPATH' ) || exit;

final class TourCatalog {

	public const SHORTCODE         = 'tour_booking_tours';
	public const ARCHIVE_SHORTCODE = 'tour_booking_archive';
	public const PER_PAGE          = 12;

	/** Query arg that pre-selects a departure on the tour page (from a date search). */
	public const DEPARTURE_PARAM = 'wptb_departure';

	/** The search applied to the current archive request, if any. */
	private ?SearchCriteria $archive_criteria = null;

	public function __construct(
		private DepartureRepository $departures,
		private DepartureRules $rules,
		private TourSearch $search,
	) {}

	public function register_hooks(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
		add_shortcode( self::ARCHIVE_SHORTCODE, array( $this, 'archive_shortcode' ) );
		add_action( 'pre_get_posts', array( $this, 'archive_query' ) );
		add_filter( 'wp_robots', array( $this, 'robots' ) );
		add_action(
			'wp_enqueue_scripts',
			function (): void {
				if ( is_post_type_archive( TourPostType::POST_TYPE ) || is_tax( TourPostType::TAXONOMY ) ) {
					$this->enqueue();
				}
			}
		);
	}

	/** Archive order, page size and (if the URL carries one) the visitor's search. */
	public function archive_query( \WP_Query $query ): void {
		if ( is_admin() || ! $query->is_main_query() ) {
			return;
		}
		$this->archive_criteria = null; // Per main query: never carry a search over to the next request in the same process.
		if ( ! $query->is_post_type_archive( TourPostType::POST_TYPE ) && ! $query->is_tax( TourPostType::TAXONOMY ) ) {
			return;
		}
		$query->set( 'posts_per_page', self::PER_PAGE );
		$query->set(
			'orderby',
			array(
				'menu_order' => 'ASC',
				'title'      => 'ASC',
			)
		);

		$params = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only search.
		if ( ! SearchCriteria::request_has_search( $params ) ) {
			return;
		}
		if ( $query->is_tax( TourPostType::TAXONOMY ) ) {
			unset( $params[ SearchCriteria::PARAM_DESTINATION ] ); // The archive's own term already filters.
		}
		$this->archive_criteria = SearchCriteria::from_request( $params, $this->rules );
		$this->search->apply( $query, $this->archive_criteria );
	}

	/** Filtered archive pages are endless permutations of the same tours: keep them out of search engines. */
	public function robots( array $robots ): array {
		if ( $this->archive_criteria && $this->archive_criteria->is_filtered() ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
		}
		return $robots;
	}

	/**
	 * [tour_booking_tours limit="6" destination="portugal" heading_level="3"]
	 * Unchanged since Task 0 (comma-separated destination slugs allowed).
	 *
	 * @param array|string $atts
	 */
	public function shortcode( $atts ): string {
		$atts = shortcode_atts(
			array(
				'limit'         => 6,
				'destination'   => '',
				'heading_level' => 3,
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE
		);

		$query_args = array(
			'post_type'              => TourPostType::POST_TYPE,
			'post_status'            => 'publish',
			'posts_per_page'         => max( 1, min( 24, (int) $atts['limit'] ) ),
			'orderby'                => array(
				'menu_order' => 'ASC',
				'title'      => 'ASC',
			),
			'no_found_rows'          => true,
			'ignore_sticky_posts'    => true,
			'update_post_term_cache' => true,
		);
		if ( '' !== $atts['destination'] ) {
			$query_args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => TourPostType::TAXONOMY,
					'field'    => 'slug',
					'terms'    => array_map( 'sanitize_title', explode( ',', (string) $atts['destination'] ) ),
				),
			);
		}

		$this->enqueue();
		return $this->render_grid( ( new \WP_Query( $query_args ) )->posts, max( 2, min( 4, (int) $atts['heading_level'] ) ) );
	}

	/** Used by the plugin's archive templates: header, search form, grid and pagination for the main query. */
	public function archive_shortcode(): string {
		global $wp_query;
		$this->enqueue();

		$term     = is_tax( TourPostType::TAXONOMY ) ? get_queried_object() : null;
		$term     = $term instanceof \WP_Term ? $term : null;
		$criteria = $this->archive_criteria ?? SearchCriteria::none();
		$filtered = $criteria->is_filtered();

		// On a destination page the form starts from that destination (and submits to /tours/).
		$form_values = $term ? SearchCriteria::from_array( array_merge( $this->criteria_input( $criteria ), array( 'destination' => $term ) ), $this->rules ) : $criteria;

		$args = array(
			'term'        => $term,
			'description' => $term ? term_description( $term ) : get_the_post_type_description(),
			'found'       => (int) $wp_query->found_posts,
			'filtered'    => $filtered,
			'notices'     => $criteria->notice_messages(),
			'search_form' => $this->search_form( $form_values ),
			'clear_url'   => $term ? (string) get_term_link( $term ) : (string) get_post_type_archive_link( TourPostType::POST_TYPE ),
			'nav'         => $this->destination_nav( $term ),
			'grid'        => $this->render_grid(
				$wp_query->posts,
				2,
				$criteria,
				array(
					'empty_message' => $filtered
						? __( 'No tours match your search. Try other dates, a wider price range or another destination.', 'tour-booking' )
						: __( 'No tours found.', 'tour-booking' ),
				)
			),
			'pagination'  => (string) paginate_links(
				array(
					'total'     => (int) $wp_query->max_num_pages,
					'current'   => max( 1, (int) get_query_var( 'paged' ) ),
					'prev_text' => __( 'Previous', 'tour-booking' ),
					'next_text' => __( 'Next', 'tour-booking' ),
				)
			),
			'archive_url' => (string) get_post_type_archive_link( TourPostType::POST_TYPE ),
		);
		return Templates::render( 'tour-archive', $args );
	}

	/** @return array<string,mixed> A criteria's values in SearchCriteria::from_array() form. */
	private function criteria_input( SearchCriteria $criteria ): array {
		return array(
			'destination' => $criteria->destination ?? '',
			'from'        => $criteria->from ?? '',
			'to'          => $criteria->to ?? '',
			'min_price'   => $criteria->min_price ?? '',
			'max_price'   => $criteria->max_price ?? '',
			'sort'        => $criteria->sort,
		);
	}

	/**
	 * The search form (archive, Tour search block). Always submits to the tours archive.
	 *
	 * @param array{show_dates?:bool,show_price?:bool,show_sort?:bool,layout?:string,button?:string} $options
	 */
	public function search_form( SearchCriteria $values, array $options = array() ): string {
		$options = array_merge(
			array(
				'show_dates' => true,
				'show_price' => true,
				'show_sort'  => true,
				'layout'     => 'bar',
				'button'     => __( 'Search tours', 'tour-booking' ),
			),
			$options
		);
		$this->enqueue();
		wp_enqueue_script( 'wptb-search-form', WPTB_URL . 'assets/search-form.js', array(), Templates::asset_version( 'assets/search-form.js' ), array( 'in_footer' => true ) );

		$currency = BookingService::currency();
		return Templates::render(
			'tour-search',
			array(
				'id'           => wp_unique_id( 'wptb-search-' ),
				'action'       => (string) get_post_type_archive_link( TourPostType::POST_TYPE ),
				'destinations' => $this->destination_options(),
				'values'       => array(
					'destination' => $values->destination ? $values->destination->slug : '',
					'from'        => (string) $values->from,
					'to'          => (string) $values->to,
					'min_price'   => SearchCriteria::display_price( $values->min_price ),
					'max_price'   => SearchCriteria::display_price( $values->max_price ),
					'sort'        => $values->sort,
				),
				'params'       => array(
					'destination' => SearchCriteria::PARAM_DESTINATION,
					'from'        => SearchCriteria::PARAM_FROM,
					'to'          => SearchCriteria::PARAM_TO,
					'min_price'   => SearchCriteria::PARAM_MIN_PRICE,
					'max_price'   => SearchCriteria::PARAM_MAX_PRICE,
					'sort'        => SearchCriteria::PARAM_SORT,
				),
				'sorts'        => array(
					SearchCriteria::SORT_DEFAULT    => __( 'Recommended', 'tour-booking' ),
					SearchCriteria::SORT_PRICE_ASC  => __( 'Price: low to high', 'tour-booking' ),
					SearchCriteria::SORT_PRICE_DESC => __( 'Price: high to low', 'tour-booking' ),
				),
				'today'        => $this->rules->today(),
				'currency'     => trim( Format::symbol( $currency ) ) ?: $currency,
				'options'      => $options,
			)
		);
	}

	/**
	 * Destinations for the search select, parents before children, with depth.
	 *
	 * @return array<int,array{slug:string,name:string,depth:int}>
	 */
	public function destination_options(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => TourPostType::TAXONOMY,
				'hide_empty' => true,
				'orderby'    => 'name',
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$children = array();
		foreach ( $terms as $term ) {
			$children[ (int) $term->parent ][] = $term;
		}
		$present = array_flip( array_map( static fn( $t ) => (int) $t->term_id, $terms ) );
		$out     = array();
		$walk    = static function ( int $parent, int $depth ) use ( &$walk, &$out, $children ): void {
			foreach ( $children[ $parent ] ?? array() as $term ) {
				$out[] = array(
					'slug'  => $term->slug,
					'name'  => $term->name,
					'depth' => $depth,
				);
				$walk( (int) $term->term_id, $depth + 1 );
			}
		};
		$walk( 0, 0 );
		// Children whose parent is empty (hidden): list them at the top level.
		foreach ( $children as $parent => $list ) {
			if ( 0 !== $parent && ! isset( $present[ $parent ] ) ) {
				foreach ( $list as $term ) {
					$out[] = array(
						'slug'  => $term->slug,
						'name'  => $term->name,
						'depth' => 0,
					);
					$walk( (int) $term->term_id, 1 );
				}
			}
		}
		return $out;
	}

	/**
	 * @param \WP_Post[]|int[]     $posts
	 * @param array<string,mixed>  $options columns (1-4|null), empty_message (string)
	 */
	public function render_grid( array $posts, int $heading_level = 2, ?SearchCriteria $criteria = null, array $options = array() ): string {
		$ids = array_map( static fn( $p ) => $p instanceof \WP_Post ? $p->ID : (int) $p, $posts );
		return Templates::render(
			'tour-list',
			array(
				'cards'         => $this->cards( $ids, $criteria ),
				'heading_level' => $heading_level,
				'dates_label'   => $this->dates_label( $criteria ),
				'columns'       => isset( $options['columns'] ) ? max( 1, min( 4, (int) $options['columns'] ) ) : null,
				'empty_message' => (string) ( $options['empty_message'] ?? __( 'No tours found.', 'tour-booking' ) ),
			)
		);
	}

	private function dates_label( ?SearchCriteria $criteria ): string {
		if ( $criteria && $criteria->has_dates() ) {
			return __( 'Dates in your search', 'tour-booking' );
		}
		if ( $criteria && $criteria->available_only ) {
			return __( 'Next available dates', 'tour-booking' );
		}
		return __( 'Next dates', 'tour-booking' );
	}

	/**
	 * Everything a tour card shows, already formatted (templates only escape and print).
	 *
	 * With an availability search, a card shows the bookable departures INSIDE the
	 * searched window (the reason the tour matched), and links to the tour page with the
	 * first of them pre-selected. Otherwise it shows the next departures, as before.
	 *
	 * @param int[] $tour_ids
	 * @return array<int,array<string,mixed>>
	 */
	public function cards( array $tour_ids, ?SearchCriteria $criteria = null ): array {
		$windowed = $criteria && $criteria->available_only;
		$upcoming = $windowed
			? $this->departures->bookable_for_tours( $tour_ids, $this->rules->cutoff_local(), $criteria->from, $criteria->to, 4 )
			: $this->departures->upcoming_for_tours( $tour_ids, $this->rules->cutoff_local(), 4 );
		$currency = BookingService::currency();
		$cards    = array();
		$this->prime_thumbnails( $tour_ids );

		foreach ( $tour_ids as $tour_id ) {
			$post = get_post( $tour_id );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$departures = $upcoming[ $tour_id ] ?? array();
			$open       = array_filter( $departures, static fn( $d ) => $d->seats_left() > 0 );
			$price      = TourPostType::price( $tour_id );

			if ( ! $departures ) {
				$status = array( 'none', __( 'No upcoming dates', 'tour-booking' ) );
			} elseif ( ! $open ) {
				$status = array( 'sold-out', __( 'Sold out', 'tour-booking' ) );
			} elseif ( 'limited' === Format::availability( reset( $open ) ) ) {
				$status = array( 'limited', __( 'Selling fast', 'tour-booking' ) );
			} else {
				$status = array( 'available', '' );
			}

			$url = (string) get_permalink( $post );
			if ( $windowed && $open ) {
				$url = add_query_arg( self::DEPARTURE_PARAM, reset( $open )->id, $url );
			}

			$cards[] = array(
				'id'          => $tour_id,
				'title'       => get_the_title( $post ),
				'url'         => $url,
				'excerpt'     => wp_trim_words( get_the_excerpt( $post ), 24 ),
				'image'       => get_the_post_thumbnail(
					$post,
					'medium_large',
					array(
						'class'   => 'wptb-tour-card__image',
						'loading' => 'lazy',
						'sizes'   => '(min-width: 1100px) 400px, (min-width: 700px) 50vw, 100vw',
					)
				),
				'destination' => TourPostType::destination_label( $tour_id ),
				'duration'    => Format::duration( (int) get_post_meta( $tour_id, TourPostType::META_DURATION_DAYS, true ) ),
				'price'       => null !== $price ? Format::money( $price, $currency, true ) : '',
				'status'      => $status[0],
				'badge'       => $status[1],
				'dates'       => array_map(
					static fn( $d ) => array(
						'label' => Format::departure_short( $d ),
						'state' => Format::availability( $d ),
						'title' => Format::departure_day( $d ) . ' · ' . Format::availability_label( $d ),
					),
					array_slice( $departures, 0, 3 )
				),
			);
		}
		return $cards;
	}

	/** Load every card's featured image (post + meta) in one query instead of one per card. */
	private function prime_thumbnails( array $tour_ids ): void {
		if ( ! $tour_ids ) {
			return;
		}
		update_meta_cache( 'post', $tour_ids ); // No-op when WP_Query already primed it.
		$thumbs = array_filter( array_map( static fn( $id ) => (int) get_post_meta( $id, '_thumbnail_id', true ), $tour_ids ) );
		if ( $thumbs ) {
			_prime_post_caches( array_values( array_unique( $thumbs ) ), false, true );
		}
	}

	/**
	 * Top-level destinations (and, on a destination page, its children) as plain links.
	 *
	 * @return array<int,array{name:string,url:string,current:bool}>
	 */
	private function destination_nav( ?\WP_Term $current ): array {
		$terms = get_terms(
			array(
				'taxonomy'   => TourPostType::TAXONOMY,
				'parent'     => 0,
				'hide_empty' => true,
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$current_root = $current;
		if ( $current && $current->parent ) {
			$chain        = get_ancestors( $current->term_id, TourPostType::TAXONOMY, 'taxonomy' );
			$current_root = get_term( (int) end( $chain ), TourPostType::TAXONOMY );
		}
		$nav = array();
		foreach ( $terms as $term ) {
			$nav[] = array(
				'name'    => $term->name,
				'url'     => (string) get_term_link( $term ),
				'current' => $current_root instanceof \WP_Term && $current_root->term_id === $term->term_id,
			);
		}
		return $nav;
	}

	public function enqueue(): void {
		wp_enqueue_style( 'wptb-frontend' );
	}

	/** Registered early (init) so blocks can declare it as their style, also in the editor. */
	public static function register_assets(): void {
		wp_register_style( 'wptb-frontend', WPTB_URL . 'assets/frontend.css', array(), Templates::asset_version( 'assets/frontend.css' ) );
	}
}
