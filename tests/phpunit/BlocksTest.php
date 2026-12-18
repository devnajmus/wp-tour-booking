<?php
/**
 * Gutenberg blocks: registration from block.json, server rendering through the same
 * search as the archive, attribute validation (also for hand-edited post content),
 * live availability without re-saving, and the editor preview endpoint's permissions.
 *
 * @package TourBooking
 */

namespace TourBooking\Tests;

use TourBooking\Frontend\Blocks;
use TourBooking\Plugin;
use TourBooking\Support\FrozenClock;
use TourBooking\Tours\DepartureRules;
use TourBooking\Tours\TourPostType;

final class BlocksTest extends TestCase {

	/** @param array<string,mixed> $attrs */
	private function block( string $name, array $attrs = array() ): string {
		$json = $attrs ? ' ' . wp_json_encode( $attrs ) : '';
		return do_blocks( "<!-- wp:{$name}{$json} /-->" );
	}

	private function cards( string $html ): int {
		return substr_count( $html, 'class="wptb-tour-card ' );
	}

	public function test_both_blocks_are_registered_from_block_json_as_dynamic_blocks(): void {
		$registry = \WP_Block_Type_Registry::get_instance();
		foreach ( array( Blocks::TOURS, Blocks::SEARCH ) as $name ) {
			$type = $registry->get_registered( $name );
			$this->assertInstanceOf( \WP_Block_Type::class, $type, $name );
			$this->assertTrue( $type->is_dynamic(), "{$name} renders on the server" );
			$this->assertSame( 3, $type->api_version );
			$this->assertContains( 'wptb-frontend', $type->style_handles, 'front-end CSS also loads in the editor iframe' );
			$this->assertNotEmpty( $type->editor_script_handles );
			$deps = wp_scripts()->registered[ $type->editor_script_handles[0] ]->deps;
			$this->assertContains( 'wp-server-side-render', $deps, 'preview is the real server output' );
			$this->assertContains( 'wp-blocks', $deps );
		}
		$this->assertSame( 'integer', $registry->get_registered( Blocks::TOURS )->attributes['destination']['type'], 'term ID: survives slug renames' );
	}

	public function test_editor_scripts_have_no_build_step_and_use_only_wp_globals(): void {
		foreach ( array( 'tours', 'tour-search' ) as $dir ) {
			$js = (string) file_get_contents( WPTB_DIR . "blocks/{$dir}/index.js" );
			$this->assertStringNotContainsString( 'import ', $js );
			$this->assertStringNotContainsString( 'require(', $js );
			$this->assertStringContainsString( 'save: function () {', $js );
		}
	}

	public function test_tours_block_filters_like_the_archive(): void {
		$italy = self::factory()->term->create( array( 'taxonomy' => TourPostType::TAXONOMY, 'slug' => 'italy' ) );
		$rome  = $this->make_tour( array( 'post_title' => 'Rome cheap', 'price' => '40.00' ) );
		$dear  = $this->make_tour( array( 'post_title' => 'Rome dear', 'price' => '400.00' ) );
		wp_set_object_terms( $rome, array( $italy ), TourPostType::TAXONOMY );
		wp_set_object_terms( $dear, array( $italy ), TourPostType::TAXONOMY );
		$this->make_tour( array( 'post_title' => 'Lisbon', 'price' => '40.00' ) );

		$html = $this->block( Blocks::TOURS, array( 'destination' => $italy, 'maxPrice' => '100' ) );
		$this->assertSame( 1, $this->cards( $html ) );
		$this->assertStringContainsString( 'Rome cheap', $html );
		$this->assertStringContainsString( 'wp-block-tour-booking-tours', $html );

		$sorted = $this->block( Blocks::TOURS, array( 'orderBy' => 'price_desc' ) );
		$this->assertLessThan( strpos( $sorted, 'Rome cheap' ), strpos( $sorted, 'Rome dear' ) );
	}

