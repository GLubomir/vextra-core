<?php
/**
 * Custom order statuses of partner forwarding (TASK-074, ADR-009 section 8): `wc-vx-attention`, `wc-vx-shipped`, `wc-vx-refused`.
 *
 * Registered through Woo's own status list (`woocommerce_register_shop_order_post_statuses` + `wc_order_statuses`), so they work with HPOS
 * and the posts table, appear in the list filters (with counts), the edit-screen dropdown and the bulk "change status" menu
 * (Woo handles `mark_<status>` for every status in `wc_get_order_statuses()`). UA labels, RU via the plugin `.po`.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

final class OrderStatuses {

	public const ATTENTION = 'vx-attention';
	public const SHIPPED   = 'vx-shipped';
	public const REFUSED   = 'vx-refused';

	/**
	 * Final Woo statuses (no partner event moves an order away from them, except refused/returned after completed).
	 */
	public const FINAL = [ 'completed', 'cancelled', self::REFUSED, 'refunded' ];

	public function register(): void {
		add_filter( 'woocommerce_register_shop_order_post_statuses', [ $this, 'post_statuses' ] );
		add_filter( 'wc_order_statuses', [ $this, 'order_statuses' ] );
		add_filter( 'woocommerce_reports_order_statuses', [ $this, 'report_statuses' ] );
		if ( is_admin() ) {
			add_filter( 'bulk_actions-edit-shop_order', [ $this, 'bulk_actions' ], 30 );
			add_filter( 'bulk_actions-woocommerce_page_wc-orders', [ $this, 'bulk_actions' ], 30 );
		}
	}

	/**
	 * Labels (UA msgid; RU from the plugin `.po`).
	 *
	 * @return array<string,string> slug => label.
	 */
	public static function labels(): array {
		return [
			self::ATTENTION => __( 'Потребує уваги', 'vextra-core' ),
			self::SHIPPED   => __( 'Відправлено', 'vextra-core' ),
			self::REFUSED   => __( 'Відмова / повернення', 'vextra-core' ),
		];
	}

	/**
	 * Count labels for the list filters.
	 *
	 * @return array<string,array<int|string,mixed>>
	 */
	private static function counts(): array {
		return [
			/* translators: %s: number of orders */
			self::ATTENTION => _n_noop( 'Потребує уваги <span class="count">(%s)</span>', 'Потребує уваги <span class="count">(%s)</span>', 'vextra-core' ),
			/* translators: %s: number of orders */
			self::SHIPPED   => _n_noop( 'Відправлено <span class="count">(%s)</span>', 'Відправлено <span class="count">(%s)</span>', 'vextra-core' ),
			/* translators: %s: number of orders */
			self::REFUSED   => _n_noop( 'Відмова / повернення <span class="count">(%s)</span>', 'Відмова / повернення <span class="count">(%s)</span>', 'vextra-core' ),
		];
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
		$labels = self::labels();
		foreach ( self::counts() as $slug => $count ) {
			$statuses[ 'wc-' . $slug ] = [
				'label'                     => $labels[ $slug ],
				'public'                    => false,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				'label_count'               => $count,
			];
		}
		return $statuses;
	}

	/**
	 * Insert after `processing` (fallback: append).
	 *
	 * @param mixed $statuses `wc-*` => label.
	 * @return mixed
	 */
	public function order_statuses( $statuses ) {
		if ( ! is_array( $statuses ) ) {
			return $statuses;
		}
		$add = [];
		foreach ( self::labels() as $slug => $label ) {
			$add[ 'wc-' . $slug ] = $label;
		}
		$out = [];
		foreach ( $statuses as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'wc-processing' === $key ) {
				$out += $add;
			}
		}
		return $out + $add;
	}

	/**
	 * Legacy reports: shipped orders count as sales.
	 *
	 * @param mixed $statuses Status slugs (no `wc-`), or false.
	 * @return mixed
	 */
	public function report_statuses( $statuses ) {
		if ( is_array( $statuses ) && in_array( 'processing', $statuses, true ) && ! in_array( self::SHIPPED, $statuses, true ) ) {
			$statuses[] = self::SHIPPED;
		}
		return $statuses;
	}

	/**
	 * Bulk "Змінити статус на …" entries.
	 *
	 * @param mixed $actions Bulk actions.
	 * @return mixed
	 */
	public function bulk_actions( $actions ) {
		if ( ! is_array( $actions ) ) {
			return $actions;
		}
		foreach ( self::labels() as $slug => $label ) {
			/* translators: %s: order status label */
			$actions[ 'mark_' . $slug ] = sprintf( __( 'Змінити статус на «%s»', 'vextra-core' ), $label );
		}
		return $actions;
	}
}
