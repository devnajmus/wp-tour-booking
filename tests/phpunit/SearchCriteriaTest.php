<?php
/**
 * Search input validation (SearchCriteria): strict dates in the site timezone, decimal
 * prices, swaps, past windows, unknown destinations never silently broadening the
 * search, and adversarial input (arrays, injection strings, impossible dates).
 *
 * @package TourBooking
 */

namespace TourBooking\Tests;

use TourBooking\Support\FrozenClock;
use TourBooking\Support\SystemClock;
use TourBooking\Tours\DepartureRules;
use TourBooking\Tours\SearchCriteria;
use TourBooking\Tours\TourPostType;

final class SearchCriteriaTest extends TestCase {

	private function rules( string $utc = '2027-03-10 12:00:00' ): DepartureRules {
		return new DepartureRules( new FrozenClock( new \DateTimeImmutable( $utc, new \DateTimeZone( 'UTC' ) ) ) );
	}

	/** @param array<string,mixed> $get */
	private function from_get( array $get, ?DepartureRules $rules = null ): SearchCriteria {
		return SearchCriteria::from_request( $get, $rules ?? $this->rules() );
	}

	public function test_no_input_is_an_unfiltered_search(): void {
		$c = $this->from_get( array() );
		$this->assertFalse( $c->is_filtered() );
		$this->assertFalse( $c->available_only );
		$this->assertSame( array(), $c->notices );
		$this->assertSame( array(), $c->to_params() );
	}

	public function test_valid_search_is_parsed_and_normalised(): void {
		$portugal = self::factory()->term->create( array( 'taxonomy' => TourPostType::TAXONOMY, 'slug' => 'portugal', 'name' => 'Portugal' ) );
		$c        = $this->from_get(
			array(
				'tour_dest' => 'portugal',
				'tour_from' => '2027-03-12',
				'tour_to'   => '2027-03-20',
				'tour_min'  => '50',
				'tour_max'  => '99.5',
				'tour_sort' => 'price_desc',
			)
		);
		$this->assertSame( $portugal, $c->destination->term_id );
		$this->assertSame( array( '2027-03-12', '2027-03-20' ), array( $c->from, $c->to ) );
		$this->assertSame( array( '50.00', '99.50' ), array( $c->min_price, $c->max_price ) );
		$this->assertSame( SearchCriteria::SORT_PRICE_DESC, $c->sort );
		$this->assertTrue( $c->available_only, 'a date window always means "with seats in it"' );
		$this->assertSame( array(), $c->notices );
		$this->assertSame(
			array(
				'tour_dest' => 'portugal',
				'tour_from' => '2027-03-12',
				'tour_to'   => '2027-03-20',
				'tour_min'  => '50',
				'tour_max'  => '99.50',
				'tour_sort' => 'price_desc',
			),
			$c->to_params()
		);
		// Round trip: the URL a search produces parses back to the same search.
		$again = $this->from_get( $c->to_params() );
		$this->assertEquals( $c, $again );
	}

	public function test_destination_accepts_slug_or_id(): void {
		$id = self::factory()->term->create( array( 'taxonomy' => TourPostType::TAXONOMY, 'slug' => 'kyoto' ) );
		$this->assertSame( $id, SearchCriteria::from_array( array( 'destination' => 'kyoto' ), $this->rules() )->destination->term_id );
		$this->assertSame( $id, SearchCriteria::from_array( array( 'destination' => $id ), $this->rules() )->destination->term_id );
		$this->assertNull( SearchCriteria::from_array( array( 'destination' => 0 ), $this->rules() )->destination, '0 = any' );
	}

	public function test_unknown_destination_matches_nothing_instead_of_everything(): void {
		$category = self::factory()->term->create( array( 'taxonomy' => 'category', 'slug' => 'news' ) );
		foreach ( array( 'atlantis', (string) $category, '999999' ) as $value ) {
			$c = $this->from_get( array( 'tour_dest' => $value ) );
			$this->assertTrue( $c->matches_nothing, "{$value}: must not broaden to all tours" );
			$this->assertContains( 'unknown_destination', $c->notices );
			$this->assertTrue( $c->is_filtered() );
		}
	}

