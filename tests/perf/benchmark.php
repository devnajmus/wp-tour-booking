<?php
/**
 * Search query benchmark: price filtering through post meta (WordPress meta_query)
 * versus an indexed price lookup table, plus EXPLAIN of the shipped search query.
 *
 *   ./bin/benchmark.sh                          sizes 1000,10000,50000
 *   ./bin/benchmark.sh --sizes=1000 --runs=9    quicker
 *
 * Safety: data is generated in the SEPARATE `wordpress_test` database under the
 * `wpbench_` table prefix. The dev site's tables are never written to; WordPress is
 * only loaded to BUILD the SQL (WP_Query is short-circuited before it executes), and
 * the generated SQL is then pointed at the wpbench_ tables.
 *
 * Writes a Markdown report to tests/perf/RESULTS.md (or --out=<path>).
 */

// ---- bootstrap WordPress (CLI) only to build queries ---------------------------
$_SERVER['HTTP_HOST']   = getenv( 'WPTB_HTTP_HOST' ) ?: 'localhost:8080';
$_SERVER['REQUEST_URI'] = '/';
define( 'WP_USE_THEMES', false );
require '/var/www/html/wp-load.php';

use TourBooking\Plugin;
use TourBooking\Tours\SearchCriteria;
use TourBooking\Tours\TourPostType;
use TourBooking\Tours\TourSearch;

const BENCH_DB     = 'wordpress_test';
const BENCH_PREFIX = 'wpbench_';

$opts  = getopt( '', array( 'sizes::', 'runs::', 'out::', 'keep' ) );
$sizes = array_map( 'intval', explode( ',', (string) ( $opts['sizes'] ?? '1000,10000,50000' ) ) );
$runs  = max( 3, (int) ( $opts['runs'] ?? 15 ) );
$out   = (string) ( $opts['out'] ?? dirname( __DIR__, 2 ) . '/tests/perf/RESULTS.md' );

global $wpdb;
if ( BENCH_DB === DB_NAME ) {
	fwrite( STDERR, "Refusing to run: the benchmark database must differ from the site database.\n" );
	exit( 1 );
}
$bench = new mysqli( DB_HOST, DB_USER, DB_PASSWORD, BENCH_DB );
if ( $bench->connect_errno || BENCH_DB !== $bench->query( 'SELECT DATABASE()' )->fetch_row()[0] ) {
	fwrite( STDERR, "Cannot connect to the benchmark database.\n" );
	exit( 1 );
}
$bench->set_charset( 'utf8mb4' );

/** Tables used by the search queries, as named on the site => bench name. */
$tables = array();
foreach ( array( 'posts', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'wptb_departures', 'wptb_tour_lookup' ) as $t ) {
	$tables[ $wpdb->prefix . $t ] = BENCH_PREFIX . $t;
}

function q( mysqli $db, string $sql ) {
	$result = $db->query( $sql );
	if ( false === $result ) {
		throw new RuntimeException( $db->error . "\n" . $sql );
	}
	return $result;
}

/** Point a site query at the bench tables (exact table names only). */
function to_bench( string $sql ): string {
	global $tables;
	$names = implode( '|', array_map( 'preg_quote', array_keys( $tables ) ) );
	return preg_replace_callback( '/\b(' . $names . ')\b/', static fn( $m ) => $tables[ $m[1] ], $sql );
}

// ---- data generation ----------------------------------------------------------

function create_tables( mysqli $db ): void {
	global $wpdb, $tables;
	foreach ( $tables as $site => $bench ) {
		q( $db, "DROP TABLE IF EXISTS `{$bench}`" );
		if ( str_ends_with( $site, 'wptb_tour_lookup' ) ) {
			// Candidate lookup table: one row per tour, price indexed.
			q( $db, "CREATE TABLE `{$bench}` (tour_id bigint(20) unsigned NOT NULL, price decimal(10,2) DEFAULT NULL, PRIMARY KEY (tour_id), KEY price (price)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci" );
			continue;
		}
		$create = $wpdb->get_row( "SHOW CREATE TABLE `{$site}`", ARRAY_N )[1]; // phpcs:ignore
		$create = preg_replace( '/^CREATE TABLE `[^`]+`/', "CREATE TABLE `{$bench}`", $create );
		$create = preg_replace( '/ AUTO_INCREMENT=\d+/', '', $create );
		q( $db, $create );
	}
}

