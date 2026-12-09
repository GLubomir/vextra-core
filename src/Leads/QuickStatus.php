<?php
/**
 * Custom order status `wc-vx-quick` «Швидке замовлення» (TASK-080a): a one-click order waiting for the owner's call.
 *
 * Same mechanism as `Integrations\Partners\Protovar\OrderStatuses` (Woo's own status list: works with HPOS and the posts table, list filter with
 * count, edit-screen dropdown, bulk menu). It is NOT a paid / processing status: no stock reduction, no forwarding (the partner forwarder listens to
 * `woocommerce_order_status_processing` only), no Woo e-mail. The owner moves it to «В обробці» by hand after entering the delivery.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads;

final class QuickStatus {

	public const QUICK = 'vx-quick';

	public function register(): void {
		add_filter( 'woocommerce_register_shop_order_post_statuses', [ $this, 'post_statuses' ] );
		add_filter( 'wc_order_statuses', [ $this, 'order_statuses' ] );
		add_filter( 'woocommerce_reports_order_statuses', [ $this, 'report_statuses' ] );
		if ( is_admin() ) {
			add_filter( 'bulk_actions-edit-shop_order', [ $this, 'bulk_actions' ], 31 );
			add_filter( 'bulk_actions-woocommerce_page_wc-orders', [ $this, 'bulk_actions' ], 31 );
		}
	}

	/**
	 * Labels (UA msgid; RU via the plugin `.po`).
	 *
	 * @return array<string,string> slug => label.
	 */
	public static function labels(): array {
		return [ self::QUICK => __( 'Швидке замовлення', 'vextra-core' ) ];
	}

	/**
	 * Callback.
	 *
	 * @param mixed $statuses `wc-*` => register_post_status args.
	 * @return mixed
	 */
	public function post_statuses( $statuses ) {
		if ( ! is_array( $statuses ) ) {
			return $statuses;
		}
		$statuses[ 'wc-' . self::QUICK ] = [
			'label'                     => self::labels()[ self::QUICK ],
			'public'                    => false,
			'exclude_from_search'       => false,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			/* translators: %s: number of orders */
			'label_count'               => _n_noop( 'Швидке замовлення <span class="count">(%s)</span>', 'Швидкі замовлення <span class="count">(%s)</span>', 'vextra-core' ),
		];
		return $statuses;
	}

	/**
	 * Put it first (a new lead is the first step of the flow).
	 *
	 * @param mixed $statuses `wc-*` => label.
	 * @return mixed
	 */
	public function order_statuses( $statuses ) {
		if ( ! is_array( $statuses ) ) {
			return $statuses;
		}
		$add = [ 'wc-' . self::QUICK => self::labels()[ self::QUICK ] ];
		$out = [];
		foreach ( $statuses as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'wc-pending' === $key ) {
				$out += $add;
			}
		}
		return $out + $add;
	}

	/**
	 * Legacy reports must not count an unconfirmed lead as a sale.
	 *
	 * @param mixed $statuses Status slugs (no `wc-`), or false.
	 * @return mixed
	 */
	public function report_statuses( $statuses ) {
		if ( is_array( $statuses ) ) {
			return array_values( array_diff( $statuses, [ self::QUICK ] ) );
		}
		return $statuses;
	}

	/**
	 * Bulk "Змінити статус на …" entry.
	 *
	 * @param mixed $actions Bulk actions.
	 * @return mixed
	 */
	public function bulk_actions( $actions ) {
		if ( is_array( $actions ) ) {
			/* translators: %s: order status label */
			$actions[ 'mark_' . self::QUICK ] = sprintf( __( 'Змінити статус на «%s»', 'vextra-core' ), self::labels()[ self::QUICK ] );
		}
		return $actions;
	}
}
