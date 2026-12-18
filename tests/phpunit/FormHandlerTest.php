<?php

namespace TourBooking\Tests;

use TourBooking\Frontend\BookingFormHandler;
use TourBooking\Frontend\TourContent;
use TourBooking\Plugin;

final class FormHandlerTest extends TestCase {

	private BookingFormHandler $handler;

	public function set_up(): void {
		parent::set_up();
		$this->handler = new BookingFormHandler( Plugin::instance()->bookings() );
	}

	private function input( int $departure_id, array $overrides = array() ): array {
		return array_merge(
			array(
				'action'                        => BookingFormHandler::ACTION,
				BookingFormHandler::NONCE_FIELD => wp_create_nonce( BookingFormHandler::NONCE_ACTION ),
				'idempotency_key'               => wp_generate_uuid4(),
				'departure_id'                  => (string) $departure_id,
				'seats'                         => '2',
				'name'                          => 'Form Customer',
				'email'                         => 'form@example.com',
				'phone'                         => '',
				'notes'                         => '',
			),
			$overrides
		);
	}

	private function query_args( string $url ): array {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
		return $args;
	}

	public function test_success_redirects_to_confirmation_with_valid_token(): void {
		$tour      = $this->make_tour();
		$departure = $this->make_departure( $tour );

		$args = $this->query_args( $this->handler->process( $this->input( $departure->id ), '203.0.113.5' ) );

		$this->assertArrayHasKey( 'wptb_booking', $args );
		$this->assertTrue( BookingFormHandler::verify_confirmation_token( $args['wptb_booking'], $args['wptb_token'] ) );
		$this->assertSame( 1, $this->booking_count() );
	}

	public function test_missing_or_invalid_nonce_is_rejected(): void {
		$departure = $this->make_departure( $this->make_tour() );

		foreach ( array( '', 'forged-nonce', array( 'x' ) ) as $nonce ) {
			$url = $this->handler->process( $this->input( $departure->id, array( BookingFormHandler::NONCE_FIELD => $nonce ) ), '203.0.113.5' );
			$this->assertSame( 'expired', $this->query_args( $url )['wptb_error'] );
		}
		$this->assertSame( 0, $this->booking_count() );
	}

	public function test_nonce_from_another_user_session_is_rejected(): void {
		$departure = $this->make_departure( $this->make_tour() );
		wp_set_current_user( self::factory()->user->create() );
		$foreign = wp_create_nonce( BookingFormHandler::NONCE_ACTION );
		wp_set_current_user( self::factory()->user->create() );

		$url = $this->handler->process( $this->input( $departure->id, array( BookingFormHandler::NONCE_FIELD => $foreign ) ), '203.0.113.5' );
		$this->assertSame( 'expired', $this->query_args( $url )['wptb_error'] );
	}

	public function test_honeypot_rejects_bots(): void {
		$departure = $this->make_departure( $this->make_tour() );
		$url       = $this->handler->process( $this->input( $departure->id, array( BookingFormHandler::HONEYPOT => 'http://spam.example' ) ), '203.0.113.5' );
		$this->assertSame( 'rejected', $this->query_args( $url )['wptb_error'] );
		$this->assertSame( 0, $this->booking_count() );
	}

	public function test_rate_limit_per_ip(): void {
		update_option( 'wptb_rate_limit', 3 );
		$departure = $this->make_departure( $this->make_tour(), 50 );

		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertArrayNotHasKey( 'wptb_error', $this->query_args( $this->handler->process( $this->input( $departure->id, array( 'seats' => '1' ) ), '198.51.100.7' ) ) );
		}
		$blocked = $this->query_args( $this->handler->process( $this->input( $departure->id, array( 'seats' => '1' ) ), '198.51.100.7' ) );
		$this->assertSame( 'rate_limited', $blocked['wptb_error'] );

		// Another IP is unaffected.
		$this->assertArrayNotHasKey( 'wptb_error', $this->query_args( $this->handler->process( $this->input( $departure->id, array( 'seats' => '1' ) ), '198.51.100.8' ) ) );
		$this->assertSame( 4, $this->booking_count() );
	}

	public function test_validation_errors_report_fields_and_prefill(): void {
		$departure = $this->make_departure( $this->make_tour() );
		$args      = $this->query_args( $this->handler->process( $this->input( $departure->id, array( 'email' => 'nope', 'seats' => '0' ) ), '203.0.113.5' ) );

		$this->assertSame( 'validation', $args['wptb_error'] );
		$this->assertEqualsCanonicalizing( array( 'email', 'seats' ), explode( ',', $args['wptb_fields'] ) );
		$this->assertSame( 'Form Customer', BookingFormHandler::prefill( $args['wptb_prefill'] )['name'] );
	}

	public function test_double_submit_yields_same_confirmation(): void {
		$departure = $this->make_departure( $this->make_tour(), 10 );
		$input     = $this->input( $departure->id );

		$first  = $this->handler->process( $input, '203.0.113.5' );
		$second = $this->handler->process( $input, '203.0.113.5' );

		$this->assertSame( $first, $second );
		$this->assertSame( 1, $this->booking_count() );
		$this->assertSame( 2, $this->seats_reserved( $departure->id ) );
	}

	public function test_sold_out_error_code(): void {
		$departure = $this->make_departure( $this->make_tour(), 1 );
		$args      = $this->query_args( $this->handler->process( $this->input( $departure->id ), '203.0.113.5' ) );
		$this->assertSame( 'sold_out', $args['wptb_error'] );
	}

	public function test_forged_confirmation_token_shows_nothing(): void {
		$tour      = $this->make_tour();
		$departure = $this->make_departure( $tour );
		$args      = $this->query_args( $this->handler->process( $this->input( $departure->id ), '203.0.113.5' ) );

		$content = Plugin::instance();
		$render  = new TourContent( $content->departures(), $content->rules(), $content->bookings() );

		$_GET = array(
			'wptb_booking' => $args['wptb_booking'],
			'wptb_token'   => 'forged',
		);
		$this->assertStringNotContainsString( $args['wptb_booking'], $render->render( $tour ) );

		$_GET['wptb_token'] = $args['wptb_token'];
		$this->assertStringContainsString( $args['wptb_booking'], $render->render( $tour ) );
		$_GET = array();
	}

	public function test_prefilled_values_are_escaped_in_the_form(): void {
		$tour = $this->make_tour();
		$this->make_departure( $tour );
		$token = md5( 'x' );
		set_transient(
			'wptb_prefill_' . $token,
			array(
				'name'  => '"><script>alert(1)</script>',
				'notes' => '</textarea><img src=x onerror=alert(1)>',
			),
			60
		);
		$p      = Plugin::instance();
		$render = new TourContent( $p->departures(), $p->rules(), $p->bookings() );

		$_GET = array( 'wptb_prefill' => $token );
		$html = $render->render( $tour );
		$_GET = array();

		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$this->assertStringNotContainsString( '<img src=x', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_unknown_error_codes_render_generic_message(): void {
		$this->assertSame( TourContent::error_message( 'rejected' ), TourContent::error_message( '<script>' ) );
	}
}
