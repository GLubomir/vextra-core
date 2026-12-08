<?php
/**
 * Admin actions on forwarded orders (TASK-074): "Відправити повторно" (`vx_pv_resend`) and "Скасувати в Protovar" (`vx_pv_cancel`) via
 * admin-post, plus the "Protovar" meta box on the order edit screen (HPOS + legacy). Each action: `manage_woocommerce` first, then a
 * per-order nonce `vx_pv_<action>_<order id>` (403 on failure), order must be a real `shop_order` with Protovar items; redirect only to
 * fixed targets (`wp_safe_redirect`). Meta box links are nonce URLs (the edit screen is itself a form, nested forms are not allowed).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Admin\Ui;
use Vextra\Core\Integrations\Partners\Admin\ProtovarPage;
use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Partners\Protovar\Emails\ShippedEmail;

final class OrderActions {

	public const CAP     = 'manage_woocommerce';
	public const NOTICES = [
		'resent'        => [ 'success', 'Замовлення поставлено в чергу на повторне відправлення в Protovar.' ],
		'resend_has_id' => [ 'error', 'Замовлення вже створене в Protovar — повторне відправлення заборонене.' ],
		'resend_done'   => [ 'warning', 'Замовлення вже пройшло dry_run — повторне відправлення не потрібне.' ],
		'resend_state'  => [ 'error', 'Повторно відправити можна лише замовлення «Потребує уваги» (або в обробці з помилкою).' ],
		'cancelled'     => [ 'success', 'Замовлення скасовано в Protovar.' ],
		'cancel_ttn'    => [ 'error', 'Скасування неможливе: Protovar уже створив ТТН.' ],
		'cancel_final'  => [ 'error', 'Скасування неможливе: замовлення вже в фінальному статусі.' ],
		'cancel_no_id'  => [ 'error', 'Скасування неможливе: замовлення не створене в Protovar (dry_run або не відправлене).' ],
		'cancel_failed' => [ 'error', 'Protovar не скасував замовлення — деталі в Журналі.' ],
		'not_partner'   => [ 'error', 'Це не замовлення з товарами Protovar.' ],
		'busy'          => [ 'warning', 'Замовлення зараз обробляється — спробуйте за хвилину.' ],
	];

	/**
	 * Client.
	 *
	 * @var Client
	 */
	private Client $client;

	public function __construct( ?Client $client = null ) {
		$this->client = $client ?? new Client();
	}

	public function register(): void {
		add_action( 'admin_post_vx_pv_resend', [ $this, 'handle_resend' ] );
		add_action( 'admin_post_vx_pv_cancel', [ $this, 'handle_cancel' ] );
		add_action( 'add_meta_boxes', [ $this, 'meta_box' ], 30 );
		add_action( 'admin_notices', [ $this, 'notice' ] );
	}

	/**
	 * Nonce action URL (GET, admin-post).
	 *
	 * @param string $action resend|cancel.
	 * @param int    $order_id Order id.
	 * @param string $back     order|tab.
	 */
	public static function action_url( string $action, int $order_id, string $back ): string {
		return wp_nonce_url(
			add_query_arg(
				[
					'action'   => 'vx_pv_' . $action,
					'order_id' => $order_id,
					'back'     => 'tab' === $back ? 'tab' : 'order',
				],
				admin_url( 'admin-post.php' )
			),
			'vx_pv_' . $action . '_' . $order_id
		);
	}

	/**
	 * Capability, order id, nonce, Protovar order. Dies 403 on failure.
	 *
	 * @param string $action resend|cancel.
	 */
	private function guard( string $action ): \WC_Order {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			wp_die( esc_html__( 'Недостатньо прав.', 'vextra-core' ), '', [ 'response' => 403 ] );
		}
		$order_id = isset( $_REQUEST['order_id'] ) ? absint( wp_unslash( $_REQUEST['order_id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified right below with the id inside the action.
		check_admin_referer( 'vx_pv_' . $action . '_' . $order_id ); // 403 on failure.
		$order = $order_id > 0 ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof \WC_Order || $order instanceof \WC_Order_Refund || 'shop_order' !== $order->get_type() ) {
			wp_die( esc_html__( 'Замовлення не знайдено.', 'vextra-core' ), '', [ 'response' => 404 ] );
		}
		return $order;
	}

	private static function is_partner_order( \WC_Order $order ): bool {
		foreach ( OrderPayload::lines( $order ) as $line ) {
			if ( $line['partner_id'] > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Back to a fixed target.
	 *
	 * @param \WC_Order $order  Order.
	 * @param string    $notice Notice code.
	 */
	private function back( \WC_Order $order, string $notice ): never {
		$back = isset( $_REQUEST['back'] ) && 'tab' === sanitize_key( wp_unslash( $_REQUEST['back'] ) ) ? 'tab' : 'order'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked in guard().
		$url  = 'tab' === $back
			? add_query_arg(
				[
					'page' => ProtovarPage::SLUG,
					'tab'  => 'orders',
				],
				admin_url( 'admin.php' )
			)
			: $order->get_edit_order_url();
		wp_safe_redirect( add_query_arg( 'vx_pv_notice', $notice, $url ) );
		exit;
	}

	public function handle_resend(): void {
		$order = $this->guard( 'resend' );
		if ( ! self::is_partner_order( $order ) ) {
			$this->back( $order, 'not_partner' );
		}
		if ( '' !== (string) $order->get_meta( StatusMapper::META_ORDER_ID, true ) ) {
			$this->back( $order, 'resend_has_id' );
		}
		if ( '' !== (string) $order->get_meta( StatusMapper::META_DRY_RUN_AT, true ) ) {
			$this->back( $order, 'resend_done' );
		}
		$status = $order->get_status();
		if ( ! ( OrderStatuses::ATTENTION === $status || ( 'processing' === $status && '' !== (string) $order->get_meta( StatusMapper::META_ERROR, true ) ) ) ) {
			$this->back( $order, 'resend_state' );
		}
		$order->delete_meta_data( StatusMapper::META_ERROR );
		$user = get_current_user_id();
		if ( 'processing' === $status ) {
			$order->add_order_note( 'Protovar: повторне відправлення (користувач #' . $user . ').' );
			$order->save();
			OrderForwarder::enqueue( $order->get_id() );
		} else {
			// -> processing fires woocommerce_order_status_processing = the normal (idempotent) forward path.
			$order->update_status( 'processing', 'Protovar: повторне відправлення (користувач #' . $user . ').' );
			OrderForwarder::enqueue( $order->get_id() );
		}
		EventLog::add(
			'info',
			'order',
			'Повторне відправлення',
			[
				'order' => $order->get_id(),
				'user'  => $user,
			]
		);
		$this->back( $order, 'resent' );
	}

	public function handle_cancel(): void {
		$order = $this->guard( 'cancel' );
		if ( ! self::is_partner_order( $order ) ) {
			$this->back( $order, 'not_partner' );
		}
		$pid = (string) $order->get_meta( StatusMapper::META_ORDER_ID, true );
		if ( '' === $pid ) {
			$this->back( $order, 'cancel_no_id' );
		}
		$state = self::cancel_block( $order );
		if ( '' !== $state ) {
			$this->back( $order, $state );
		}
		global $wpdb;
		$lock = OrderForwarder::lock_name( $order->get_id() );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- named lock.
			$this->back( $order, 'busy' );
		}
		$user = get_current_user_id();
		try {
			// SEC-133: re-check the state server-side under the lock (a webhook may have added a TTN / final status meanwhile).
			$fresh = wc_get_order( $order->get_id() );
			$order = $fresh instanceof \WC_Order ? $fresh : $order;
			$state = self::cancel_block( $order );
			$res   = '' === $state ? $this->client->cancel_order( $pid ) : null;
			if ( null === $res ) {
				$notice = $state;
			} elseif ( is_wp_error( $res ) ) {
				EventLog::add(
					'error',
					'order',
					'Скасування в Protovar не вдалося',
					[
						'order' => $order->get_id(),
						'code'  => $res->get_error_code(),
						'user'  => $user,
					]
				);
				$order->add_order_note( esc_html( 'Protovar: скасування не вдалося — ' . OrderForwarder::safe_text( $res->get_error_message() ) ) );
				$order->save();
				$notice = 'cancel_failed';
			} else {
				$fresh = wc_get_order( $order->get_id() );
				$order = $fresh instanceof \WC_Order ? $fresh : $order;
				$order->update_meta_data( StatusMapper::META_STATUS, 'cancelled' );
				$order->update_status( 'cancelled', 'Protovar: замовлення скасовано адміністратором (користувач #' . $user . ').' );
				EventLog::add(
					'info',
					'order',
					'Скасовано в Protovar',
					[
						'order'         => $order->get_id(),
						'partner_order' => $pid,
						'user'          => $user,
					]
				);
				$notice = 'cancelled';
			}
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- named lock.
		}
		$this->back( $order, $notice );
	}

	/**
	 * Why a cancel is not allowed ('' = allowed): TTN exists or the order is final.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function cancel_block( \WC_Order $order ): string {
		if ( '' !== (string) $order->get_meta( StatusMapper::META_TTN, true ) ) {
			return 'cancel_ttn';
		}
		return in_array( $order->get_status(), OrderStatuses::FINAL, true ) ? 'cancel_final' : '';
	}

	public function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only, allow-listed.
		$code = isset( $_GET['vx_pv_notice'] ) ? sanitize_key( wp_unslash( $_GET['vx_pv_notice'] ) ) : '';
		if ( ! isset( self::NOTICES[ $code ] ) || ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			return;
		}
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( self::NOTICES[ $code ][0] ), esc_html( self::NOTICES[ $code ][1] ) );
	}

	public function meta_box(): void {
		$screens = [ 'shop_order' ];
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box( 'vx-protovar-order', 'Protovar', [ $this, 'render_box' ], $screen, 'side', 'default' );
		}
	}

	/**
	 * Meta box.
	 *
	 * @param mixed $post_or_order WP_Post (legacy) or WC_Order (HPOS).
	 */
	public function render_box( $post_or_order ): void {
		$order = $post_or_order instanceof \WC_Order ? $post_or_order : wc_get_order( $post_or_order instanceof \WP_Post ? $post_or_order->ID : 0 );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( ! self::is_partner_order( $order ) ) {
			echo '<p>' . esc_html__( 'Немає товарів Protovar.', 'vextra-core' ) . '</p>';
			return;
		}
		self::render_state( $order, 'order' );
	}

	/**
	 * State + action links (meta box and tab).
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $back  order|tab.
	 */
	public static function render_state( \WC_Order $order, string $back ): void {
		$pid    = (string) $order->get_meta( StatusMapper::META_ORDER_ID, true );
		$pstat  = (string) $order->get_meta( StatusMapper::META_STATUS, true );
		$ttn    = (string) $order->get_meta( StatusMapper::META_TTN, true );
		$error  = (string) $order->get_meta( StatusMapper::META_ERROR, true );
		$status = $order->get_status();
		$id     = (int) $order->get_id();

		if ( 'order' === $back ) {
			echo '<div class="vx-admin vx-protovar-box"><dl class="vx-dl vx-dl--compact">';
			echo '<div><dt>' . esc_html__( 'Режим', 'vextra-core' ) . '</dt><dd><code class="vx-code">' . esc_html( Mode::get() ) . '</code> ' . esc_html( Ui::mode_label( Mode::get() ) ) . '</dd></div>';
			echo '<div><dt>' . esc_html__( 'Статус у Protovar', 'vextra-core' ) . '</dt><dd>' . Ui::partner_status_badge( $pstat ) . '</dd></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped helper.
			echo '<div><dt>' . esc_html__( '№ у Protovar', 'vextra-core' ) . '</dt><dd>' . esc_html( '' !== $pid ? $pid : '—' ) . '</dd></div>';
			echo '<div><dt>' . esc_html__( 'ТТН', 'vextra-core' ) . '</dt><dd>';
			if ( '' !== $ttn ) {
				echo '<a class="vx-link" href="' . esc_url( ShippedEmail::tracking_url( $ttn ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $ttn ) . '</a>';
			} else {
				echo '—';
			}
			echo '</dd></div></dl>';
			if ( '' !== $error ) {
				echo Ui::notice( 'error', $error ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped helper.
			}
		} else {
			echo '<div class="vx-row">';
		}

		$can_resend = '' === $pid && '' === (string) $order->get_meta( StatusMapper::META_DRY_RUN_AT, true )
			&& ( OrderStatuses::ATTENTION === $status || ( 'processing' === $status && '' !== $error ) );
		$can_cancel = '' !== $pid && '' === $ttn && ! in_array( $status, OrderStatuses::FINAL, true );
		$btn        = 'vx-btn vx-btn--secondary vx-btn--sm';

		if ( 'order' === $back ) {
			echo '<div class="vx-row">';
		}
		if ( $can_resend ) {
			echo '<a class="' . esc_attr( $btn ) . '" href="' . esc_url( self::action_url( 'resend', $id, $back ) ) . '" aria-label="' . esc_attr( sprintf( 'Відправити повторно замовлення №%d', $id ) ) . '">' . esc_html__( 'Повторити', 'vextra-core' ) . '</a>';
		}
		if ( $can_cancel ) {
			echo '<a class="' . esc_attr( $btn . ' vx-btn--danger' ) . '" href="' . esc_url( self::action_url( 'cancel', $id, $back ) ) . '" data-vx-confirm="' . esc_attr__( 'Скасувати замовлення в Protovar?', 'vextra-core' ) . '" aria-label="' . esc_attr( sprintf( 'Скасувати в Protovar замовлення №%d', $id ) ) . '">' . esc_html__( 'Скасувати', 'vextra-core' ) . '</a>';
		} elseif ( '' === $pid ) {
			if ( 'order' === $back ) {
				echo '<button type="button" class="' . esc_attr( $btn ) . '" disabled title="' . esc_attr__( 'Замовлення не створене в Protovar (dry_run / не відправлене) — скасовувати нічого.', 'vextra-core' ) . '">' . esc_html__( 'Скасувати в Protovar', 'vextra-core' ) . '</button>';
			}
		} elseif ( '' !== $ttn ) {
			echo '<span class="vx-hint">' . esc_html__( 'ТТН створено — скасування неможливе.', 'vextra-core' ) . '</span>';
		}
		echo '</div>';
		if ( 'order' === $back ) {
			echo '</div>';
		}
	}
}
