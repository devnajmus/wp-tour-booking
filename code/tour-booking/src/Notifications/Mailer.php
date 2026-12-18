<?php
/**
 * Booking e-mails (plain text). Hooked to post-commit events only, so a mail failure
 * can never undo or block a committed booking - it is logged instead.
 *
 * @package TourBooking
 */

namespace TourBooking\Notifications;

use TourBooking\Bookings\Booking;
use TourBooking\Support\Format;
use TourBooking\Tours\DepartureRepository;

defined( 'ABSPATH' ) || exit;

final class Mailer {

	public function __construct( private DepartureRepository $departures ) {}

	public function register_hooks(): void {
		add_action( 'wptb_booking_created', array( $this, 'on_created' ) );
		add_action( 'wptb_booking_confirmed', array( $this, 'on_confirmed' ) );
		add_action( 'wptb_booking_cancelled', array( $this, 'on_cancelled' ) );
	}

	public function on_created( Booking $booking ): void {
		$summary = $this->summary( $booking );

		$this->send(
			$booking->customer_email,
			/* translators: %s: booking reference */
			sprintf( __( 'Booking request received: %s', 'tour-booking' ), $booking->booking_ref ),
			sprintf(
				/* translators: 1: customer name, 2: booking summary */
				__( "Hi %1\$s,\n\nThank you! We have received your booking request. It is pending until we confirm it.\n\n%2\$s\n", 'tour-booking' ),
				$booking->customer_name,
				$summary
			)
		);

		$this->send(
			(string) get_option( 'admin_email' ),
			/* translators: %s: booking reference */
			sprintf( __( 'New booking: %s', 'tour-booking' ), $booking->booking_ref ),
			sprintf(
				/* translators: 1: booking summary, 2: admin URL */
				__( "A new booking needs your review.\n\n%1\$s\nManage bookings: %2\$s\n", 'tour-booking' ),
				$summary . sprintf( "Customer: %s <%s> %s\n", $booking->customer_name, $booking->customer_email, $booking->customer_phone ),
				admin_url( 'edit.php?post_type=wptb_tour&page=wptb-bookings' )
			)
		);
	}

	public function on_confirmed( Booking $booking ): void {
		$this->send(
			$booking->customer_email,
			/* translators: %s: booking reference */
			sprintf( __( 'Booking confirmed: %s', 'tour-booking' ), $booking->booking_ref ),
			sprintf(
				/* translators: 1: customer name, 2: booking summary */
				__( "Hi %1\$s,\n\nGood news - your booking is confirmed.\n\n%2\$s\n", 'tour-booking' ),
				$booking->customer_name,
				$this->summary( $booking )
			)
		);
	}

	public function on_cancelled( Booking $booking ): void {
		$this->send(
			$booking->customer_email,
			/* translators: %s: booking reference */
			sprintf( __( 'Booking cancelled: %s', 'tour-booking' ), $booking->booking_ref ),
			sprintf(
				/* translators: 1: customer name, 2: booking summary */
				__( "Hi %1\$s,\n\nYour booking has been cancelled.\n\n%2\$s\n", 'tour-booking' ),
				$booking->customer_name,
				$this->summary( $booking )
			)
		);
	}

	private function summary( Booking $booking ): string {
		$departure = $this->departures->find( $booking->departure_id );
		return sprintf(
			"Reference: %s\nTour: %s\nDeparture: %s\nSeats: %d\nTotal: %s\nStatus: %s\n",
			$booking->booking_ref,
			wp_specialchars_decode( get_the_title( $booking->tour_id ), ENT_QUOTES ),
			$departure ? Format::departure( $departure ) : '-',
			$booking->seats,
			Format::money( $booking->total, $booking->currency ),
			$booking->status->label()
		);
	}

	private function send( string $to, string $subject, string $body ): void {
		/** Allows suppressing e-mails, e.g. while seeding demo data. */
		if ( ! apply_filters( 'wptb_send_emails', true ) || ! is_email( $to ) ) {
			return;
		}
		if ( ! wp_mail( $to, $subject, $body ) ) {
			error_log( '[tour-booking] e-mail could not be sent: ' . $subject ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			do_action( 'wptb_mail_failed', $to, $subject );
		}
	}
}
