<?php
/**
 * Delivery cost guard (TASK-073a, ADR-009 section 7): the buyer must never be charged for delivery by the shop.
 *
 * - Runtime: `woocommerce_package_rates` keeps only `vx_novaposhta` rates, forces cost 0 / no tax and the localised label;
 *   `woocommerce_cart_calculate_fees` drops every positive fee that is not allow-listed (filter `vextra/np/allowed_fees`, default none; discounts are negative fees and stay).
 * - Order totals (thank-you, e-mails): the 0-cost NP shipping row shows "за тарифами перевізника" ONCE, in the active (order) locale
 *   (TASK-074 QA: Woo e-mail improvements print the method name as `meta` next to the label AND as the value).
 * - Compat rule `delivery-cost-guard` (CLI `wp vextra compat`, admin notice): another zone / enabled non-NP method exists, or an NP instance has cost > 0.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Delivery\NovaPoshta;

final class CostGuard {

	public function register(): void {
		add_filter( 'woocommerce_package_rates', [ $this, 'package_rates' ], 999, 2 );
		add_filter( 'woocommerce_cart_shipping_packages', [ $this, 'packages' ], 20 );
		add_action( 'woocommerce_cart_calculate_fees', [ $this, 'fees' ], 9999 );
		add_filter( 'vextra/core/compat/conflict_rules', [ $this, 'rules' ] );
		add_filter( 'woocommerce_get_order_item_totals', [ $this, 'order_totals' ], 20, 2 );
	}

	/**
	 * Single, localised shipping value for a 0-cost Nova Poshta order.
	 *
	 * @param mixed $totals Rows.
	 * @param mixed $order  Order.
	 * @return mixed
	 */
	public function order_totals( $totals, $order = null ) {
		if ( ! is_array( $totals ) || ! isset( $totals['shipping'] ) || ! is_array( $totals['shipping'] ) || ! $order instanceof \WC_Order ) {
			return $totals;
		}
		if ( ! $order->has_shipping_method( ShippingMethod::ID ) || 0.0 !== (float) $order->get_shipping_total() ) {
			return $totals;
		}
		unset( $totals['shipping']['meta'] );
		$totals['shipping']['value'] = esc_html__( 'за тарифами перевізника', 'vextra-core' );
		return $totals;
	}

	/**
	 * Add the request language to every package (TASK-086 B1): Woo caches calculated rates in the session under a hash of the package, so
	 * without it a UA -> RU switch kept the cached UA label. The key changes the hash only on a language switch (one recalculation); no extra
	 * session write, cookie or request.
	 *
	 * @param mixed $packages Packages.
	 * @return mixed
	 */
	public function packages( $packages ) {
		if ( ! is_array( $packages ) || [] === $packages ) {
			return $packages;
		}
		$pll  = \Vextra\Core\Plugin::instance()->integration( 'polylang' );
		$lang = $pll instanceof \Vextra\Core\Integrations\Polylang\Polylang && $pll->is_ready() ? $pll->request_language() : '';
		if ( '' === $lang ) {
			return $packages;
		}
		foreach ( $packages as $key => $package ) {
			if ( is_array( $package ) ) {
				$packages[ $key ]['vx_lang'] = $lang;
			}
		}
		return $packages;
	}

	/**
	 * Callback.
	 *
	 * @param mixed $rates   Rates by id.
	 * @param mixed $package Package.
	 * @return mixed
	 */
	public function package_rates( $rates, $package = [] ) {
		unset( $package );
		if ( ! is_array( $rates ) ) {
			return $rates;
		}
		$out = [];
		foreach ( $rates as $id => $rate ) {
			if ( ! $rate instanceof \WC_Shipping_Rate ) {
				continue;
			}
			if ( ShippingMethod::ID !== $rate->get_method_id() ) {
				$this->log_once( 'rate-' . $rate->get_method_id(), 'Removed foreign shipping rate ' . $rate->get_method_id() );
				continue;
			}
			$rate->set_cost( '0' );
			$rate->set_taxes( [] );
			$rate->set_label( ShippingMethod::rate_label() );
			$out[ $id ] = $rate;
		}
		return $out;
	}

	/**
	 * Callback.
	 *
	 * @param mixed $cart Cart.
	 */
	public function fees( $cart ): void {
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}
		/**
		 * Fee names allowed to be positive (default none: delivery must not be charged by any fee).
		 *
		 * @param string[] $names Names.
		 */
		$allowed = (array) apply_filters( 'vextra/np/allowed_fees', [] );
		$api     = $cart->fees_api();
		$kept    = [];
		foreach ( $api->get_fees() as $key => $fee ) {
			if ( (float) $fee->amount > 0 && ! in_array( $fee->name, $allowed, true ) ) {
				$this->log_once( 'fee-' . md5( (string) $fee->name ), 'Removed positive fee "' . $fee->name . '"' );
				continue;
			}
			$kept[ $key ] = $fee;
		}
		if ( count( $kept ) !== count( $api->get_fees() ) ) {
			$api->set_fees( $kept );
		}
	}

	/**
	 * Log a message at most once per hour per key.
	 *
	 * @param string $key     Dedupe key.
	 * @param string $message Message.
	 */
	private function log_once( string $key, string $message ): void {
		$flag = 'vx_np_guard_' . substr( md5( $key ), 0, 16 );
		if ( false !== get_transient( $flag ) || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		set_transient( $flag, 1, HOUR_IN_SECONDS );
		wc_get_logger()->warning( 'NP cost guard: ' . $message, [ 'source' => 'vextra-np' ] );
	}

	/**
	 * Callback.
	 *
	 * @param mixed $rules Conflict rules.
	 * @return mixed
	 */
	public function rules( $rules ) {
		if ( ! is_array( $rules ) ) {
			return $rules;
		}
		$rules[] = [
			'id'       => 'delivery-cost-guard',
			'title'    => static fn(): string => __( 'Доставка: окрім Нової Пошти (0 ₴, «за тарифами перевізника») є інші зони чи способи доставки або NP має вартість', 'vextra-core' ),
			'module'   => 'delivery',
			'detector' => fn() => $this->detect(),
			'action'   => 'warn',
			'blocking' => true,
			'fix_hint' => static fn(): string => __( 'Виконайте `wp vextra np apply-config` і видаліть інші зони та способи доставки (flat rate, free shipping, local pickup, плагіни доставки): магазин не бере плату за доставку, її сплачує одержувач перевізнику.', 'vextra-core' ),
			'scope'    => 'settings',
		];
		return $rules;
	}

	/**
	 * Callback.
	 *
	 * @return string|false Detail text when something would charge delivery.
	 */
	private function detect() {
		if ( ! class_exists( '\WC_Shipping_Zones' ) ) {
			return false;
		}
		$ours  = (int) get_option( Config::ZONE_OPTION, 0 );
		$found = [];
		foreach ( \WC_Shipping_Zones::get_zones() as $zone ) {
			if ( (int) $zone['id'] !== $ours ) {
				$found[] = 'zone "' . $zone['zone_name'] . '"';
			}
			foreach ( (array) ( $zone['shipping_methods'] ?? [] ) as $method ) {
				if ( ! $method instanceof \WC_Shipping_Method || 'yes' !== $method->enabled ) {
					continue;
				}
				if ( ShippingMethod::ID !== $method->id ) {
					if ( (int) $zone['id'] === $ours ) {
						$found[] = 'method ' . $method->id . ' in the NP zone';
					}
				} elseif ( (float) $method->get_option( 'cost', 0 ) > 0 ) {
					$found[] = 'NP method with cost > 0';
				}
			}
		}
		$rest = new \WC_Shipping_Zone( 0 );
		foreach ( $rest->get_shipping_methods( true ) as $method ) {
			$found[] = 'enabled method ' . $method->id . ' in "locations not covered"';
		}
		return [] === $found ? false : implode( '; ', array_unique( $found ) );
	}
}