	/** @return array<string,array{0:array<string,mixed>,1:string}> */
	public function adversarial_input(): array {
		return array(
			'array destination'    => array( array( 'tour_dest' => array( 'portugal' ) ), 'invalid_input' ),
			'huge destination'     => array( array( 'tour_dest' => str_repeat( 'a', 5000 ) ), 'invalid_input' ),
			'array date'           => array( array( 'tour_from' => array( '2027-03-12' ) ), 'invalid_date' ),
			'impossible date'      => array( array( 'tour_from' => '2027-02-30' ), 'invalid_date' ),
			'other date format'    => array( array( 'tour_from' => '12/03/2027' ), 'invalid_date' ),
			'unpadded date'        => array( array( 'tour_to' => '2027-3-5' ), 'invalid_date' ),
			'SQL in date'          => array( array( 'tour_to' => "2027-03-12' OR '1'='1" ), 'invalid_date' ),
			'year 0001'            => array( array( 'tour_from' => '0001-01-01' ), 'invalid_date' ),
			'negative price'       => array( array( 'tour_min' => '-5' ), 'invalid_price' ),
			'exponent price'       => array( array( 'tour_max' => '1e3' ), 'invalid_price' ),
			'three decimals'       => array( array( 'tour_max' => '12.345' ), 'invalid_price' ),
			'text price'           => array( array( 'tour_min' => 'abc' ), 'invalid_price' ),
			'SQL in price'         => array( array( 'tour_max' => '100 OR 1=1' ), 'invalid_price' ),
			'array price'          => array( array( 'tour_max' => array( 100 ) ), 'invalid_price' ),
			'oversized price'      => array( array( 'tour_max' => '123456789' ), 'invalid_price' ),
			'unknown sort'         => array( array( 'tour_sort' => 'RAND()' ), 'invalid_input' ),
			'array sort'           => array( array( 'tour_sort' => array( 'price_asc' ) ), 'invalid_input' ),
			'script in sort'       => array( array( 'tour_sort' => '<script>' ), 'invalid_input' ),
		);
	}

	/**
	 * @dataProvider adversarial_input
	 * @param array<string,mixed> $get
	 */
	public function test_malformed_input_is_ignored_with_a_visible_notice( array $get, string $notice ): void {
		$c = $this->from_get( $get );
		$this->assertContains( $notice, $c->notices );
		$this->assertNotEmpty( $c->notice_messages() );
		$this->assertNull( $c->from );
		$this->assertNull( $c->to );
		$this->assertNull( $c->min_price );
		$this->assertNull( $c->max_price );
		$this->assertSame( '', $c->sort );
		$this->assertNull( $c->destination );
	}

	public function test_reversed_ranges_are_swapped_and_explained(): void {
		$c = $this->from_get( array( 'tour_from' => '2027-04-01', 'tour_to' => '2027-03-20', 'tour_min' => '200', 'tour_max' => '50' ) );
		$this->assertSame( array( '2027-03-20', '2027-04-01' ), array( $c->from, $c->to ) );
		$this->assertSame( array( '50.00', '200.00' ), array( $c->min_price, $c->max_price ) );
		$this->assertContains( 'dates_swapped', $c->notices );
		$this->assertContains( 'prices_swapped', $c->notices );
	}

	public function test_past_start_moves_to_today_and_fully_past_window_matches_nothing(): void {
		$c = $this->from_get( array( 'tour_from' => '2027-01-01', 'tour_to' => '2027-03-15' ) );
		$this->assertSame( '2027-03-10', $c->from, 'nothing before today can be booked' );
		$this->assertFalse( $c->matches_nothing );

		$past = $this->from_get( array( 'tour_from' => '2027-01-01', 'tour_to' => '2027-03-09' ) );
		$this->assertTrue( $past->matches_nothing );
		$this->assertContains( 'dates_past', $past->notices );
	}

	public function test_today_is_the_site_timezone_date_not_utc(): void {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		// 2027-01-20 11:30 UTC = 2027-01-21 00:30 in Auckland (NZDT, UTC+13).
		$rules = $this->rules( '2027-01-20 11:30:00' );

		$c = SearchCriteria::from_array( array( 'to' => '2027-01-20' ), $rules );
		$this->assertTrue( $c->matches_nothing, 'the 20th is already over in Auckland although it is still the 20th in UTC' );

		$c = SearchCriteria::from_array( array( 'from' => '2027-01-20', 'to' => '2027-01-25' ), $rules );
		$this->assertSame( '2027-01-21', $c->from );
	}

	public function test_numbers_from_block_attributes_are_accepted(): void {
		$c = SearchCriteria::from_array( array( 'min_price' => 40, 'max_price' => 99.5 ), new DepartureRules( new SystemClock() ) );
		$this->assertSame( array( '40.00', '99.50' ), array( $c->min_price, $c->max_price ) );
	}

	public function test_request_detection_only_reacts_to_search_parameters(): void {
		$this->assertFalse( SearchCriteria::request_has_search( array( 'utm_source' => 'x', 'paged' => '2' ) ) );
		$this->assertTrue( SearchCriteria::request_has_search( array( 'tour_min' => '' ) ) );
	}
}
