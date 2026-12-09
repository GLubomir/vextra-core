<?php
/**
 * One-click order (TASK-080a): validate product / variation / quantity and build the `vx-quick` order.
 *
 * The price is ALWAYS the server's (the client sends no price). The order has no shipping line, guest customer, payment method `cod`, no IP.
 * Stock is not reduced here (the status is not paid / on-hold / processing); Woo reduces it when the owner moves the order to «В обробці».
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads;

use Vextra\Core\Support\Log;

final class QuickOrder {

	public const SOURCE      = 'one_click';
	public const CREATED_VIA = 'vextra-one-click';

	/**
	 * Resolve and validate the purchasable line.
	 *
	 * @param int   $product_id   Product id (simple or variable parent).
	 * @param int   $variation_id Variation id (variable only).
	 * @param mixed $qty_raw      Quantity as sent (int or digit string).
	 * @return array{line:\WC_Product,parent:\WC_Product,qty:int}|array{error:string,field:string}
	 */
	public static function resolve( int $product_id, int $variation_id, $qty_raw ): array {
		$bad_product = [
			'error' => 'invalid_product',
			'field' => 'product',
		];
		$parent      = $product_id > 0 ? wc_get_product( $product_id ) : false;
		if ( ! $parent instanceof \WC_Product || 'publish' !== get_post_status( $product_id ) || ! in_array( $parent->get_type(), [ 'simple', 'variable' ], true )
			|| 'hidden' === $parent->get_catalog_visibility() || '' !== (string) get_post_field( 'post_password', $product_id ) ) {
			return $bad_product;
		}

		$line = $parent;
		if ( $parent->is_type( 'variable' ) ) {
			if ( $variation_id <= 0 ) {
				return [
					'error' => 'variation_required',
					'field' => 'product',
				];
			}
			$variation = wc_get_product( $variation_id );
			if ( ! $variation instanceof \WC_Product_Variation || $variation->get_parent_id() !== $product_id || 'publish' !== get_post_status( $variation_id ) || ! $variation->is_purchasable() ) {
				return [
					'error' => 'invalid_variation',
					'field' => 'product',
				];
			}
			$line = $variation;
		} elseif ( ! $parent->is_purchasable() ) {
			return $bad_product;
		}

		if ( ! $line->is_in_stock() || ! $parent->is_in_stock() ) {
			return [
				'error' => 'out_of_stock',
				'field' => 'product',
			];
		}

		$bad_qty = [
			'error' => 'invalid_qty',
			'field' => 'qty',
		];
		if ( is_int( $qty_raw ) ) {
			$qty = $qty_raw;
		} elseif ( is_string( $qty_raw ) && 1 === preg_match( '/^\d{1,3}$/', trim( $qty_raw ) ) ) {
			$qty = (int) trim( $qty_raw );
		} else {
			return $bad_qty;
		}
		$max = max( 1, Config::get( 'max_qty' ) );
		$cap = (int) $line->get_max_purchase_quantity();
		if ( $cap > 0 ) {
			$max = min( $max, $cap );
		}
		if ( $line->is_sold_individually() || $parent->is_sold_individually() ) {
			$max = 1;
		}
		if ( $qty < 1 || $qty > $max ) {
			return $bad_qty;
		}

		return [
			'line'   => $line,
			'parent' => $parent,
			'qty'    => $qty,
		];
	}

	/**
	 * Build the order.
	 *
	 * @param \WC_Product $line   Product or variation.
	 * @param \WC_Product $page_product Parent product (permalink source).
	 * @param int         $qty    Validated quantity.
	 * @param string      $name   Validated buyer name.
	 * @param string      $phone  Normalised phone.
	 * @param string      $lang   `uk` | `ru`.
	 * @return int Order id, 0 on failure.
	 */
	public static function create( \WC_Product $line, \WC_Product $page_product, int $qty, string $name, string $phone, string $lang ): int {
		try {
			$order = wc_create_order(
				[
					'status'      => QuickStatus::QUICK,
					'created_via' => self::CREATED_VIA,
					'customer_id' => 0,
				]
			);
			if ( is_wp_error( $order ) || ! $order instanceof \WC_Order ) {
				return 0;
			}
			$order->add_product( $line, $qty );
			$order->set_billing_first_name( $name );
			$order->set_billing_last_name( '' );
			$order->set_billing_phone( $phone );
			$order->set_customer_ip_address( '' ); // Woo fills it from the request; a lead stores no IP.
			$order->set_customer_user_agent( '' );
			$order->set_payment_method( 'cod' );
			$title = self::cod_title();
			if ( '' !== $title ) {
				$order->set_payment_method_title( $title );
			}
			$order->update_meta_data( '_vx_source', self::SOURCE );
			$order->update_meta_data( '_vx_lead_lang', $lang );
			$order->update_meta_data( '_vx_lead_page', (string) get_permalink( $page_product->get_id() ) );
			$order->calculate_totals();
			$order->add_order_note( 'Швидке замовлення зі сторінки товару. Очікує дзвінка.' );
			$order->save();
			return (int) $order->get_id();
		} catch ( \Throwable $e ) {
			Log::warning( 'Quick order failed: ' . get_class( $e ), [], 'leads' );
			return 0;
		}
	}

	/**
	 * Title of the COD gateway (empty when not available).
	 */
	private static function cod_title(): string {
		if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->payment_gateways() ) {
			return '';
		}
		$all = WC()->payment_gateways()->payment_gateways();
		return isset( $all['cod'] ) ? wp_strip_all_tags( (string) $all['cod']->get_title() ) : '';
	}
}
