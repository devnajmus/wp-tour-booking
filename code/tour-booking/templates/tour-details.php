<?php
/**
 * Single tour layout: key facts, description, "good to know" and the booking card.
 * Override in your theme: tour-booking/tour-details.php
 *
 * @package TourBooking
 * @var array $args See TourContent::render().
 */

use TourBooking\Support\Format;

defined( 'ABSPATH' ) || exit;

$next     = null;
foreach ( $args['departures'] as $departure ) {
	if ( $departure->seats_left() > 0 ) {
		$next = $departure;
		break;
	}
}
$duration = Format::duration( (int) $args['duration_days'] );
?>
<div class="wptb wptb-tour alignwide">
	<?php if ( $args['image_credit'] ) : ?>
		<p class="wptb-credit"><?php echo esc_html( $args['image_credit'] ); ?></p>
	<?php endif; ?>

	<ul class="wptb-facts" role="list" aria-label="<?php esc_attr_e( 'Tour facts', 'tour-booking' ); ?>">
		<?php if ( $args['price_display'] ) : ?>
			<li><span class="wptb-facts__label"><?php esc_html_e( 'From', 'tour-booking' ); ?></span>
				<span class="wptb-facts__value"><?php echo esc_html( $args['price_display'] ); ?> <small><?php esc_html_e( 'per person', 'tour-booking' ); ?></small></span></li>
		<?php endif; ?>
		<?php if ( $duration ) : ?>
			<li><span class="wptb-facts__label"><?php esc_html_e( 'Duration', 'tour-booking' ); ?></span>
				<span class="wptb-facts__value"><?php echo esc_html( $duration ); ?></span></li>
		<?php endif; ?>
		<?php if ( $args['destination'] ) : ?>
			<li><span class="wptb-facts__label"><?php esc_html_e( 'Destination', 'tour-booking' ); ?></span>
				<span class="wptb-facts__value"><?php echo esc_html( $args['destination'] ); ?></span></li>
		<?php endif; ?>
		<li><span class="wptb-facts__label"><?php esc_html_e( 'Next departure', 'tour-booking' ); ?></span>
			<span class="wptb-facts__value"><?php echo esc_html( $next ? Format::departure_day( $next ) : __( 'No open dates', 'tour-booking' ) ); ?></span></li>
	</ul>
	<p class="wptb-jump"><a class="wptb-button" href="#wptb-booking"><?php esc_html_e( 'Check dates & book', 'tour-booking' ); ?></a></p>

	<div class="wptb-tour__layout">
		<div class="wptb-tour__main">
			<?php if ( '' !== trim( wp_strip_all_tags( $args['content'] ) ) ) : ?>
				<section class="wptb-section" aria-labelledby="wptb-about">
					<h2 id="wptb-about" class="wptb-section__title"><?php esc_html_e( 'About this tour', 'tour-booking' ); ?></h2>
					<div class="wptb-prose">
						<?php echo $args['content']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the post's own filtered the_content. ?>
					</div>
				</section>
			<?php endif; ?>

			<section class="wptb-section" aria-labelledby="wptb-good-to-know">
				<h2 id="wptb-good-to-know" class="wptb-section__title"><?php esc_html_e( 'Good to know', 'tour-booking' ); ?></h2>
				<dl class="wptb-info">
					<?php if ( '' !== $args['meeting_point'] ) : ?>
						<div><dt><?php esc_html_e( 'Meeting point', 'tour-booking' ); ?></dt><dd><?php echo esc_html( $args['meeting_point'] ); ?></dd></div>
					<?php endif; ?>
					<?php if ( $duration ) : ?>
						<div><dt><?php esc_html_e( 'Duration', 'tour-booking' ); ?></dt><dd><?php echo esc_html( $duration ); ?></dd></div>
					<?php endif; ?>
					<div><dt><?php esc_html_e( 'Group bookings', 'tour-booking' ); ?></dt>
						<dd>
						<?php
						/* translators: %d: maximum travellers per booking */
						echo esc_html( sprintf( _n( 'Up to %d traveller per booking.', 'Up to %d travellers per booking.', $args['max_per_booking'], 'tour-booking' ), $args['max_per_booking'] ) );
						?>
						</dd></div>
					<div><dt><?php esc_html_e( 'How booking works', 'tour-booking' ); ?></dt>
						<dd>
							<?php
							$supplier_tour = ! empty( $args['supplier_tour'] );
							if ( ! empty( $args['payments'] ) && $supplier_tour ) {
								// Task 3: confirmed by the tour operator after payment, not by the payment itself.
								esc_html_e( 'Choose a date and pay securely online. Your seats are held while you check out. This tour is run by our partner tour operator: once your payment goes through, we confirm your seats with them, usually within a minute, and e-mail you the confirmation. If they cannot confirm your seats, you get a full refund automatically. You can manage or cancel your booking from your account.', 'tour-booking' );
							} elseif ( ! empty( $args['payments'] ) ) {
								esc_html_e( 'Choose a date and pay securely online. Your seats are held while you check out and confirmed the moment your payment goes through. You can manage or cancel your booking from your account.', 'tour-booking' );
							} elseif ( $supplier_tour ) {
								esc_html_e( 'Your seats are held with our partner tour operator as soon as you send the request. Our team then confirms the booking by e-mail. No payment is taken online.', 'tour-booking' );
							} else {
								esc_html_e( 'Your seats are held as soon as you send the request. Our team then confirms the booking by e-mail. No payment is taken online.', 'tour-booking' );
							}
							?>
						</dd></div>
					<?php if ( $args['destinations'] ) : ?>
						<div><dt><?php esc_html_e( 'More tours in', 'tour-booking' ); ?></dt>
							<dd>
							<?php
							echo wp_kses_post(
								implode(
									', ',
									array_map(
										static fn( $term ) => sprintf( '<a href="%s">%s</a>', esc_url( get_term_link( $term ) ), esc_html( $term->name ) ),
										$args['destinations']
									)
								)
							);
							?>
							</dd></div>
					<?php endif; ?>
				</dl>
			</section>
		</div>

		<aside class="wptb-tour__aside">
			<?php echo $args['booking_form']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered by booking-form.php, escaped there. ?>
		</aside>
	</div>
</div>
