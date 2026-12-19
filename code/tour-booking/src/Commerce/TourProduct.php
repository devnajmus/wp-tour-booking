<?php
/**
 * The one hidden WooCommerce product that carries every tour booking through the cart.
 *
 * Each cart line is ONE booking (quantity 1). Its name, image and price are taken from
 * the booking row at runtime (CartBridge), so the product's own price is only a
 * placeholder. The tour stays the source of truth; nothing is synchronised per tour.
 *
 * Trade-off (documented in README): WooCommerce analytics show every booking under this
 * one product; per-tour figures live in Tours > Bookings.
 *
 * @package TourBooking
 */

namespace TourBooking\Commerce;

defined( 'ABSPATH' ) || exit;

final class TourProduct {

	public const OPTION = 'wptb_wc_product_id';
	public const META   = '_wptb_booking_product';

	public static function register_hooks(): void {
		// The product exists only to carry bookings: no product page, no catalogue entry.
		add_action( 'template_redirect', array( self::class, 'hide_product_page' ) );
		add_filter( 'woocommerce_product_is_visible', static fn( $visible, $product_id ) => self::is_booking_product( (int) $product_id ) ? false : $visible, 10, 2 );
	}

	/** ID of the booking product, created (once) if it is missing. */
	public static function id(): int {
		$id = (int) get_option( self::OPTION, 0 );
		if ( $id && self::is_booking_product( $id ) ) {
			return $id;
		}

		// The option was lost (e.g. restored database): reuse an existing booking product.
		$existing = get_posts(
			array(
				'post_type'   => 'product',
				'post_status' => array( 'publish' ),
				'meta_key'    => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'  => 'yes', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);
		if ( $existing ) {
			update_option( self::OPTION, (int) $existing[0], true );
			return (int) $existing[0];
		}

		$product = new \WC_Product_Simple();
		$product->set_name( __( 'Tour booking', 'tour-booking' ) );
		$product->set_slug( 'tour-booking' );
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'hidden' );
		$product->set_virtual( true );
		$product->set_sold_individually( true );
		$product->set_regular_price( '0' );
		$product->set_tax_status( 'none' );
		$product->set_manage_stock( false );
		$product->set_reviews_allowed( false );
		// Shown to nobody: the cart and checkout show the tour (name, image, price) of each booking.
		$product->set_description( __( 'Placeholder used by the Tour Booking plugin. Each cart line is one booking; its price comes from the booking. Do not delete.', 'tour-booking' ) );
		$product->update_meta_data( self::META, 'yes' );
		$id = (int) $product->save();
		update_option( self::OPTION, $id, true );
		return $id;
	}

	/** @param int|\WC_Product|null $product */
	public static function is_booking_product( $product ): bool {
		if ( is_numeric( $product ) ) {
			$product = $product > 0 ? wc_get_product( (int) $product ) : null;
		}
		return $product instanceof \WC_Product
			&& 'yes' === $product->get_meta( self::META )
			&& 'trash' !== $product->get_status();
	}

	public static function hide_product_page(): void {
		if ( function_exists( 'is_product' ) && is_product() && self::is_booking_product( (int) get_queried_object_id() ) ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
		}
	}
}
