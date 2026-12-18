<?php
/**
 * Tour search accuracy and performance (TourSearch + archive + cards).
 *
 * The key rule: a date search matches a tour only if ONE departure is inside the window
 * AND scheduled AND has a seat AND starts after "now" (site timezone). A sold-out
 * departure in the window plus an open one outside it must not match.
 *
 * Fixed dates come from a FrozenClock (site timezone Europe/London): "today" is
 * 2027-03-10, 12:00 local.
 *
 * @package TourBooking
 */

namespace TourBooking\Tests;

use TourBooking\Frontend\TourCatalog;
use TourBooking\Support\FrozenClock;
use TourBooking\Tours\DepartureRules;
use TourBooking\Tours\SearchCriteria;
use TourBooking\Tours\TourLookup;
use TourBooking\Tours\TourPostType;
use TourBooking\Tours\TourSearch;

final class SearchTest extends TestCase {

	private DepartureRules $rules;
	private TourSearch $search;

	/** @var array<int,string[]> */
	private array $query_log = array();

	public function set_up(): void {
		parent::set_up();
		$this->rules  = new DepartureRules( new FrozenClock( new \DateTimeImmutable( '2027-03-10 12:00:00', new \DateTimeZone( 'UTC' ) ) ) );
		$this->search = new TourSearch( $this->departures, $this->rules, new TourLookup() );
	}

	private function term( string $slug, int $parent = 0 ): int {
		return self::factory()->term->create(
			array(
				'taxonomy' => TourPostType::TAXONOMY,
				'slug'     => $slug,
				'name'     => ucfirst( $slug ),
				'parent'   => $parent,
			)
		);
	}

	/** @param int[] $terms */
	private function tour( string $title, string $price, array $terms = array(), array $extra = array() ): int {
		$id = $this->make_tour( array_merge( array( 'post_title' => $title, 'price' => $price ), $extra ) );
		if ( $terms ) {
			wp_set_object_terms( $id, $terms, TourPostType::TAXONOMY );
		}
		return $id;
	}

	/** Departure on a fixed site-local date; $reserved seats already taken. */
	private function dep( int $tour, string $date, int $capacity = 5, int $reserved = 0, string $time = '10:00:00', string $status = 'scheduled' ): int {
		$d = $this->make_departure_at( $tour, $date, $time, $capacity );
		if ( $reserved ) {
			$this->departures->reserve_seats( $d->id, $reserved, '2000-01-01 00:00:00' );
		}
		if ( 'scheduled' !== $status ) {
			$this->departures->set_status( $d->id, $status );
		}
		return $d->id;
	}

	/**
	 * @param array<string,mixed> $input SearchCriteria::from_array() input.
	 * @return string[] Matching tour titles, in result order.
	 */
	private function titles( array $input, int $per_page = 50 ): array {
		$query = $this->search->query( SearchCriteria::from_array( $input, $this->rules ), $per_page );
		return array_map( static fn( $p ) => $p->post_title, $query->posts );
	}

	private function sorted( array $titles ): array {
		sort( $titles );
		return $titles;
	}

	public function test_destination_includes_child_destinations_without_duplicates(): void {
		$portugal = $this->term( 'portugal' );
		$porto    = $this->term( 'porto', $portugal );
		$italy    = $this->term( 'italy' );
		$this->tour( 'Porto walk', '30', array( $porto ) );
		$this->tour( 'Douro (tagged twice)', '400', array( $porto, $portugal ) );
		$this->tour( 'Rome walk', '40', array( $italy ) );

		$query = $this->search->query( SearchCriteria::from_array( array( 'destination' => 'portugal' ), $this->rules ), 10, 1, false );
		$this->assertSame( array( 'Douro (tagged twice)', 'Porto walk' ), $this->sorted( wp_list_pluck( $query->posts, 'post_title' ) ) );
		$this->assertSame( 2, $query->found_posts, 'a tour in two matching terms is counted once' );
		$this->assertSame( array( 'Douro (tagged twice)', 'Porto walk' ), $this->sorted( $this->titles( array( 'destination' => 'porto' ) ) ) );
	}

