<?php
/**
 * Generic "not enough stock" messages (TASK-044a fix round 3, SEC-070; Store API part SEC-084, TASK-051a round 3): Woo's cart messages print the
 * exact remaining stock ("залишилось 8"), which would undo the rule that exact stock is public only when low. Above the low-stock threshold (the
 * product's own, else the store's) the message carries no number; at or below it Woo's text with the number stays.
 *
 * Classic cart: Woo filters. Store API (`add-item`, `update-item`, `batch` sub-requests): the exception text is built inside Woo without a filter, so
 * the ERROR answer is rewritten on `rest_request_after_callbacks` (a stock error code whose message holds "(N remaining)").
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Product;

use Vextra\Core\Integrations\WooCommerce\WooCommerce;
use Vextra\Core\Plugin;

final class StockMessages {

	public function register(): void {
		add_filter( 'woocommerce_cart_product_not_enough_stock_message', [ $this, 'filter' ], 20, 3 );
		add_filter( 'woocommerce_cart_product_not_enough_stock_already_in_cart_message', [ $this, 'filter' ], 20, 3 );
		add_filter( 'rest_request_after_callbacks', [ $this, 'store_api' ], 20, 3 );
	}

	/**
	 * Generic text.
	 */
	private function generic(): string {
		return __( 'На складі недостатньо цього товару. Зменште кількість і спробуйте ще раз.', 'vextra-core' );
	}

	/**
	 * Replace the message when the remaining stock is above the low-stock threshold.
	 *
	 * @param mixed $message Woo message.
	 * @param mixed $product Product.
	 * @param mixed $stock   Remaining quantity.
	 * @return mixed
	 */
	public function filter( $message, $product = null, $stock = 0 ) {
		if ( ! $product instanceof \WC_Product ) {
			return $message;
		}
		if ( (int) $stock <= $this->threshold( $product ) ) {
			return $message;
		}
		return $this->generic();
	}

	/**
	 * Remove the exact remaining stock from a Store API stock error when it is above the low-stock threshold of the product.
	 *
	 * @param mixed $response Response or WP_Error.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function store_api( $response, $handler = null, $request = null ) {
		if ( ! $request instanceof \WP_REST_Request || 0 !== strpos( $request->get_route(), '/wc/store/' ) ) {
			return $response;
		}
		$code = '';
		$text = '';
		if ( $response instanceof \WP_Error ) {
			$code = (string) $response->get_error_code();
			$text = $response->get_error_message();
		} elseif ( $response instanceof \WP_REST_Response && $response->get_status() >= 400 && is_array( $response->get_data() ) ) {
			$code = (string) ( $response->get_data()['code'] ?? '' );
			$text = (string) ( $response->get_data()['message'] ?? '' );
		}
		$product = $this->product_of( $request );
		$m       = [];
		$stocky  = false !== strpos( $code, 'stock' ) && 1 === preg_match( '/\([^\d)]*(\d+)[^)]*\)/', $text, $m );
		// `invalid_quantity` (update-item): "maximum quantity allowed in the cart is N"; N is the exact stock when it equals the product's purchase limit.
		if ( ! $stocky && false !== strpos( $code, 'quantity' ) && 1 === preg_match( '/(\d+)\D*$/', $text, $m ) && $product instanceof \WC_Product && $product->managing_stock() && (int) $m[1] === (int) $product->get_max_purchase_quantity() ) {
			$stocky = true;
		}
		if ( '' === $code || ! $stocky ) {
			return $response;
		}
		if ( $product instanceof \WC_Product && (int) $m[1] <= $this->threshold( $product ) ) {
			return $response; // Low stock: the number stays.
		}
		if ( $response instanceof \WP_Error ) {
			return new \WP_Error( $code, $this->generic(), $response->get_error_data() );
		}
		$data            = (array) $response->get_data();
		$data['message'] = $this->generic();
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Product a Store API cart request is about: `id` (add-item) or the cart item `key` (update-item).
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	private function product_of( \WP_REST_Request $request ): ?\WC_Product {
		$id = absint( $request->get_param( 'id' ) );
		if ( $id > 0 && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $id );
			return $product instanceof \WC_Product ? $product : null;
		}
		$key = (string) $request->get_param( 'key' );
		if ( '' !== $key && function_exists( 'WC' ) && WC()->cart instanceof \WC_Cart ) {
			$item = WC()->cart->get_cart_item( $key );
			return isset( $item['data'] ) && $item['data'] instanceof \WC_Product ? $item['data'] : null;
		}
		return null;
	}

	/**
	 * Low-stock threshold of a product (its own, else the store's).
	 *
	 * @param \WC_Product $product Product.
	 */
	private function threshold( \WC_Product $product ): int {
		$own = $product->get_low_stock_amount();
		$woo = Plugin::instance()->integration( 'woocommerce' );
		return '' !== $own && null !== $own ? (int) $own : ( $woo instanceof WooCommerce ? $woo->low_stock_threshold() : 2 );
	}
}
