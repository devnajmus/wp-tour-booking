<?php
/**
 * My Account > Bookings > one booking. Override in your theme: tour-booking/account-booking.php
 *
 * Keep the forms' hidden fields (action field and nonce) if you override this.
 *
 * @package TourBooking
 * @var array $args See AccountEndpoint::detail_args().
 */

use TourBooking\Bookings\CustomerStatus;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Support\Format;

defined( 'ABSPATH' ) || exit;

$booking   = $args['booking'];
$departure = $args['departure'];
$order     = $args['order'];
?>
<div class="wptb wptb-account wptb-account-booking">
	<p><a href="<?php echo esc_url( $args['list_url'] ); ?>">&larr; <?php esc_html_e( 'All bookings', 'tour-booking' ); ?></a></p>

	<div class="wptb-card wptb-account-booking__card">
		<h3 class="wptb-account-booking__title">
			<?php if ( $args['tour_url'] ) : ?>
				<a href="<?php echo esc_url( $args['tour_url'] ); ?>"><?php echo esc_html( $args['tour_title'] ); ?></a>
			<?php else : ?>
				<?php echo esc_html( $args['tour_title'] ); ?>
			<?php endif; ?>
			<span class="wptb-status-pill wptb-status-pill--<?php echo esc_attr( CustomerStatus::css_class( $booking ) ); ?>"><?php echo esc_html( CustomerStatus::label( $booking ) ); ?></span>
		</h3>

		<dl class="wptb-receipt">
			<div><dt><?php esc_html_e( 'Reference', 'tour-booking' ); ?></dt><dd><code><?php echo esc_html( $booking->booking_ref ); ?></code></dd></div>
			<div><dt><?php esc_html_e( 'Departure', 'tour-booking' ); ?></dt><dd><?php echo esc_html( $departure ? Format::departure( $departure ) : '—' ); ?></dd></div>
			<div><dt><?php esc_html_e( 'Travellers', 'tour-booking' ); ?></dt><dd><?php echo esc_html( (string) $booking->seats ); ?></dd></div>
			<div><dt><?php esc_html_e( 'Total', 'tour-booking' ); ?></dt><dd><?php echo esc_html( Format::money( $booking->total, $booking->currency ) ); ?></dd></div>
			<?php if ( '' !== $args['meeting_point'] ) : ?>
				<div><dt><?php esc_html_e( 'Meeting point', 'tour-booking' ); ?></dt><dd><?php echo esc_html( $args['meeting_point'] ); ?></dd></div>
			<?php endif; ?>
			<?php if ( $order ) : ?>
				<div><dt><?php esc_html_e( 'Order', 'tour-booking' ); ?></dt><dd><a href="<?php echo esc_url( $order->get_view_order_url() ); ?>">#<?php echo esc_html( $order->get_order_number() ); ?></a></dd></div>
			<?php endif; ?>
		</dl>

		<?php $message = CustomerStatus::message( $booking ); ?>
		<?php if ( $message ) : ?>
			<p class="wptb-notice wptb-notice--<?php echo esc_attr( $message['type'] ); ?>"><?php echo esc_html( $message['text'] ); ?></p>
		<?php endif; ?>

		<div class="wptb-account-booking__actions">
			<?php if ( $args['can_pay'] ) : ?>
				<form method="post" action="<?php echo esc_url( $args['action_url'] ); ?>">
					<input type="hidden" name="<?php echo esc_attr( $args['action_field'] ); ?>" value="pay">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $args['pay_nonce'] ); ?>">
					<button type="submit" class="wp-element-button"><?php esc_html_e( 'Pay now', 'tour-booking' ); ?></button>
				</form>
			<?php endif; ?>

			<?php if ( $args['can_cancel'] ) : ?>
				<details class="wptb-account-booking__cancel">
					<summary><?php esc_html_e( 'Cancel this booking', 'tour-booking' ); ?></summary>
					<p>
						<?php
						echo esc_html(
							BookingStatus::Confirmed === $booking->status
								? __( 'You will receive a full refund to your original payment method. This cannot be undone.', 'tour-booking' )
								: __( 'Your seats will be released. This cannot be undone.', 'tour-booking' )
						);
						?>
					</p>
					<form method="post" action="<?php echo esc_url( $args['action_url'] ); ?>">
						<input type="hidden" name="<?php echo esc_attr( $args['action_field'] ); ?>" value="cancel">
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( $args['cancel_nonce'] ); ?>">
						<button type="submit" class="wp-element-button wptb-button--danger"><?php esc_html_e( 'Yes, cancel my booking', 'tour-booking' ); ?></button>
					</form>
				</details>
			<?php endif; ?>
		</div>

		<?php if ( BookingStatus::Confirmed === $booking->status ) : ?>
			<p class="wptb-help">
				<?php
				if ( $args['can_cancel'] && $args['deadline'] ) {
					/* translators: %s: date and time */
					echo esc_html( sprintf( __( 'Free cancellation with a full refund until %s.', 'tour-booking' ), (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $args['deadline']->getTimestamp() ) ) );
				} elseif ( 'too_late' === $args['refusal'] ) {
					/* translators: %d: hours */
					echo esc_html( sprintf( __( 'Online cancellation closes %d hours before departure. Please contact us if you need to change your plans.', 'tour-booking' ), $args['cutoff_hours'] ) );
				}
				?>
			</p>
		<?php endif; ?>
	</div>
</div>
