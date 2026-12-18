<?php
/**
 * Price lookup table (wp_wptb_tour_lookup): one row per tour that has a valid price,
 * with an index on price - the same pattern as WooCommerce's wc_product_meta_lookup.
 *
 * Why: post meta values are LONGTEXT, so a price filter/sort through meta_query is a
 * CAST() on every price row and cannot use an index. tests/perf/RESULTS.md has the
 * measurements (≈15-30× faster combined searches from 10,000 tours up).
 *
 * The post meta `_wptb_price` stays the source of truth (editor, REST, meta box all
 * write it). This table is a derived copy, kept in step by:
 *  1. hooks on every meta write of `_wptb_price` and on post deletion (sync()/remove());
 *  2. a full rebuild on schema install/upgrade (backfill());
 *  3. self-healing: if a sync write fails, a flag triggers a rebuild on the next
 *     request; a daily cron event rebuilds as well (catches raw-SQL imports);
 *  4. `wp tour-booking reconcile [--fix]` reports and repairs drift.
 * Only stable data lives here; seat counts stay in the departures table.
 *
 * @package TourBooking
 */

namespace TourBooking\Tours;

use TourBooking\Support\Db;
use TourBooking\Support\DatabaseException;

defined( 'ABSPATH' ) || exit;

final class TourLookup {

	public const REBUILD_FLAG = 'wptb_lookup_needs_rebuild';
	public const CRON_HOOK    = 'wptb_lookup_rebuild';
	public const ALIAS        = 'wptb_l';

	public static function table(): string {
		return Db::table( 'tour_lookup' );
	}

