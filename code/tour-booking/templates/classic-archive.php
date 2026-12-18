<?php
/**
 * Tours / destination archive for CLASSIC themes (block themes use the registered block
 * template instead). Override in your theme: tour-booking/classic-archive.php
 *
 * @package TourBooking
 */

defined( 'ABSPATH' ) || exit;

get_header();
?>
<main id="primary" class="site-main wptb-main wptb-main--classic">
	<?php echo do_shortcode( '[' . \TourBooking\Frontend\TourCatalog::ARCHIVE_SHORTCODE . ']' ); ?>
</main>
<?php
get_footer();
