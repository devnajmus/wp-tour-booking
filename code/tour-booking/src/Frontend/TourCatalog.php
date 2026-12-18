<?php
/**
 * Tour listings: the tours archive, destination archives and the [tour_booking_tours]
 * shortcode (any page, e.g. a home page). Rendering only - no search/filtering (Task 1).
 *
 * Departures for all listed tours are loaded in one query.
 *
 * @package TourBooking
 */

namespace TourBooking\Frontend;

use TourBooking\Bookings\BookingService;
use TourBooking\Support\Format;
use TourBooking\Tours\DepartureRepository;
use TourBooking\Tours\DepartureRules;
use TourBooking\Tours\TourPostType;

defined( 'ABSPATH' ) || exit;

final class TourCatalog {

	public const SHORTCODE         = 'tour_booking_tours';
	public const ARCHIVE_SHORTCODE = 'tour_booking_archive';
	public const PER_PAGE          = 12;

	public function __construct(
		private DepartureRepository $departures,
		private DepartureRules $rules,
	) {}

	public function register_hooks(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
		add_shortcode( self::ARCHIVE_SHORTCODE, array( $this, 'archive_shortcode' ) );
		add_action( 'pre_get_posts', array( $this, 'archive_query' ) );
		add_action(
			'wp_enqueue_scripts',
			function (): void {
				if ( is_post_type_archive( TourPostType::POST_TYPE ) || is_tax( TourPostType::TAXONOMY ) ) {
					$this->enqueue();
				}
			}
		);
	}

	/** Archive order and page size for the main tours / destination query. */
	public function archive_query( \WP_Query $query ): void {
		if ( is_admin() || ! $query->is_main_query() ) {
			return;
		}
		if ( $query->is_post_type_archive( TourPostType::POST_TYPE ) || $query->is_tax( TourPostType::TAXONOMY ) ) {
			$query->set( 'posts_per_page', self::PER_PAGE );
			$query->set( 'orderby', array( 'menu_order' => 'ASC', 'title' => 'ASC' ) );
		}
	}

	/**
	 * [tour_booking_tours limit="6" destination="portugal" heading_level="3"]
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

	/** Used by the plugin's archive templates: header + grid + pagination for the main query. */
	public function archive_shortcode(): string {
		global $wp_query;
		$this->enqueue();

		$term  = is_tax( TourPostType::TAXONOMY ) ? get_queried_object() : null;
		$args  = array(
			'term'        => $term instanceof \WP_Term ? $term : null,
			'description' => $term instanceof \WP_Term ? term_description( $term ) : get_the_post_type_description(),
			'found'       => (int) $wp_query->found_posts,
			'nav'         => $this->destination_nav( $term instanceof \WP_Term ? $term : null ),
			'grid'        => $this->render_grid( $wp_query->posts, 2 ),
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

	/**
	 * @param \WP_Post[]|int[] $posts
	 */
	public function render_grid( array $posts, int $heading_level = 2 ): string {
		$ids = array_map( static fn( $p ) => $p instanceof \WP_Post ? $p->ID : (int) $p, $posts );
		return Templates::render(
			'tour-list',
			array(
				'cards'         => $this->cards( $ids ),
				'heading_level' => $heading_level,
			)
		);
	}

	/**
	 * Everything a tour card shows, already formatted (templates only escape and print).
	 *
	 * @param int[] $tour_ids
	 * @return array<int,array<string,mixed>>
	 */
	public function cards( array $tour_ids ): array {
		$upcoming = $this->departures->upcoming_for_tours( $tour_ids, $this->rules->cutoff_local(), 4 );
		$currency = BookingService::currency();
		$cards    = array();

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

			$cards[] = array(
				'id'          => $tour_id,
				'title'       => get_the_title( $post ),
				'url'         => (string) get_permalink( $post ),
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
		wp_enqueue_style( 'wptb-frontend', WPTB_URL . 'assets/frontend.css', array(), Templates::asset_version( 'assets/frontend.css' ) );
	}
}
