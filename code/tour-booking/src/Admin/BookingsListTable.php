<?php
/**
 * Bookings list table. Rendered inside a POST form: row and bulk actions submit
 * buttons (never GET links), so state changes always carry a nonce and a method check.
 *
 * @package TourBooking
 */

namespace TourBooking\Admin;

use TourBooking\Bookings\BookingRepository;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Support\Format;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

final class BookingsListTable extends \WP_List_Table {

	public function __construct( private BookingRepository $repository ) {
		parent::__construct(
			array(
				'singular' => 'booking',
				'plural'   => 'bookings',
				'ajax'     => false,
			)
		);
	}

	public function get_columns(): array {
		return array(
			'cb'       => '<input type="checkbox" />',
			'booking'  => __( 'Booking', 'tour-booking' ),
			'customer' => __( 'Customer', 'tour-booking' ),
			'tour'     => __( 'Tour / departure', 'tour-booking' ),
			'seats'    => __( 'Seats', 'tour-booking' ),
			'total'    => __( 'Total', 'tour-booking' ),
			'status'   => __( 'Status', 'tour-booking' ),
			'actions'  => __( 'Actions', 'tour-booking' ),
		);
	}

	protected function get_sortable_columns(): array {
		return array(
			'booking' => array( 'created', true ),
			'tour'    => array( 'departure', false ),
			'status'  => array( 'status', false ),
		);
	}

	protected function get_bulk_actions(): array {
		return array(
			'confirm' => __( 'Confirm', 'tour-booking' ),
			'cancel'  => __( 'Cancel', 'tour-booking' ),
		);
	}

	protected function get_views(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- view filter only.
		$current = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$counts  = $this->repository->count_by_status();
		$base    = BookingsPage::url();
		$views   = array(
			'all' => sprintf( '<a href="%s"%s>%s <span class="count">(%d)</span></a>', esc_url( $base ), '' === $current ? ' class="current"' : '', esc_html__( 'All', 'tour-booking' ), array_sum( $counts ) ),
		);
		foreach ( BookingStatus::cases() as $status ) {
			$views[ $status->value ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( add_query_arg( 'status', $status->value, $base ) ),
				$current === $status->value ? ' class="current"' : '',
				esc_html( $status->label() ),
				$counts[ $status->value ] ?? 0
			);
		}
		return $views;
	}

	public function prepare_items(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list parameters.
		$per_page = 20;
		$result   = $this->repository->search(
			array(
				'status'   => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '',
				'search'   => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
				'orderby'  => isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created',
				'order'    => isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc',
				'per_page' => $per_page,
				'page'     => $this->get_pagenum(),
			)
		);
		// phpcs:enable
		$this->items           = $result['items'];
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'booking' );
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
			)
		);
	}

	public function no_items(): void {
		esc_html_e( 'No bookings found.', 'tour-booking' );
	}

	protected function column_cb( $item ): string {
		return sprintf( '<input type="checkbox" name="booking[]" value="%d" />', (int) $item->id );
	}

	protected function column_booking( $item ): string {
		return sprintf(
			'<strong><code>%s</code></strong><br><span class="description">%s</span>',
			esc_html( $item->booking_ref ),
			esc_html( (string) get_date_from_gmt( $item->created_at, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) )
		);
	}

	protected function column_customer( $item ): string {
		$html = sprintf( '%s<br><a href="mailto:%s">%s</a>', esc_html( $item->customer_name ), esc_attr( $item->customer_email ), esc_html( $item->customer_email ) );
		if ( '' !== $item->customer_phone ) {
			$html .= '<br>' . esc_html( $item->customer_phone );
		}
		if ( ! empty( $item->notes ) ) {
			$html .= '<br><em>' . esc_html( wp_trim_words( $item->notes, 20 ) ) . '</em>';
		}
		return $html;
	}

	protected function column_tour( $item ): string {
		$title = $item->tour_title ? $item->tour_title : __( '(deleted tour)', 'tour-booking' );
		$link  = get_edit_post_link( (int) $item->tour_id );
		$html  = $link ? sprintf( '<a href="%s">%s</a>', esc_url( $link ), esc_html( $title ) ) : esc_html( $title );
		if ( $item->start_date ) {
			$start = new \DateTimeImmutable( $item->start_date . ' ' . $item->start_time, wp_timezone() );
			$html .= '<br>' . esc_html( (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $start->getTimestamp() ) );
		}
		return $html;
	}

	protected function column_seats( $item ): string {
		return (string) (int) $item->seats;
	}

	protected function column_total( $item ): string {
		return esc_html( Format::money( $item->total, $item->currency ) );
	}

	protected function column_status( $item ): string {
		$status = BookingStatus::tryFrom( $item->status );
		$html   = sprintf( '<span class="wptb-status wptb-status--%s">%s</span>', esc_attr( $item->status ), esc_html( $status ? $status->label() : $item->status ) );

		if ( BookingStatus::Held === $status && ! empty( $item->expires_at ) ) {
			/* translators: %s: time the seat hold expires */
			$html .= '<br><span class="description">' . esc_html( sprintf( __( 'Hold until %s', 'tour-booking' ), (string) get_date_from_gmt( $item->expires_at, get_option( 'time_format' ) ) ) ) . '</span>';
		}
		if ( ! empty( $item->cancel_reason ) && in_array( $status, array( BookingStatus::Cancelled, BookingStatus::Expired ), true ) ) {
			$html .= '<br><span class="description">' . esc_html( str_replace( '_', ' ', (string) $item->cancel_reason ) ) . '</span>';
		}
		if ( ! empty( $item->order_id ) ) {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $item->order_id ) : null;
			/* translators: %d: WooCommerce order number */
			$label = sprintf( __( 'Order #%s', 'tour-booking' ), $order ? $order->get_order_number() : (int) $item->order_id );
			$html .= '<br>' . ( $order ? sprintf( '<a href="%s">%s</a>', esc_url( $order->get_edit_order_url() ), esc_html( $label ) ) : esc_html( $label ) );
		}
		if ( ! empty( $item->refund_state ) && in_array( $item->refund_state, array( 'failed', 'due' ), true ) ) {
			$html .='<br><strong class="wptb-refund-failed">' . esc_html( 'due' === $item->refund_state ? __( 'Paid without seats: refund or rebook', 'tour-booking' ) : __( 'Refund failed: refund manually', 'tour-booking' ) ) . '</strong>';
		}
		return $html;
	}

	protected function column_actions( $item ): string {
		$status = BookingStatus::tryFrom( $item->status );
		if ( ! $status ) {
			return '';
		}
		$buttons = '';
		if ( BookingStatus::Pending === $status ) { // Held bookings are confirmed by their payment, never by hand.
			$buttons .= sprintf( '<button type="submit" class="button button-small button-primary" name="wptb_row_action" value="confirm:%d">%s</button> ', (int) $item->id, esc_html__( 'Confirm', 'tour-booking' ) );
		}
		if ( $status->can_transition_to( BookingStatus::Cancelled ) ) {
			$buttons .= sprintf( '<button type="submit" class="button button-small button-link-delete" name="wptb_row_action" value="cancel:%d">%s</button>', (int) $item->id, esc_html__( 'Cancel', 'tour-booking' ) );
		}
		return $buttons;
	}
}
