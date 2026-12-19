<?php
/**
 * One-time (idempotent) initialisation: schema, epoch, agency credentials, seed data.
 * Run by entrypoint.sh before the server starts. Prints no credentials.
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';

$data = sup_data_dir();
if ( ! is_dir( $data ) ) {
	mkdir( $data, 0750, true );
}
$result = sup_init( sup_env( 'SUPPLIER_FIXTURE', '/fixtures/tours.json' ) );
fwrite( STDOUT, '[supplier] ready (epoch ' . sup_meta( 'epoch' ) . '): ' . $result . "\n" );