/**
 * N tours (5% drafts) + 3N other posts; ~7 meta rows per tour plus attachment meta;
 * each tour in one city (30% also tagged with its country); 12 departures per tour
 * spread over a year (≈10% sold out, ≈3% cancelled). Deterministic (CRC32 based).
 */
function generate( mysqli $db, int $n, array $city_parent, string $today ): void {
	$p     = BENCH_PREFIX;
	$now   = gmdate( 'Y-m-d H:i:s' );
	$total = 4 * $n;
	$cities = array_keys( $city_parent );
	$nc     = count( $cities );
	$city_case    = 'CASE seq % ' . $nc;
	$country_case = 'CASE seq % ' . $nc;
	foreach ( $cities as $i => $tt ) {
		$city_case    .= " WHEN {$i} THEN {$tt}";
		$country_case .= " WHEN {$i} THEN " . (int) $city_parent[ $tt ];
	}
	$city_case    .= ' END';
	$country_case .= ' END';

	q( $db, "INSERT INTO {$p}posts (ID, post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_name, to_ping, pinged, post_modified, post_modified_gmt, post_content_filtered, post_parent, guid, menu_order, post_type)
		SELECT seq, 1, '{$now}', '{$now}', REPEAT('Lorem ipsum dolor sit amet. ', 12), CONCAT('Tour ', seq), 'Short excerpt',
		       IF(seq <= {$n}, IF(seq % 20 = 0, 'draft', 'publish'), IF(seq % 3 = 0, 'inherit', 'publish')),
		       'closed', 'closed', CONCAT('item-', seq), '', '', '{$now}', '{$now}', '', 0, '', IF(seq <= {$n}, seq % 7, 0),
		       IF(seq <= {$n}, 'wptb_tour', ELT(1 + seq % 3, 'attachment', 'post', 'page'))
		FROM seq_1_to_{$total}" );

	$meta = array(
		'_wptb_price'           => "CAST(20 + (CRC32(CONCAT('price', seq)) % 198000) / 100 AS DECIMAL(10,2))",
		'_wptb_duration_days'   => '1 + seq % 5',
		'_wptb_meeting_point'   => "'Main square, by the fountain'",
		'_wptb_max_per_booking' => '4 + seq % 7',
		'_thumbnail_id'         => "{$n} + seq",
		'_edit_last'            => "'1'",
		'_edit_lock'            => "'1700000000:1'",
	);
	foreach ( $meta as $key => $value ) {
		q( $db, "INSERT INTO {$p}postmeta (post_id, meta_key, meta_value) SELECT seq, '{$key}', {$value} FROM seq_1_to_{$n}" );
	}
	// Attachment and other noise meta, as on a real site.
	q( $db, "INSERT INTO {$p}postmeta (post_id, meta_key, meta_value) SELECT seq, '_wp_attached_file', CONCAT('2026/12/photo-', seq, '.jpg') FROM seq_1_to_{$total} WHERE seq > {$n}" );
	q( $db, "INSERT INTO {$p}postmeta (post_id, meta_key, meta_value) SELECT seq, '_wp_attachment_metadata', REPEAT('a:5:{s:5:\"width\";i:1600;}', 20) FROM seq_1_to_{$total} WHERE seq > {$n}" );

	q( $db, "INSERT INTO {$p}term_relationships (object_id, term_taxonomy_id, term_order) SELECT seq, {$city_case}, 0 FROM seq_1_to_{$n}" );
	q( $db, "INSERT INTO {$p}term_relationships (object_id, term_taxonomy_id, term_order) SELECT seq, {$country_case}, 0 FROM seq_1_to_{$n} WHERE seq % 10 < 3" );

	// 12 departures per tour: one in each 30-day block of the coming year.
	q( $db, "INSERT INTO {$p}wptb_departures (tour_id, start_date, start_time, capacity, seats_reserved, status, created_at, updated_at)
		SELECT t.seq,
		       DATE_ADD('{$today}', INTERVAL (k.seq - 1) * 30 + CRC32(CONCAT(t.seq, '-', k.seq)) % 30 DAY),
		       '09:00:00',
		       4 + CRC32(CONCAT('cap', t.seq, k.seq)) % 17 AS cap,
		       0, IF(CRC32(CONCAT('st', t.seq, k.seq)) % 100 < 3, 'cancelled', 'scheduled'), '{$now}', '{$now}'
		FROM seq_1_to_{$n} t CROSS JOIN seq_1_to_12 k" );
	// ≈10% sold out, the rest partly booked.
	q( $db, "UPDATE {$p}wptb_departures SET seats_reserved = IF(CRC32(CONCAT('so', id)) % 100 < 10, capacity, CRC32(CONCAT('sr', id)) % capacity)" );

	q( $db, "INSERT INTO {$p}wptb_tour_lookup (tour_id, price) SELECT post_id, CAST(meta_value AS DECIMAL(10,2)) FROM {$p}postmeta WHERE meta_key = '_wptb_price'" );

	foreach ( array( 'posts', 'postmeta', 'term_relationships', 'wptb_departures', 'wptb_tour_lookup' ) as $t ) {
		q( $db, "ANALYZE TABLE {$p}{$t}" )->free();
	}
}

// ---- query building (WordPress builds the SQL, nothing is executed on the site) -----

/** Capture the SQL a WP_Query would run, without running it. */
function capture_sql( array $args ): string {
	$sql  = '';
	$stop = static function ( $posts, $query ) use ( &$sql ) {
		$sql = $query->request;
		return array();
	};
	add_filter( 'posts_pre_query', $stop, PHP_INT_MAX, 2 );
	new WP_Query( $args );
	remove_filter( 'posts_pre_query', $stop, PHP_INT_MAX );
	return $sql;
}

/**
 * The two candidate implementations of the price filter/sort, on top of the same
 * destination + departure-availability search (the shipped TourSearch, price excluded).
 *
 * @param array{dest?:string,from?:string,to?:string,min?:string,max?:string,sort?:string} $c
 */
function build( string $variant, array $c, bool $found_rows ): string {
	global $wpdb;
	$criteria_no_price = SearchCriteria::from_array(
		array(
			'destination' => $c['dest'] ?? '',
			'from'        => $c['from'] ?? '',
			'to'          => $c['to'] ?? '',
			'sort'        => 'price_asc' === ( $c['sort'] ?? '' ) ? '' : ( $c['sort'] ?? '' ),
		),
		Plugin::instance()->rules()
	);
	$search = Plugin::instance()->search();
	$args   = $search->query_args( $criteria_no_price, 12, 1, ! $found_rows );

	$min = $c['min'] ?? null;
	$max = $c['max'] ?? null;
	$by_price = 'price_asc' === ( $c['sort'] ?? '' );

	if ( 'meta' === $variant ) {
		$meta = array();
		if ( null !== $min || null !== $max ) {
			$meta['wptb_price'] = array(
				'key'     => TourPostType::META_PRICE,
				'value'   => array( $min ?? 0, $max ?? 99999999 ),
				'compare' => 'BETWEEN',
				'type'    => 'DECIMAL(10,2)',
			);
		} elseif ( $by_price ) {
			$meta['wptb_price'] = array( 'key' => TourPostType::META_PRICE, 'compare' => 'EXISTS', 'type' => 'DECIMAL(10,2)' );
		}
		if ( $meta ) {
			$args['meta_query'] = $meta; // phpcs:ignore
		}
		if ( $by_price ) {
			$args['orderby'] = array( 'wptb_price' => 'ASC', 'ID' => 'ASC' );
		}
		return capture_sql( $args );
	}

	// 'lookup': join the indexed lookup table.
	$lookup = $wpdb->prefix . 'wptb_tour_lookup';
	$filter = static function ( $clauses, $query ) use ( $lookup, $min, $max, $by_price, $wpdb ) {
		if ( ! $query->get( 'wptb_bench' ) ) {
			return $clauses;
		}
		if ( null !== $min || null !== $max || $by_price ) {
			$clauses['join'] .= " INNER JOIN {$lookup} wptb_l ON wptb_l.tour_id = {$wpdb->posts}.ID";
		}
		if ( null !== $min || null !== $max ) {
			$clauses['where'] .= $wpdb->prepare( ' AND wptb_l.price BETWEEN %f AND %f', $min ?? 0, $max ?? 99999999 );
		}
		if ( $by_price ) {
			$clauses['orderby'] = "wptb_l.price ASC, {$wpdb->posts}.ID ASC";
		}
		return $clauses;
	};
	$args['wptb_bench'] = 1;
	add_filter( 'posts_clauses', $filter, 20, 2 );
	$sql = capture_sql( $args );
	remove_filter( 'posts_clauses', $filter, 20 );
	return $sql;
}

/** The query the plugin actually ships, for the same criteria. */
function shipped( array $c, bool $found_rows ): string {
	$criteria = SearchCriteria::from_array(
		array(
			'destination' => $c['dest'] ?? '',
			'from'        => $c['from'] ?? '',
			'to'          => $c['to'] ?? '',
			'min_price'   => $c['min'] ?? '',
			'max_price'   => $c['max'] ?? '',
			'sort'        => $c['sort'] ?? '',
		),
		Plugin::instance()->rules()
	);
	$search = Plugin::instance()->search();
	return capture_sql( $search->query_args( $criteria, 12, 1, ! $found_rows ) );
}

// ---- measuring ----------------------------------------------------------------

/** @return array{median:float,p95:float,rows:int,ids:string} */
function measure( mysqli $db, string $sql, int $runs ): array {
	$sql   = preg_replace( '/^\s*SELECT\s+/i', 'SELECT SQL_NO_CACHE ', to_bench( $sql ), 1 );
	$found = str_contains( $sql, 'SQL_CALC_FOUND_ROWS' );
	$times = array();
	$ids   = '';
	$rows  = 0;
	for ( $i = 0; $i < $runs + 2; $i++ ) {
		$t0     = hrtime( true );
		$result = q( $db, $sql );
		$list   = array_column( $result->fetch_all(), 0 );
		$result->free();
		if ( $found ) {
			$rows = (int) q( $db, 'SELECT FOUND_ROWS()' )->fetch_row()[0];
		}
		$ms = ( hrtime( true ) - $t0 ) / 1e6;
		if ( $i >= 2 ) {
			$times[] = $ms; // first two runs are warm-up
		}
		$ids = implode( ',', $list );
	}
	sort( $times );
	return array(
		'median' => $times[ intdiv( count( $times ), 2 ) ],
		'p95'    => $times[ min( count( $times ) - 1, (int) ceil( 0.95 * count( $times ) ) - 1 ) ],
		'rows'   => $found ? $rows : count( explode( ',', $ids ) ),
		'ids'    => $ids,
	);
}

function explain( mysqli $db, string $sql ): string {
	$result = q( $db, 'EXPLAIN ' . to_bench( $sql ) );
	$lines  = array( '| id | select_type | table | type | key | rows | Extra |', '|---|---|---|---|---|---|---|' );
	while ( $r = $result->fetch_assoc() ) {
		$lines[] = sprintf( '| %s | %s | %s | %s | %s | %s | %s |', $r['id'], $r['select_type'], str_replace( BENCH_PREFIX, 'wp_', (string) $r['table'] ), $r['type'], $r['key'] ?? '', $r['rows'], $r['Extra'] ?? '' );
	}
	return implode( "\n", $lines );
}

// ---- scenarios ----------------------------------------------------------------

$rules = Plugin::instance()->rules();
$today = $rules->today();
$in30  = ( new DateTimeImmutable( $today ) )->modify( '+30 days' )->format( 'Y-m-d' );

$scenarios = array(
	'A. price 50–150'                               => array( 'min' => '50', 'max' => '150' ),
	'B. price 50–150 + Portugal (incl. cities)'     => array( 'min' => '50', 'max' => '150', 'dest' => 'portugal' ),
	'C. price 50–150 + Portugal + next 30 days'     => array( 'min' => '50', 'max' => '150', 'dest' => 'portugal', 'from' => $today, 'to' => $in30 ),
	'D. sort by price, no filter'                   => array( 'sort' => 'price_asc' ),
	'E. all filters + sort by price'                => array( 'min' => '50', 'max' => '150', 'dest' => 'portugal', 'from' => $today, 'to' => $in30, 'sort' => 'price_asc' ),
	'F. narrow price 100–101 (high selectivity)'    => array( 'min' => '100', 'max' => '101' ),
);

// City term_taxonomy_id => its country's term_taxonomy_id, from the site's destinations.
$city_parent = array();
foreach ( get_terms( array( 'taxonomy' => TourPostType::TAXONOMY, 'hide_empty' => false ) ) as $term ) {
	if ( $term->parent ) {
		$city_parent[ (int) $term->term_taxonomy_id ] = (int) get_term( $term->parent, TourPostType::TAXONOMY )->term_taxonomy_id;
	}
}
if ( ! $city_parent ) {
	fwrite( STDERR, "No destinations found: run ./bin/up.sh (seeded site) first.\n" );
	exit( 1 );
}

$version = $bench->query( 'SELECT VERSION()' )->fetch_row()[0];
$report  = array(
	'# Search query benchmark',
	'',
	sprintf( 'Generated by `./bin/benchmark.sh` on %s. MariaDB %s (Docker, default `innodb_buffer_pool_size` 128 MB), PHP %s, WordPress %s. Times are the median and p95 of %d runs after 2 warm-up runs, `SQL_NO_CACHE`, measured from the PHP client (query + fetch + `FOUND_ROWS()` where used).', gmdate( 'Y-m-d' ), $version, PHP_VERSION, get_bloginfo( 'version' ), $runs ),
	'',
	'Data per size N: N tours (5% drafts) plus 3N other posts (attachments, posts, pages); 7 meta rows per tour plus 2 per other post; each tour in one city (30% also tagged with the country); 12 departures per tour over the next year (≈10% sold out, ≈3% cancelled). Prices are uniform between 20 and 2,000.',
	'',
	'Both variants use the same destination filter (`tax_query`) and departure-availability `EXISTS`; only the price filter/sort differs:',
	'- **meta**: WordPress `meta_query` on `_wptb_price` with `type => DECIMAL(10,2)` (a `CAST()` on every price row; ordering by price is a filesort over the cast value).',
	'- **lookup**: `INNER JOIN wp_wptb_tour_lookup` (one row per tour, `KEY price`).',
	'',
	'"Same IDs" checks that both variants return the identical page of tours in the same order.',
	'',
);

$explains = array();
foreach ( $sizes as $n ) {
	fwrite( STDOUT, "== N = {$n}: generating data...\n" );
	$t0 = microtime( true );
	create_tables( $bench );
	generate( $bench, $n, $city_parent, $today );
	$counts = array();
	foreach ( array( 'posts', 'postmeta', 'wptb_departures' ) as $t ) {
		$counts[ $t ] = (int) q( $bench, 'SELECT COUNT(*) FROM ' . BENCH_PREFIX . $t )->fetch_row()[0];
	}
	fwrite( STDOUT, sprintf( "   generated in %.1fs (%s)\n", microtime( true ) - $t0, wp_json_encode( $counts ) ) );

	$report[] = sprintf( '## N = %s tours (%s posts, %s postmeta rows, %s departures)', number_format( $n ), number_format( $counts['posts'] ), number_format( $counts['postmeta'] ), number_format( $counts['wptb_departures'] ) );
	$report[] = '';
	$report[] = '| Scenario | Query | meta median / p95 (ms) | lookup median / p95 (ms) | Speed-up | Matches | Same IDs |';
	$report[] = '|---|---|---|---|---|---|---|';

	foreach ( $scenarios as $label => $c ) {
		foreach ( array( 'archive' => true, 'block' => false ) as $kind => $found_rows ) {
			$meta   = measure( $bench, build( 'meta', $c, $found_rows ), $runs );
			$lookup = measure( $bench, build( 'lookup', $c, $found_rows ), $runs );
			$report[] = sprintf(
				'| %s | %s | %.2f / %.2f | %.2f / %.2f | %.1f× | %s | %s |',
				$label,
				'archive' === $kind ? 'archive (12/page + total)' : 'block (12, no total)',
				$meta['median'],
				$meta['p95'],
				$lookup['median'],
				$lookup['p95'],
				$meta['median'] / max( 0.001, $lookup['median'] ),
				'archive' === $kind ? number_format( $meta['rows'] ) : '—',
				$meta['ids'] === $lookup['ids'] ? 'yes' : '**NO**'
			);
			fwrite( STDOUT, sprintf( "   %-46s %-7s meta %7.2fms  lookup %7.2fms\n", $label, $kind, $meta['median'], $lookup['median'] ) );
		}
		if ( $n === max( $sizes ) && in_array( $label[0], array( 'C', 'D', 'E' ), true ) ) {
			$explains[ $label ] = array(
				'meta'   => explain( $bench, build( 'meta', $c, true ) ),
				'lookup' => explain( $bench, build( 'lookup', $c, true ) ),
			);
		}
	}

	// The query the plugin ships (TourSearch as it is now), every scenario. Its sort-only
	// case (D) uses a LEFT JOIN with unpriced tours last, so sorting never drops a tour.
	$report[] = '';
	$report[] = sprintf( '**Shipped `TourSearch` query, N = %s**', number_format( $n ) );
	$report[] = '';
	// Accuracy check: the shipped query must find exactly as many tours as the benchmark
	// reference (ties in a price sort are broken by title in the plugin, by ID here, so
	// the first page can legitimately differ in order; the match count cannot).
	$report[] = '| Scenario | archive median / p95 (ms) | block median / p95 (ms) | Matches | Same match count as reference |';
	$report[] = '|---|---|---|---|---|';
	foreach ( $scenarios as $label => $c ) {
		$archive = measure( $bench, shipped( $c, true ), $runs );
		$block   = measure( $bench, shipped( $c, false ), $runs );
		$ref     = measure( $bench, build( 'meta', $c, true ), 1 );
		$report[] = sprintf( '| %s | %.2f / %.2f | %.2f / %.2f | %s | %s |', $label, $archive['median'], $archive['p95'], $block['median'], $block['p95'], number_format( $archive['rows'] ), $archive['rows'] === $ref['rows'] ? 'yes' : '**NO**' );
		fwrite( STDOUT, sprintf( "   shipped %-38s archive %7.2fms  block %7.2fms\n", $label, $archive['median'], $block['median'] ) );
	}
	$report[] = '';
	if ( $n === max( $sizes ) ) {
		foreach ( array( 'C', 'D', 'E' ) as $letter ) {
			$label = (string) current( array_filter( array_keys( $scenarios ), static fn( $l ) => $l[0] === $letter ) );
			$report[] = '### EXPLAIN of the shipped query: ' . $label . ' (archive, N = ' . number_format( $n ) . ')';
			$report[] = '';
			$report[] = explain( $bench, shipped( $scenarios[ $label ], true ) );
			$report[] = '';
			$report[] = '```sql';
			$report[] = trim( preg_replace( '/\s+/', ' ', shipped( $scenarios[ $label ], true ) ) );
			$report[] = '```';
			$report[] = '';
		}
	}
}

$report[] = '## EXPLAIN, meta vs. lookup (N = ' . number_format( max( $sizes ) ) . ', archive query)';
$report[] = '';
foreach ( $explains as $label => $pair ) {
	$report[] = "### {$label}";
	$report[] = '';
	$report[] = '**meta**';
	$report[] = '';
	$report[] = $pair['meta'];
	$report[] = '';
	$report[] = '**lookup**';
	$report[] = '';
	$report[] = $pair['lookup'];
	$report[] = '';
}

if ( ! isset( $opts['keep'] ) ) {
	foreach ( $tables as $bench_table ) {
		q( $bench, "DROP TABLE IF EXISTS `{$bench_table}`" );
	}
}

file_put_contents( $out, rtrim( implode( "\n", $report ) ) . "\n" );
fwrite( STDOUT, "Report written to {$out}\n" );