	public function test_price_range_is_inclusive_and_numeric_not_textual(): void {
		foreach ( array( '9.99', '49.99', '50.00', '100.00', '100.01', '1000.00' ) as $price ) {
			$this->tour( "P{$price}", $price );
		}
		$this->assertSame( array( 'P100.00', 'P50.00' ), $this->sorted( $this->titles( array( 'min_price' => '50', 'max_price' => '100' ) ) ) );
		// "1000" < "200" as text; must compare as numbers.
		$this->assertSame( array( 'P1000.00' ), $this->titles( array( 'min_price' => '200' ) ) );
		$this->assertSame( array( 'P9.99' ), $this->titles( array( 'max_price' => '10' ) ) );
	}

	public function test_date_window_needs_one_departure_that_is_inside_open_and_scheduled(): void {
		$a = $this->tour( 'A: sold out inside, open outside', '50' );
		$this->dep( $a, '2027-03-15', 4, 4 );
		$this->dep( $a, '2027-03-25', 4, 0 );

		$b = $this->tour( 'B: open inside', '50' );
		$this->dep( $b, '2027-03-16', 4, 3 );

		$c = $this->tour( 'C: cancelled inside', '50' );
		$this->dep( $c, '2027-03-16', 4, 0, '10:00:00', 'cancelled' );

		$d = $this->tour( 'D: on both boundary days', '50' );
		$this->dep( $d, '2027-03-14', 4 );
		$this->dep( $d, '2027-03-20', 4 );

		$e = $this->tour( 'E: no departures', '50' );

		$this->assertSame(
			array( 'B: open inside', 'D: on both boundary days' ),
			$this->sorted( $this->titles( array( 'from' => '2027-03-14', 'to' => '2027-03-20' ) ) )
		);
		$this->assertSame( array( 'D: on both boundary days' ), $this->titles( array( 'from' => '2027-03-20', 'to' => '2027-03-20' ) ), 'single day, inclusive' );
		$this->assertSame( array( 'D: on both boundary days' ), $this->titles( array( 'from' => '2027-03-14', 'to' => '2027-03-14' ) ) );
		$this->assertContains( 'A: sold out inside, open outside', $this->titles( array( 'from' => '2027-03-21' ) ), 'open-ended window reaches the open departure' );
		unset( $e );
	}

	public function test_departure_earlier_today_is_not_bookable_but_later_today_is(): void {
		$morning = $this->tour( 'Started this morning', '50' );
		$this->dep( $morning, '2027-03-10', 5, 0, '09:00:00' );
		$evening = $this->tour( 'Tonight', '50' );
		$this->dep( $evening, '2027-03-10', 5, 0, '19:00:00' );

		$this->assertSame( array( 'Tonight' ), $this->titles( array( 'from' => '2027-03-10', 'to' => '2027-03-10' ) ) );
	}

	public function test_today_follows_the_site_timezone(): void {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		// 2027-01-20 11:30 UTC = 2027-01-21 00:30 in Auckland.
		$rules  = new DepartureRules( new FrozenClock( new \DateTimeImmutable( '2027-01-20 11:30:00', new \DateTimeZone( 'UTC' ) ) ) );
		$search = new TourSearch( $this->departures, $rules, new TourLookup() );

		$t = $this->tour( 'Auckland tour', '50' );
		$this->dep( $t, '2027-01-20', 5, 0, '22:00:00' ); // Over in Auckland, still "later today" in UTC.
		$query = $search->query( SearchCriteria::from_array( array( 'from' => '2027-01-20', 'to' => '2027-01-21' ), $rules ), 10 );
		$this->assertSame( array(), $query->posts );

		$this->dep( $t, '2027-01-21', 5, 0, '09:00:00' );
		$query = $search->query( SearchCriteria::from_array( array( 'from' => '2027-01-20', 'to' => '2027-01-21' ), $rules ), 10 );
		$this->assertCount( 1, $query->posts );
	}

