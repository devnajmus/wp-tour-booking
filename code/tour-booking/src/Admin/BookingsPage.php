<?php
/**
 * Tours > Bookings admin screen.
 *
 * State changes are POST-only, nonce-checked and capability-checked, then redirected
 * (PRG). Each transition goes through BookingService, so repeated clicks, double
 * submits or overlapping bulk actions change a booking - and release seats - once.
 *
 * @package TourBooking
 */

namespace TourBooking\Admin;

use TourBooking\Bookings\BookingException;
use TourBooking\Bookings\BookingRepository;
use TourBooking\Bookings\BookingService;
use TourBooking\Install\Activator;
use TourBooking\Tours\TourPostType;

defined( 'ABSPATH' ) || exit;

final class BookingsPage {

	public const SLUG         = 'wptb-bookings';
	public const NONCE_ACTION = 'bulk-bookings'; // Matches WP_List_Table's bulk nonce for plural "bookings".

	public function __construct(
		private BookingService $bookings,
		private BookingRepository $repository,
	) {}

	public static function url(): string {
		return admin_url( 'edit.php?post_type=' . TourPostType::POST_TYPE . '&page=' . self::SLUG );
	}

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
	}

	public function menu(): void {
		$hook = add_submenu_page(
			'edit.php?post_type=' . TourPostType::POST_TYPE,
			__( 'Bookings', 'tour-booking' ),
			__( 'Bookings', 'tour-booking' ),
			Activator::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'handle_post' ) );
		}
	}

	public function handle_post(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'POST' !== $method ) {
			return; // GET never changes state.
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in process_actions().
		$result = $this->process_actions( wp_unslash( $_POST ) );
		wp_safe_redirect( add_query_arg( $result, self::url() ), 303 );
		exit;
	}

	/**
	 * @param array<string,mixed> $post Unslashed POST data.
	 * @return array<string,int|string> Query args describing the outcome.
	 */
	public function process_actions( array $post ): array {
		if ( ! current_user_can( Activator::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage bookings.', 'tour-booking' ), 403 );
		}
		check_admin_referer( self::NONCE_ACTION );

		[ $action, $ids ] = $this->parse_action( $post );
		if ( '' === $action || ! $ids ) {
			return array( 'wptb_done' => 'none' );
		}

		$counts = array(
			'changed' => 0,
			'noop'    => 0,
			'failed'  => 0,
		);
		$integrity = false;

		foreach ( $ids as $id ) {
			try {
				$result = 'confirm' === $action ? $this->bookings->confirm( $id ) : $this->bookings->cancel( $id );
				++$counts[ $result->changed ? 'changed' : 'noop' ];
			} catch ( BookingException $e ) {
				++$counts['failed'];
				$integrity = $integrity || BookingException::INVENTORY_INTEGRITY === $e->error_code();
			}
		}

		return array(
			'wptb_done'      => $action,
			'wptb_changed'   => $counts['changed'],
			'wptb_noop'      => $counts['noop'],
			'wptb_failed'    => $counts['failed'],
			'wptb_integrity' => $integrity ? 1 : 0,
		);
	}

	/**
	 * @param array<string,mixed> $post
	 * @return array{0:string,1:int[]} Action and de-duplicated booking ids.
	 */
	private function parse_action( array $post ): array {
		$allowed = array( 'confirm', 'cancel' );

		if ( isset( $post['wptb_row_action'] ) && is_string( $post['wptb_row_action'] ) && preg_match( '/^(confirm|cancel):(\d+)$/', $post['wptb_row_action'], $m ) ) {
			return array( $m[1], array( (int) $m[2] ) );
		}

		$action = '';
		foreach ( array( 'action', 'action2' ) as $field ) {
			if ( isset( $post[ $field ] ) && in_array( $post[ $field ], $allowed, true ) ) {
				$action = $post[ $field ];
				break;
			}
		}
		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $post['booking'] ?? array() ) ) ) ) );
		return array( $action, $ids );
	}

	public function render(): void {
		if ( ! current_user_can( Activator::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage bookings.', 'tour-booking' ), 403 );
		}
		$table = new BookingsListTable( $this->repository );
		$table->prepare_items();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:enable
		?>
		<div class="wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Bookings', 'tour-booking' ); ?></h1>
			<hr class="wp-header-end">
			<?php $this->render_notice(); ?>
			<?php $table->views(); ?>

			<form method="get" class="search-form">
				<input type="hidden" name="post_type" value="<?php echo esc_attr( TourPostType::POST_TYPE ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<?php if ( $status ) : ?>
					<input type="hidden" name="status" value="<?php echo esc_attr( $status ); ?>">
				<?php endif; ?>
				<p class="search-box">
					<label class="screen-reader-text" for="wptb-search"><?php esc_html_e( 'Search bookings', 'tour-booking' ); ?></label>
					<input type="search" id="wptb-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Reference, name or e-mail', 'tour-booking' ); ?>">
					<button type="submit" class="button"><?php esc_html_e( 'Search', 'tour-booking' ); ?></button>
				</p>
			</form>

			<form method="post">
				<?php $table->display(); ?>
			</form>
		</div>
		<?php
	}

	private function render_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		if ( empty( $_GET['wptb_done'] ) || 'none' === $_GET['wptb_done'] ) {
			return;
		}
		$changed   = isset( $_GET['wptb_changed'] ) ? absint( $_GET['wptb_changed'] ) : 0;
		$noop      = isset( $_GET['wptb_noop'] ) ? absint( $_GET['wptb_noop'] ) : 0;
		$failed    = isset( $_GET['wptb_failed'] ) ? absint( $_GET['wptb_failed'] ) : 0;
		$integrity = ! empty( $_GET['wptb_integrity'] );
		// phpcs:enable

		$parts = array();
		/* translators: %d: number of bookings */
		$parts[] = sprintf( _n( '%d booking updated.', '%d bookings updated.', $changed, 'tour-booking' ), $changed );
		if ( $noop ) {
			/* translators: %d: number of bookings */
			$parts[] = sprintf( _n( '%d was already in that state (nothing changed).', '%d were already in that state (nothing changed).', $noop, 'tour-booking' ), $noop );
		}
		if ( $failed ) {
			/* translators: %d: number of bookings */
			$parts[] = sprintf( _n( '%d could not be changed.', '%d could not be changed.', $failed, 'tour-booking' ), $failed );
		}
		if ( $integrity ) {
			$parts[] = __( 'A seat counter is inconsistent; run `wp tour-booking reconcile`.', 'tour-booking' );
		}
		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( $failed ? 'warning' : 'success' ),
			esc_html( implode( ' ', $parts ) )
		);
	}
}