	public function test_departing_within_next_days_is_relative_to_today(): void {
		$soon  = $this->make_tour( array( 'post_title' => 'Soon' ) );
		$later = $this->make_tour( array( 'post_title' => 'Later' ) );
		$this->make_departure( $soon, 5, 3 );
		$this->make_departure( $later, 5, 20 );

		$html = $this->block( Blocks::TOURS, array( 'dateMode' => 'next', 'withinDays' => 7 ) );
		$this->assertStringContainsString( 'Soon', $html );
		$this->assertStringNotContainsString( 'Later', $html );
		$this->assertStringContainsString( 'Dates in your search', $html );

		$rules    = new DepartureRules( new FrozenClock( new \DateTimeImmutable( '2027-03-10 12:00:00', new \DateTimeZone( 'UTC' ) ) ) );
		$criteria = Blocks::tours_criteria( array( 'dateMode' => 'next', 'withinDays' => 7 ), $rules );
		$this->assertSame( array( '2027-03-10', '2027-03-17' ), array( $criteria->from, $criteria->to ) );
	}

	public function test_block_reflects_live_availability_without_resaving_the_post(): void {
		$tour = $this->make_tour( array( 'post_title' => 'Two seats' ) );
		$dep  = $this->make_departure( $tour, 2, 3 );
		$post = self::factory()->post->create( array( 'post_content' => '<!-- wp:tour-booking/tours {"onlyAvailable":true} /-->' ) );

		$this->assertStringContainsString( 'Two seats', apply_filters( 'the_content', get_post( $post )->post_content ) );
		$this->make_service()->create( $this->request( $dep, array( 'seats' => '2' ) ) );
		$this->assertStringNotContainsString( 'Two seats', apply_filters( 'the_content', get_post( $post )->post_content ), 'sold out now; the saved post did not change' );
	}

	public function test_deleted_destination_shows_an_empty_state_not_every_tour(): void {
		$this->make_tour( array( 'post_title' => 'Some tour' ) );
		$html = $this->block( Blocks::TOURS, array( 'destination' => 987654 ) );
		$this->assertSame( 0, $this->cards( $html ) );
		$this->assertStringContainsString( 'No tours match these settings', $html );
	}

	public function test_hostile_attributes_are_clamped_even_when_rendered_directly(): void {
		for ( $i = 0; $i < Blocks::MAX_TOURS + 2; $i++ ) {
			$this->make_tour( array( 'post_title' => "T{$i}" ) );
		}
		$blocks = new Blocks( new \TourBooking\Frontend\TourCatalog( $this->departures, Plugin::instance()->rules(), Plugin::instance()->search() ), Plugin::instance()->search(), Plugin::instance()->rules() );
		$html   = $blocks->render_tours(
			array(
				'limit'        => 100000,
				'columns'      => 99,
				'headingLevel' => 9,
				'minPrice'     => array( 'x' ),
				'dateMode'     => 'range',
				'dateFrom'     => "'; DROP TABLE x; --",
				'orderBy'      => 'RAND()',
				'destination'  => '-5',
			)
		);
		$this->assertSame( Blocks::MAX_TOURS, $this->cards( $html ) );
		$this->assertStringContainsString( '--wptb-columns:4', $html );
		$this->assertStringContainsString( '<h4 class="wptb-tour-card__title">', $html );

		// Through do_blocks WordPress first validates against block.json (bad enum => default).
		$this->assertStringContainsString( '<h3 class="wptb-tour-card__title">', $this->block( Blocks::TOURS, array( 'headingLevel' => 9, 'limit' => 1 ) ) );
	}

	public function test_view_all_link_opens_the_archive_with_the_same_search(): void {
		$italy = self::factory()->term->create( array( 'taxonomy' => TourPostType::TAXONOMY, 'slug' => 'italy' ) );
		$tour  = $this->make_tour( array( 'price' => '40.00' ) );
		wp_set_object_terms( $tour, array( $italy ), TourPostType::TAXONOMY );
		$this->make_departure( $tour, 5, 3 );

		$html = $this->block( Blocks::TOURS, array( 'destination' => $italy, 'maxPrice' => '100', 'onlyAvailable' => true, 'showViewAll' => true ) );
		$this->assertSame( 1, preg_match( '#<a class="wptb-button" href="([^"]+)">View all matching tours#', $html, $m ) );
		$url = html_entity_decode( $m[1] );
		$this->assertStringStartsWith( get_post_type_archive_link( TourPostType::POST_TYPE ), $url );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
		$this->assertSame( 'italy', $q['tour_dest'] ?? null );
		$this->assertSame( '100', $q['tour_max'] ?? null );
		$this->assertSame( Plugin::instance()->rules()->today(), $q['tour_from'] ?? null, '"only with seats" = available from today' );

		$this->assertStringNotContainsString( 'View all matching tours', $this->block( Blocks::TOURS, array( 'destination' => 987654, 'showViewAll' => true ) ), 'no link to an empty page' );
	}

