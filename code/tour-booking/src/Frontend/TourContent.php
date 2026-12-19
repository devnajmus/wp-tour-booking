<?php
/**
 * Lays out single tour pages: facts, the original description, "good to know" and a
 * booking card (departures, travellers, live price summary).
 *
 * Uses the_content (not a PHP page template) so it works in block themes such as
 * Twenty Twenty-Five as well as classic themes.
 *
 * @package TourBooking
 */

namespace TourBooking\Frontend;

use TourBooking\Bookings\BookingService;
use TourBooking\Support\Format;
use TourBooking\Tours\Departure;
use TourBooking\Tours\DepartureRepository;
use TourBooking\Tours\DepartureRules;
use TourBooking\Tours\TourPostType;

defined( 'ABSPATH' ) || exit;

final class TourContent {

	private bool $rendering = false;

	public function __construct(
		private DepartureRepository $departures,
		private DepartureRules $rules,
		private BookingService $bookings,
	) {}

	public function register_hooks(): void {
		add_filter( 'the_content', array( $this, 'filter_content' ), 20 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	public function enqueue(): void {
		if ( ! is_singular( TourPostType::POST_TYPE ) ) {
			return;
		}
		wp_enqueue_style( 'wptb-frontend', WPTB_URL . 'assets/frontend.css', array(), Templates::asset_version( 'assets/frontend.css' ) );
		wp_enqueue_script( 'wptb-booking-form', WPTB_URL . 'assets/booking-form.js', array(), Templates::asset_version( 'assets/booking-form.js' ), array( 'in_footer' => true ) );
	}

	public function filter_content( $content ) {
		if ( $this->rendering
			|| ! is_singular( TourPostType::POST_TYPE )
			|| get_the_ID() !== get_queried_object_id()
			|| doing_filter( 'get_the_excerpt' )
		) {
			return $content;
		}

		$this->rendering = true;
		try {
			return $this->render( (int) get_the_ID(), (string) $content );
		} finally {
			$this->rendering = false;
		}
	}

	public function render( int $tour_id, string $content = '' ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only display of redirect parameters.
		$ref     = isset( $_GET['wptb_booking'] ) ? sanitize_text_field( wp_unslash( $_GET['wptb_booking'] ) ) : '';
		$token   = isset( $_GET['wptb_token'] ) ? sanitize_text_field( wp_unslash( $_GET['wptb_token'] ) ) : '';
		$error   = isset( $_GET['wptb_error'] ) ? sanitize_key( wp_unslash( $_GET['wptb_error'] ) ) : '';
		$fields  = isset( $_GET['wptb_fields'] ) ? array_map( 'sanitize_key', explode( ',', sanitize_text_field( wp_unslash( $_GET['wptb_fields'] ) ) ) ) : array();
		$prefill = isset( $_GET['wptb_prefill'] ) ? BookingFormHandler::prefill( sanitize_key( wp_unslash( $_GET['wptb_prefill'] ) ) ) : null;
		// Departure chosen in a date search (a hint only: ignored unless it is open on this tour).
		$wanted = isset( $_GET[ TourCatalog::DEPARTURE_PARAM ] ) && is_scalar( $_GET[ TourCatalog::DEPARTURE_PARAM ] ) ? absint( $_GET[ TourCatalog::DEPARTURE_PARAM ] ) : 0;
		// phpcs:enable

		$booking = null;
		if ( $ref && BookingFormHandler::verify_confirmation_token( $ref, $token ) ) {
			$found = $this->bookings->find_by_ref( $ref );
			if ( $found && $found->tour_id === $tour_id ) {
				$booking = $found;
			}
		}

		$user     = wp_get_current_user();
		$defaults = array(
			'departure_id' => $wanted ? (string) $wanted : '',
			'seats'        => '1',
			'name'         => $user->exists() ? $user->display_name : '',
			'email'        => $user->exists() ? $user->user_email : '',
			'phone'        => '',
			'notes'        => '',
		);

		$departures = $this->departures->upcoming_for_tour( $tour_id, $this->rules->cutoff_local() );
		$values     = array_merge( $defaults, $prefill ?? array() );
		$max        = TourPostType::max_per_booking( $tour_id );
		$selected   = self::selected_departure( $departures, (string) $values['departure_id'] );
		$price      = TourPostType::price( $tour_id );
		$currency   = BookingService::currency();
		$seat_max   = $selected ? max( 1, min( $max, $selected->seats_left() ) ) : $max;
		$seats      = max( 1, min( $seat_max, (int) $values['seats'] ) );

		$args = array(
			'tour_id'         => $tour_id,
			'content'         => $content,
			'price'           => $price,
			'price_display'   => null !== $price ? Format::money( $price, $currency, true ) : '',
			'currency'        => $currency,
			'money'           => Format::money_config( $currency ),
			'duration_days'   => (int) get_post_meta( $tour_id, TourPostType::META_DURATION_DAYS, true ),
			'meeting_point'   => (string) get_post_meta( $tour_id, TourPostType::META_MEETING_POINT, true ),
			'destinations'    => get_the_terms( $tour_id, TourPostType::TAXONOMY ) ?: array(),
			'destination'     => TourPostType::destination_label( $tour_id ),
			'image_credit'    => has_post_thumbnail( $tour_id ) ? (string) wp_get_attachment_caption( (int) get_post_thumbnail_id( $tour_id ) ) : '',
			'departures'      => $departures,
			'selected'        => $selected,
			'seat_max'        => $seat_max,
			'seats'           => $seats,
			'total_display'   => null !== $price ? Format::money( number_format( (float) $price * $seats, 2, '.', '' ), $currency, true ) : '',
			'max_per_booking' => $max,
			'bookable'        => TourPostType::is_bookable_tour( $tour_id ),
			'booking'         => $booking,
			'error'           => $error,
			'error_message'   => $error ? self::error_message( $error ) : '',
			'error_fields'    => $fields,
			'values'          => $values,
			'action_url'      => admin_url( 'admin-post.php' ),
			'idempotency_key' => wp_generate_uuid4(),
			// Task 2: pay through WooCommerce (date + travellers here, contact details at checkout).
			'payments'        => \TourBooking\Commerce\Integration::payments_enabled(),
			'hold_minutes'    => $this->bookings->hold_minutes(),
			// Task 3: sold from the supplier's inventory, so confirmed by the supplier after payment.
			'supplier_tour'   => (bool) apply_filters( 'wptb_tour_supplier_managed', false, $tour_id ),
		);

		$args['booking_form'] = Templates::render( 'booking-form', $args );
		return Templates::render( 'tour-details', $args );
	}

	/**
	 * Departure pre-selected in the form: the visitor's previous choice if it is still
	 * open, otherwise the first departure with seats left.
	 *
	 * @param Departure[] $departures
	 */
	public static function selected_departure( array $departures, string $preferred_id ): ?Departure {
		$open = array_values( array_filter( $departures, static fn( Departure $d ) => $d->seats_left() > 0 ) );
		foreach ( $open as $departure ) {
			if ( (string) $departure->id === $preferred_id ) {
				return $departure;
			}
		}
		return $open[0] ?? null;
	}

	public static function error_message( string $code ): string {
		$messages = array(
			'expired'            => __( 'Your session expired. Please submit the form again.', 'tour-booking' ),
			'rejected'           => __( 'Your booking could not be processed.', 'tour-booking' ),
			'rate_limited'       => __( 'Too many booking attempts. Please wait a few minutes and try again.', 'tour-booking' ),
			'validation'         => __( 'Please check the highlighted fields.', 'tour-booking' ),
			'not_bookable'       => __( 'Sorry, this departure can no longer be booked. Please choose another date.', 'tour-booking' ),
			'sold_out'           => __( 'Sorry, there are not enough seats left on that departure.', 'tour-booking' ),
			'duplicate_conflict' => __( 'This form was already used for another booking. Please reload the page and try again.', 'tour-booking' ),
			'storage_failure'    => __( 'Something went wrong while saving your booking. Nothing was booked - please try again.', 'tour-booking' ),
			'hold_expired'       => __( 'Your earlier seat hold has expired or was already used. Please choose your date again.', 'tour-booking' ),
			'supplier_sold_out'    => __( 'Sorry, those seats were just sold. The availability shown has been updated - please choose another date or fewer travellers.', 'tour-booking' ),
			'supplier_unavailable' => __( 'We could not confirm availability with the tour operator just now, so nothing was booked. Please try again in a minute.', 'tour-booking' ),
		);
		return $messages[ $code ] ?? $messages['rejected'];
	}
}
