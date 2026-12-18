<?php
/**
 * Editor script dependencies (hand-written: the block scripts use the wp.* globals
 * directly and have no build step).
 *
 * @package TourBooking
 */

defined( 'ABSPATH' ) || exit;

return array(
	'dependencies' => array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-data', 'wp-core-data', 'wp-i18n', 'wp-server-side-render', 'wp-date' ),
	'version'      => (string) filemtime( __DIR__ . '/index.js' ),
);
