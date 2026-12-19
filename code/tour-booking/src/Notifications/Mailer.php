<?php
/**
 * Booking e-mails (plain text). Hooked to post-commit events only, so a mail failure
 * can never undo or block a committed booking - it is logged instead.
 *
 * @package TourBooking
 */

namespace TourBooking\Notifications;

use TourBooking\Bookings\Booking;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Bookings\CustomerStatus;
use TourBooking\Support\Format;
use TourBooking\Tours\DepartureRepository;

defined( 'ABSPATH' ) || exit;

final class Mailer {

	public function __construct( private DepartureRepository $departures ) {}

	public function register_hooks(): void {
		add_action( 'wptb_booking_created', array( $this, 'on_created' ) );
		add_action( 'wptb_booking_confirmed', array( $this, 'on_confirmed' ) );
		// Task 3: for supplier-linked bookings the same e-mails wait for the supplier's answer.
		add_action( 'wptb_booking_supplier_held', array( $this, 'on_supplier_held' ) );
		add_action( 'wptb_booking_supplier_confirmed', array( $this, 'on_supplier_confirmed' ) );
		add_action( 'wptb_booking_supplier_rejected', array( $this, 'on_supplier_rejected' ), 10, 3 );
		add_action( 'wptb_supplier_alert', array( $this, 'on_supplier_alert' ), 10, 2 );
		add_action( 'wptb_booking_cancelled', array( $this, 'on_cancelled' ) );
		add_action( 'wptb_paid_without_seats', array( $this, 'on_paid_without_seats' ), 10, 3 );
		add_action( 'wptb_duplicate_payment', array( $this, 'on_duplicate_payment' ), 10, 4 );
	}

	/**
	 * The customer paid, but the seats were gone (the hold had expired and the departure
	 * sold out). Sent once per flagged booking set; replaces WooCommerce's order e-mail.
	 *
	 * @param Booking[] $bookings
	 */
	public function on_paid_without_seats( string $order_number, array $bookings, string $account_url = '' ): void {
		$by_email = array();
		foreach ( $bookings as $booking ) {
			if ( $booking instanceof Booking ) {
				$by_email[ strtolower( $booking->customer_email ) ][] = $booking;
			}
		}
		foreach ( $by_email as $group ) {
			$first   = $group[0];
			$refs    = implode( ', ', array_map( static fn( Booking $b ) => $b->booking_ref, $group ) );
			$total   = array_sum( array_map( static fn( Booking $b ) => (float) $b->total, $group ) );
			$details = implode( "\n", array_map( fn( Booking $b ) => $this->summary( $b ), $group ) );
			$this->send(
				$first->customer_email,
				/* translators: %s: booking reference(s) */
				sprintf( __( 'We could not confirm your booking %s: you will get a full refund', 'tour-booking' ), $refs ),
				sprintf(
					/* translators: 1: customer name, 2: order number, 3: amount, 4: booking summaries, 5: account link line */
					__( "Hi %1\$s,\n\nWe received your payment for order #%2\$s, but it arrived after your seat hold had expired, and the departure sold out in the meantime. We are sorry: we could not confirm these seats, so this booking is not going ahead.\n\nYou will get a full refund of %3\$s to your original payment method. You do not need to do anything; our team is handling it and will contact you if we can offer another date.\n\n%4\$s\n%5\$s", 'tour-booking' ),
					$first->customer_name,
					$order_number,
					Format::money( (string) $total, $first->currency ),
					$details,
					'' !== $account_url ? sprintf( /* translators: %s: URL */ __( "Your bookings: %s\n", 'tour-booking' ), $account_url ) : ''
				)
			);
		}
	}

	/** A second payment for bookings already paid under another order: that payment is refunded. */
	public function on_duplicate_payment( string $email, string $name, string $order_number, string $amount ): void {
		$this->send(
			$email,
			/* translators: %s: order number */
			sprintf( __( 'Duplicate payment for order #%s: you will get a full refund', 'tour-booking' ), $order_number ),
			sprintf(
				/* translators: 1: customer name, 2: order number, 3: amount */
				__( "Hi %1\$s,\n\nWe received a payment for order #%2\$s, but its booking had already been paid for in another order. Your booking is unchanged and nothing was booked twice.\n\nYou will get a full refund of %3\$s for order #%2\$s to your original payment method. You do not need to do anything; our team is handling it.\n", 'tour-booking' ),
				'' !== $name ? $name : __( 'there', 'tour-booking' ),
				$order_number,
				$amount
			)
		);
	}

	/**
	 * Whether an e-mail about this booking waits for the supplier (Task 3): "request received"
	 * until the supplier holds the seats, "confirmed" until the supplier confirms them.
	 */
	private function deferred( Booking $booking, string $event ): bool {
		return (bool) apply_filters( 'wptb_defer_booking_email', false, $booking, $event );
	}

	public function on_supplier_held( Booking $booking ): void {
		if ( BookingStatus::Pending === $booking->status ) {
			$this->send_created( $booking );
		}
	}

	public function on_supplier_confirmed( Booking $booking ): void {
		if ( BookingStatus::Confirmed === $booking->status ) {
			$this->send_confirmed( $booking );
		}
	}

