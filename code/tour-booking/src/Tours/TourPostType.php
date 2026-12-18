<?php
/**
 * Tour custom post type, destination taxonomy and typed tour meta.
 *
 * @package TourBooking
 */

namespace TourBooking\Tours;

defined( 'ABSPATH' ) || exit;

final class TourPostType {

	public const POST_TYPE = 'wptb_tour';
	public const TAXONOMY  = 'wptb_destination';

	public const META_PRICE           = '_wptb_price';
	public const META_DURATION_DAYS   = '_wptb_duration_days';
	public const META_MEETING_POINT   = '_wptb_meeting_point';
	public const META_MAX_PER_BOOKING = '_wptb_max_per_booking';

	public const DEFAULT_MAX_PER_BOOKING = 10;
	public const HARD_MAX_PER_BOOKING    = 50;

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register' ) );
	}

	public function register(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'        => array(
					'name'               => __( 'Tours', 'tour-booking' ),
					'singular_name'      => __( 'Tour', 'tour-booking' ),
					'add_new_item'       => __( 'Add New Tour', 'tour-booking' ),
					'edit_item'          => __( 'Edit Tour', 'tour-booking' ),
					'new_item'           => __( 'New Tour', 'tour-booking' ),
					'view_item'          => __( 'View Tour', 'tour-booking' ),
					'search_items'       => __( 'Search Tours', 'tour-booking' ),
					'not_found'          => __( 'No tours found.', 'tour-booking' ),
					'not_found_in_trash' => __( 'No tours found in Trash.', 'tour-booking' ),
					'all_items'          => __( 'All Tours', 'tour-booking' ),
					'menu_name'          => __( 'Tours', 'tour-booking' ),
				),
				'public'        => true,
				'has_archive'   => 'tours',
				'rewrite'       => array(
					'slug'       => 'tours',
					'with_front' => false,
				),
				'menu_icon'     => 'dashicons-palmtree',
				'menu_position' => 25,
				'show_in_rest'  => true,
				'supports'      => array( 'title', 'editor', 'excerpt', 'thumbnail', 'revisions' ),
				'taxonomies'    => array( self::TAXONOMY ),
			)
		);

		register_taxonomy(
			self::TAXONOMY,
			self::POST_TYPE,
			array(
				'labels'            => array(
					'name'          => __( 'Destinations', 'tour-booking' ),
					'singular_name' => __( 'Destination', 'tour-booking' ),
					'add_new_item'  => __( 'Add New Destination', 'tour-booking' ),
					'edit_item'     => __( 'Edit Destination', 'tour-booking' ),
					'search_items'  => __( 'Search Destinations', 'tour-booking' ),
					'parent_item'   => __( 'Parent Destination', 'tour-booking' ),
				),
				'hierarchical'      => true,
				'public'            => true,
				'show_in_rest'      => true,
				'show_admin_column' => true,
				'rewrite'           => array(
					'slug'       => 'destination',
					'with_front' => false,
				),
			)
		);

		$this->register_meta();
	}

	private function register_meta(): void {
		$auth = static fn( $allowed, $meta_key, $post_id ) => current_user_can( 'edit_post', $post_id );

		register_post_meta(
			self::POST_TYPE,
			self::META_PRICE,
			array(
				'type'              => 'number',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => array( self::class, 'sanitize_price' ),
				'auth_callback'     => $auth,
			)
		);
		register_post_meta(
			self::POST_TYPE,
			self::META_DURATION_DAYS,
			array(
				'type'              => 'integer',
				'single'            => true,
				'default'           => 1,
				'show_in_rest'      => true,
				'sanitize_callback' => static fn( $v ) => max( 1, min( 365, absint( $v ) ) ),
				'auth_callback'     => $auth,
			)
		);
		register_post_meta(
			self::POST_TYPE,
			self::META_MEETING_POINT,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => static fn( $v ) => mb_substr( sanitize_text_field( (string) $v ), 0, 190 ),
				'auth_callback'     => $auth,
			)
		);
		register_post_meta(
			self::POST_TYPE,
			self::META_MAX_PER_BOOKING,
			array(
				'type'              => 'integer',
				'single'            => true,
				'default'           => self::DEFAULT_MAX_PER_BOOKING,
				'show_in_rest'      => true,
				'sanitize_callback' => static fn( $v ) => max( 1, min( self::HARD_MAX_PER_BOOKING, absint( $v ) ) ),
				'auth_callback'     => $auth,
			)
		);
	}

	/** Non-negative price with 2 decimals, as a string (avoids float drift in storage). */
	public static function sanitize_price( $value ): string {
		$number = is_numeric( $value ) ? (float) $value : 0.0;
		return number_format( max( 0.0, min( 99999999.99, $number ) ), 2, '.', '' );
	}

	/** Price per person, or null when the tour has no valid price (=> not bookable). */
	public static function price( int $tour_id ): ?string {
		$raw = get_post_meta( $tour_id, self::META_PRICE, true );
		if ( '' === $raw || ! is_numeric( $raw ) || (float) $raw < 0 ) {
			return null;
		}
		return number_format( (float) $raw, 2, '.', '' );
	}

	public static function max_per_booking( int $tour_id ): int {
		$raw = get_post_meta( $tour_id, self::META_MAX_PER_BOOKING, true );
		$max = '' === $raw ? self::DEFAULT_MAX_PER_BOOKING : absint( $raw );
		return max( 1, min( self::HARD_MAX_PER_BOOKING, $max ) );
	}

	/**
	 * Most specific destinations of a tour, e.g. "Porto, Portugal". A term that is an
	 * ancestor of another assigned term is dropped (Porto + Portugal => "Porto, Portugal").
	 */
	public static function destination_label( int $tour_id ): string {
		$terms = get_the_terms( $tour_id, self::TAXONOMY );
		if ( ! is_array( $terms ) || ! $terms ) {
			return '';
		}
		$ancestors = array();
		foreach ( $terms as $term ) {
			$ancestors = array_merge( $ancestors, get_ancestors( $term->term_id, self::TAXONOMY, 'taxonomy' ) );
		}
		$labels = array();
		foreach ( $terms as $term ) {
			if ( in_array( $term->term_id, $ancestors, true ) ) {
				continue;
			}
			$chain = get_ancestors( $term->term_id, self::TAXONOMY, 'taxonomy' );
			$root  = $chain ? get_term( (int) end( $chain ), self::TAXONOMY ) : null;
			$labels[] = $root instanceof \WP_Term ? $term->name . ', ' . $root->name : $term->name;
		}
		return implode( ' · ', array_unique( $labels ) );
	}

	public static function is_bookable_tour( int $tour_id ): bool {
		$post = get_post( $tour_id );
		return $post instanceof \WP_Post
			&& self::POST_TYPE === $post->post_type
			&& 'publish' === $post->post_status
			&& null !== self::price( $tour_id );
	}
}
