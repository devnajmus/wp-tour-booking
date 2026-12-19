<?php
/**
 * DEMO SITE ONLY - not part of the plugin.
 *
 * Turns the fresh WordPress install into a believable tour-company site around the
 * seeded tours: brand name, home page, navigation, footer, and removal of WordPress'
 * sample content. Run by docker/setup.sh after `wp tour-booking seed`:
 *
 *   wp eval-file /demo/site.php
 *
 * Idempotent: everything is matched by slug and updated in place on every run.
 * Uses only core blocks plus the plugin's Tour search and Tours blocks.
 *
 * @package TourBookingDemo
 */

defined( 'ABSPATH' ) || exit;

const DEMO_BRAND   = 'Little Compass Tours';
const DEMO_TAGLINE = 'Small-group tours with fixed departures';
const DEMO_HERO    = '/fixtures/images/home-hero.jpg';

$log = static function ( string $message ): void {
	WP_CLI::log( '[demo] ' . $message );
};

// 1. Identity.
update_option( 'blogname', DEMO_BRAND );
update_option( 'blogdescription', DEMO_TAGLINE );

// 2. Remove WordPress' sample content (only the untouched defaults, matched by slug).
foreach ( array( array( 'hello-world', 'post' ), array( 'sample-page', 'page' ) ) as list( $slug, $type ) ) {
	$post = get_page_by_path( $slug, OBJECT, $type );
	if ( $post ) {
		wp_delete_post( $post->ID, true );
		$log( "removed sample {$type} '{$slug}'" );
	}
}

// 3. Hero image (once).
$hero_id = (int) ( get_posts(
	array(
		'post_type'   => 'attachment',
		'post_status' => 'inherit',
		'numberposts' => 1,
		'fields'      => 'ids',
		'meta_key'    => '_wptb_demo_asset', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		'meta_value'  => 'home-hero',        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
	)
)[0] ?? 0 );
if ( ! $hero_id && is_file( DEMO_HERO ) ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/media.php';
	require_once ABSPATH . 'wp-admin/includes/image.php';
	$tmp     = wp_tempnam( 'home-hero.jpg' );
	copy( DEMO_HERO, $tmp );
	$hero_id = media_handle_sideload(
		array(
			'name'     => 'home-hero.jpg',
			'tmp_name' => $tmp,
		),
		0,
		null,
		array( 'post_excerpt' => 'Photo: NorbertNagel, CC BY-SA 4.0, via Wikimedia Commons' )
	);
	if ( is_wp_error( $hero_id ) ) {
		WP_CLI::error( 'hero image: ' . $hero_id->get_error_message() );
	}
	update_post_meta( $hero_id, '_wptb_demo_asset', 'home-hero' );
	update_post_meta( $hero_id, '_wp_attachment_image_alt', 'Rooftops of Lisbon and the Tagus river' );
	$log( 'imported hero image' );
}
$hero_url = (string) wp_get_attachment_image_url( $hero_id, 'full' );

