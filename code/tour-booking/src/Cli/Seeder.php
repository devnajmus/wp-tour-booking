<?php
/**
 * Loads demo data from a JSON fixture. Idempotent:
 *  - destinations matched by slug, tours by slug;
 *  - departures by (tour, date, time) - dates are "today + offset" in the site timezone,
 *    so demo data never goes stale;
 *  - bookings by their fixed idempotency key, created THROUGH BookingService so seat
 *    counters are consistent by construction.
 *  - Task 3: with a supplier configured, tours listed in the fixture's supplier.products
 *    are mapped to their supplier product and their departures are IMPORTED from the
 *    supplier (the supplier owns them) instead of created from the fixture. Bookings on
 *    them go through BookingService too, so they get real supplier holds.
 *
 * @package TourBooking
 */

namespace TourBooking\Cli;

use TourBooking\Bookings\BookingRequest;
use TourBooking\Bookings\BookingStatus;
use TourBooking\Plugin;
use TourBooking\Support\DatabaseException;
use TourBooking\Support\Db;
use TourBooking\Tours\TourPostType;

defined( 'ABSPATH' ) || exit;

final class Seeder {

	/** @var array<string,int> */
	private array $stats = array(
		'destinations' => 0,
		'tours'        => 0,
		'departures'   => 0,
		'bookings'     => 0,
		'skipped'      => 0,
		'images'       => 0,
		'customers'    => 0,
		'orders'       => 0,
	);

	/** Marks attachments created by the seeder (so --reset can remove them). */
	public const IMAGE_META = '_wptb_seed_image';

	private string $base_dir = '';

	/** @var array<string,string> Task 3: tour slug => supplier product id (supplier mode only). */
	private array $products = array();

	public function __construct( private Plugin $plugin ) {}

	/**
	 * Sets a tour's featured image from a fixture file, once: tours that already have
	 * one (seeded earlier or chosen by an editor) are left alone.
	 *
	 * @param array{file?:string,alt?:string,credit?:string} $image
	 */
	private function featured_image( int $tour_id, array $image ): void {
		if ( empty( $image['file'] ) || '' === $this->base_dir || has_post_thumbnail( $tour_id ) ) {
			return;
		}
		$base = realpath( $this->base_dir );
		$path = realpath( $this->base_dir . '/' . $image['file'] );
		if ( ! $base || ! $path || ! str_starts_with( $path, $base . DIRECTORY_SEPARATOR ) || ! is_file( $path ) ) {
			throw new \RuntimeException( 'Fixture image not found inside the fixture directory: ' . $image['file'] );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		// media_handle_sideload() moves the file, so hand it a temporary copy.
		$tmp = wp_tempnam( basename( $path ) );
		copy( $path, $tmp );
		$attachment_id = media_handle_sideload(
			array(
				'name'     => basename( $path ),
				'tmp_name' => $tmp,
			),
			$tour_id,
			null,
			array( 'post_excerpt' => (string) ( $image['credit'] ?? '' ) ) // Caption = photo credit.
		);
		if ( is_wp_error( $attachment_id ) ) {
			wp_delete_file( $tmp );
			throw new \RuntimeException( 'Could not import ' . $image['file'] . ': ' . $attachment_id->get_error_message() );
		}
		update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( (string) ( $image['alt'] ?? '' ) ) );
		update_post_meta( $attachment_id, self::IMAGE_META, sanitize_text_field( $image['file'] ) );
		set_post_thumbnail( $tour_id, $attachment_id );
		++$this->stats['images'];
	}

	/**
	 * @param array<string,mixed> $data     Decoded fixture.
	 * @param string               $base_dir Directory of the fixture file; tour images are resolved inside it.
	 * @return array<string,int> Created counts.
	 */
	public function seed( array $data, string $base_dir = '' ): array {
		$this->base_dir = $base_dir;
		add_filter( 'wptb_send_emails', '__return_false' );
		try {
			foreach ( (array) ( $data['destinations'] ?? array() ) as $destination ) {
				$this->destination( (array) $destination, 0 );
			}
			$this->products = $this->plugin->supplier() ? self::supplier_products( $data ) : array();
			$tour_ids       = array();
			foreach ( (array) ( $data['tours'] ?? array() ) as $tour ) {
				$tour                       = (array) $tour;
				$tour_ids[ $tour['slug'] ] = $this->tour( $tour );
				$this->featured_image( $tour_ids[ $tour['slug'] ], (array) ( $tour['image'] ?? array() ) );
			}
			if ( $this->products ) {
				$this->import_supplier_departures();
			}
			foreach ( (array) ( $data['bookings'] ?? array() ) as $booking ) {
				$this->booking( (array) $booking, $tour_ids, (array) ( $data['tours'] ?? array() ) );
			}
			// Task 2: demo customers and WooCommerce orders (only when WooCommerce is active).
			if ( ! empty( $data['customers'] ) || ! empty( $data['orders'] ) ) {
				$tours = (array) ( $data['tours'] ?? array() );
				$shop  = ( new ShopSeeder( $this->plugin ) )->seed(
					(array) ( $data['customers'] ?? array() ),
					(array) ( $data['orders'] ?? array() ),
					fn( string $slug, int $index ) => $this->find_departure( $slug, $index, $tour_ids, $tours )
				);
				$this->stats['customers'] += $shop['customers'];
				$this->stats['orders']    += $shop['orders'];
				$this->stats['skipped']   += $shop['skipped'];
			}
		} finally {
			remove_filter( 'wptb_send_emails', '__return_false' );
		}
		return $this->stats;
	}