	/**
	 * Every combination of destination × date × price, each tour designed to fail
	 * exactly one condition (or none). Only the all-pass tour may match.
	 */
	public function test_combined_filters_return_exactly_the_tours_meeting_every_condition(): void {
		$portugal = $this->term( 'portugal' );
		$lisbon   = $this->term( 'lisbon', $portugal );
		$italy    = $this->term( 'italy' );

		$ok = $this->tour( 'Match', '80', array( $lisbon ) );
		$this->dep( $ok, '2027-03-15' );

		$wrong_place = $this->tour( 'Wrong destination', '80', array( $italy ) );
		$this->dep( $wrong_place, '2027-03-15' );

		$wrong_price = $this->tour( 'Too expensive', '180', array( $lisbon ) );
		$this->dep( $wrong_price, '2027-03-15' );

		$wrong_date = $this->tour( 'Outside dates', '80', array( $lisbon ) );
		$this->dep( $wrong_date, '2027-04-15' );

		$full = $this->tour( 'Sold out in window', '80', array( $lisbon ) );
		$this->dep( $full, '2027-03-15', 3, 3 );

		$draft = $this->tour( 'Draft', '80', array( $lisbon ), array( 'post_status' => 'draft' ) );
		$this->dep( $draft, '2027-03-15' );

		$input = array(
			'destination' => 'portugal',
			'from'        => '2027-03-12',
			'to'          => '2027-03-20',
			'min_price'   => '50',
			'max_price'   => '100',
		);
		$this->assertSame( array( 'Match' ), $this->titles( $input ) );

		// Dropping one filter lets exactly the tour that failed it back in.
		$this->assertSame( array( 'Match', 'Wrong destination' ), $this->sorted( $this->titles( array_diff_key( $input, array( 'destination' => 1 ) ) ) ) );
		$this->assertSame( array( 'Match', 'Too expensive' ), $this->sorted( $this->titles( array_diff_key( $input, array( 'max_price' => 1 ) ) ) ) );
		$this->assertSame( array( 'Match', 'Outside dates' ), $this->sorted( $this->titles( array_diff_key( $input, array( 'to' => 1 ) ) ) ) );
	}

	public function test_sorting_by_price_orders_numerically_with_a_stable_tie_break(): void {
		$this->tour( 'Cheap', '9.50' );
		$this->tour( 'Mid first', '120' );
		$this->tour( 'Mid second', '120' );
		$this->tour( 'Dear', '1500' );
		$unpriced = $this->make_tour( array( 'post_title' => 'No price yet' ) );
		delete_post_meta( $unpriced, TourPostType::META_PRICE );

		// Ties follow the tour ID in the sort direction: the price index order (see TourLookup::orderby_sql()).
		$this->assertSame( array( 'Cheap', 'Mid first', 'Mid second', 'Dear' ), $this->titles( array( 'sort' => 'price_asc' ) ) );
		$this->assertSame( array( 'Dear', 'Mid second', 'Mid first', 'Cheap' ), $this->titles( array( 'sort' => 'price_desc' ) ) );
		$this->assertNotContains( 'No price yet', $this->titles( array( 'max_price' => '5000' ) ), 'a price filter needs a price' );
		$this->assertContains( 'No price yet', $this->titles( array() ), 'the default order still lists it' );
	}

	public function test_only_available_without_dates_hides_fully_sold_out_tours(): void {
		$open = $this->tour( 'Has seats', '50' );
		$this->dep( $open, '2027-03-20', 4, 3 );
		$full = $this->tour( 'All sold out', '50' );
		$this->dep( $full, '2027-03-20', 4, 4 );
		$this->dep( $full, '2027-03-27', 4, 4 );
		$past = $this->tour( 'Only past dates', '50' );
		$this->dep( $past, '2027-03-01' );

		$this->assertSame( array( 'All sold out', 'Has seats', 'Only past dates' ), $this->sorted( $this->titles( array() ) ), 'unfiltered list unchanged' );
		$this->assertSame( array( 'Has seats' ), $this->titles( array( 'available' => true ) ) );
	}

	public function test_selling_the_last_seat_removes_the_tour_from_date_results(): void {
		$tour = $this->tour( 'Last seat', '50' );
		$this->dep( $tour, '2027-03-15', 2, 1 );
		$input = array( 'from' => '2027-03-14', 'to' => '2027-03-16' );
		$this->assertSame( array( 'Last seat' ), $this->titles( $input ) );

		// A real booking through the booking service takes the last seat...
		$service = $this->make_service( $this->rules->clock() );
		$dep     = $this->departures->find_slot( $tour, '2027-03-15', '10:00:00' );
		$result = $service->create( $this->request( $dep, array( 'seats' => '1' ) ) );
		$this->assertSame( array(), $this->titles( $input ), 'search and booking share one availability rule' );

		// ...and cancelling it gives the tour back to the search.
		$service->cancel( $result->booking->id );
		$this->assertSame( array( 'Last seat' ), $this->titles( $input ) );
	}

