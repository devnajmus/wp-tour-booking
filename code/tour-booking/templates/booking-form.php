<?php
/**
 * Booking card: departures, travellers, contact details and a price summary.
 * Override in your theme: tour-booking/booking-form.php
 *
 * Keep the hidden fields (action, nonce, idempotency key, honeypot) and field names if
 * you override this. The seat limits here are a convenience only: the server re-checks
 * availability and limits on submit.
 *
 * @package TourBooking
 * @var array $args See TourContent::render().
 */

use TourBooking\Frontend\BookingFormHandler;
use TourBooking\Support\Format;

defined( 'ABSPATH' ) || exit;

$values     = $args['values'];
$departures = $args['departures'];
$booking    = $args['booking'];
$selected   = $args['selected'];
$has_error  = static fn( string $field ) => in_array( $field, $args['error_fields'], true );
$invalid    = static fn( string $field ) => $has_error( $field ) ? ' aria-invalid="true"' : '';
$open_notes = '' !== (string) $values['notes'] || $has_error( 'notes' ) || $has_error( 'phone' );
?>
<section id="wptb-booking" class="wptb-card wptb-booking" aria-labelledby="wptb-booking-title">
	<header class="wptb-booking__header">
		<h2 id="wptb-booking-title" class="wptb-booking__title"><?php esc_html_e( 'Book this tour', 'tour-booking' ); ?></h2>
		<?php if ( $args['price_display'] ) : ?>
			<p class="wptb-booking__price"><strong><?php echo esc_html( $args['price_display'] ); ?></strong> <span class="wptb-muted"><?php esc_html_e( 'per person', 'tour-booking' ); ?></span></p>
		<?php endif; ?>
	</header>

	<?php if ( $booking ) : ?>
		<div class="wptb-notice wptb-notice--success" role="status" tabindex="-1">
			<p class="wptb-notice__title"><?php esc_html_e( 'Thank you! Your booking request has been received.', 'tour-booking' ); ?></p>
			<dl class="wptb-receipt">
				<div><dt><?php esc_html_e( 'Reference', 'tour-booking' ); ?></dt><dd><code><?php echo esc_html( $booking->booking_ref ); ?></code></dd></div>
				<div><dt><?php esc_html_e( 'Travellers', 'tour-booking' ); ?></dt><dd><?php echo esc_html( (string) $booking->seats ); ?></dd></div>
				<div><dt><?php esc_html_e( 'Total', 'tour-booking' ); ?></dt><dd><?php echo esc_html( Format::money( $booking->total, $booking->currency, true ) ); ?></dd></div>
				<div><dt><?php esc_html_e( 'Status', 'tour-booking' ); ?></dt><dd><?php echo esc_html( $booking->status->label() ); ?></dd></div>
			</dl>
			<p><?php esc_html_e( 'Your seats are held. We have sent a summary to your e-mail address and will confirm your booking shortly.', 'tour-booking' ); ?></p>
			<p><a href="<?php echo esc_url( get_permalink( $args['tour_id'] ) . '#wptb-booking' ); ?>"><?php esc_html_e( 'Make another booking', 'tour-booking' ); ?></a></p>
		</div>
	<?php endif; ?>

	<?php if ( $args['error_message'] ) : ?>
		<div class="wptb-notice wptb-notice--error" role="alert" tabindex="-1">
			<p><?php echo esc_html( $args['error_message'] ); ?></p>
		</div>
	<?php endif; ?>

	<?php if ( $booking ) : ?>
		<?php // Confirmation shown; the form is one click away ("Make another booking"). ?>
	<?php elseif ( ! $args['bookable'] || ! $selected ) : ?>
		<p class="wptb-muted wptb-booking__empty">
			<?php
			echo esc_html(
				$args['bookable'] && $departures
					? __( 'All upcoming departures are sold out. Please check back soon.', 'tour-booking' )
					: __( 'There are no upcoming departures available for booking right now.', 'tour-booking' )
			);
			?>
		</p>
	<?php else : ?>
		<form class="wptb-form" method="post" action="<?php echo esc_url( $args['action_url'] ); ?>"
			data-unit-price="<?php echo esc_attr( (string) $args['price'] ); ?>"
			data-max-per-booking="<?php echo esc_attr( (string) $args['max_per_booking'] ); ?>"
			data-money="<?php echo esc_attr( (string) wp_json_encode( $args['money'] ) ); ?>"
			data-i18n="<?php echo esc_attr( (string) wp_json_encode( array(
				/* translators: 1: price per person, 2: number of travellers */
				'line'    => __( '%1$s × %2$s', 'tour-booking' ),
				'one'     => __( 'traveller', 'tour-booking' ),
				'many'    => __( 'travellers', 'tour-booking' ),
				/* translators: %d: seats left on the selected departure */
				'limited' => __( 'Only %d left on this date.', 'tour-booking' ),
				/* translators: %d: maximum travellers per booking */
				'max'     => __( 'Up to %d per booking.', 'tour-booking' ),
			) ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( BookingFormHandler::ACTION ); ?>">
			<input type="hidden" name="idempotency_key" value="<?php echo esc_attr( $args['idempotency_key'] ); ?>">
			<?php wp_nonce_field( BookingFormHandler::NONCE_ACTION, BookingFormHandler::NONCE_FIELD, false ); ?>
			<div class="wptb-hp" aria-hidden="true">
				<label><?php esc_html_e( 'Leave this field empty', 'tour-booking' ); ?>
					<input type="text" name="<?php echo esc_attr( BookingFormHandler::HONEYPOT ); ?>" value="" tabindex="-1" autocomplete="off">
				</label>
			</div>

			<fieldset class="wptb-step wptb-departures<?php echo $has_error( 'departure_id' ) ? ' wptb-invalid' : ''; ?>">
				<legend class="wptb-step__title"><span class="wptb-step__num" aria-hidden="true">1</span> <?php esc_html_e( 'Choose a date', 'tour-booking' ); ?></legend>
				<div class="wptb-departure-list">
					<?php foreach ( $departures as $departure ) : ?>
						<?php
						$left  = $departure->seats_left();
						$state = Format::availability( $departure );
						?>
						<label class="wptb-departure wptb-departure--<?php echo esc_attr( $state ); ?>">
							<input type="radio" name="departure_id" value="<?php echo esc_attr( (string) $departure->id ); ?>"
								data-seats-left="<?php echo esc_attr( (string) $left ); ?>"
								<?php checked( $selected && $selected->id === $departure->id ); ?>
								<?php disabled( $left < 1 ); ?> required>
							<span class="wptb-departure__when">
								<span class="wptb-departure__date"><?php echo esc_html( Format::departure_day( $departure ) ); ?></span>
								<span class="wptb-departure__time"><?php echo esc_html( Format::departure_time( $departure ) ); ?></span>
							</span>
							<span class="wptb-badge wptb-badge--<?php echo esc_attr( $state ); ?>"><?php echo esc_html( Format::availability_label( $departure ) ); ?></span>
						</label>
					<?php endforeach; ?>
				</div>
			</fieldset>

			<div class="wptb-step">
				<p class="wptb-step__title"><span class="wptb-step__num" aria-hidden="true">2</span> <label for="wptb-seats"><?php esc_html_e( 'Travellers', 'tour-booking' ); ?></label></p>
				<div class="wptb-field<?php echo $has_error( 'seats' ) ? ' wptb-invalid' : ''; ?>">
					<select id="wptb-seats" name="seats" aria-describedby="wptb-seats-help"<?php echo $invalid( 'seats' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant attribute. ?>>
						<?php for ( $i = 1; $i <= $args['seat_max']; $i++ ) : ?>
							<option value="<?php echo esc_attr( (string) $i ); ?>" <?php selected( $args['seats'], $i ); ?>><?php echo esc_html( (string) $i ); ?></option>
						<?php endfor; ?>
					</select>
					<p id="wptb-seats-help" class="wptb-help" aria-live="polite">
						<?php
						echo esc_html(
							$selected && $selected->seats_left() < $args['max_per_booking']
								/* translators: %d: seats left on the selected departure */
								? sprintf( __( 'Only %d left on this date.', 'tour-booking' ), $selected->seats_left() )
								/* translators: %d: maximum travellers per booking */
								: sprintf( __( 'Up to %d per booking.', 'tour-booking' ), $args['max_per_booking'] )
						);
						?>
					</p>
				</div>
			</div>

			<?php if ( empty( $args['payments'] ) ) : // With payments, contact details are collected at checkout. ?>
			<fieldset class="wptb-step">
				<legend class="wptb-step__title"><span class="wptb-step__num" aria-hidden="true">3</span> <?php esc_html_e( 'Your details', 'tour-booking' ); ?></legend>
				<div class="wptb-field<?php echo $has_error( 'name' ) ? ' wptb-invalid' : ''; ?>">
					<label for="wptb-name"><?php esc_html_e( 'Full name', 'tour-booking' ); ?></label>
					<input id="wptb-name" type="text" name="name" maxlength="190" autocomplete="name" value="<?php echo esc_attr( (string) $values['name'] ); ?>" required<?php echo $invalid( 'name' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant attribute. ?>>
				</div>
				<div class="wptb-field<?php echo $has_error( 'email' ) ? ' wptb-invalid' : ''; ?>">
					<label for="wptb-email"><?php esc_html_e( 'E-mail', 'tour-booking' ); ?></label>
					<input id="wptb-email" type="email" name="email" maxlength="190" autocomplete="email" value="<?php echo esc_attr( (string) $values['email'] ); ?>" required<?php echo $invalid( 'email' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant attribute. ?>>
				</div>
				<details class="wptb-more"<?php echo $open_notes ? ' open' : ''; ?>>
					<summary><?php esc_html_e( 'Add phone number or a note', 'tour-booking' ); ?></summary>
					<div class="wptb-field<?php echo $has_error( 'phone' ) ? ' wptb-invalid' : ''; ?>">
						<label for="wptb-phone"><?php esc_html_e( 'Phone (optional)', 'tour-booking' ); ?></label>
						<input id="wptb-phone" type="tel" name="phone" maxlength="40" autocomplete="tel" value="<?php echo esc_attr( (string) $values['phone'] ); ?>"<?php echo $invalid( 'phone' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant attribute. ?>>
					</div>
					<div class="wptb-field<?php echo $has_error( 'notes' ) ? ' wptb-invalid' : ''; ?>">
						<label for="wptb-notes"><?php esc_html_e( 'Notes (optional)', 'tour-booking' ); ?></label>
						<textarea id="wptb-notes" name="notes" maxlength="1000" rows="3"<?php echo $invalid( 'notes' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constant attribute. ?>><?php echo esc_textarea( (string) $values['notes'] ); ?></textarea>
					</div>
				</details>
			</fieldset>
			<?php endif; ?>

			<?php if ( $args['price_display'] ) : ?>
				<div class="wptb-summary" aria-live="polite">
					<div class="wptb-summary__row">
						<span class="wptb-summary__line">
							<?php
							/* translators: 1: price per person, 2: number of travellers */
							echo esc_html( sprintf( __( '%1$s × %2$s', 'tour-booking' ), $args['price_display'], $args['seats'] . ' ' . _n( 'traveller', 'travellers', $args['seats'], 'tour-booking' ) ) );
							?>
						</span>
						<span class="wptb-summary__subtotal"><?php echo esc_html( $args['total_display'] ); ?></span>
					</div>
					<div class="wptb-summary__row wptb-summary__total">
						<span><?php esc_html_e( 'Total', 'tour-booking' ); ?></span>
						<strong class="wptb-summary__amount"><?php echo esc_html( $args['total_display'] ); ?></strong>
					</div>
					<?php if ( ! empty( $args['payments'] ) ) : ?>
						<p class="wptb-help">
							<?php
							/* translators: %d: minutes */
							echo esc_html( sprintf( __( 'Pay securely at checkout. Your seats are held for %d minutes once you continue, and the price is locked in.', 'tour-booking' ), (int) $args['hold_minutes'] ) );
							?>
						</p>
					<?php else : ?>
						<p class="wptb-help"><?php esc_html_e( 'Nothing to pay now. This price is locked in with your request.', 'tour-booking' ); ?></p>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<button type="submit" class="wp-element-button wptb-submit"><?php echo esc_html( ! empty( $args['payments'] ) ? __( 'Continue to payment', 'tour-booking' ) : __( 'Request booking', 'tour-booking' ) ); ?></button>
		</form>
	<?php endif; ?>
</section>
