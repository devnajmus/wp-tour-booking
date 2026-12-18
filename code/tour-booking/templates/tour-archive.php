<?php
/**
 * Tours archive / destination archive body. Override in your theme: tour-booking/tour-archive.php
 *
 * @package TourBooking
 * @var array $args See TourCatalog::archive_shortcode().
 */

defined( 'ABSPATH' ) || exit;

$term = $args['term'];
?>
<div class="wptb wptb-archive alignwide">
	<header class="wptb-archive__header">
		<p class="wptb-eyebrow">
			<?php if ( $term ) : ?>
				<a href="<?php echo esc_url( $args['archive_url'] ); ?>"><?php esc_html_e( 'All tours', 'tour-booking' ); ?></a>
				<span aria-hidden="true">/</span> <?php esc_html_e( 'Destination', 'tour-booking' ); ?>
			<?php else : ?>
				<?php esc_html_e( 'Tours', 'tour-booking' ); ?>
			<?php endif; ?>
		</p>
		<h1 class="wptb-archive__title"><?php echo esc_html( $term ? $term->name : __( 'Explore our tours', 'tour-booking' ) ); ?></h1>
		<?php if ( $args['description'] ) : ?>
			<div class="wptb-archive__description"><?php echo wp_kses_post( $args['description'] ); ?></div>
		<?php endif; ?>
		<p class="wptb-muted">
			<?php
			/* translators: %d: number of tours */
			echo esc_html( sprintf( _n( '%d tour', '%d tours', $args['found'], 'tour-booking' ), $args['found'] ) );
			?>
		</p>

		<?php if ( count( $args['nav'] ) > 1 ) : ?>
			<nav class="wptb-pills" aria-label="<?php esc_attr_e( 'Destinations', 'tour-booking' ); ?>">
				<a class="wptb-pill<?php echo $term ? '' : ' is-current'; ?>" href="<?php echo esc_url( $args['archive_url'] ); ?>"<?php echo $term ? '' : ' aria-current="page"'; ?>><?php esc_html_e( 'All', 'tour-booking' ); ?></a>
				<?php foreach ( $args['nav'] as $item ) : ?>
					<a class="wptb-pill<?php echo $item['current'] ? ' is-current' : ''; ?>" href="<?php echo esc_url( $item['url'] ); ?>"<?php echo $item['current'] ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $item['name'] ); ?></a>
				<?php endforeach; ?>
			</nav>
		<?php endif; ?>
	</header>

	<?php echo $args['grid']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered by tour-list.php, escaped there. ?>

	<?php if ( $args['pagination'] ) : ?>
		<nav class="wptb-pagination" aria-label="<?php esc_attr_e( 'Tour pages', 'tour-booking' ); ?>">
			<?php echo wp_kses_post( $args['pagination'] ); ?>
		</nav>
	<?php endif; ?>
</div>
