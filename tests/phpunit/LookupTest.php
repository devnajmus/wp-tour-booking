<?php
/**
 * The search price lookup table stays in step with the tour price (post meta, the
 * source of truth) through every write path, recovers from failed writes, migrates
 * existing data on upgrade, and reports drift.
 *
 * @package TourBooking
 */

namespace TourBooking\Tests;

use TourBooking\Admin\TourDetailsMetaBox;
use TourBooking\Install\Schema;
use TourBooking\Plugin;
use TourBooking\Support\Db;
use TourBooking\Tours\TourLookup;
use TourBooking\Tours\TourPostType;

final class LookupTest extends TestCase {

	private function row( int $tour_id ): ?string {
		$wpdb = Db::wpdb();
		$v    = $wpdb->get_var( $wpdb->prepare( 'SELECT price FROM ' . TourLookup::table() . ' WHERE tour_id = %d', $tour_id ) );
		return null === $v ? null : (string) $v;
	}

	private function lookup(): TourLookup {
		return Plugin::instance()->lookup();
	}

	public function test_every_price_write_path_keeps_the_row_in_step(): void {
		$tour = $this->make_tour( array( 'price' => '50.00' ) );
		$this->assertSame( '50.00', $this->row( $tour ), 'added_post_meta' );

		update_post_meta( $tour, TourPostType::META_PRICE, '75.50' );
		$this->assertSame( '75.50', $this->row( $tour ), 'updated_post_meta' );

		update_post_meta( $tour, TourPostType::META_PRICE, 'not a price' );
		$this->assertSame( TourPostType::price( $tour ), $this->row( $tour ), 'same value the tour page shows (the meta sanitizer stores 0.00)' );

		update_post_meta( $tour, TourPostType::META_PRICE, '80' );
		delete_post_meta( $tour, TourPostType::META_PRICE );
		$this->assertNull( $this->row( $tour ), 'deleted_post_meta' );

		update_post_meta( $tour, TourPostType::META_PRICE, '90' );
		wp_trash_post( $tour );
		$this->assertSame( '90.00', $this->row( $tour ), 'trash keeps the row; searches only list published tours' );
		wp_delete_post( $tour, true );
		$this->assertNull( $this->row( $tour ), 'deleted_post' );
		$this->assertSame( array(), $this->lookup()->drift() );
	}

	public function test_post_api_meta_input_is_synced(): void {
		// The path importers and wp_insert_post()/wp_update_post() callers use.
		$tour = wp_insert_post(
			array(
				'post_type'   => TourPostType::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Imported',
				'meta_input'  => array( TourPostType::META_PRICE => '88' ),
			)
		);
		$this->assertSame( '88.00', $this->row( $tour ) );
		wp_update_post( array( 'ID' => $tour, 'meta_input' => array( TourPostType::META_PRICE => '123.4' ) ) );
		$this->assertSame( '123.40', $this->row( $tour ) );
	}

	public function test_meta_box_save_is_synced(): void {
		$tour = $this->make_tour( array( 'price' => '50.00' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST = array(
			TourDetailsMetaBox::NONCE_FIELD => wp_create_nonce( TourDetailsMetaBox::NONCE_ACTION ),
			'wptb_price'                    => '64.00',
		);
		( new TourDetailsMetaBox( $this->departures, Plugin::instance()->rules() ) )->save( $tour, get_post( $tour ) );
		$_POST = array();
		$this->assertSame( '64.00', $this->row( $tour ) );
	}

	public function test_price_meta_on_other_post_types_is_ignored(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		update_post_meta( $page, TourPostType::META_PRICE, '10' );
		$this->assertNull( $this->row( $page ) );
	}

	public function test_failed_sync_never_breaks_saving_and_heals_on_the_next_request(): void {
		$tour  = $this->make_tour( array( 'price' => '50.00' ) );
		$break = static function ( $sql ) {
			return str_contains( $sql, TourLookup::table() ) && preg_match( '/^\s*INSERT/i', $sql ) ? 'INSERT INTO wptb_table_that_does_not_exist VALUES (1)' : $sql;
		};
		add_filter( 'query', $break );
		update_post_meta( $tour, TourPostType::META_PRICE, '99.00' ); // Must not throw.
		remove_filter( 'query', $break );

		$this->assertSame( '99.00', TourPostType::price( $tour ), 'the price itself was saved' );
		$this->assertSame( '50.00', $this->row( $tour ), 'the derived row is stale...' );
		$this->assertSame( '1', (string) get_option( TourLookup::REBUILD_FLAG ), '...and a rebuild is flagged' );
		$this->assertCount( 1, $this->lookup()->drift(), 'reconcile would report it' );

		$this->lookup()->maybe_self_heal(); // Runs on init of the next request.
		$this->assertSame( '99.00', $this->row( $tour ) );
		$this->assertFalse( get_option( TourLookup::REBUILD_FLAG ) );
	}

	public function test_rebuild_backfills_missing_rows_and_removes_stale_ones(): void {
		$a = $this->make_tour( array( 'price' => '10.00' ) );
		$b = $this->make_tour( array( 'price' => '20.00' ) );
		$c = $this->make_tour( array( 'price' => '30.00' ) );
		$wpdb  = Db::wpdb();
		$table = TourLookup::table();
		// Simulate writes that bypassed WordPress (raw SQL import, restored backup...).
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE tour_id = %d", $a ) ); // phpcs:ignore
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET price = 1 WHERE tour_id = %d", $b ) ); // phpcs:ignore
		$wpdb->query( "INSERT INTO {$table} (tour_id, price) VALUES (987654, 5)" ); // phpcs:ignore

		$drift = $this->lookup()->drift();
		$this->assertEqualsCanonicalizing( array( $a, $b, 987654 ), array_column( $drift, 'tour_id' ) );

		$this->lookup()->rebuild();
		$this->assertSame( array(), $this->lookup()->drift() );
		$this->assertSame( array( '10.00', '20.00', '30.00' ), array( $this->row( $a ), $this->row( $b ), $this->row( $c ) ) );
		$this->assertNull( $this->row( 987654 ) );
		$this->assertSame( 0, $this->lookup()->rebuild(), 'idempotent' );
	}

	public function test_upgrade_from_schema_1_0_0_fills_the_table(): void {
		$tour = $this->make_tour( array( 'price' => '42.00' ) );
		$wpdb = Db::wpdb();
		$wpdb->query( 'DELETE FROM ' . TourLookup::table() ); // phpcs:ignore -- state before 1.1.0: no rows.
		update_option( Schema::OPTION, '1.0.0' );

		Schema::maybe_upgrade();

		$this->assertSame( Schema::VERSION, get_option( Schema::OPTION ) );
		$this->assertSame( '42.00', $this->row( $tour ) );
	}

	public function test_lookup_table_shape(): void {
		$wpdb    = Db::wpdb();
		$table   = TourLookup::table();
		$engine  = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) );
		$indexes = $wpdb->get_col( "SHOW INDEX FROM {$table}", 2 ); // phpcs:ignore
		$this->assertSame( 'InnoDB', $engine );
		$this->assertContains( 'PRIMARY', $indexes );
		$this->assertContains( 'price', $indexes );
	}

	public function test_daily_rebuild_is_scheduled(): void {
		TourLookup::schedule();
		$this->assertNotFalse( wp_next_scheduled( TourLookup::CRON_HOOK ) );
		$this->assertSame( 10, has_action( TourLookup::CRON_HOOK, array( $this->lookup(), 'rebuild' ) ) );
	}
}