// Helpers producing core block markup (validated in the block editor).
$tours_url = (string) get_post_type_archive_link( 'wptb_tour' );
$esc       = static fn( string $s ): string => esc_html( $s );
$countries = get_terms(
	array(
		'taxonomy'   => 'wptb_destination',
		'parent'     => 0,
		'hide_empty' => false,
		'orderby'    => 'name',
	)
);
$countries = is_array( $countries ) ? $countries : array();
$tour_count = static function ( WP_Term $term ): int {
	return count(
		get_posts(
			array(
				'post_type'   => 'wptb_tour',
				'numberposts' => -1,
				'fields'      => 'ids',
				'tax_query'   => array( array( 'taxonomy' => 'wptb_destination', 'terms' => $term->term_id, 'include_children' => true ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			)
		)
	);
};
$country_image = static function ( WP_Term $term ): string {
	$tour = get_posts(
		array(
			'post_type'   => 'wptb_tour',
			'numberposts' => 1,
			'orderby'     => 'title',
			'order'       => 'ASC',
			'tax_query'   => array( array( 'taxonomy' => 'wptb_destination', 'terms' => $term->term_id, 'include_children' => true ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
		)
	);
	return $tour ? (string) get_the_post_thumbnail_url( $tour[0], 'large' ) : '';
};

// 4. Home page.
$destination_cards = '';
foreach ( $countries as $country ) {
	$count              = $tour_count( $country );
	$destination_cards .= '<!-- wp:column -->
<div class="wp-block-column"><!-- wp:cover {"url":"' . esc_url( $country_image( $country ) ) . '","dimRatio":40,"overlayColor":"contrast","isUserOverlayColor":true,"minHeight":280,"contentPosition":"bottom left","style":{"border":{"radius":"14px"}},"layout":{"type":"constrained"}} -->
<div class="wp-block-cover has-custom-content-position is-position-bottom-left" style="border-radius:14px;min-height:280px"><img class="wp-block-cover__image-background" alt="" src="' . esc_url( $country_image( $country ) ) . '" data-object-fit="cover"/><span aria-hidden="true" class="wp-block-cover__background has-contrast-background-color has-background-dim-40 has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:heading {"level":3,"style":{"elements":{"link":{"color":{"text":"var:preset|color|base"}}}},"textColor":"base"} -->
<h3 class="wp-block-heading has-base-color has-text-color has-link-color"><a href="' . esc_url( get_term_link( $country ) ) . '">' . $esc( $country->name ) . '</a></h3>
<!-- /wp:heading -->

<!-- wp:paragraph {"textColor":"base"} -->
<p class="has-base-color has-text-color">' . $esc( sprintf( _n( '%d tour', '%d tours', $count ), $count ) ) . '</p>
<!-- /wp:paragraph --></div></div>
<!-- /wp:cover --></div>
<!-- /wp:column -->

';
}

// "How booking works" follows the booking flow this site runs (re-run this script after
// switching payments or the supplier on or off):
//  - no online payment (Task 0): requests, confirmed by our team;
//  - payment (Task 2): agency-operated tours are confirmed by the payment itself;
//  - supplier (Task 3): tours sold from a partner operator's inventory are confirmed by
//    that operator right after payment, or refunded automatically.
$tour_plugin = class_exists( '\TourBooking\Plugin' ) ? \TourBooking\Plugin::instance() : null;
$pays_online = class_exists( '\TourBooking\Commerce\Integration' ) && \TourBooking\Commerce\Integration::payments_enabled();
$partner     = $tour_plugin && $tour_plugin->supplier() && $tour_plugin->supplier()->sync()->product_tours();
$pick_step   = array( '1. Pick a date', 'Every tour lists its upcoming departures with live seat availability, so you know straight away what is open.' );
if ( ! $pays_online ) {
	$steps = array(
		$pick_step,
		array( '2. Request your seats', 'Choose how many travellers and send your request. Your seats are held immediately. Nothing to pay now.' ),
		array( '3. Get confirmed', 'Our team checks every request and confirms your booking by e-mail, usually within a day.' ),
	);
} else {
	$hold_minutes = $tour_plugin ? $tour_plugin->bookings()->hold_minutes() : 15;
	$steps        = array(
		$pick_step,
		array( '2. Book and pay online', sprintf( 'Choose how many travellers and pay securely at checkout. Your seats are held for %d minutes while you pay, and the price is locked in.', $hold_minutes ) ),
		$partner
			? array( '3. Get confirmed', 'Tours we run ourselves are confirmed the moment your payment goes through. Tours run by our partner operators are confirmed with them right after payment, usually within a minute, or refunded in full automatically if they cannot confirm. Either way, your confirmation arrives by e-mail.' )
			: array( '3. Get confirmed', 'Your booking is confirmed the moment your payment goes through, and your confirmation arrives by e-mail. Manage or cancel it from your account.' ),
	);
}
$log( sprintf( 'how booking works: %s', ! $pays_online ? 'requests' : ( $partner ? 'online payment + partner operators' : 'online payment' ) ) );
$step_columns = '';
foreach ( $steps as list( $title, $text ) ) {
	$step_columns .= '<!-- wp:column -->
<div class="wp-block-column"><!-- wp:heading {"level":3,"fontSize":"large"} -->
<h3 class="wp-block-heading has-large-font-size">' . $esc( $title ) . '</h3>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>' . $esc( $text ) . '</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->

';
}

$home_content = '<!-- wp:cover {"url":"' . esc_url( $hero_url ) . '","alt":"Rooftops of Lisbon and the Tagus river","dimRatio":50,"overlayColor":"contrast","isUserOverlayColor":true,"minHeight":640,"align":"full","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70","left":"var:preset|spacing|50","right":"var:preset|spacing|50"}}},"layout":{"type":"constrained","contentSize":"780px"}} -->
<div class="wp-block-cover alignfull" style="padding-top:var(--wp--preset--spacing--70);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--70);padding-left:var(--wp--preset--spacing--50);min-height:640px"><img class="wp-block-cover__image-background" alt="Rooftops of Lisbon and the Tagus river" src="' . esc_url( $hero_url ) . '" data-object-fit="cover"/><span aria-hidden="true" class="wp-block-cover__background has-contrast-background-color has-background-dim"></span><div class="wp-block-cover__inner-container"><!-- wp:paragraph {"align":"center","style":{"typography":{"textTransform":"uppercase","letterSpacing":"0.12em","fontWeight":"600"}},"textColor":"base","fontSize":"small"} -->
<p class="has-text-align-center has-base-color has-text-color has-small-font-size" style="font-weight:600;letter-spacing:0.12em;text-transform:uppercase">Lisbon · Porto · Rome · Florence · Reykjavik · Kyoto</p>
<!-- /wp:paragraph -->

<!-- wp:heading {"textAlign":"center","level":1,"textColor":"base","fontSize":"xx-large"} -->
<h1 class="wp-block-heading has-text-align-center has-base-color has-text-color has-xx-large-font-size">Small-group tours to places worth the trip</h1>
<!-- /wp:heading -->

<!-- wp:paragraph {"align":"center","textColor":"base","fontSize":"large"} -->
<p class="has-text-align-center has-base-color has-text-color has-large-font-size">Walking tours, food nights and day trips led by local guides. See live availability and book your seats online in a minute.</p>
<!-- /wp:paragraph -->

<!-- wp:buttons {"className":"demo-hero__actions","layout":{"type":"flex","justifyContent":"center"}} -->
<div class="wp-block-buttons demo-hero__actions"><!-- wp:button {"className":"demo-hero__button demo-hero__button--primary"} -->
<div class="wp-block-button demo-hero__button demo-hero__button--primary"><a class="wp-block-button__link wp-element-button" href="' . esc_url( $tours_url ) . '">Browse all tours</a></div>
<!-- /wp:button -->

<!-- wp:button {"className":"demo-hero__button demo-hero__button--secondary"} -->
<div class="wp-block-button demo-hero__button demo-hero__button--secondary"><a class="wp-block-button__link wp-element-button" href="#how-it-works">How booking works</a></div>
<!-- /wp:button --></div>
<!-- /wp:buttons --></div></div>
<!-- /wp:cover -->

<!-- wp:group {"align":"full","className":"demo-search","style":{"spacing":{"padding":{"top":"var:preset|spacing|50","left":"var:preset|spacing|50","right":"var:preset|spacing|50"}}},"layout":{"type":"constrained","contentSize":"1340px"}} -->
<div class="wp-block-group alignfull demo-search" style="padding-top:var(--wp--preset--spacing--50);padding-right:var(--wp--preset--spacing--50);padding-left:var(--wp--preset--spacing--50)"><!-- wp:heading {"fontSize":"large"} -->
<h2 class="wp-block-heading has-large-font-size">Find your tour</h2>
<!-- /wp:heading -->

<!-- wp:tour-booking/tour-search {"buttonText":"Find tours"} /--></div>
<!-- /wp:group -->

<!-- wp:group {"align":"full","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|60","left":"var:preset|spacing|50","right":"var:preset|spacing|50"}}},"layout":{"type":"constrained","contentSize":"1340px"}} -->
<div class="wp-block-group alignfull" style="padding-top:var(--wp--preset--spacing--70);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--50)"><!-- wp:group {"layout":{"type":"flex","flexWrap":"wrap","justifyContent":"space-between","verticalAlignment":"bottom"}} -->
<div class="wp-block-group"><!-- wp:heading {"fontSize":"x-large"} -->
<h2 class="wp-block-heading has-x-large-font-size">Popular tours</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p><a href="' . esc_url( $tours_url ) . '">See all tours →</a></p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->

<!-- wp:tour-booking/tours {"limit":6,"columns":3,"headingLevel":3} /--></div>
<!-- /wp:group -->

<!-- wp:group {"align":"full","style":{"spacing":{"padding":{"top":"0","bottom":"var:preset|spacing|60","left":"var:preset|spacing|50","right":"var:preset|spacing|50"}}},"layout":{"type":"constrained","contentSize":"1340px"}} -->
<div class="wp-block-group alignfull" style="padding-top:0;padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--50)"><!-- wp:heading {"fontSize":"x-large"} -->
<h2 class="wp-block-heading has-x-large-font-size">Departing in the next 7 days</h2>
<!-- /wp:heading -->

<!-- wp:paragraph -->
<p>Last-minute plans? These tours still have seats this week, cheapest first.</p>
<!-- /wp:paragraph -->

<!-- wp:tour-booking/tours {"dateMode":"next","withinDays":7,"orderBy":"price_asc","limit":3,"columns":3,"headingLevel":3,"showViewAll":true} /--></div>
<!-- /wp:group -->

<!-- wp:group {"align":"full","style":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|60","left":"var:preset|spacing|50","right":"var:preset|spacing|50"}}},"backgroundColor":"accent-5","layout":{"type":"constrained","contentSize":"1340px"}} -->
<div class="wp-block-group alignfull has-accent-5-background-color has-background" style="padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--60);padding-left:var(--wp--preset--spacing--50)"><!-- wp:heading {"fontSize":"x-large"} -->
<h2 class="wp-block-heading has-x-large-font-size">Where we travel</h2>
<!-- /wp:heading -->

<!-- wp:columns -->
<div class="wp-block-columns">' . $destination_cards . '</div>
<!-- /wp:columns --></div>
<!-- /wp:group -->

<!-- wp:group {"align":"full","anchor":"how-it-works","style":{"spacing":{"padding":{"top":"var:preset|spacing|70","bottom":"var:preset|spacing|70","left":"var:preset|spacing|50","right":"var:preset|spacing|50"}}},"layout":{"type":"constrained","contentSize":"1340px"}} -->
<div id="how-it-works" class="wp-block-group alignfull" style="padding-top:var(--wp--preset--spacing--70);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--70);padding-left:var(--wp--preset--spacing--50)"><!-- wp:heading {"fontSize":"x-large"} -->
<h2 class="wp-block-heading has-x-large-font-size">How booking works</h2>
<!-- /wp:heading -->

<!-- wp:columns -->
<div class="wp-block-columns">' . $step_columns . '</div>
<!-- /wp:columns --></div>
<!-- /wp:group -->';

$home = get_page_by_path( 'home', OBJECT, 'page' );
$home_id = wp_insert_post(
	array(
		'ID'           => $home ? $home->ID : 0,
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_name'    => 'home',
		'post_title'   => 'Home',
		'post_content' => wp_slash( $home_content ),
		'meta_input'   => array( '_wp_page_template' => 'page-no-title' ),
	),
	true
);
if ( is_wp_error( $home_id ) ) {
	WP_CLI::error( 'home page: ' . $home_id->get_error_message() );
}
update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', $home_id );
$log( 'home page ready' );

// 5. Navigation menu (the theme header's Navigation block falls back to the newest menu).
$submenu = '';
foreach ( $countries as $country ) {
	$submenu .= '<!-- wp:navigation-link {"label":"' . esc_attr( $country->name ) . '","type":"wptb_destination","id":' . (int) $country->term_id . ',"url":"' . esc_url( get_term_link( $country ) ) . '","kind":"taxonomy"} /-->';
}
$nav_content = '<!-- wp:navigation-link {"label":"All tours","url":"' . esc_url( $tours_url ) . '","kind":"custom"} /-->'
	. '<!-- wp:navigation-submenu {"label":"Destinations","url":"' . esc_url( $tours_url ) . '","kind":"custom"} -->' . $submenu . '<!-- /wp:navigation-submenu -->'
	. '<!-- wp:navigation-link {"label":"How it works","url":"' . esc_url( home_url( '/#how-it-works' ) ) . '","kind":"custom"} /-->';
$nav = get_page_by_path( 'demo-main-menu', OBJECT, 'wp_navigation' );
wp_insert_post(
	array(
		'ID'           => $nav ? $nav->ID : 0,
		'post_type'    => 'wp_navigation',
		'post_status'  => 'publish',
		'post_name'    => 'demo-main-menu',
		'post_title'   => 'Main menu',
		'post_content' => wp_slash( $nav_content ),
	)
);
$log( 'navigation ready' );

// 6. Footer: replaces the theme's sample footer links (stored as a Site Editor customisation).
$footer_links = '';
foreach ( $countries as $country ) {
	$footer_links .= '<!-- wp:list-item --><li><a href="' . esc_url( get_term_link( $country ) ) . '">' . $esc( $country->name ) . '</a></li><!-- /wp:list-item -->';
}
$footer = '<!-- wp:group {"align":"full","style":{"spacing":{"padding":{"top":"var:preset|spacing|60","bottom":"var:preset|spacing|50","left":"var:preset|spacing|50","right":"var:preset|spacing|50"}},"elements":{"link":{"color":{"text":"var:preset|color|base"}}}},"backgroundColor":"contrast","textColor":"base","layout":{"type":"constrained","contentSize":"1340px"}} -->
<div class="wp-block-group alignfull has-base-color has-contrast-background-color has-text-color has-background has-link-color" style="padding-top:var(--wp--preset--spacing--60);padding-right:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--50);padding-left:var(--wp--preset--spacing--50)"><!-- wp:columns -->
<div class="wp-block-columns"><!-- wp:column {"width":"50%"} -->
<div class="wp-block-column" style="flex-basis:50%"><!-- wp:site-title {"level":0} /-->

<!-- wp:paragraph -->
<p>' . $esc( DEMO_TAGLINE ) . '. Local guides, groups of up to 14, and live availability on every departure.</p>
<!-- /wp:paragraph --></div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column"><!-- wp:heading {"level":3,"fontSize":"medium"} -->
<h3 class="wp-block-heading has-medium-font-size">Destinations</h3>
<!-- /wp:heading -->

<!-- wp:list {"className":"is-style-default"} -->
<ul class="wp-block-list is-style-default">' . $footer_links . '</ul>
<!-- /wp:list --></div>
<!-- /wp:column -->

<!-- wp:column -->
<div class="wp-block-column"><!-- wp:heading {"level":3,"fontSize":"medium"} -->
<h3 class="wp-block-heading has-medium-font-size">Plan your trip</h3>
<!-- /wp:heading -->

<!-- wp:list -->
<ul class="wp-block-list"><!-- wp:list-item --><li><a href="' . esc_url( $tours_url ) . '">All tours</a></li><!-- /wp:list-item --><!-- wp:list-item --><li><a href="' . esc_url( home_url( '/#how-it-works' ) ) . '">How booking works</a></li><!-- /wp:list-item --></ul>
<!-- /wp:list --></div>
<!-- /wp:column --></div>
<!-- /wp:columns -->

<!-- wp:separator {"style":{"color":{"background":"#ffffff33"}}} -->
<hr class="wp-block-separator has-text-color has-alpha-channel-opacity has-background" style="background-color:#ffffff33;color:#ffffff33"/>
<!-- /wp:separator -->

<!-- wp:paragraph {"fontSize":"small"} -->
<p class="has-small-font-size">© ' . gmdate( 'Y' ) . ' ' . $esc( DEMO_BRAND ) . '. Demo site for the Tour Booking plugin: tours, dates and prices are fictional. Photos via Wikimedia Commons, credited on each tour.</p>
<!-- /wp:paragraph --></div>
<!-- /wp:group -->';

$theme       = get_stylesheet();
$footer_post = get_posts(
	array(
		'post_type'   => 'wp_template_part',
		'name'        => 'footer',
		'post_status' => 'any',
		'numberposts' => 1,
		'tax_query'   => array( array( 'taxonomy' => 'wp_theme', 'field' => 'name', 'terms' => $theme ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
	)
);
$footer_id   = wp_insert_post(
	array(
		'ID'           => $footer_post ? $footer_post[0]->ID : 0,
		'post_type'    => 'wp_template_part',
		'post_status'  => 'publish',
		'post_name'    => 'footer',
		'post_title'   => 'Footer',
		'post_content' => wp_slash( $footer ),
	),
	true
);
if ( ! is_wp_error( $footer_id ) ) {
	wp_set_object_terms( $footer_id, $theme, 'wp_theme' );
	wp_set_object_terms( $footer_id, 'footer', 'wp_template_part_area' );
	$log( 'footer ready' );
}

// 7. Hero buttons: scoped CSS in the site's Additional CSS (Global Styles). It stays
// editable in the Site Editor, also loads in the block editor, and never touches the plugin.
// Only the block between the markers is replaced; any other Additional CSS is kept.
$hero_css = <<<'CSS'
/* demo-hero:start */
.demo-hero__actions { gap: .75rem 1rem; margin-top: var(--wp--preset--spacing--40, 1.5rem); }
.demo-hero__actions .wp-block-button__link {
	display: inline-flex; align-items: center; justify-content: center; box-sizing: border-box;
	min-width: 13rem; min-height: 3rem; padding: .75rem 1.5rem;
	font-size: 1rem; font-weight: 600; line-height: 1.25; letter-spacing: 0; text-decoration: none;
	border: 2px solid #fff; border-radius: 999px;
	transition: background-color .15s ease, border-color .15s ease, color .15s ease;
}
.demo-hero__button--primary .wp-block-button__link,
.demo-hero__button--primary .wp-block-button__link:focus { background: #fff; border-color: #fff; color: #111; }
.demo-hero__button--primary .wp-block-button__link:hover,
.demo-hero__button--primary .wp-block-button__link:active { background: #e6e6e6; border-color: #e6e6e6; color: #111; }
.demo-hero__button--secondary .wp-block-button__link,
.demo-hero__button--secondary .wp-block-button__link:focus { background: rgba(0, 0, 0, .55); border-color: #fff; color: #fff; }
.demo-hero__button--secondary .wp-block-button__link:hover,
.demo-hero__button--secondary .wp-block-button__link:active { background: rgba(0, 0, 0, .8); border-color: #fff; color: #fff; }
.demo-hero__actions .wp-block-button__link:focus { outline: none; }
.demo-hero__actions .wp-block-button__link:focus-visible { outline: 3px solid #fff; outline-offset: 3px; box-shadow: 0 0 0 3px #111; }
@media (max-width: 600px) {
	.demo-hero__actions { flex-direction: column; align-items: stretch; width: 100%; max-width: 20rem; margin-inline: auto; }
	.demo-hero__actions .wp-block-button { width: 100%; }
	.demo-hero__actions .wp-block-button__link { width: 100%; min-width: 0; }
}
@media (prefers-reduced-motion: reduce) { .demo-hero__actions .wp-block-button__link { transition: none; } }
/* demo-hero:end */
CSS;
// Find the theme's user styles post ourselves: WP's own helper would create it without the
// wp_theme term under WP-CLI (no user may assign terms), leaving an orphan the theme never reads.
$theme_obj = wp_get_theme();
$styles_id = (int) ( WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( $theme_obj )['ID'] ?? 0 );
if ( ! $styles_id ) {
	$styles_id = (int) wp_insert_post(
		array(
			'post_type'    => 'wp_global_styles',
			'post_status'  => 'publish',
			'post_title'   => 'Custom Styles',
			'post_name'    => 'wp-global-styles-' . rawurlencode( $theme_obj->get_stylesheet() ),
			'post_content' => '{"version": 3, "isGlobalStylesUserThemeJSON": true }',
		)
	);
	wp_set_object_terms( $styles_id, $theme_obj->get_stylesheet(), 'wp_theme' );
}
$styles = json_decode( (string) get_post_field( 'post_content', $styles_id ), true );
if ( ! is_array( $styles ) ) {
	$styles = array( 'version' => 3, 'isGlobalStylesUserThemeJSON' => true );
}
$other_css               = preg_replace( '#/\* demo-hero:start \*/.*?/\* demo-hero:end \*/\s*#s', '', (string) ( $styles['styles']['css'] ?? '' ) );
$styles['styles']['css'] = trim( $other_css . "\n" . $hero_css );
kses_remove_filters(); // WP-CLI runs without a user; this CSS is ours, not user input.
$saved = wp_update_post( array( 'ID' => $styles_id, 'post_content' => wp_slash( wp_json_encode( $styles ) ) ), true );
kses_init();
if ( ! is_wp_error( $saved ) ) {
	$log( 'hero button styles ready' );
}

WP_CLI::success( 'Demo site configured.' );
