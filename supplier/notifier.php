<?php
/**
 * Background loop of the mock supplier (separate process, so the API never waits on an
 * agency's website):
 *   - expires lapsed holds every second (versions move, so pollers see the seats return);
 *   - sends each agency with pending changes ONE signed, payload-free "something changed"
 *     ping (coalesced; at most one per agency per second). The agency then pulls the
 *     delta feed itself. A lost, duplicated or late ping is harmless by design.
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';

sup_schema();
fwrite( STDERR, "[supplier-notifier] started\n" );

while ( true ) {
	try {
		sup_tx( fn() => sup_expire_lapsed() );

		$agencies = sup_tx(
			function () {
				$db   = sup_db();
				$rows = $db->query( "SELECT id, code, ping_url, ping_secret FROM agencies WHERE ping_dirty = 1 AND ping_url != ''" )->fetchAll();
				if ( $rows ) {
					$db->exec( "UPDATE agencies SET ping_dirty = 0 WHERE ping_dirty = 1 AND ping_url != ''" );
				}
				return $rows;
			}
		);
		if ( $agencies && '1' === sup_meta( 'pings', '1' ) ) {
			foreach ( $agencies as $agency ) {
				$timestamp = (string) time();
				$body      = '';
				$signature = hash_hmac( 'sha256', $timestamp . '.' . $body, (string) $agency['ping_secret'] );
				$context   = stream_context_create(
					array(
						'http' => array(
							'method'        => 'POST',
							'header'        => "Content-Type: application/json\r\nContent-Length: 0\r\nX-Supplier-Signature: t={$timestamp},v1={$signature}\r\n",
							'content'       => $body,
							'timeout'       => 1.5,
							'ignore_errors' => true,
						),
					)
				);
				$ok = @file_get_contents( (string) $agency['ping_url'], false, $context ); // phpcs:ignore
				if ( false === $ok ) {
					fwrite( STDERR, '[supplier-notifier] ping to ' . $agency['code'] . " failed (the agency will catch up by polling)\n" );
				}
			}
		}
	} catch ( Throwable $e ) {
		fwrite( STDERR, '[supplier-notifier] ' . $e->getMessage() . "\n" );
	}
	usleep( 1000000 );
}
