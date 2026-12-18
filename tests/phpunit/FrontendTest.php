<?php
/**
 * Customer-facing rendering: tour cards, the booking card's seat limits and price
 * summary, money formatting, plugin templates, and fixture images.
 *
 * @package TourBooking
 */

namespace TourBooking\Tests;

use TourBooking\Cli\Seeder;
use TourBooking\Frontend\TemplateLoader;
use TourBooking\Frontend\TourCatalog;
use TourBooking\Frontend\TourContent;
use TourBooking\Plugin;
use TourBooking\Support\Format;
use TourBooking\Tours\DepartureRules;
use TourBooking\Support\SystemClock;
use TourBooking\Tours\TourLookup;
use TourBooking\Tours\TourPostType;
use TourBooking\Tours\TourSearch;

final class FrontendTest extends TestCase {

	private function catalog(): TourCatalog {
		$rules = new DepartureRules( new SystemClock() );
		return new TourCatalog( $this->departures, $rules, new TourSearch( $this->departures, $rules, new TourLookup() ) );
	}

	private function content(): TourContent {
		return new TourContent( $this->departures, new DepartureRules( new SystemClock() ), $this->make_service() );
	}

	private function book( $departure, int $seats ): void {
		$this->make_service()->create( $this->request( $departure, array( 'seats' => (string) $seats ) ) );
	}

	public function test_upcoming_departures_for_many_tours_use_one_query(): void {
		$a = $this->make_tour();
		$b = $this->make_tour();
		$this->make_departure( $a, 5, 2 );
		$this->make_departure( $a, 5, 4 );
		$this->make_departure( $a, 5, 6 );
		$past = $this->make_departure( $b, 5, 1 );
		$this->departures->set_status( $past->id, 'cancelled' );
		$this->make_departure( $b, 5, 3 );

		global $wpdb;
		$before  = $wpdb->num_queries;
		$grouped = $this->departures->upcoming_for_tours( array( $a, $b, $a ), $this->make_service_rules()->cutoff_local(), 2 );

		$this->assertSame( 1, $wpdb->num_queries - $before );
		$this->assertCount( 2, $grouped[ $a ], 'limited per tour' );
		$this->assertLessThan( $grouped[ $a ][1]->start_date, $grouped[ $a ][0]->start_date, 'soonest first' );
		$this->assertCount( 1, $grouped[ $b ], 'cancelled departure excluded' );
	}

	private function make_service_rules(): DepartureRules {
		return new DepartureRules( new SystemClock() );
	}

	public function test_cards_show_price_destination_and_availability(): void {
		$country = self::factory()->term->create( array( 'taxonomy' => TourPostType::TAXONOMY, 'name' => 'Portugal' ) );
		$city    = self::factory()->term->create( array( 'taxonomy' => TourPostType::TAXONOMY, 'name' => 'Porto', 'parent' => $country ) );
		$open    = $this->make_tour( array( 'post_title' => 'Open tour', 'price' => '59.00' ) );
		wp_set_object_terms( $open, array( $city, $country ), TourPostType::TAXONOMY );
		$this->make_departure( $open, 10, 3 );

		$limited = $this->make_tour( array( 'post_title' => 'Limited tour' ) );
		$this->book( $this->make_departure( $limited, 4, 3 ), 2 );

		$sold = $this->make_tour( array( 'post_title' => 'Sold tour' ) );
		$this->book( $this->make_departure( $sold, 2, 3 ), 2 );

		$none = $this->make_tour( array( 'post_title' => 'No dates' ) );

		$cards = array_column( $this->catalog()->cards( array( $open, $limited, $sold, $none ) ), null, 'title' );

		$this->assertSame( '$59', $cards['Open tour']['price'] );
		$this->assertSame( 'Porto, Portugal', $cards['Open tour']['destination'], 'parent term folded into the city label' );
		$this->assertSame( 'available', $cards['Open tour']['status'] );
		$this->assertSame( 'limited', $cards['Limited tour']['status'] );
		$this->assertSame( 'sold-out', $cards['Sold tour']['status'] );
		$this->assertSame( 'sold-out', $cards['Sold tour']['dates'][0]['state'] );
		$this->assertSame( 'none', $cards['No dates']['status'] );
	}

	public function test_grid_escapes_titles_and_excerpts(): void {
		$tour = $this->make_tour( array( 'post_title' => 'Evil <script>alert(1)</script>', 'post_excerpt' => '<img src=x onerror=alert(2)>' ) );
		$html = $this->catalog()->render_grid( array( $tour ) );
		$this->assertStringNotContainsString( '<script>alert(1)', $html );
		$this->assertStringNotContainsString( 'onerror=alert(2)>', $html );
	}

	public function test_shortcode_filters_by_destination_and_limits(): void {
		$rome = self::factory()->term->create( array( 'taxonomy' => TourPostType::TAXONOMY, 'slug' => 'rome' ) );
		$in   = $this->make_tour( array( 'post_title' => 'In Rome' ) );
		wp_set_object_terms( $in, array( $rome ), TourPostType::TAXONOMY );
		$this->make_tour( array( 'post_title' => 'Elsewhere' ) );

		$html = do_shortcode( '[' . TourCatalog::SHORTCODE . ' destination="rome" limit="3"]' );
		$this->assertStringContainsString( 'In Rome', $html );
		$this->assertStringNotContainsString( 'Elsewhere', $html );
	}

