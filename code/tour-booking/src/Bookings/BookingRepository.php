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
			'status'          => ( $data['status'] ?? BookingStatus::Pending )->value,
			'notes'           => $data['notes'],
			'created_at'      => $now,
			'updated_at'      => $now,
			'owner_token'     => (string) ( $data['owner_token'] ?? '' ),
		);
		$fmt  = array( '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' );
		if ( ! empty( $data['expires_at'] ) ) {
			$row['expires_at'] = $data['expires_at'];
			$fmt[]             = '%s';
		}
		if ( null === $row['user_id'] ) {
			// $wpdb would turn null into 0 with %d; keep it a real NULL.
			unset( $row['user_id'] );
			unset( $fmt[5] );
			$fmt = array_values( $fmt );
		}
		return Db::insert( $this->table(), $row, $fmt );
	}

	/** @return Booking[] Bookings linked to a WooCommerce order (our table is the source of truth for the link). */
	public function find_by_order( int $order_id ): array {
		$wpdb = Db::wpdb();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE order_id = %d ORDER BY id", $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( array( Booking::class, 'from_row' ), $rows ?: array() );
	}

	/**
	 * A customer's bookings, newest departure first, with tour title and departure start.
	 *
	 * @return object[] Booking rows plus tour_title, start_date, start_time.
	 */
	public function for_user( int $user_id, int $limit = 100 ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$wpdb       = Db::wpdb();
		$departures = Db::table( 'departures' );
		$rows       = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.*, p.post_title AS tour_title, d.start_date, d.start_time
				 FROM {$this->table()} b
				 LEFT JOIN {$departures} d ON d.id = b.departure_id
				 LEFT JOIN {$wpdb->posts} p ON p.ID = b.tour_id
				 WHERE b.user_id = %d
				 ORDER BY d.start_date DESC, d.start_time DESC, b.id DESC
				 LIMIT %d",
				$user_id,
				max( 1, min( 500, $limit ) )
			) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		return $rows ?: array();
	}

	/**
	 * Holds whose expiry time has passed, oldest first.
	 *
	 * @return Booking[]
	 */
	public function due_holds( string $now_utc, int $limit, ?int $departure_id = null ): array {
		$wpdb = Db::wpdb();
		$sql  = $wpdb->prepare(
			"SELECT * FROM {$this->table()} WHERE status = %s AND expires_at <= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			BookingStatus::Held->value,
			$now_utc
		);
		if ( null !== $departure_id ) {
			$sql .= $wpdb->prepare( ' AND departure_id = %d', $departure_id );
		}
		$sql .= $wpdb->prepare( ' ORDER BY expires_at, id LIMIT %d', max( 1, $limit ) );
		$rows = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- assembled from prepared parts.
		return array_map( array( Booking::class, 'from_row' ), $rows ?: array() );
	}

	/**
	 * held -> expired, only if the hold has really lapsed at $now_utc. Compare-and-swap: a
	 * payment confirming the booking at the same moment makes this a no-op, and vice versa.
	 */
	public function expire_if_lapsed( int $id, string $now_utc ): bool {
		$wpdb = Db::wpdb();
		return 1 === Db::execute(
			$wpdb->prepare(
				"UPDATE {$this->table()} SET status = %s, cancel_reason = %s, updated_at = %s
				 WHERE id = %d AND status = %s AND expires_at IS NOT NULL AND expires_at <= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				BookingStatus::Expired->value,
				'expired',
				current_time( 'mysql', true ),
				$id,
				BookingStatus::Held->value,
				$now_utc
			)
		);
	}

	/**
	 * Link a live hold to an order and push its expiry out to at least $expires_at.
	 * Succeeds only while the hold is still live and not linked to another order, except
	 * $previous_order_id (an unpaid order the caller decided may hand the booking over).
	 */
	public function attach_order( int $id, int $order_id, int $order_item_id, string $expires_at, string $now_utc, int $previous_order_id = 0 ): bool {
		$wpdb    = Db::wpdb();
		$allowed = $previous_order_id > 0
			? $wpdb->prepare( '(order_id IS NULL OR order_id IN (%d, %d))', $order_id, $previous_order_id )
			: $wpdb->prepare( '(order_id IS NULL OR order_id = %d)', $order_id );
		$changed = Db::execute(
			$wpdb->prepare(
				"UPDATE {$this->table()}
				 SET order_id = %d, order_item_id = %d, expires_at = GREATEST(expires_at, %s), updated_at = %s
				 WHERE id = %d AND status = %s AND expires_at > %s AND {$allowed}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$order_id,
				$order_item_id,
				$expires_at,
				current_time( 'mysql', true ),
				$id,
				BookingStatus::Held->value,
				$now_utc
			)
		);
		if ( 1 === $changed ) {
			return true;
		}
		// 0 rows also means "already linked with identical values": check before failing.
		$fresh = $this->find( $id );
		return $fresh && BookingStatus::Held === $fresh->status && $fresh->order_id === $order_id && null !== $fresh->expires_at && $fresh->expires_at > $now_utc;
	}

	/** Link a booking that is not linked to any order yet (paid order whose checkout hook was missed). */
	public function claim_for_order( int $id, int $order_id, int $order_item_id ): bool {
		$wpdb = Db::wpdb();
		return 1 === Db::execute(
			$wpdb->prepare(
				"UPDATE {$this->table()} SET order_id = %d, order_item_id = %d, updated_at = %s WHERE id = %d AND order_id IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$order_id,
				$order_item_id,
				current_time( 'mysql', true ),
				$id
			)
		);
	}

	/** Contact details and owner, taken from the order at checkout. */
	public function update_customer( int $id, string $name, string $email, string $phone, ?int $user_id ): void {
		$wpdb = Db::wpdb();
		$sql  = $wpdb->prepare(
			"UPDATE {$this->table()} SET customer_name = %s, customer_email = %s, customer_phone = %s, updated_at = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			mb_substr( $name, 0, BookingRequest::MAX_NAME ),
			mb_substr( $email, 0, BookingRequest::MAX_EMAIL ),
			mb_substr( $phone, 0, BookingRequest::MAX_PHONE ),
			current_time( 'mysql', true )
		);
		if ( $user_id && $user_id > 0 ) {
			$sql .= $wpdb->prepare( ', user_id = %d', $user_id );
		}
		Db::execute( $sql . $wpdb->prepare( ' WHERE id = %d', $id ) );
	}

	/**
	 * Claim the right to refund a cancelled booking. Exactly one caller wins, so a booking
	 * is never refunded twice however many requests race here.
	 */
	public function claim_refund( int $id ): bool {
		$wpdb = Db::wpdb();
		return 1 === Db::execute(
			$wpdb->prepare(
				"UPDATE {$this->table()} SET refund_state = %s, updated_at = %s WHERE id = %d AND status = %s AND refund_state = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Booking::REFUND_REQUESTED,
				current_time( 'mysql', true ),
				$id,
				BookingStatus::Cancelled->value,
				Booking::REFUND_NONE
			)
		);
	}

	/** Record the outcome of a refund. $from guards against overwriting a newer state. */
	public function set_refund_state( int $id, string $state, ?int $refund_id = null, ?string $from = null ): bool {
		$wpdb = Db::wpdb();
		$sql  = $wpdb->prepare( "UPDATE {$this->table()} SET refund_state = %s, updated_at = %s", $state, current_time( 'mysql', true ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( null !== $refund_id ) {
			$sql .= $wpdb->prepare( ', refund_id = %d', $refund_id );
		}
		$sql .= $wpdb->prepare( ' WHERE id = %d', $id );
		if ( null !== $from ) {
			$sql .= $wpdb->prepare( ' AND refund_state = %s', $from );
		}
		return 1 === Db::execute( $sql );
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
			if ( in_array( $column, array( 'confirmed_at', 'cancelled_at', 'paid_at', 'cancel_reason' ), true ) ) {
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
