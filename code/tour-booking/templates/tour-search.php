<?php
/**
 * Tour search form (tours archive and the Tour search block). A plain GET form: works
 * without JavaScript, results have shareable URLs, nothing is written so no nonce.
 * Override in your theme: tour-booking/tour-search.php
 *
 * @package TourBooking
 * @var array $args See TourCatalog::search_form().
 */

defined( 'ABSPATH' ) || exit;

$wptb_id     = $args['id'];
$wptb_values = $args['values'];
$wptb_params = $args['params'];
$wptb_opts   = $args['options'];
?>
<form class="wptb wptb-search wptb-search--<?php echo esc_attr( $wptb_opts['layout'] ); ?>" role="search" method="get" action="<?php echo esc_url( $args['action'] ); ?>" aria-label="<?php esc_attr_e( 'Find a tour', 'tour-booking' ); ?>" data-wptb-search>
	<div class="wptb-search__field wptb-search__field--destination">
		<label for="<?php echo esc_attr( $wptb_id . '-dest' ); ?>"><?php esc_html_e( 'Destination', 'tour-booking' ); ?></label>
		<select id="<?php echo esc_attr( $wptb_id . '-dest' ); ?>" name="<?php echo esc_attr( $wptb_params['destination'] ); ?>">
			<option value=""><?php esc_html_e( 'Anywhere', 'tour-booking' ); ?></option>
			<?php foreach ( $args['destinations'] as $wptb_dest ) : ?>
				<option value="<?php echo esc_attr( $wptb_dest['slug'] ); ?>"<?php selected( $wptb_values['destination'], $wptb_dest['slug'] ); ?>>
					<?php echo esc_html( str_repeat( "\u{2003}", $wptb_dest['depth'] ) . $wptb_dest['name'] ); ?>
				</option>
			<?php endforeach; ?>
		</select>
	</div>

	<?php if ( $wptb_opts['show_dates'] ) : ?>
		<fieldset class="wptb-search__group wptb-search__group--dates">
			<legend><?php esc_html_e( 'Departure dates', 'tour-booking' ); ?></legend>
			<div class="wptb-search__pair">
				<div class="wptb-search__field">
					<label for="<?php echo esc_attr( $wptb_id . '-from' ); ?>"><?php esc_html_e( 'From', 'tour-booking' ); ?></label>
					<input type="date" id="<?php echo esc_attr( $wptb_id . '-from' ); ?>" name="<?php echo esc_attr( $wptb_params['from'] ); ?>" value="<?php echo esc_attr( $wptb_values['from'] ); ?>" min="<?php echo esc_attr( $args['today'] ); ?>" data-wptb-from>
				</div>
				<div class="wptb-search__field">
					<label for="<?php echo esc_attr( $wptb_id . '-to' ); ?>"><?php esc_html_e( 'To', 'tour-booking' ); ?></label>
					<input type="date" id="<?php echo esc_attr( $wptb_id . '-to' ); ?>" name="<?php echo esc_attr( $wptb_params['to'] ); ?>" value="<?php echo esc_attr( $wptb_values['to'] ); ?>" min="<?php echo esc_attr( $wptb_values['from'] ? $wptb_values['from'] : $args['today'] ); ?>" data-wptb-to>
				</div>
			</div>
		</fieldset>
	<?php endif; ?>

	<?php if ( $wptb_opts['show_price'] ) : ?>
		<fieldset class="wptb-search__group wptb-search__group--price">
			<legend>
				<?php
				/* translators: %s: currency symbol or code */
				echo esc_html( sprintf( __( 'Price per person (%s)', 'tour-booking' ), $args['currency'] ) );
				?>
			</legend>
			<div class="wptb-search__pair">
				<div class="wptb-search__field">
					<label for="<?php echo esc_attr( $wptb_id . '-min' ); ?>"><?php esc_html_e( 'Min', 'tour-booking' ); ?></label>
					<input type="number" inputmode="numeric" min="0" max="99999999" step="1" id="<?php echo esc_attr( $wptb_id . '-min' ); ?>" name="<?php echo esc_attr( $wptb_params['min_price'] ); ?>" value="<?php echo esc_attr( $wptb_values['min_price'] ); ?>" placeholder="<?php esc_attr_e( 'Any', 'tour-booking' ); ?>">
				</div>
				<div class="wptb-search__field">
					<label for="<?php echo esc_attr( $wptb_id . '-max' ); ?>"><?php esc_html_e( 'Max', 'tour-booking' ); ?></label>
					<input type="number" inputmode="numeric" min="0" max="99999999" step="1" id="<?php echo esc_attr( $wptb_id . '-max' ); ?>" name="<?php echo esc_attr( $wptb_params['max_price'] ); ?>" value="<?php echo esc_attr( $wptb_values['max_price'] ); ?>" placeholder="<?php esc_attr_e( 'Any', 'tour-booking' ); ?>">
				</div>
			</div>
		</fieldset>
	<?php endif; ?>

	<?php if ( $wptb_opts['show_sort'] ) : ?>
		<div class="wptb-search__field wptb-search__field--sort">
			<label for="<?php echo esc_attr( $wptb_id . '-sort' ); ?>"><?php esc_html_e( 'Sort by', 'tour-booking' ); ?></label>
			<select id="<?php echo esc_attr( $wptb_id . '-sort' ); ?>" name="<?php echo esc_attr( $wptb_params['sort'] ); ?>">
				<?php foreach ( $args['sorts'] as $wptb_value => $wptb_label ) : ?>
					<option value="<?php echo esc_attr( $wptb_value ); ?>"<?php selected( $wptb_values['sort'], $wptb_value ); ?>><?php echo esc_html( $wptb_label ); ?></option>
				<?php endforeach; ?>
			</select>
		</div>
	<?php endif; ?>

	<div class="wptb-search__actions">
		<button type="submit" class="wptb-button"><?php echo esc_html( $wptb_opts['button'] ); ?></button>
	</div>
</form>