	/** Delete all plugin data (tours, destinations, departures, bookings). */
	public function reset(): void {
		foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => self::IMAGE_META ) ) as $attachment_id ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			wp_delete_attachment( (int) $attachment_id, true );
		}
		Db::execute( 'DELETE FROM ' . Db::table( 'bookings' ) );
		Db::execute( 'DELETE FROM ' . Db::table( 'departures' ) );

		$ids = get_posts(
			array(
				'post_type'   => TourPostType::POST_TYPE,
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		foreach ( $ids as $id ) {
			wp_delete_post( (int) $id, true );
		}
		$terms = get_terms(
			array(
				'taxonomy'   => TourPostType::TAXONOMY,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term_id ) {
			wp_delete_term( (int) $term_id, TourPostType::TAXONOMY );
		}
	}

	private function destination( array $item, int $parent ): void {
		$existing = get_term_by( 'slug', $item['slug'], TourPostType::TAXONOMY );
		if ( $existing ) {
			$term_id = (int) $existing->term_id;
		} else {
			$created = wp_insert_term(
				$item['name'],
				TourPostType::TAXONOMY,
				array(
					'slug'   => $item['slug'],
					'parent' => $parent,
				)
			);
			if ( is_wp_error( $created ) ) {
				return;
			}
			$term_id = (int) $created['term_id'];
			++$this->stats['destinations'];
		}
		foreach ( (array) ( $item['children'] ?? array() ) as $child ) {
			$this->destination( (array) $child, $term_id );
		}
	}

	private function tour( array $tour ): int {
		$existing = get_posts(
			array(
				'post_type'   => TourPostType::POST_TYPE,
				'name'        => $tour['slug'],
				'post_status' => 'any',
				'numberposts' => 1,
				'fields'      => 'ids',
			)
		);

		if ( $existing ) {
			$tour_id = (int) $existing[0];
		} else {
			$tour_id = wp_insert_post(
				array(
					'post_type'    => TourPostType::POST_TYPE,
					'post_status'  => 'publish',
					'post_name'    => $tour['slug'],
					'post_title'   => $tour['title'],
					'post_excerpt' => $tour['excerpt'] ?? '',
					'post_content' => $tour['content'] ?? '',
					'meta_input'   => array(
						TourPostType::META_PRICE           => $tour['price'],
						TourPostType::META_DURATION_DAYS   => $tour['duration_days'] ?? 1,
						TourPostType::META_MEETING_POINT   => $tour['meeting_point'] ?? '',
						TourPostType::META_MAX_PER_BOOKING => $tour['max_per_booking'] ?? TourPostType::DEFAULT_MAX_PER_BOOKING,
					),
				),
				true
			);
			if ( is_wp_error( $tour_id ) ) {
				throw new \RuntimeException( 'Could not create tour ' . $tour['slug'] . ': ' . $tour_id->get_error_message() );
			}
			wp_set_object_terms( $tour_id, (array) ( $tour['destinations'] ?? array() ), TourPostType::TAXONOMY );
			++$this->stats['tours'];
		}

		if ( isset( $this->products[ $tour['slug'] ] ) ) {
			// Sold from the supplier's inventory: departures come from the supplier.
			update_post_meta( $tour_id, \TourBooking\Supplier\AvailabilitySync::PRODUCT_META, $this->products[ $tour['slug'] ] );
			return $tour_id;
		}

		foreach ( (array) ( $tour['departures'] ?? array() ) as $departure ) {
			[ $date, $time ] = $this->slot( (array) $departure );
			try {
				$this->plugin->departures()->create( $tour_id, $date, $time, (int) $departure['capacity'] );
				++$this->stats['departures'];
			} catch ( DatabaseException $e ) {
				if ( ! $e->is_duplicate_key( 'tour_slot' ) ) {
					throw $e;
				}
			}
		}
		return $tour_id;
	}

	/**
	 * @param array<string,int> $tour_ids slug => id
	 * @param array<int,mixed>  $tours    Fixture tours (to resolve departure indexes).
	 */
	private function booking( array $item, array $tour_ids, array $tours ): void {
		$repository = $this->plugin->booking_repository();
		if ( $repository->find_by_idempotency_key( $item['key'] ) ) {
			++$this->stats['skipped'];
			return;
		}

		$tour_fixture = null;
		foreach ( $tours as $tour ) {
			if ( ( (array) $tour )['slug'] === $item['tour'] ) {
				$tour_fixture = (array) $tour;
			}
		}
		$tour_id = $tour_ids[ $item['tour'] ] ?? 0;
		$slot    = $tour_fixture['departures'][ (int) $item['departure'] ] ?? null;
		if ( ! $tour_id || ! $slot ) {
			++$this->stats['skipped'];
			return;
		}
		$departure = $this->find_departure( $item['tour'], (int) $item['departure'], $tour_ids, $tours );
		if ( ! $departure ) {
			++$this->stats['skipped'];
			return;
		}

		$service = $this->plugin->bookings();
		$result  = $service->create(
			BookingRequest::from_input(
				array(
					'idempotency_key' => $item['key'],
					'departure_id'    => (string) $departure->id,
					'seats'           => (string) $item['seats'],
					'name'            => $item['name'],
					'email'           => $item['email'],
					'phone'           => $item['phone'] ?? '',
					'notes'           => $item['notes'] ?? '',
				)
			)
		);

		$status = BookingStatus::from( $item['status'] ?? 'pending' );
		if ( BookingStatus::Confirmed === $status ) {
			$service->confirm( $result->booking->id );
		} elseif ( BookingStatus::Cancelled === $status ) {
			$service->cancel( $result->booking->id );
		}
		++$this->stats['bookings'];
	}

	/**
	 * The departure a fixture refers to: tour slug + index into that tour's departures.
	 *
	 * @param array<string,int> $tour_ids
	 * @param array<int,mixed>  $tours
	 */
	private function find_departure( string $slug, int $index, array $tour_ids, array $tours ): ?\TourBooking\Tours\Departure {
		foreach ( $tours as $tour ) {
			$tour = (array) $tour;
			if ( $tour['slug'] === $slug && isset( $tour['departures'][ $index ], $tour_ids[ $slug ] ) ) {
				[ $date, $time ] = $this->slot( (array) $tour['departures'][ $index ] );
				$found           = $this->plugin->departures()->find_slot( $tour_ids[ $slug ], $date, $time );
				if ( ! $found && isset( $this->products[ $slug ] ) ) {
					// Imported from the supplier, which may have seeded on another day: the
					// fixture's departure index is the tour's n-th upcoming departure.
					$upcoming = $this->plugin->departures()->upcoming_for_tour( $tour_ids[ $slug ], $this->plugin->rules()->cutoff_local() );
					$found    = $upcoming[ $index ] ?? null;
				}
				return $found;
			}
		}
		return null;
	}

	/**
	 * @param array<string,mixed> $data
	 * @return array<string,string> tour slug => supplier product id
	 */
	public static function supplier_products( array $data ): array {
		$map = array();
		foreach ( (array) ( $data['supplier']['products'] ?? array() ) as $product ) {
			$product = (array) $product;
			if ( ! empty( $product['tour'] ) && ! empty( $product['id'] ) ) {
				$map[ (string) $product['tour'] ] = (string) $product['id'];
			}
		}
		return $map;
	}

	private function import_supplier_departures(): void {
		$module = $this->plugin->supplier();
		$before = (int) Db::wpdb()->get_var( 'SELECT COUNT(*) FROM ' . Db::table( 'departures' ) . ' WHERE supplier_departure_id IS NOT NULL' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$module->sync()->forget_products();
		$result = $module->sync()->pull( true );
		if ( ! $result['ok'] ) {
			throw new \RuntimeException( 'Could not import departures from the supplier: ' . ( $result['error'] ?? 'unknown error' ) );
		}
		$after                      = (int) Db::wpdb()->get_var( 'SELECT COUNT(*) FROM ' . Db::table( 'departures' ) . ' WHERE supplier_departure_id IS NOT NULL' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$this->stats['departures'] += max( 0, $after - $before );
	}

	/** @return array{0:string,1:string} Site-local date and time for a fixture slot. */
	private function slot( array $departure ): array {
		$date = $this->plugin->rules()->clock()->now()
			->setTime( 0, 0 )
			->modify( '+' . (int) $departure['offset_days'] . ' days' )
			->format( 'Y-m-d' );
		$time = ( $departure['time'] ?? '09:00' ) . ':00';
		return array( $date, substr( $time, 0, 8 ) );
	}
}
