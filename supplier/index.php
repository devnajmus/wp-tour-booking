<?php
/**
 * Mock supplier: HTTP front controller for PHP's built-in server. All logic is in api.php
 * (sup_dispatch), so the plugin's PHPUnit suite can run the very same code in-process.
 * DEVELOPMENT MOCK ONLY.
 */

declare(strict_types=1);

require __DIR__ . '/api.php';

$headers = array();
foreach ( $_SERVER as $name => $value ) {
	if ( str_starts_with( $name, 'HTTP_' ) && is_string( $value ) ) {
		$headers[ strtolower( str_replace( '_', '-', substr( $name, 5 ) ) ) ] = $value;
	}
}
$body = (string) file_get_contents( 'php://input', false, null, 0, 65536 );

[ $status, $payload, $extra ] = sup_dispatch( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ), (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), $headers, $body );

http_response_code( $status );
header( 'Content-Type: application/json' );
header( 'Cache-Control: no-store' );
foreach ( $extra as $name => $value ) {
	header( $name . ': ' . $value );
}
echo json_encode( $payload, JSON_UNESCAPED_SLASHES );
