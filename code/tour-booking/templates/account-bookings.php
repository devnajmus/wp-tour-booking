<?php
/**
 * My Account > Bookings (list). Override in your theme: tour-booking/account-bookings.php
 *
 * @package TourBooking
 * @var array $args See AccountEndpoint::render().
 */

use TourBooking\Bookings\BookingStatus;
use TourBooking\Bookings\CustomerStatus;
use TourBooking\Support\Format;

defined( 'ABSPATH' ) || exit;

$wptb_section = static function ( string $heading, array $entries, string $empty ) {
	?>
	<section class="wptb-account__section">
		<h3 class="wptb-account__heading"><?php echo esc_html( $heading ); ?></h3>
		<?php if ( ! $entries ) : ?>
			<p class="wptb-muted"><?php echo esc_html( $empty ); ?></p>
		<?php else : ?>
			<ul class="wptb-account__list">
				<?php foreach ( $entries as $entry ) : ?>
					<?php $booking = $entry['booking']; ?>
					<li class="wptb-account__item wptb-account__item--<?php echo esc_attr( $booking->status->value ); ?>">
						<a class="wptb-account__link" href="<?php echo esc_url( $entry['url'] ); ?>">
							<span class="wptb-account__title"><?php echo esc_html( $entry['title'] ); ?></span>
							<span class="wptb-account__when">
								<?php echo esc_html( $entry['start'] ? (string) wp_date( get_option( 'date_format' ) . ' · ' . get_option( 'time_format' ), $entry['start']->getTimestamp() ) : '—' ); ?>
							</span>
							<span class="wptb-account__meta">
								<code><?php echo esc_html( $booking->booking_ref ); ?></code>
								· <?php echo esc_html( sprintf( /* translators: %d: travellers */ _n( '%d traveller', '%d travellers', $booking->seats, 'tour-booking' ), $booking->seats ) ); ?>
								· <?php echo esc_html( Format::money( $booking->total, $booking->currency ) ); ?>
							</span>
							<span class="wptb-status-pill wptb-status-pill--<?php echo esc_attr( CustomerStatus::css_class( $booking ) ); ?>"><?php echo esc_html( CustomerStatus::label( $booking ) ); ?></span>
						</a>
						<?php if ( BookingStatus::Held === $booking->status && $booking->expires_at ) : ?>
							<p class="wptb-account__hint">
								<?php
								/* translators: %s: time */
								echo esc_html( sprintf( __( 'Complete payment by %s to keep these seats.', 'tour-booking' ), (string) get_date_from_gmt( $booking->expires_at, get_option( 'time_format' ) ) ) );
								?>
							</p>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</section>
	<?php
};
?>
<div class="wptb wptb-account">
	<?php
	$wptb_section( __( 'Upcoming', 'tour-booking' ), $args['upcoming'], __( 'You have no upcoming tours.', 'tour-booking' ) );
	$wptb_section( __( 'Past and cancelled', 'tour-booking' ), $args['past'], __( 'Nothing here yet.', 'tour-booking' ) );
	?>
	<?php if ( $args['tours'] ) : ?>
		<p><a class="wp-element-button" href="<?php echo esc_url( $args['tours'] ); ?>"><?php esc_html_e( 'Browse tours', 'tour-booking' ); ?></a></p>
	<?php endif; ?>
</div>
