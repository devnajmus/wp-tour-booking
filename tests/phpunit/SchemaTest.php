<?php

namespace TourBooking\Tests;

use TourBooking\Install\Schema;
use TourBooking\Support\DatabaseException;
use TourBooking\Support\Db;

final class SchemaTest extends TestCase {

	public function test_tables_use_innodb(): void {
		$wpdb = Db::wpdb();
		foreach ( array( 'departures', 'bookings' ) as $table ) {
			$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', Db::table( $table ) ) );
			$this->assertSame( 'InnoDB', $engine, "{$table} must be InnoDB for transactions" );
		}
	}

	public function test_install_is_idempotent(): void {
		$wpdb    = Db::wpdb();
		$columns = $wpdb->get_col( 'SHOW COLUMNS FROM ' . Db::table( 'bookings' ) );
		Schema::install();
		Schema::install();
		$this->assertSame( $columns, $wpdb->get_col( 'SHOW COLUMNS FROM ' . Db::table( 'bookings' ) ) );
		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION ) );
	}

	public function test_unique_keys_exist(): void {
		$wpdb    = Db::wpdb();
		$indexes = $wpdb->get_results( 'SHOW INDEX FROM ' . Db::table( 'bookings' ) . ' WHERE Non_unique = 0' );
		$names   = array_unique( wp_list_pluck( $indexes, 'Key_name' ) );
		$this->assertContains( 'idempotency_key', $names );
		$this->assertContains( 'booking_ref', $names );

		$indexes = $wpdb->get_results( 'SHOW INDEX FROM ' . Db::table( 'departures' ) . ' WHERE Non_unique = 0' );
		$this->assertContains( 'tour_slot', array_unique( wp_list_pluck( $indexes, 'Key_name' ) ) );
	}

	public function test_check_constraint_blocks_overbooking_at_database_level(): void {
		$departure = $this->make_departure( $this->make_tour(), 5 );
		$this->expectException( DatabaseException::class );
		Db::execute( Db::wpdb()->prepare( 'UPDATE ' . Db::table( 'departures' ) . ' SET seats_reserved = 6 WHERE id = %d', $departure->id ) );
	}

	public function test_no_sql_clock_functions_in_plugin_source(): void {
		// Timezone rule: "now" must come from the Clock (site timezone), never from the DB (UTC).
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( WPTB_DIR . 'src' ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			// SQL only lives in string literals: scan those tokens, not comments or PHP calls like $clock->now().
			foreach ( token_get_all( (string) file_get_contents( $file->getPathname() ) ) as $token ) {
				if ( is_array( $token ) && in_array( $token[0], array( T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ), true ) ) {
					$found = preg_match( '/\b(NOW|CURDATE|CURTIME|UTC_TIMESTAMP|CURRENT_TIMESTAMP|SYSDATE)\s*\(/i', $token[1], $m );
					$this->assertSame( 0, $found, $file->getFilename() . " line {$token[2]} uses SQL clock function: " . ( $m[0] ?? '' ) );
				}
			}
		}
	}
}
