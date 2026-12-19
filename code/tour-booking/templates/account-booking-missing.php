<?php
/**
 * My Account > Bookings: unknown reference, or a booking that belongs to someone else
 * (deliberately the same response, so references cannot be probed).
 * Override in your theme: tour-booking/account-booking-missing.php
 *
 * @package TourBooking
 * @var array $args
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wptb wptb-account">
	<p class="wptb-notice wptb-notice--error"><?php esc_html_e( 'Booking not found.', 'tour-booking' ); ?></p>
	<p><a href="<?php echo esc_url( $args['list_url'] ); ?>">&larr; <?php esc_html_e( 'All bookings', 'tour-booking' ); ?></a></p>
</div>