	/**
	 * Task 3: the tour operator definitively refused seats we had held or the customer had
	 * paid for. One e-mail to the customer (with the refund, if paid) and one to the admin.
	 */
	public function on_supplier_rejected( Booking $booking, string $refund_state = Booking::REFUND_NONE, string $why = '' ): void {
		$amount = Format::money( $booking->total, $booking->currency );
		$paid   = null !== $booking->paid_at;
		$refund = match ( true ) {
			! $paid                                     => '',
			Booking::REFUND_DONE === $refund_state      => sprintf( /* translators: %s: amount */ __( "A full refund of %s has been issued to your original payment method. Depending on your bank it can take a few days to appear.\n\n", 'tour-booking' ), $amount ),
			default                                     => sprintf( /* translators: %s: amount */ __( "You will get a full refund of %s to your original payment method; our team is handling it.\n\n", 'tour-booking' ), $amount ),
		};
		$this->send(
			$booking->customer_email,
			/* translators: %s: booking reference */
			sprintf( __( 'We could not confirm your booking %s', 'tour-booking' ), $booking->booking_ref ),
			sprintf(
				/* translators: 1: customer name, 2: refund paragraph, 3: booking summary */
				__( "Hi %1\$s,\n\nWe are sorry: the tour operator could not confirm the seats for your booking, so it is not going ahead.\n\n%2\$s%3\$s\nPlease reply to this e-mail if you would like help finding another date.\n", 'tour-booking' ),
				$booking->customer_name,
				$refund,
				$this->summary( $booking )
			)
		);
		$this->send(
			(string) get_option( 'admin_email' ),
			/* translators: %s: booking reference */
			sprintf( __( 'Action needed: supplier refused booking %s', 'tour-booking' ), $booking->booking_ref ),
			sprintf(
				/* translators: 1: booking reference, 2: supplier reason, 3: refund state, 4: summary */
				__( "The supplier definitively refused booking %1\$s (%2\$s). It was cancelled and its seats released.\nRefund: %3\$s\n\n%4\$s", 'tour-booking' ),
				$booking->booking_ref,
				'' !== $why ? $why : 'refused',
				$paid ? $refund_state : 'not paid',
				$this->summary( $booking ) . sprintf( "Customer: %s <%s>\n", $booking->customer_name, $booking->customer_email )
			)
		);
	}

	/** Task 3: a supplier-linked booking needs a person (stuck unconfirmed, hold at its maximum). */
	public function on_supplier_alert( Booking $booking, string $kind ): void {
		$what = 'supplier_stuck' === $kind
			? __( 'is paid but the tour operator has not confirmed it for over two hours (we keep retrying). Check the supplier and contact the customer if needed.', 'tour-booking' )
			: __( 'is pending and its supplier hold reached the maximum hold time. Confirm or cancel it; if the hold lapses its seats are only re-held while available.', 'tour-booking' );
		$this->send(
			(string) get_option( 'admin_email' ),
			/* translators: %s: booking reference */
			sprintf( __( 'Action needed: booking %s at the supplier', 'tour-booking' ), $booking->booking_ref ),
			sprintf( "%s %s\n\n%s%s\n", $booking->booking_ref, $what, $this->summary( $booking ), '' !== $booking->supplier_error ? 'Last supplier error: ' . $booking->supplier_error . "\n" : '' )
		);
	}

	public function on_created( Booking $booking ): void {
		if ( BookingStatus::Held === $booking->status ) {
			// Paid flow: WooCommerce sends the order e-mails; a hold in a cart is not news yet.
			return;
		}
		if ( $this->deferred( $booking, 'created' ) ) {
			return;
		}
		$this->send_created( $booking );
	}

	private function send_created( Booking $booking ): void {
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
		if ( $this->deferred( $booking, 'confirmed' ) ) {
			return;
		}
		$this->send_confirmed( $booking );
	}

	private function send_confirmed( Booking $booking ): void {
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
		if ( 'removed' === $booking->cancel_reason ) {
			return; // The customer took it out of their own cart: nothing to tell them.
		}
		if ( str_starts_with( $booking->cancel_reason, 'supplier_' ) ) {
			// Task 3: refused by the supplier. Sold out / unavailable is shown on screen while
			// booking; a refusal after we held the seats gets its own e-mail (with the refund).
			return;
		}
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
		$meeting   = (string) get_post_meta( $booking->tour_id, \TourBooking\Tours\TourPostType::META_MEETING_POINT, true );
		$summary   = sprintf(
			"Reference: %s\nTour: %s\nDeparture: %s\nSeats: %d\nTotal: %s\nStatus: %s\n",
			$booking->booking_ref,
			wp_specialchars_decode( get_the_title( $booking->tour_id ), ENT_QUOTES ),
			$departure ? Format::departure( $departure ) : '-',
			$booking->seats,
			Format::money( $booking->total, $booking->currency ),
			CustomerStatus::label( $booking )
		);
		if ( '' !== $meeting && BookingStatus::Confirmed === $booking->status ) {
			$summary .= "Meeting point: {$meeting}\n";
		}
		return $summary;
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
