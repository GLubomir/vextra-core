<?php
/**
 * Top-level admin menu «Заявки» (TASK-080b): «Дзвінки» (our list) + «Швидкі замовлення» (link to the Woo orders list filtered by `vx-quick`).
 * ONE shared bubble = new callbacks + quick orders awaiting; computed only inside `admin_menu` (admin requests), 2 cheap queries
 * (an indexed COUNT + Woo's own cached order count). Our assets load on our screens only.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads\Admin;

use Vextra\Core\Admin\Assets;
use Vextra\Core\Leads\Callbacks;
use Vextra\Core\Leads\QuickStatus;

final class Menu {

	private CallbacksPage $page;

	public function __construct( CallbacksPage $page ) {
		$this->page = $page;
	}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
	}

	/**
	 * Orders waiting for the owner («Швидке замовлення»). Woo caches the count.
	 */
	public static function quick_count(): int {
		return function_exists( 'wc_orders_count' ) ? (int) wc_orders_count( QuickStatus::QUICK ) : 0;
	}

	/**
	 * Bubble markup (empty at 0).
	 *
	 * @param int $n Count.
	 */
	public static function bubble( int $n ): string {
		if ( $n <= 0 ) {
			return '';
		}
		return ' <span class="awaiting-mod count-' . $n . '"><span class="pending-count">' . $n . '</span></span>';
	}

	/**
	 * Orders list URL filtered by the quick status (HPOS or legacy posts screen).
	 */
	public static function orders_url(): string {
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		return $hpos ? 'admin.php?page=wc-orders&status=wc-' . QuickStatus::QUICK : 'edit.php?post_status=wc-' . QuickStatus::QUICK . '&post_type=shop_order';
	}

	public function menu(): void {
		if ( ! current_user_can( CallbacksPage::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			return;
		}
		$new   = Callbacks::count_new();
		$quick = self::quick_count();
		$hook  = (string) add_menu_page( __( 'Заявки', 'vextra-core' ), __( 'Заявки', 'vextra-core' ) . self::bubble( $new + $quick ), CallbacksPage::CAP, Callbacks::ADMIN_SLUG, [ $this->page, 'render' ], 'dashicons-phone', 57 );
		add_submenu_page( Callbacks::ADMIN_SLUG, __( 'Дзвінки', 'vextra-core' ), __( 'Дзвінки', 'vextra-core' ) . self::bubble( $new ), CallbacksPage::CAP, Callbacks::ADMIN_SLUG, [ $this->page, 'render' ] );
		add_submenu_page( Callbacks::ADMIN_SLUG, __( 'Швидкі замовлення', 'vextra-core' ), __( 'Швидкі замовлення', 'vextra-core' ) . self::bubble( $quick ), CallbacksPage::CAP, self::orders_url() );
		if ( '' !== $hook ) {
			add_action( 'load-' . $hook, [ $this->page, 'handle_bulk' ] );
		}
	}

	/**
	 * Our stylesheet: the «Дзвінки» page and the order screens (the NP box). The JS is enqueued by the box itself, for eligible orders only.
	 */
	public function enqueue(): void {
		$kind = Assets::kind();
		if ( 'leads' !== $kind && 'order' !== $kind ) {
			return;
		}
		$file = VEXTRA_CORE_DIR . 'assets/admin/leads.css';
		wp_enqueue_style( 'vextra-leads', plugins_url( 'assets/admin/leads.css', VEXTRA_CORE_FILE ), [ 'vextra-admin' ], Assets::ver( $file ) );
	}
}
