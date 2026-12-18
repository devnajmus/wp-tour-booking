<?php
/**
 * WordPress test-suite configuration (runs inside the `phpunit` container).
 * Uses a SEPARATE database (wordpress_test) and table prefix; the test suite
 * drops and recreates its tables on every run. Local throw-away credentials only.
 */

define( 'ABSPATH', '/var/www/html/' );

define( 'DB_NAME', 'wordpress_test' );
define( 'DB_USER', getenv( 'WORDPRESS_DB_USER' ) ?: 'wordpress' );
define( 'DB_PASSWORD', getenv( 'WORDPRESS_DB_PASSWORD' ) ?: 'wordpress' );
define( 'DB_HOST', 'db' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Tour Booking Tests' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );
define( 'WP_DEBUG', true );

// Unique salts are irrelevant for tests but must be defined.
foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $wptb_salt ) {
	define( $wptb_salt, 'wptb-tests-' . strtolower( $wptb_salt ) );
}