	public function test_align_and_anchor_supports_reach_the_wrapper(): void {
		$this->make_tour();
		$html = $this->block( Blocks::TOURS, array( 'align' => 'wide', 'anchor' => 'our-tours' ) );
		$this->assertMatchesRegularExpression( '/<div class="([^"]*)" id="our-tours"/', $html );
		preg_match( '/<div class="([^"]*)" id="our-tours"/', $html, $m );
		$this->assertContains( 'alignwide', explode( ' ', $m[1] ) );
		$this->assertContains( 'wp-block-tour-booking-tours', explode( ' ', $m[1] ) );
	}

	public function test_search_block_renders_the_shared_form_with_its_options(): void {
		$html = $this->block( Blocks::SEARCH, array( 'showPrice' => false, 'showSort' => true, 'layout' => 'stacked', 'buttonText' => '<b>Go</b>' ) );
		$this->assertStringContainsString( 'wptb-search--stacked', $html );
		$this->assertStringContainsString( 'name="tour_dest"', $html );
		$this->assertStringContainsString( 'name="tour_from"', $html );
		$this->assertStringNotContainsString( 'name="tour_min"', $html );
		$this->assertStringContainsString( 'name="tour_sort"', $html );
		$this->assertStringContainsString( '>Go</button>', $html, 'markup stripped from the button text' );
		$this->assertStringContainsString( 'action="' . esc_url( get_post_type_archive_link( TourPostType::POST_TYPE ) ) . '"', $html );

		$default = $this->block( Blocks::SEARCH );
		$this->assertStringContainsString( '>Search tours</button>', $default );
		$this->assertStringNotContainsString( 'name="tour_sort"', $default );
	}

	public function test_two_search_forms_on_one_page_have_unique_field_ids(): void {
		$html = $this->block( Blocks::SEARCH ) . $this->block( Blocks::SEARCH );
		preg_match_all( '/ id="([^"]+)"/', $html, $m );
		$this->assertSame( count( $m[1] ), count( array_unique( $m[1] ) ) );
	}

	public function test_editor_preview_endpoint_requires_edit_rights(): void {
		$this->make_tour( array( 'post_title' => 'Preview me' ) );
		$route = '/wp/v2/block-renderer/' . Blocks::TOURS;

		wp_set_current_user( 0 );
		$anon_request = new \WP_REST_Request( 'GET', $route );
		$anon_request->set_param( 'context', 'edit' );
		$anon = rest_get_server()->dispatch( $anon_request );
		$this->assertContains( $anon->get_status(), array( 401, 403 ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$request = new \WP_REST_Request( 'GET', $route );
		$request->set_param( 'context', 'edit' );
		$request->set_param( 'attributes', array( 'limit' => 2 ) );
		$response = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertStringContainsString( 'Preview me', $response->get_data()['rendered'] );

		$bad = new \WP_REST_Request( 'GET', $route );
		$bad->set_param( 'context', 'edit' );
		$bad->set_param( 'attributes', array( 'dateMode' => 'yesterday' ) );
		$this->assertSame( 400, rest_get_server()->dispatch( $bad )->get_status(), 'attributes validated against block.json' );
	}

	public function test_shortcode_keeps_working_unchanged(): void {
		$this->make_tour( array( 'post_title' => 'Via shortcode' ) );
		$this->assertStringContainsString( 'Via shortcode', do_shortcode( '[tour_booking_tours limit="2"]' ) );
	}
}
