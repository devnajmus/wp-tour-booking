<?php
/**
 * "Tour details & departures" meta box (works in the block editor and classic editor).
 *
 * Inventory rules enforced on save (and again in SQL):
 *  - departures are only ever touched if they belong to the tour being saved;
 *  - capacity can never drop below seats already reserved;
 *  - a departure with any booking cannot be deleted - cancel it instead;
 *  - new departures must start in the future (site timezone);
 *  - date/time of an existing departure are immutable (customers booked that slot);
 *  - re-submitting the same new row is harmless (UNIQUE tour+date+time).
 *
 * @package TourBooking
 */

namespace TourBooking\Admin;

use TourBooking\Support\DatabaseException;
use TourBooking\Support\Format;
use TourBooking\Tours\Departure;
use TourBooking\Tours\DepartureRepository;
use TourBooking\Tours\DepartureRules;
use TourBooking\Tours\TourPostType;

defined( 'ABSPATH' ) || exit;

final class TourDetailsMetaBox {

	public const NONCE_ACTION = 'wptb_save_tour_details';
	public const NONCE_FIELD  = '_wptb_tour_nonce';
	public const MAX_CAPACITY = 1000;
	private const NEW_ROWS    = 3;

	public function __construct(
		private DepartureRepository $departures,
		private DepartureRules $rules,
	) {}

	public function register_hooks(): void {
		add_action( 'add_meta_boxes_' . TourPostType::POST_TYPE, array( $this, 'add' ) );
		add_action( 'save_post_' . TourPostType::POST_TYPE, array( $this, 'save' ), 10, 2 );
	}

	public function add(): void {
		add_meta_box( 'wptb_tour_details', __( 'Tour details & departures', 'tour-booking' ), array( $this, 'render' ), TourPostType::POST_TYPE, 'normal', 'high' );
	}

