<?php
/**
 * «Заявки > Дзвінки» page (TASK-080b): render + write handlers. Row actions = admin-post GET links (`vx_leads_cb_done|new|delete`, distinct
 * nonce per action and per row); bulk = POST of the list form to the page itself, handled on `load-{page}` (nonce `bulk-callbacks`).
 * Every write: `manage_woocommerce` first (403), then the nonce (403), then `absint` ids, then `wp_safe_redirect` with a notice CODE.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads\Admin;

use Vextra\Core\Admin\Ui;
use Vextra\Core\Leads\Callbacks;

final class CallbacksPage {

	public const CAP = 'manage_woocommerce';

	private const ACTIONS = [ 'vx_leads_cb_done', 'vx_leads_cb_new', 'vx_leads_cb_delete' ];

	/**
	 * Notice code => [tone, text].
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function notices(): array {
		return [
			'done'   => [ 'success', __( 'Позначено як виконане.', 'vextra-core' ) ],
			'new'    => [ 'success', __( 'Повернуто в нові.', 'vextra-core' ) ],
			'delete' => [ 'success', __( 'Видалено.', 'vextra-core' ) ],
			'none'   => [ 'warning', __( 'Нічого не змінено: рядок не підходить для цієї дії.', 'vextra-core' ) ],
			'empty'  => [ 'warning', __( 'Оберіть хоча б одну заявку.', 'vextra-core' ) ],
		];
	}

	public function register(): void {
		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_' . $action, [ $this, 'handle_row' ] );
		}
	}

	/**
	 * Nonce URL of a row action.
	 *
	 * @param string $action One of ACTIONS.
	 * @param int    $id     Row id.
	 */
	public static function action_url( string $action, int $id ): string {
		return wp_nonce_url(
			add_query_arg(
				[
					'action' => $action,
					'id'     => $id,
				],
				admin_url( 'admin-post.php' )
			),
			$action . '_' . $id
		);
	}

	private static function forbid(): never {
		wp_die( esc_html__( 'Недостатньо прав.', 'vextra-core' ), '', [ 'response' => 403 ] );
	}

	/**
	 * Run a state change.
	 *
	 * @param string         $op  done|new|delete.
	 * @param array<int,int> $ids Ids.
	 * @return string Notice code.
	 */
	private static function apply( string $op, array $ids ): string {
		if ( array() === array_filter( $ids ) ) {
			return 'empty';
		}
		if ( 'delete' === $op ) {
			$n = Callbacks::delete_done( $ids );
		} else {
			$n = Callbacks::set_state( $ids, $op, get_current_user_id() );
		}
		return $n > 0 ? $op : 'none';
	}

	/**
	 * Row action (admin-post).
	 */
	public function handle_row(): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			self::forbid();
		}
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- allow-listed below, nonce checked next.
		$id     = isset( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked next.
		if ( ! in_array( $action, self::ACTIONS, true ) || $id <= 0 || false === wp_verify_nonce( isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '', $action . '_' . $id ) ) {
			self::forbid();
		}
		$op = substr( $action, strlen( 'vx_leads_cb_' ) );
		self::back( self::apply( $op, [ $id ] ), 'done' === $op ? 'new' : 'done' );
	}

	/**
	 * Bulk action (`load-{page}`): runs before any output.
	 */
	public function handle_bulk(): void {
		$bulk = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked below.
		if ( '-1' === $bulk || '' === $bulk ) {
			$bulk = isset( $_POST['action2'] ) ? sanitize_key( wp_unslash( $_POST['action2'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked below.
		}
		if ( ! in_array( $bulk, [ 'vx_done', 'vx_new', 'vx_delete' ], true ) ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			self::forbid();
		}
		if ( false === wp_verify_nonce( isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '', 'bulk-callbacks' ) ) {
			self::forbid();
		}
		$ids = isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ? array_map( 'absint', wp_unslash( $_POST['ids'] ) ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint above.
		$op  = substr( $bulk, 3 );
		self::back( self::apply( $op, array_slice( $ids, 0, 200 ) ), 'done' === $op ? 'new' : 'done' );
	}

	/**
	 * Redirect back to the list with a notice code (never reflected text).
	 *
	 * @param string $notice Code.
	 * @param string $view   View to land on.
	 */
	private static function back( string $notice, string $view ): never {
		wp_safe_redirect(
			add_query_arg(
				[
					'page'      => Callbacks::ADMIN_SLUG,
					'view'      => $view,
					'vx_notice' => $notice,
				],
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			self::forbid();
		}
		$table = new CallbacksTable();
		$table->prepare_items();
		$nc = isset( $_GET['vx_notice'] ) ? sanitize_key( wp_unslash( $_GET['vx_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only code, allow-listed.
		$n  = self::notices();

		echo '<div class="wrap"><div class="vx-wrap"><hr class="wp-header-end"><main class="vx-page">';
		echo Ui::header( __( 'Дзвінки', 'vextra-core' ), __( 'Запити «Передзвоніть мені» з сайту. Зателефонуйте покупцю та натисніть «Виконано» — лічильник біля меню «Заявки» зменшиться.', 'vextra-core' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped helper.
		if ( isset( $n[ $nc ] ) ) {
			echo Ui::notice( $n[ $nc ][0], $n[ $nc ][1] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped helper.
		}
		echo '<section class="vx-card"><div class="vx-card__body vx-leads-list">';
		$table->views();
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '"><input type="hidden" name="page" value="' . esc_attr( Callbacks::ADMIN_SLUG ) . '"><input type="hidden" name="view" value="' . esc_attr( $table->view() ) . '">';
		$table->search_box( __( 'Пошук за ім\'ям або телефоном', 'vextra-core' ), 'vx-callbacks' );
		echo '</form>';
		echo '<form method="post" action="' . esc_url( add_query_arg( 'view', $table->view(), admin_url( 'admin.php?page=' . Callbacks::ADMIN_SLUG ) ) ) . '">';
		$table->display();
		echo '</form></div></section>';
		echo '</main></div></div>';
	}
}