	public function register_hooks(): void {
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'on_meta_change' ), 10, 3 );
		}
		add_action( 'deleted_post', array( $this, 'on_post_deleted' ), 10, 2 );
		add_action( self::CRON_HOOK, array( $this, 'rebuild' ) );
		add_action( 'init', array( $this, 'maybe_self_heal' ), 99 );
	}

	/** @param int|int[] $meta_ids */
	public function on_meta_change( $meta_ids, $object_id, $meta_key ): void {
		if ( TourPostType::META_PRICE !== $meta_key || TourPostType::POST_TYPE !== get_post_type( (int) $object_id ) ) {
			return;
		}
		$this->guarded( fn() => $this->sync( (int) $object_id ) );
	}

	public function on_post_deleted( $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && TourPostType::POST_TYPE !== $post->post_type ) {
			return;
		}
		$this->guarded( fn() => $this->remove( (int) $post_id ) );
	}

	/**
	 * A failed derived-data write must not break saving a tour: log it, flag a rebuild
	 * (done on the next request), and carry on. Searches stay correct for every other
	 * tour; this one is repaired within a request.
	 */
	private function guarded( callable $write ): void {
		try {
			$write();
		} catch ( DatabaseException $e ) {
			error_log( '[tour-booking] price lookup sync failed, rebuild scheduled: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			update_option( self::REBUILD_FLAG, 1, false );
		}
	}

	public function maybe_self_heal(): void {
		if ( get_option( self::REBUILD_FLAG ) ) {
			try {
				$this->rebuild();
				delete_option( self::REBUILD_FLAG );
			} catch ( DatabaseException $e ) {
				error_log( '[tour-booking] price lookup rebuild failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			}
		}
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Copy one tour's price from post meta (the source of truth) into the table, using
	 * the same SQL rule as rebuild() and drift(), so the three can never disagree.
	 */
	public function sync( int $tour_id ): void {
		$wpdb     = Db::wpdb();
		$table    = self::table();
		$expected = $this->expected_sql() . $wpdb->prepare( ' AND p.ID = %d', $tour_id );
		$upserted = Db::execute( "INSERT INTO {$table} (tour_id, price) SELECT e.tour_id, e.price FROM ({$expected}) e ON DUPLICATE KEY UPDATE price = VALUES(price)" );
		if ( 0 === $upserted && null === $wpdb->get_var( "SELECT tour_id FROM ({$expected}) e" ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$this->remove( $tour_id ); // No valid price (deleted, emptied or not a tour).
		}
	}

	public function remove( int $tour_id ): void {
		$wpdb = Db::wpdb();
		Db::execute( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE tour_id = %d', $tour_id ) );
	}

	/**
	 * Price of every tour as the table should hold it, derived in SQL with the same
	 * rule as TourPostType::price(): the first `_wptb_price` row, numeric and >= 0.
	 */
	private function expected_sql(): string {
		$wpdb = Db::wpdb();
		return $wpdb->prepare(
			"SELECT p.ID AS tour_id, CAST(pm.meta_value AS DECIMAL(10,2)) AS price
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
			 WHERE p.post_type = %s
			   AND pm.meta_id = (SELECT MIN(m2.meta_id) FROM {$wpdb->postmeta} m2 WHERE m2.post_id = p.ID AND m2.meta_key = %s)
			   AND pm.meta_value REGEXP %s",
			TourPostType::META_PRICE,
			TourPostType::POST_TYPE,
			TourPostType::META_PRICE,
			'^[0-9]{1,8}(\\.[0-9]+)?$'
		);
	}

	/**
	 * Rebuild from post meta: upsert every priced tour, delete rows that should not be
	 * there. Idempotent; used by install/upgrade, self-healing, cron and reconcile --fix.
	 *
	 * @return int Rows inserted, changed or deleted.
	 */
	public function rebuild(): int {
		$table   = self::table();
		$changed = Db::execute( "INSERT INTO {$table} (tour_id, price) SELECT e.tour_id, e.price FROM (" . $this->expected_sql() . ') e ON DUPLICATE KEY UPDATE price = VALUES(price)' );
		$changed += Db::execute( "DELETE l FROM {$table} l LEFT JOIN (" . $this->expected_sql() . ') e ON e.tour_id = l.tour_id WHERE e.tour_id IS NULL' );
		return $changed;
	}

	/**
	 * Rows that differ from post meta: missing, stale or orphaned.
	 *
	 * @return array<int,array{tour_id:int,recorded:?string,actual:?string}>
	 */
	public function drift(): array {
		$wpdb     = Db::wpdb();
		$table    = self::table();
		$expected = $this->expected_sql();
		$rows     = $wpdb->get_results(
			"SELECT e.tour_id, l.price AS recorded, e.price AS actual
			 FROM ({$expected}) e LEFT JOIN {$table} l ON l.tour_id = e.tour_id
			 WHERE l.tour_id IS NULL OR l.price <> e.price
			 UNION ALL
			 SELECT l.tour_id, l.price AS recorded, NULL AS actual
			 FROM {$table} l LEFT JOIN ({$expected}) e ON e.tour_id = l.tour_id
			 WHERE e.tour_id IS NULL" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		return array_map(
			static fn( $r ) => array(
				'tour_id'  => (int) $r->tour_id,
				'recorded' => null === $r->recorded ? null : (string) $r->recorded,
				'actual'   => null === $r->actual ? null : (string) $r->actual,
			),
			$rows ?: array()
		);
	}

	// ---- SQL fragments for TourSearch (all SQL for this table lives here) ----------

	/**
	 * JOIN clause, used for price filters and price sorting alike. INNER on purpose: a tour
	 * with no price at all (only possible through code; the editor requires one) has no row
	 * and is not listed by a price search. A LEFT JOIN with "unpriced last" was measured
	 * and rejected: it forces a filesort of every tour (see tests/perf/RESULTS.md).
	 */
	public function join_sql( string $posts_table ): string {
		return sprintf( ' INNER JOIN %s %s ON %s.tour_id = %s.ID', self::table(), self::ALIAS, self::ALIAS, $posts_table );
	}

	public function where_sql( ?string $min, ?string $max ): string {
		$wpdb = Db::wpdb();
		$sql  = '';
		if ( null !== $min ) {
			$sql .= $wpdb->prepare( ' AND ' . self::ALIAS . '.price >= %s', $min );
		}
		if ( null !== $max ) {
			$sql .= $wpdb->prepare( ' AND ' . self::ALIAS . '.price <= %s', $max );
		}
		return $sql;
	}

	/**
	 * Price order with the tour ID as a stable tie-breaker, both in one direction: that is
	 * exactly the order of the `price` index (InnoDB appends the primary key), so the
	 * database reads the index in order and stops at the page size instead of sorting.
	 */
	public function orderby_sql( bool $desc ): string {
		$dir = $desc ? 'DESC' : 'ASC';
		return self::ALIAS . ".price {$dir}, " . self::ALIAS . ".tour_id {$dir}";
	}
}
