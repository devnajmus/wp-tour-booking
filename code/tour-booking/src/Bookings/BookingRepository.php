<?php
/**
 * All SQL for bookings.
 *
 * @package TourBooking
 */

namespace TourBooking\Bookings;

use TourBooking\Support\Db;

defined( 'ABSPATH' ) || exit;

final class BookingRepository {

	private function table(): string {
		return Db::table( 'bookings' );
	}

	/**
	 * @param array<string,mixed> $data Column => value (see Schema).
	 * @throws \TourBooking\Support\DatabaseException Including duplicate keys
	 *         'idempotency_key' and 'booking_ref'.
	 */
	public function insert( array $data ): int {
		$now  = current_time( 'mysql', true );
		$row  = array(
			'booking_ref'     => $data['booking_ref'],
			'idempotency_key' => $data['idempotency_key'],
			'request_hash'    => $data['request_hash'],
			'departure_id'    => $data['departure_id'],
			'tour_id'         => $data['tour_id'],
			'user_id'         => $data['user_id'],
			'customer_name'   => $data['customer_name'],
			'customer_email'  => $data['customer_email'],
			'customer_phone'  => $data['customer_phone'],
			'seats'           => $data['seats'],
			'unit_price'      => $data['unit_price'],
			'total'           => $data['total'],
			'currency'        => $data['currency'],
			'status'          => BookingStatus::Pending->value,
			'notes'           => $data['notes'],
			'created_at'      => $now,
			'updated_at'      => $now,
		);
		$fmt  = array( '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' );
		if ( null === $row['user_id'] ) {
			// $wpdb would turn null into 0 with %d; keep it a real NULL.
			unset( $row['user_id'] );
			unset( $fmt[5] );
			$fmt = array_values( $fmt );
		}
		return Db::insert( $this->table(), $row, $fmt );
	}

	public function find( int $id ): ?Booking {
		$wpdb = Db::wpdb();
		$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? Booking::from_row( $row ) : null;
	}

	public function find_by_ref( string $ref ): ?Booking {
		$wpdb = Db::wpdb();
		$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE booking_ref = %s", $ref ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? Booking::from_row( $row ) : null;
	}

	public function find_by_idempotency_key( string $key ): ?Booking {
		$wpdb = Db::wpdb();
		$row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE idempotency_key = %s", $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $row ? Booking::from_row( $row ) : null;
	}

	/**
	 * Compare-and-swap status change: only succeeds if the booking is currently in one
	 * of the $from statuses. Exactly one of any number of concurrent callers wins.
	 *
	 * @param string[]              $from
	 * @param array<string,string> $timestamps Extra datetime columns to set, e.g. ['cancelled_at' => ...].
	 */
	public function transition( int $id, array $from, BookingStatus $to, array $timestamps = array() ): bool {
		if ( ! $from ) {
			return false;
		}
		$wpdb = Db::wpdb();
		$set  = $wpdb->prepare( 'status = %s, updated_at = %s', $to->value, current_time( 'mysql', true ) );
		foreach ( $timestamps as $column => $value ) {
			if ( in_array( $column, array( 'confirmed_at', 'cancelled_at' ), true ) ) {
				$set .= $wpdb->prepare( ", {$column} = %s", $value ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- whitelisted column.
			}
		}
		$in = implode( ',', array_fill( 0, count( $from ), '%s' ) );

		return 1 === Db::execute(
			$wpdb->prepare( "UPDATE {$this->table()} SET {$set} WHERE id = %d AND status IN ({$in})", array_merge( array( $id ), $from ) ) // phpcs:ignore WordPress.DB.PreparedSQL
		);
	}

	/**
	 * Admin listing.
	 *
	 * @param array{status?:string,search?:string,orderby?:string,order?:string,per_page?:int,page?:int} $args
	 * @return array{items: object[], total: int} Rows joined with tour title and departure date/time.
	 */
	public function search( array $args ): array {
		$wpdb       = Db::wpdb();
		$departures = Db::table( 'departures' );
		$where      = array( '1=1' );
		$params     = array();

		if ( ! empty( $args['status'] ) && BookingStatus::tryFrom( $args['status'] ) ) {
			$where[]  = 'b.status = %s';
			$params[] = $args['status'];
		}
		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[]  = '(b.booking_ref LIKE %s OR b.customer_email LIKE %s OR b.customer_name LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$orderby_map = array(
			'created'   => 'b.id',
			'departure' => 'd.start_date %1$s, d.start_time',
			'status'    => 'b.status',
		);
		$order       = ( isset( $args['order'] ) && 'asc' === strtolower( $args['order'] ) ) ? 'ASC' : 'DESC';
		$orderby     = $orderby_map[ $args['orderby'] ?? 'created' ] ?? 'b.id';
		$orderby     = sprintf( $orderby, $order ) . ' ' . $order;

		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$offset   = ( $page - 1 ) * $per_page;

		$where_sql = implode( ' AND ', $where );
		$from_sql  = "FROM {$this->table()} b
			LEFT JOIN {$departures} d ON d.id = b.departure_id
			LEFT JOIN {$wpdb->posts} p ON p.ID = b.tour_id";

		$count_sql = "SELECT COUNT(*) {$from_sql} WHERE {$where_sql}";
		$total     = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql ); // phpcs:ignore WordPress.DB.PreparedSQL

		$list_sql = "SELECT b.*, p.post_title AS tour_title, d.start_date, d.start_time
			{$from_sql} WHERE {$where_sql} ORDER BY {$orderby} LIMIT %d OFFSET %d";
		$items    = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $params, array( $per_page, $offset ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL

		return array(
			'items' => $items ?: array(),
			'total' => $total,
		);
	}

	/** @return array<string,int> status => count */
	public function count_by_status(): array {
		$wpdb   = Db::wpdb();
		$rows   = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$this->table()} GROUP BY status" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$counts = array();
		foreach ( $rows ?: array() as $row ) {
			$counts[ $row->status ] = (int) $row->n;
		}
		return $counts;
	}
}