	public function test_seat_selector_is_limited_by_selected_departure_and_max_per_booking(): void {
		$tour  = $this->make_tour( array( 'max' => 6, 'price' => '59.00' ) );
		$early = $this->make_departure( $tour, 6, 2 );
		$this->book( $early, 4 ); // 2 left.
		$this->make_departure( $tour, 20, 5 );

		$html = $this->content()->render( $tour );

		// First open departure is pre-selected and only 1..2 travellers are offered.
		$this->assertMatchesRegularExpression( '/value="' . $early->id . '"\s+data-seats-left="2"\s+checked/', $html );
		preg_match( '/<select id="wptb-seats".*?<\/select>/s', $html, $select );
		$this->assertSame( 2, substr_count( $select[0], '<option' ) );
		$this->assertStringContainsString( 'Only 2 left on this date.', $html );
		$this->assertStringContainsString( 'data-max-per-booking="6"', $html );
		$this->assertStringContainsString( '$59 × 1 traveller', html_entity_decode( $html ) );
	}

	public function test_sold_out_departures_are_disabled_and_skipped_for_preselection(): void {
		$tour = $this->make_tour();
		$sold = $this->make_departure( $tour, 2, 2 );
		$this->book( $sold, 2 );
		$open = $this->make_departure( $tour, 5, 4 );

		$html = $this->content()->render( $tour );
		$this->assertMatchesRegularExpression( '/value="' . $sold->id . '"\s+data-seats-left="0"\s+disabled/', $html );
		$this->assertMatchesRegularExpression( '/value="' . $open->id . '"\s+data-seats-left="5"\s+checked/', $html );
	}

	public function test_fully_sold_out_tour_shows_message_instead_of_form(): void {
		$tour = $this->make_tour();
		$this->book( $this->make_departure( $tour, 2, 2 ), 2 );
		$html = $this->content()->render( $tour );
		$this->assertStringNotContainsString( 'class="wptb-form"', $html );
		$this->assertStringContainsString( 'sold out', $html );
	}

	public function test_prefilled_departure_that_sold_out_falls_back_to_next_open_one(): void {
		$tour = $this->make_tour();
		$a    = $this->make_departure( $tour, 1, 2 );
		$b    = $this->make_departure( $tour, 5, 4 );
		$this->book( $a, 1 );
		$this->assertSame( $b->id, TourContent::selected_departure( $this->departures->upcoming_for_tour( $tour, $this->make_service_rules()->cutoff_local() ), (string) $a->id )->id );
	}

	public function test_money_formatting(): void {
		$this->assertSame( '$59.00', Format::money( '59', 'USD' ), 'e-mails and admin keep cents' );
		$this->assertSame( '$59', Format::money( '59.00', 'USD', true ) );
		$this->assertSame( '$59.50', Format::money( '59.5', 'usd', true ) );
		$this->assertSame( '€1,250', Format::money( '1250', 'EUR', true ) );
		$this->assertSame( '12.00 XYZ', Format::money( '12', 'XYZ' ) );
	}

	public function test_block_templates_are_registered_without_overriding_themes(): void {
		if ( ! function_exists( 'register_block_template' ) ) {
			$this->markTestSkipped( 'WordPress < 6.7' );
		}
		$registry = \WP_Block_Templates_Registry::get_instance();
		foreach ( array_keys( TemplateLoader::block_templates() ) as $slug ) {
			$this->assertTrue( $registry->is_registered( TemplateLoader::NAMESPACE . '//' . $slug ), $slug );
		}
		$archive = TemplateLoader::block_templates()[ 'archive-' . TourPostType::POST_TYPE ]['content'];
		$this->assertStringNotContainsString( 'wp:shortcode', $archive, 'bare shortcode: a Shortcode block would wpautop() the output' );
	}

	public function test_seeder_rejects_images_outside_the_fixture_directory(): void {
		$seeder = new Seeder( Plugin::instance() );
		$this->expectException( \RuntimeException::class );
		$seeder->seed(
			array(
				'tours' => array(
					array(
						'slug'  => 'traversal-tour',
						'title' => 'Traversal',
						'price' => '10',
						'image' => array( 'file' => '../../wp-config.php' ),
					),
				),
			),
			dirname( __DIR__, 2 ) . '/fixtures'
		);
	}

	public function test_seeder_attaches_fixture_image_once_with_credit_caption(): void {
		$data   = array(
			'tours' => array(
				array(
					'slug'  => 'image-tour',
					'title' => 'Image tour',
					'price' => '10',
					'image' => array(
						'file'   => 'images/porto-wine-cellars.jpg',
						'alt'    => 'Boats',
						'credit' => 'Photo: Someone, CC BY 4.0',
					),
				),
			),
		);
		$fixtures = dirname( __DIR__, 2 ) . '/fixtures';
		$stats    = ( new Seeder( Plugin::instance() ) )->seed( $data, $fixtures );
		$tour     = get_page_by_path( 'image-tour', OBJECT, TourPostType::POST_TYPE );
		$image    = (int) get_post_thumbnail_id( $tour );

		try {
			$this->assertSame( 1, $stats['images'] );
			$this->assertSame( 'Photo: Someone, CC BY 4.0', wp_get_attachment_caption( $image ) );
			$this->assertSame( 'Boats', get_post_meta( $image, '_wp_attachment_image_alt', true ) );
			$again = ( new Seeder( Plugin::instance() ) )->seed( $data, $fixtures );
			$this->assertSame( 0, $again['images'], 'second run keeps the existing image' );
		} finally {
			wp_delete_attachment( $image, true ); // Remove the copied files from the uploads folder.
		}
	}

	public function test_no_sql_in_templates(): void {
		foreach ( glob( WPTB_DIR . 'templates/*.php' ) as $template ) {
			$this->assertDoesNotMatchRegularExpression( '/\$wpdb|Db::/', (string) file_get_contents( $template ), basename( $template ) );
		}
	}
}