	public function render( \WP_Post $post ): void {
		$notices = get_transient( $this->notice_key( $post->ID ) );
		delete_transient( $this->notice_key( $post->ID ) );

		$price    = get_post_meta( $post->ID, TourPostType::META_PRICE, true );
		$duration = get_post_meta( $post->ID, TourPostType::META_DURATION_DAYS, true );
		$meeting  = get_post_meta( $post->ID, TourPostType::META_MEETING_POINT, true );
		$max      = TourPostType::max_per_booking( $post->ID );

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		if ( is_array( $notices ) ) {
			foreach ( $notices as $notice ) {
				printf( '<div class="notice notice-%s inline"><p>%s</p></div>', esc_attr( $notice['type'] ), esc_html( $notice['message'] ) );
			}
		}
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th><label for="wptb_price"><?php esc_html_e( 'Price per person', 'tour-booking' ); ?></label></th>
				<td><input id="wptb_price" name="wptb_price" type="number" min="0" step="0.01" value="<?php echo esc_attr( (string) $price ); ?>" class="small-text" required>
					<?php echo esc_html( \TourBooking\Bookings\BookingService::currency() ); ?>
					<p class="description"><?php esc_html_e( 'Tours without a price cannot be booked.', 'tour-booking' ); ?></p></td>
			</tr>
			<tr>
				<th><label for="wptb_duration_days"><?php esc_html_e( 'Duration (days)', 'tour-booking' ); ?></label></th>
				<td><input id="wptb_duration_days" name="wptb_duration_days" type="number" min="1" max="365" value="<?php echo esc_attr( (string) ( $duration ?: 1 ) ); ?>" class="small-text"></td>
			</tr>
			<tr>
				<th><label for="wptb_meeting_point"><?php esc_html_e( 'Meeting point', 'tour-booking' ); ?></label></th>
				<td><input id="wptb_meeting_point" name="wptb_meeting_point" type="text" maxlength="190" value="<?php echo esc_attr( (string) $meeting ); ?>" class="regular-text"></td>
			</tr>
			<tr>
				<th><label for="wptb_max_per_booking"><?php esc_html_e( 'Max seats per booking', 'tour-booking' ); ?></label></th>
				<td><input id="wptb_max_per_booking" name="wptb_max_per_booking" type="number" min="1" max="<?php echo esc_attr( (string) TourPostType::HARD_MAX_PER_BOOKING ); ?>" value="<?php echo esc_attr( (string) $max ); ?>" class="small-text"></td>
			</tr>
		</table>

		<h3><?php esc_html_e( 'Departures', 'tour-booking' ); ?></h3>
		<p class="description">
			<?php
			/* translators: %s: timezone name */
			echo esc_html( sprintf( __( 'Dates and times are in the site timezone (%s).', 'tour-booking' ), wp_timezone_string() ) );
			?>
		</p>
		<table class="widefat striped wptb-departures-admin">
			<thead><tr>
				<th><?php esc_html_e( 'Starts', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Capacity', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Reserved', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Status', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Delete', 'tour-booking' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $this->departures->for_tour( $post->ID ) as $departure ) : ?>
				<?php
				$base = 'wptb_dep[' . $departure->id . ']';
				$past = $departure->starts_at() <= $this->rules->clock()->now();
				?>
				<?php if ( $departure->is_linked() ) : ?>
				<tr class="wptb-supplier<?php echo $past ? ' wptb-past' : ''; ?>">
					<td><?php echo esc_html( Format::departure( $departure ) ); ?><?php echo $past ? ' <em>(' . esc_html__( 'past', 'tour-booking' ) . ')</em>' : ''; ?><br><small><?php echo esc_html( sprintf( /* translators: %s: supplier departure id */ __( 'Supplier: %s', 'tour-booking' ), (string) $departure->supplier_departure_id ) ); ?></small></td>
					<td><?php echo esc_html( (string) $departure->capacity ); ?><br><small><?php echo esc_html( sprintf( /* translators: 1: seats free at the supplier, 2: seats the supplier holds for us */ __( '%1$s free + %2$s ours at supplier', 'tour-booking' ), null === $departure->supplier_available ? '?' : (string) $departure->supplier_available, null === $departure->supplier_held_by_us ? '?' : (string) $departure->supplier_held_by_us ) ); ?></small></td>
					<td><?php echo esc_html( (string) $departure->seats_reserved ); ?></td>
					<td><?php echo esc_html( Departure::STATUS_SCHEDULED === $departure->status ? __( 'Scheduled', 'tour-booking' ) : __( 'Closed by supplier', 'tour-booking' ) ); ?><br><small><?php echo esc_html( $departure->supplier_synced_at ? sprintf( /* translators: %s: date and time */ __( 'synced %s', 'tour-booking' ), (string) get_date_from_gmt( $departure->supplier_synced_at, 'M j, H:i' ) ) : __( 'not synced yet', 'tour-booking' ) ); ?></small></td>
					<td>&mdash;</td>
				</tr>
					<?php continue; ?>
				<?php endif; ?>
				<tr<?php echo $past ? ' class="wptb-past"' : ''; ?>>
					<td><?php echo esc_html( Format::departure( $departure ) ); ?><?php echo $past ? ' <em>(' . esc_html__( 'past', 'tour-booking' ) . ')</em>' : ''; ?></td>
					<td><input type="number" name="<?php echo esc_attr( $base ); ?>[capacity]" min="<?php echo esc_attr( (string) max( 1, $departure->seats_reserved ) ); ?>" max="<?php echo esc_attr( (string) self::MAX_CAPACITY ); ?>" value="<?php echo esc_attr( (string) $departure->capacity ); ?>" class="small-text"></td>
					<td><?php echo esc_html( (string) $departure->seats_reserved ); ?></td>
					<td>
						<select name="<?php echo esc_attr( $base ); ?>[status]">
							<option value="<?php echo esc_attr( Departure::STATUS_SCHEDULED ); ?>" <?php selected( $departure->status, Departure::STATUS_SCHEDULED ); ?>><?php esc_html_e( 'Scheduled', 'tour-booking' ); ?></option>
							<option value="<?php echo esc_attr( Departure::STATUS_CANCELLED ); ?>" <?php selected( $departure->status, Departure::STATUS_CANCELLED ); ?>><?php esc_html_e( 'Cancelled', 'tour-booking' ); ?></option>
						</select>
					</td>
					<td><input type="checkbox" name="<?php echo esc_attr( $base ); ?>[delete]" value="1" aria-label="<?php esc_attr_e( 'Delete departure', 'tour-booking' ); ?>"></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<h4><?php esc_html_e( 'Add departures', 'tour-booking' ); ?></h4>
		<table class="widefat wptb-new-departures">
			<thead><tr>
				<th><?php esc_html_e( 'Date', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Start time', 'tour-booking' ); ?></th>
				<th><?php esc_html_e( 'Capacity', 'tour-booking' ); ?></th>
			</tr></thead>
			<tbody>
			<?php for ( $i = 0; $i < self::NEW_ROWS; $i++ ) : ?>
				<tr>
					<td><input type="date" name="wptb_new[<?php echo (int) $i; ?>][date]" min="<?php echo esc_attr( $this->rules->today() ); ?>"></td>
					<td><input type="time" name="wptb_new[<?php echo (int) $i; ?>][time]" value="09:00"></td>
					<td><input type="number" name="wptb_new[<?php echo (int) $i; ?>][capacity]" min="1" max="<?php echo esc_attr( (string) self::MAX_CAPACITY ); ?>" class="small-text"></td>
				</tr>
			<?php endfor; ?>
			</tbody>
		</table>
		<p class="description"><?php esc_html_e( 'Rows without a date are ignored. Save the tour to add more rows.', 'tour-booking' ); ?></p>
		<?php
	}

	public function save( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitised in apply().
		$this->apply( $post_id, wp_unslash( $_POST ) );
	}

	/**
	 * Apply submitted values. Public so it can be tested without a request.
	 *
	 * @param array<string,mixed> $input Unslashed POST data.
	 * @return array<int,array{type:string,message:string}> Notices.
	 */
	public function apply( int $tour_id, array $input ): array {
		$notices = array();

		// Registered sanitize callbacks (TourPostType) run inside update_post_meta().
		$meta = array(
			'wptb_price'           => TourPostType::META_PRICE,
			'wptb_duration_days'   => TourPostType::META_DURATION_DAYS,
			'wptb_meeting_point'   => TourPostType::META_MEETING_POINT,
			'wptb_max_per_booking' => TourPostType::META_MAX_PER_BOOKING,
		);
		foreach ( $meta as $field => $key ) {
			if ( isset( $input[ $field ] ) && is_scalar( $input[ $field ] ) && '' !== trim( (string) $input[ $field ] ) ) {
				update_post_meta( $tour_id, $key, (string) $input[ $field ] );
			}
		}

		foreach ( (array) ( $input['wptb_dep'] ?? array() ) as $id => $row ) {
			$notices = array_merge( $notices, $this->apply_existing( $tour_id, absint( $id ), is_array( $row ) ? $row : array() ) );
		}
		foreach ( (array) ( $input['wptb_new'] ?? array() ) as $row ) {
			$notices = array_merge( $notices, $this->apply_new( $tour_id, is_array( $row ) ? $row : array() ) );
		}

		if ( $notices ) {
			set_transient( $this->notice_key( $tour_id ), $notices, 300 );
		}
		return $notices;
	}

	/** @return array<int,array{type:string,message:string}> */
	private function apply_existing( int $tour_id, int $id, array $row ): array {
		$departure = $id ? $this->departures->find( $id ) : null;
		if ( ! $departure || $departure->tour_id !== $tour_id ) {
			return array( $this->notice( 'error', __( 'Ignored a departure that does not belong to this tour.', 'tour-booking' ) ) );
		}
		$label = Format::departure( $departure );

		if ( $departure->is_linked() ) {
			// Task 3: the supplier owns this departure's capacity and status; the next sync would
			// overwrite a local edit anyway, so refuse it rather than pretend it took effect.
			$wanted_status   = isset( $row['status'] ) && is_string( $row['status'] ) && $row['status'] !== $departure->status;
			$wanted_capacity = isset( $row['capacity'] ) && is_scalar( $row['capacity'] ) && '' !== (string) $row['capacity'] && (int) $row['capacity'] !== $departure->capacity;
			if ( ! empty( $row['delete'] ) || $wanted_status || $wanted_capacity ) {
				/* translators: %s: departure date */
				return array( $this->notice( 'warning', sprintf( __( 'Departure %s is managed by the tour operator (supplier): its seats and status are synchronised from the supplier and cannot be changed here.', 'tour-booking' ), $label ) ) );
			}
			return array();
		}

		if ( ! empty( $row['delete'] ) ) {
			if ( $this->departures->delete_if_unbooked( $id ) ) {
				/* translators: %s: departure date */
				return array( $this->notice( 'success', sprintf( __( 'Deleted departure %s.', 'tour-booking' ), $label ) ) );
			}
			/* translators: %s: departure date */
			return array( $this->notice( 'error', sprintf( __( 'Departure %s has bookings and cannot be deleted. Set it to Cancelled instead.', 'tour-booking' ), $label ) ) );
		}

		$notices = array();
		$status  = isset( $row['status'] ) && is_string( $row['status'] ) ? $row['status'] : $departure->status;
		if ( in_array( $status, array( Departure::STATUS_SCHEDULED, Departure::STATUS_CANCELLED ), true ) && $status !== $departure->status ) {
			$this->departures->set_status( $id, $status );
			if ( Departure::STATUS_CANCELLED === $status && $departure->seats_reserved > 0 ) {
				/* translators: 1: departure date, 2: number of reserved seats */
				$notices[] = $this->notice( 'warning', sprintf( __( 'Departure %1$s is cancelled but still has %2$d reserved seat(s). Review its bookings.', 'tour-booking' ), $label, $departure->seats_reserved ) );
			}
		}

		if ( isset( $row['capacity'] ) && is_scalar( $row['capacity'] ) && '' !== (string) $row['capacity'] ) {
			$capacity = (int) $row['capacity'];
			if ( $capacity !== $departure->capacity ) {
				if ( $capacity < 1 || $capacity > self::MAX_CAPACITY ) {
					/* translators: %s: departure date */
					$notices[] = $this->notice( 'error', sprintf( __( 'Invalid capacity for %s.', 'tour-booking' ), $label ) );
				} elseif ( ! $this->departures->update_capacity( $id, $capacity ) ) {
					$fresh     = $this->departures->find( $id );
					$notices[] = $this->notice(
						'error',
						/* translators: 1: departure date, 2: reserved seats */
						sprintf( __( 'Capacity of %1$s cannot be lower than the %2$d seats already reserved.', 'tour-booking' ), $label, $fresh ? $fresh->seats_reserved : $departure->seats_reserved )
					);
				}
			}
		}
		return $notices;
	}

	/** @return array<int,array{type:string,message:string}> */
	private function apply_new( int $tour_id, array $row ): array {
		$date     = isset( $row['date'] ) && is_string( $row['date'] ) ? trim( $row['date'] ) : '';
		$time     = isset( $row['time'] ) && is_string( $row['time'] ) ? trim( $row['time'] ) : '';
		$capacity = isset( $row['capacity'] ) && is_scalar( $row['capacity'] ) ? (int) $row['capacity'] : 0;

		if ( '' === $date ) {
			return array(); // Empty row.
		}
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
		if ( ! $parsed || $parsed->format( 'Y-m-d' ) !== $date || ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $time ) ) {
			return array( $this->notice( 'error', __( 'Skipped a departure with an invalid date or time.', 'tour-booking' ) ) );
		}
		$time = strlen( $time ) === 5 ? $time . ':00' : $time;
		if ( $capacity < 1 || $capacity > self::MAX_CAPACITY ) {
			/* translators: %s: date */
			return array( $this->notice( 'error', sprintf( __( 'Skipped departure %s: capacity must be between 1 and 1000.', 'tour-booking' ), $date ) ) );
		}
		if ( $this->rules->is_in_past( $date, $time ) ) {
			/* translators: %s: date and time */
			return array( $this->notice( 'error', sprintf( __( 'Skipped departure %s: it is in the past (site timezone).', 'tour-booking' ), $date . ' ' . substr( $time, 0, 5 ) ) ) );
		}

		try {
			$this->departures->create( $tour_id, $date, $time, $capacity );
		} catch ( DatabaseException $e ) {
			if ( $e->is_duplicate_key( 'tour_slot' ) ) {
				return array(); // Already exists (e.g. form submitted twice): idempotent.
			}
			error_log( '[tour-booking] departure create failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			return array( $this->notice( 'error', __( 'A departure could not be saved.', 'tour-booking' ) ) );
		}
		return array();
	}

	/** @return array{type:string,message:string} */
	private function notice( string $type, string $message ): array {
		return array(
			'type'    => $type,
			'message' => $message,
		);
	}

	private function notice_key( int $tour_id ): string {
		return 'wptb_mb_' . get_current_user_id() . '_' . $tour_id;
	}
}
