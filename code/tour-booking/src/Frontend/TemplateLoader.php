<?php
/**
 * Page templates for tours, without taking over the theme:
 *
 * - Block themes: registers plugin block templates (core blocks + the theme's own header
 *   and footer parts). A theme template with the same slug, or a user edit in the Site
 *   Editor, always wins over these.
 * - Classic themes: archive/destination pages use templates/classic-archive.php
 *   (get_header/get_footer) unless the theme ships its own archive template. Single
 *   tours keep the theme's single.php; details are added through the_content.
 *
 * @package TourBooking
 */

namespace TourBooking\Frontend;

use TourBooking\Tours\TourPostType;

defined( 'ABSPATH' ) || exit;

final class TemplateLoader {

	public const NAMESPACE = 'tour-booking';

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register_block_templates' ), 20 );
		add_filter( 'template_include', array( $this, 'classic_template' ), 20 );
	}

	/** @return array<string,array{title:string,description:string,content:string}> */
	public static function block_templates(): array {
		$header = '<!-- wp:template-part {"slug":"header"} /-->';
		$footer = '<!-- wp:template-part {"slug":"footer"} /-->';
		$main   = static fn( string $inner ) => '<!-- wp:group {"tagName":"main","className":"wptb-main","style":{"spacing":{"margin":{"top":"var:preset|spacing|50"},"padding":{"bottom":"var:preset|spacing|70"}}},"layout":{"type":"constrained"}} -->'
			. '<main class="wp-block-group wptb-main" style="margin-top:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--70)">' . $inner . '</main><!-- /wp:group -->';
		// The shortcode sits as plain text, not in a Shortcode block: block templates run
		// do_shortcode() BEFORE do_blocks(), and the Shortcode block would then wpautop() our HTML.
		$archive = $header . $main( '[' . TourCatalog::ARCHIVE_SHORTCODE . ']' ) . $footer;

		return array(
			'single-' . TourPostType::POST_TYPE    => array(
				'title'       => __( 'Single tour', 'tour-booking' ),
				'description' => __( 'Tour page with photo, details and the booking form.', 'tour-booking' ),
				'content'     => $header . $main(
					'<!-- wp:group {"align":"wide","className":"wptb-tour-header","layout":{"type":"default"}} --><div class="wp-block-group alignwide wptb-tour-header">'
					. '<!-- wp:post-terms {"term":"' . TourPostType::TAXONOMY . '","separator":" · ","className":"wptb-eyebrow"} /-->'
					. '<!-- wp:post-title {"level":1,"className":"wptb-tour-title"} /-->'
					. '</div><!-- /wp:group -->'
					. '<!-- wp:post-featured-image {"aspectRatio":"21/9","align":"wide","className":"wptb-tour-hero"} /-->'
					. '<!-- wp:post-content {"align":"wide","layout":{"type":"constrained"}} /-->'
				) . $footer,
			),
			'archive-' . TourPostType::POST_TYPE   => array(
				'title'       => __( 'Tours archive', 'tour-booking' ),
				'description' => __( 'All tours as cards with prices and next departures.', 'tour-booking' ),
				'content'     => $archive,
			),
			'taxonomy-' . TourPostType::TAXONOMY   => array(
				'title'       => __( 'Destination', 'tour-booking' ),
				'description' => __( 'Tours of one destination.', 'tour-booking' ),
				'content'     => $archive,
			),
		);
	}

	public function register_block_templates(): void {
		if ( ! function_exists( 'register_block_template' ) ) {
			return; // WordPress < 6.7: the theme's templates are used; content still works via the_content.
		}
		foreach ( self::block_templates() as $slug => $template ) {
			$args = $template;
			if ( str_starts_with( $slug, 'single-' ) ) {
				$args['post_types'] = array( TourPostType::POST_TYPE );
			}
			register_block_template( self::NAMESPACE . '//' . $slug, $args );
		}
	}

	public function classic_template( $template ) {
		if ( wp_is_block_theme() || ! ( is_post_type_archive( TourPostType::POST_TYPE ) || is_tax( TourPostType::TAXONOMY ) ) ) {
			return $template;
		}
		$theme_own = locate_template(
			array(
				'archive-' . TourPostType::POST_TYPE . '.php',
				'taxonomy-' . TourPostType::TAXONOMY . '.php',
				'tour-booking/classic-archive.php',
			)
		);
		return $theme_own ? $theme_own : WPTB_DIR . 'templates/classic-archive.php';
	}
}
