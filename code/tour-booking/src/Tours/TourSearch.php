<?php
/**
 * Applies a SearchCriteria to a normal WP_Query. One code path serves the tours
 * archive (main query), the Tours block and the [tour_booking_tours] shortcode.
 *
 * - Destination: native tax_query on the term ID, including child destinations.
 * - Availability / dates: one EXISTS on the departures table (see
 *   DepartureRepository::bookable_exists_sql()), added by a posts_clauses filter that
 *   only touches queries carrying this class's query var.
 * - Price: joins the indexed lookup table (TourLookup) - INNER JOIN when filtering by
 *   price, LEFT JOIN when only sorting, so sorting never changes which tours are listed.
 *   Measured against meta_query in tests/perf/RESULTS.md.
 *
 * WordPress keeps doing pagination, found_posts and cache priming. Queries that test
 * availability opt out of WP_Query's ID cache, because seat counts change without
 * bumping the posts "last_changed" key and a persistent object cache would otherwise
 * serve stale availability; their post/meta/term caches are primed explicitly instead.
 *
 * @package TourBooking
 */

namespace TourBooking\Tours;

defined( 'ABSPATH' ) || exit;

final class TourSearch {

	public const QUERY_VAR  = 'wptb_search';
	public const CUTOFF_VAR = 'wptb_cutoff';

	public function __construct(
		private DepartureRepository $departures,
		private DepartureRules $rules,
		private TourLookup $lookup,
	) {}

	public function register_hooks(): void {
		add_filter( 'posts_clauses', array( $this, 'clauses' ), 10, 2 );
		add_filter( 'the_posts', array( $this, 'prime_caches' ), 10, 2 );
	}

	/** Run a search (block, shortcode). */
	public function query( SearchCriteria $criteria, int $per_page, int $paged = 1, bool $no_found_rows = true ): \WP_Query {
		return new \WP_Query( $this->query_args( $criteria, $per_page, $paged, $no_found_rows ) );
	}

	/** @return array<string,mixed> WP_Query arguments for the search. */
	public function query_args( SearchCriteria $criteria, int $per_page, int $paged = 1, bool $no_found_rows = true ): array {
		return array_merge(
			array(
				'post_type'           => TourPostType::POST_TYPE,
				'post_status'         => 'publish',
				'posts_per_page'      => max( 1, $per_page ),
				'paged'               => max( 1, $paged ),
				'no_found_rows'       => $no_found_rows,
				'ignore_sticky_posts' => true,
			),
			$this->vars( $criteria )
		);
	}

	/** Apply a search to an existing query (the archive's main query, in pre_get_posts). */
	public function apply( \WP_Query $query, SearchCriteria $criteria ): void {
		foreach ( $this->vars( $criteria ) as $key => $value ) {
			$query->set( $key, $value );
		}
	}

	/** @return array<string,mixed> */
	private function vars( SearchCriteria $criteria ): array {
		$vars = array(
			self::QUERY_VAR  => $criteria,
			// "Now" travels with the query (from the rules that built it), so the SQL is
			// deterministic whichever TourSearch instance's filter adds the clauses.
			self::CUTOFF_VAR => $this->rules->cutoff_local(),
			'orderby'       => array(
				'menu_order' => 'ASC',
				'title'      => 'ASC',
			),
		);

		if ( $criteria->matches_nothing ) {
			$vars['post__in'] = array( 0 );
			return $vars;
		}
		if ( $criteria->destination ) {
			$vars['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy'         => TourPostType::TAXONOMY,
					'field'            => 'term_id',
					'terms'            => array( $criteria->destination->term_id ),
					'include_children' => true,
				),
			);
		}
		if ( $criteria->available_only ) {
			$vars['cache_results'] = false; // Availability changes without invalidating the ID cache.
		}
		return $vars;
	}

	/**
	 * @param array<string,string> $clauses
	 * @return array<string,string>
	 */
	public function clauses( $clauses, $query ) {
		$criteria = $query instanceof \WP_Query ? $query->get( self::QUERY_VAR ) : null;
		if ( ! $criteria instanceof SearchCriteria || $criteria->matches_nothing ) {
			return $clauses;
		}
		$posts = \TourBooking\Support\Db::wpdb()->posts;

		if ( $criteria->available_only ) {
			$cutoff             = (string) $query->get( self::CUTOFF_VAR );
			$cutoff             = preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $cutoff ) ? $cutoff : $this->rules->cutoff_local();
			$clauses['where'] .= ' AND ' . $this->departures->bookable_exists_sql( "{$posts}.ID", $cutoff, $criteria->from, $criteria->to );
		}

		$sorting = SearchCriteria::SORT_DEFAULT !== $criteria->sort;
		if ( $criteria->has_price() || $sorting ) {
			$clauses['join'] .= $this->lookup->join_sql( $posts );
		}
		if ( $criteria->has_price() ) {
			$clauses['where'] .= $this->lookup->where_sql( $criteria->min_price, $criteria->max_price );
		}
		if ( $sorting ) {
			$clauses['orderby'] = $this->lookup->orderby_sql( SearchCriteria::SORT_PRICE_DESC === $criteria->sort );
		}
		return $clauses;
	}

	/**
	 * Queries that skipped WP_Query's caches (availability searches) still get their
	 * posts, meta and terms primed in bulk, so rendering cards stays N+1-free.
	 *
	 * @param \WP_Post[] $posts
	 * @return \WP_Post[]
	 */
	public function prime_caches( $posts, $query ) {
		if ( $posts && $query instanceof \WP_Query && $query->get( self::QUERY_VAR ) instanceof SearchCriteria && false === $query->get( 'cache_results' ) ) {
			update_post_caches( $posts, TourPostType::POST_TYPE, true, true );
		}
		return $posts;
	}
}