	public function test_matches_nothing_returns_no_posts(): void {
		$this->tour( 'Any', '50' );
		$this->assertSame( array(), $this->titles( array( 'destination' => 'nowhere' ) ) );
	}

	public function test_cards_show_the_matching_departures_and_link_to_the_first_open_one(): void {
		$tour  = $this->tour( 'Card tour', '50' );
		$sold  = $this->dep( $tour, '2027-03-15', 3, 3 );
		$open  = $this->dep( $tour, '2027-03-16', 3, 1 );
		$later = $this->dep( $tour, '2027-04-30', 3 );

		$catalog  = new TourCatalog( $this->departures, $this->rules, $this->search );
		$criteria = SearchCriteria::from_array( array( 'from' => '2027-03-14', 'to' => '2027-03-20' ), $this->rules );
		$cards    = $catalog->cards( array( $tour ), $criteria );

		$this->assertCount( 1, $cards[0]['dates'], 'only bookable departures inside the window' );
		$this->assertStringContainsString( TourCatalog::DEPARTURE_PARAM . '=' . $open, $cards[0]['url'] );
		$this->assertStringContainsString( 'Dates in your search', $catalog->render_grid( array( $tour ), 2, $criteria ) );

		// Without a search: the next departures, as in Task 0, plain permalink.
		$plain = $catalog->cards( array( $tour ) );
		$this->assertCount( 3, $plain[0]['dates'] );
		$this->assertStringNotContainsString( TourCatalog::DEPARTURE_PARAM, $plain[0]['url'] );
		unset( $sold, $later );
	}

	public function test_tour_page_preselects_the_searched_departure_only_if_it_is_open(): void {
		$tour  = $this->make_tour();
		$first = $this->make_departure( $tour, 5, 2 );
		$other = $this->make_departure( $tour, 5, 6 );
		$content = new \TourBooking\Frontend\TourContent( $this->departures, new DepartureRules( new \TourBooking\Support\SystemClock() ), $this->make_service() );

		$_GET[ TourCatalog::DEPARTURE_PARAM ] = (string) $other->id;
		$this->assertMatchesRegularExpression( '/value="' . $other->id . '"[^>]*checked/', $content->render( $tour ) );

		$_GET[ TourCatalog::DEPARTURE_PARAM ] = '999999'; // Not on this tour: falls back to the first open one.
		$this->assertMatchesRegularExpression( '/value="' . $first->id . '"[^>]*checked/', $content->render( $tour ) );

		$_GET[ TourCatalog::DEPARTURE_PARAM ] = array( 'x' ); // Malformed: ignored.
		$this->assertMatchesRegularExpression( '/value="' . $first->id . '"[^>]*checked/', $content->render( $tour ) );
	}

