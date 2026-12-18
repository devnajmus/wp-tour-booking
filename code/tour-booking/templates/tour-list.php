<?php
/**
 * Grid of tour cards. Override in your theme: tour-booking/tour-list.php
 *
 * @package TourBooking
 * @var array $args { cards: array, heading_level: int, dates_label?: string, columns?: int|null,
 *                   empty_message?: string } See TourCatalog::render_grid() and cards().
 */

defined( 'ABSPATH' ) || exit;

$heading     = 'h' . (int) $args['heading_level'];
$dates_label = $args['dates_label'] ?? __( 'Next dates', 'tour-booking' );
$columns     = isset( $args['columns'] ) ? (int) $args['columns'] : 0;
?>
<?php if ( ! $args['cards'] ) : ?>
	<p class="wptb wptb-empty"><?php echo esc_html( $args['empty_message'] ?? __( 'No tours found.', 'tour-booking' ) ); ?></p>
<?php else : ?>
<ul class="wptb wptb-tour-grid<?php echo $columns ? ' wptb-tour-grid--columns' : ''; ?>" role="list"<?php echo $columns ? ' style="--wptb-columns:' . esc_attr( (string) $columns ) . '"' : ''; ?>>
	<?php foreach ( $args['cards'] as $card ) : ?>
		<li class="wptb-tour-card wptb-tour-card--<?php echo esc_attr( $card['status'] ); ?>">
			<a class="wptb-tour-card__media" href="<?php echo esc_url( $card['url'] ); ?>" tabindex="-1" aria-hidden="true">
				<?php if ( $card['image'] ) : ?>
					<?php echo $card['image']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core-generated <img>. ?>
				<?php else : ?>
					<span class="wptb-tour-card__placeholder"><?php echo esc_html( mb_substr( $card['title'], 0, 1 ) ); ?></span>
				<?php endif; ?>
				<?php if ( $card['badge'] ) : ?>
					<span class="wptb-badge wptb-badge--<?php echo esc_attr( $card['status'] ); ?>"><?php echo esc_html( $card['badge'] ); ?></span>
				<?php endif; ?>
			</a>
			<div class="wptb-tour-card__body">
				<?php if ( $card['destination'] ) : ?>
					<p class="wptb-eyebrow"><?php echo esc_html( $card['destination'] ); ?></p>
				<?php endif; ?>
				<<?php echo esc_html( $heading ); ?> class="wptb-tour-card__title">
					<a href="<?php echo esc_url( $card['url'] ); ?>"><?php echo esc_html( $card['title'] ); ?></a>
				</<?php echo esc_html( $heading ); ?>>
				<?php if ( $card['excerpt'] ) : ?>
					<p class="wptb-tour-card__excerpt"><?php echo esc_html( $card['excerpt'] ); ?></p>
				<?php endif; ?>

				<div class="wptb-tour-card__dates">
					<?php if ( $card['dates'] ) : ?>
						<span class="wptb-tour-card__dates-label"><?php echo esc_html( $dates_label ); ?></span>
						<ul role="list">
							<?php foreach ( $card['dates'] as $date ) : ?>
								<li class="wptb-chip wptb-chip--<?php echo esc_attr( $date['state'] ); ?>" title="<?php echo esc_attr( $date['title'] ); ?>">
									<?php echo esc_html( $date['label'] ); ?>
									<span class="screen-reader-text"><?php echo esc_html( $date['title'] ); ?></span>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php else : ?>
						<span class="wptb-muted"><?php esc_html_e( 'New dates coming soon', 'tour-booking' ); ?></span>
					<?php endif; ?>
				</div>

				<div class="wptb-tour-card__footer">
					<p class="wptb-tour-card__price">
						<?php if ( $card['price'] ) : ?>
							<span class="wptb-muted"><?php esc_html_e( 'From', 'tour-booking' ); ?></span>
							<strong><?php echo esc_html( $card['price'] ); ?></strong>
							<span class="wptb-muted"><?php esc_html_e( 'per person', 'tour-booking' ); ?></span>
						<?php endif; ?>
						<?php if ( $card['duration'] ) : ?>
							<span class="wptb-tour-card__duration"><?php echo esc_html( $card['duration'] ); ?></span>
						<?php endif; ?>
					</p>
					<a class="wptb-button wptb-button--small" href="<?php echo esc_url( $card['url'] ); ?>">
						<?php esc_html_e( 'View dates', 'tour-booking' ); ?><span class="screen-reader-text">: <?php echo esc_html( $card['title'] ); ?></span>
					</a>
				</div>
			</div>
		</li>
	<?php endforeach; ?>
</ul>
<?php endif; ?>
