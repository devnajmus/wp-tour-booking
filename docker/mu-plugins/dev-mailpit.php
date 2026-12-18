<?php
/**
 * Plugin Name: Dev – Route mail to Mailpit
 * Description: Local development only. Sends all wp_mail() through the Mailpit SMTP
 *              container so booking e-mails can be inspected at http://localhost:8025.
 *              Not part of the tour-booking plugin; mounted by docker-compose only.
 */

defined( 'ABSPATH' ) || exit;

$wptb_dev_mail_host = getenv( 'MAILPIT_HOST' );

if ( $wptb_dev_mail_host ) {
	add_action(
		'phpmailer_init',
		static function ( $phpmailer ) use ( $wptb_dev_mail_host ) {
			$phpmailer->isSMTP();
			$phpmailer->Host       = $wptb_dev_mail_host;
			$phpmailer->Port       = (int) ( getenv( 'MAILPIT_PORT' ) ?: 1025 );
			$phpmailer->SMTPAuth   = false;
			$phpmailer->SMTPSecure = '';
			$phpmailer->SMTPAutoTLS = false;
		}
	);

	// Give outgoing mail a sensible local sender instead of wordpress@localhost.
	add_filter( 'wp_mail_from', static fn() => 'bookings@tours.test' );
	add_filter( 'wp_mail_from_name', static fn() => 'Tour Booking (dev)' );
}