	public function test_rendering_search_results_takes_a_fixed_number_of_queries(): void {
		$count = function ( int $tours ): int {
			$ids = array();
			for ( $i = 0; $i < $tours; $i++ ) {
				$id    = $this->tour( "Q{$tours}-{$i}", (string) ( 40 + $i ) );
				$image = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $id );
				set_post_thumbnail( $id, $image );
				$this->dep( $id, '2027-03-15' );
				$this->dep( $id, '2027-03-16' );
				$ids[] = $id;
			}
			wp_cache_flush();
			$catalog  = new TourCatalog( $this->departures, $this->rules, $this->search );
			$criteria = SearchCriteria::from_array( array( 'from' => '2027-03-14', 'to' => '2027-03-20', 'min_price' => '1' ), $this->rules );

			global $wpdb;
			$log    = array();
			$spy    = static function ( $sql ) use ( &$log ) {
				$log[] = preg_replace( array( '/\d+/', '/IN \((N,?\s*)+\)/' ), array( 'N', 'IN (N)' ), preg_replace( '/\s+/', ' ', $sql ) );
				return $sql;
			};
			add_filter( 'query', $spy );
			$before = $wpdb->num_queries;
			$query  = $this->search->query( $criteria, 50 );
			$html   = $catalog->render_grid( array_values( array_filter( $query->posts, static fn( $p ) => in_array( $p->ID, $ids, true ) ) ), 2, $criteria );
			$this->assertSame( $tours, substr_count( $html, 'class="wptb-tour-card ' ) );
			$queries = $wpdb->num_queries - $before;
			remove_filter( 'query', $spy );
			$this->query_log[ $tours ] = $log;
			foreach ( $ids as $id ) {
				wp_delete_post( $id, true );
			}
			return $queries;
		};
		$count( 1 ); // Warm-up: core loads theme roots once per process (static cache), whichever render comes first.
		$small = $count( 2 );
		$large = $count( 8 );
		$s     = array_count_values( $this->query_log[2] );
		$l     = array_count_values( $this->query_log[8] );
		$extra = array( 'only/more with 8 tours' => array_diff_assoc( $l, $s ), 'only/more with 2 tours' => array_diff_assoc( $s, $l ) );
		$this->assertSame( $small, $large, "query count must not grow with the number of cards ({$small} vs {$large}):\n" . print_r( $extra, true ) ); // phpcs:ignore
	}

	public function test_availability_searches_bypass_the_wp_query_id_cache_but_prime_post_caches(): void {
		$tour = $this->tour( 'Cached?', '50' );
		$this->dep( $tour, '2027-03-15' );
		$args = $this->search->query_args( SearchCriteria::from_array( array( 'from' => '2027-03-14' ), $this->rules ), 10 );
		$this->assertFalse( $args['cache_results'], 'seat changes do not invalidate WP_Query\'s ID cache' );
		$this->assertArrayNotHasKey( 'cache_results', $this->search->query_args( SearchCriteria::from_array( array( 'min_price' => '1' ), $this->rules ), 10 ) );

		$query = new \WP_Query( $args );
		global $wpdb;
		$before = $wpdb->num_queries;
		get_post_meta( $tour, TourPostType::META_PRICE, true );
		get_the_terms( $tour, TourPostType::TAXONOMY );
		$this->assertSame( $before, $wpdb->num_queries, 'meta and terms primed in bulk' );
		$this->assertCount( 1, $query->posts );
	}

	public function test_search_sql_contains_no_database_clock_functions(): void {
		$query = $this->search->query( SearchCriteria::from_array( array( 'from' => '2027-03-11', 'min_price' => '1', 'sort' => 'price_asc' ), $this->rules ), 5 );
		$this->assertStringNotContainsStringIgnoringCase( 'NOW()', $query->request );
		$this->assertStringNotContainsStringIgnoringCase( 'CURDATE', $query->request );
		$this->assertStringContainsString( "'2027-03-10 12:00:00'", $query->request, 'site-local cutoff computed in PHP' );
	}

	// ---- the tours archive (main query) ---------------------------------------------

	public function test_archive_applies_the_search_from_the_url(): void {
		$portugal = $this->term( 'portugal' );
		$this->tour( 'Lisbon cheap', '30', array( $portugal ) );
		$this->tour( 'Lisbon dear', '300', array( $portugal ) );
		$this->tour( 'Elsewhere cheap', '30' );

		$this->go_to( add_query_arg( array( 'tour_dest' => 'portugal', 'tour_max' => '100' ), get_post_type_archive_link( TourPostType::POST_TYPE ) ) );
		global $wp_query;
		$this->assertTrue( is_post_type_archive( TourPostType::POST_TYPE ) );
		$this->assertSame( array( 'Lisbon cheap' ), wp_list_pluck( $wp_query->posts, 'post_title' ) );
		$this->assertSame( 1, (int) $wp_query->found_posts );

		$html = do_shortcode( '[' . TourCatalog::ARCHIVE_SHORTCODE . ']' );
		$this->assertStringContainsString( '1 tour matches your search', $html );
		$this->assertStringContainsString( 'Clear search', $html );
		$this->assertMatchesRegularExpression( '/<option value="portugal"\s+selected/', $html, 'form shows the current search' );
		$this->assertStringContainsString( 'value="100"', $html );
	}

	public function test_archive_without_search_parameters_is_unchanged(): void {
		$this->tour( 'One', '30' );
		$this->tour( 'Two', '300' );
		$this->go_to( get_post_type_archive_link( TourPostType::POST_TYPE ) );
		global $wp_query;
		$this->assertCount( 2, $wp_query->posts );
		$this->assertNull( $wp_query->get( TourSearch::QUERY_VAR ) ?: null );
		$html = do_shortcode( '[' . TourCatalog::ARCHIVE_SHORTCODE . ']' );
		$this->assertStringContainsString( '2 tours', $html );
		$this->assertStringNotContainsString( 'Clear search', $html );
		$this->assertArrayNotHasKey( 'noindex', apply_filters( 'wp_robots', array() ) );
	}

	public function test_filtered_archive_is_noindex_and_pagination_keeps_the_search(): void {
		for ( $i = 1; $i <= TourCatalog::PER_PAGE + 2; $i++ ) {
			$this->tour( sprintf( 'Tour %02d', $i ), '50' );
		}
		$this->tour( 'Too dear', '500' );
		$this->go_to( add_query_arg( array( 'tour_max' => '60' ), get_post_type_archive_link( TourPostType::POST_TYPE ) ) );
		global $wp_query;
		$this->assertSame( TourCatalog::PER_PAGE + 2, (int) $wp_query->found_posts );
		$this->assertSame( 2, (int) $wp_query->max_num_pages );

		$robots = apply_filters( 'wp_robots', array() );
		$this->assertTrue( $robots['noindex'] ?? false );

		$html = do_shortcode( '[' . TourCatalog::ARCHIVE_SHORTCODE . ']' );
		$this->assertSame( 1, preg_match( '#<a class="next page-numbers" href="([^"]+)"#', $html, $m ) );
		parse_str( (string) wp_parse_url( html_entity_decode( $m[1] ), PHP_URL_QUERY ), $q );
		$this->assertSame( '60', $q['tour_max'] ?? null, 'page 2 link carries the search' );
	}

	public function test_archive_shows_notices_and_never_reflects_raw_input(): void {
		$this->tour( 'Any', '50' );
		$payload = '"><script>alert(1)</script>';
		$this->go_to( add_query_arg( array( 'tour_dest' => $payload, 'tour_min' => $payload, 'tour_from' => $payload ), get_post_type_archive_link( TourPostType::POST_TYPE ) ) );
		$html = do_shortcode( '[' . TourCatalog::ARCHIVE_SHORTCODE . ']' );
		$this->assertStringNotContainsString( '<script>alert(1)', $html );
		$this->assertStringContainsString( 'We could not find that destination', $html );
		$this->assertStringContainsString( 'A date was not valid', $html );
		$this->assertStringContainsString( 'A price was not valid', $html );
	}

	public function test_destination_archive_keeps_its_term_and_form_preselects_it(): void {
		$italy = $this->term( 'italy' );
		$this->tour( 'Rome', '50', array( $italy ) );
		$this->tour( 'Rome dear', '500', array( $italy ) );
		$this->tour( 'Lisbon', '50' );
		$this->go_to( add_query_arg( array( 'tour_max' => '100', 'tour_dest' => 'other' ), get_term_link( $italy ) ) );
		global $wp_query;
		$this->assertSame( array( 'Rome' ), wp_list_pluck( $wp_query->posts, 'post_title' ), 'the archive term wins over a tour_dest parameter' );
		$html = do_shortcode( '[' . TourCatalog::ARCHIVE_SHORTCODE . ']' );
		$this->assertMatchesRegularExpression( '/<option value="italy"\s+selected/', $html );
		$this->assertStringContainsString( 'action="' . esc_url( get_post_type_archive_link( TourPostType::POST_TYPE ) ) . '"', $html, 'the form searches all tours' );
	}

	public function test_search_form_lists_destinations_hierarchically(): void {
		$portugal = $this->term( 'portugal' );
		$lisbon   = $this->term( 'lisbon', $portugal );
		$this->tour( 'L', '50', array( $lisbon ) );
		$html = ( new TourCatalog( $this->departures, $this->rules, $this->search ) )->search_form( SearchCriteria::none() );
		$this->assertMatchesRegularExpression( '/value="portugal"[^>]*>\s*Portugal.*value="lisbon"[^>]*>\s*\x{2003}Lisbon/su', $html );
		$this->assertStringContainsString( 'min="2027-03-10"', $html, 'date inputs start at today (site timezone)' );
		$this->assertStringContainsString( 'role="search"', $html );
	}
}
