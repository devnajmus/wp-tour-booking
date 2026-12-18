<?php
/**
 * Template loader. Themes can override any template by copying it to
 * {theme}/tour-booking/{name}.php.
 *
 * @package TourBooking
 */

namespace TourBooking\Frontend;

defined( 'ABSPATH' ) || exit;

final class Templates {

	/** @param array<string,mixed> $args Available inside the template as $args. */
	public static function render( string $name, array $args = array() ): string {
		$name = sanitize_file_name( $name );
		$path = locate_template( 'tour-booking/' . $name . '.php' );
		if ( ! $path ) {
			$path = WPTB_DIR . 'templates/' . $name . '.php';
		}
		if ( ! is_readable( $path ) ) {
			return '';
		}
		ob_start();
		load_template( $path, false, $args );
		return (string) ob_get_clean();
	}

	/** Cache-busting version for a plugin asset: plugin version + file modification time. */
	public static function asset_version( string $relative ): string {
		$mtime = @filemtime( WPTB_DIR . $relative ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return WPTB_VERSION . ( $mtime ? '.' . $mtime : '' );
	}
}
