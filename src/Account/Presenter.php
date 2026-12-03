<?php
/**
 * Data of the account dashboard and orders list (TASK-052a item 5) for the two theme overrides (`myaccount/dashboard.php`, `myaccount/orders.php`,
 * TASK-052b): arrays only, no HTML, no query in the theme. One `wc_get_orders()` per page (Woo primes the items of the returned orders in the
 * same pass), one post-cache priming for the thumbnails of the first 3 items of every order. Per-request memo only (per-user data, never a
 * persistent cache).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

final class Presenter {

	public const PER_PAGE = 10;
	public const THUMBS   = 3;

	/**
	 * Request memo.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private static array $memo = [];

	/**
	 * Forget the request memo (dev checks measuring cold calls).
	 */
	public static function reset(): void {
		self::$memo = [];
	}

	/**
	 * Dashboard data.
	 *
	 * @param int $user_id User.
	 * @return array<string,mixed> `name`, `orders` (last 3 rows), `order_count`, `address` { has, name, lines[], phone, email }, `wishlist_count`, `urls`.
	 */
	public static function dashboard( int $user_id ): array {
		$memo = 'd' . $user_id;
		if ( isset( self::$memo[ $memo ] ) ) {
			return self::$memo[ $memo ];
		}
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user instanceof \WP_User || ! function_exists( 'wc_get_orders' ) ) {
			return [];
		}
		$result = wc_get_orders( self::query( $user_id, 3, 1 ) );
		$orders = is_object( $result ) && isset( $result->orders ) ? (array) $result->orders : [];
		$total  = is_object( $result ) && isset( $result->total ) ? (int) $result->total : count( $orders );

		$customer = new \WC_Customer( $user_id );
		$name     = trim( (string) $customer->get_billing_first_name() . ' ' . (string) $customer->get_billing_last_name() );
		$lines    = array_values(
			array_filter(
				[
					(string) $customer->get_billing_address_1(),
					(string) $customer->get_billing_address_2(),
					trim( (string) $customer->get_billing_city() . ( '' !== (string) $customer->get_billing_state() ? ', ' . self::state_name( $customer ) : '' ) ),
				],
				static fn( string $line ): bool => '' !== trim( $line, ', ' )
			)
		);

		self::$memo[ $memo ] = [
			'name'           => '' !== trim( (string) $user->first_name ) ? (string) $user->first_name : (string) $user->display_name,
			'orders'         => self::rows( $orders ),
			'order_count'    => $total,
			'address'        => [
				'has'   => array() !== $lines || '' !== (string) $customer->get_billing_phone(),
				'name'  => $name,
				'lines' => $lines,
				'phone' => (string) $customer->get_billing_phone(),
				'email' => (string) $customer->get_billing_email(),
			],
			'wishlist_count' => Wishlist::count( $user_id ),
			'urls'           => self::urls(),
		];
		return self::$memo[ $memo ];
	}

	/**
	 * Orders page data.
	 *
	 * @param int $user_id User.
	 * @param int $page    1-based page.
	 * @return array<string,mixed> `orders` (rows), `total`, `page`, `pages`, `prev_url`, `next_url`, `urls`.
	 */
	public static function orders( int $user_id, int $page = 1 ): array {
		$page = max( 1, $page );
		$memo = 'o' . $user_id . '|' . $page;
		if ( isset( self::$memo[ $memo ] ) ) {
			return self::$memo[ $memo ];
		}
		if ( $user_id <= 0 || ! function_exists( 'wc_get_orders' ) ) {
			return [];
		}
		$result = wc_get_orders( self::query( $user_id, self::PER_PAGE, $page ) );
		$orders = is_object( $result ) && isset( $result->orders ) ? (array) $result->orders : [];
		$total  = is_object( $result ) && isset( $result->total ) ? (int) $result->total : count( $orders );
		$pages  = is_object( $result ) && isset( $result->max_num_pages ) ? (int) $result->max_num_pages : 1;
		$base   = wc_get_endpoint_url( 'orders' );

		self::$memo[ $memo ] = [
			'orders'   => self::rows( $orders ),
			'total'    => $total,
			'page'     => $page,
			'pages'    => max( 1, $pages ),
			'prev_url' => $page > 1 ? wc_get_endpoint_url( 'orders', 2 === $page ? '' : (string) ( $page - 1 ) ) : '',
			'next_url' => $page < $pages ? wc_get_endpoint_url( 'orders', (string) ( $page + 1 ) ) : '',
			'base_url' => $base,
			'urls'     => self::urls(),
		];
		return self::$memo[ $memo ];
	}

	/**
	 * Order rows: id, number, status key + label, total HTML, dates, item count, first 3 thumbnail ids, view URL.
	 *
	 * @param array<int,mixed> $orders Orders.
	 * @return array<int,array<string,mixed>>
	 */
	private static function rows( array $orders ): array {
		$items = [];
		$need  = [];
		foreach ( $orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$list = [];
			$qty  = 0;
			foreach ( $order->get_items() as $item ) {
				if ( ! $item instanceof \WC_Order_Item_Product ) {
					continue;
				}
				$qty += (int) $item->get_quantity();
				if ( count( $list ) < self::THUMBS ) {
					$list[] = [ (int) $item->get_variation_id(), (int) $item->get_product_id() ];
					$need[] = (int) $item->get_variation_id();
					$need[] = (int) $item->get_product_id();
				}
			}
			$items[ (int) $order->get_id() ] = [ $list, $qty, count( $order->get_items() ) ];
		}
		$need = array_values( array_unique( array_filter( $need ) ) );
		if ( array() !== $need ) {
			_prime_post_caches( $need, false, true ); // One pass for the thumbnail meta of every listed item.
		}

		$rows = [];
		foreach ( $orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			[ $list, $qty, $lines ] = $items[ (int) $order->get_id() ] ?? [ [], 0, 0 ];
			$thumbs                 = [];
			foreach ( $list as [ $variation, $product ] ) {
				$thumb = $variation > 0 ? (int) get_post_thumbnail_id( $variation ) : 0;
				if ( $thumb <= 0 && $product > 0 ) {
					$thumb = (int) get_post_thumbnail_id( $product );
				}
				$thumbs[] = $thumb;
			}
			$created = $order->get_date_created();
			$status  = (string) $order->get_status();
			$rows[]  = [
				'id'           => (int) $order->get_id(),
				'number'       => (string) $order->get_order_number(),
				'status'       => $status,
				'status_label' => wc_get_order_status_name( $status ),
				'total_html'   => (string) wc_price( (float) $order->get_total(), [ 'currency' => $order->get_currency() ] ), // Not get_formatted_order_total(): its refund lookup costs 3 queries per page; the order view shows refunds.
				'date'         => $created ? wc_format_datetime( $created ) : '',
				'date_iso'     => $created ? $created->date( 'c' ) : '',
				'item_count'   => $qty,
				'line_count'   => $lines,
				'thumbs'       => $thumbs,
				'more'         => max( 0, $lines - count( $thumbs ) ),
				'view_url'     => (string) $order->get_view_order_url(),
				'can_pay'      => $order->needs_payment(),
				'pay_url'      => $order->needs_payment() ? (string) $order->get_checkout_payment_url() : '',
			];
		}
		// Attachment posts + meta of every thumbnail in ONE pass: the theme renders them with wp_get_attachment_image(), which otherwise reads
		// each attachment post and its meta separately (2 queries per distinct image = the per-order growth QA saw).
		$attachments = array_values( array_unique( array_filter( array_merge( [], ...array_column( $rows, 'thumbs' ) ) ) ) );
		if ( array() !== $attachments ) {
			_prime_post_caches( $attachments, false, true );
		}
		return $rows;
	}

	/**
	 * Query of the customer's orders (real orders only, newest first).
	 *
	 * @param int $user_id User.
	 * @param int $limit   Per page.
	 * @param int $page    Page.
	 * @return array<string,mixed>
	 */
	private static function query( int $user_id, int $limit, int $page ): array {
		return [
			'customer_id' => $user_id,
			'type'        => 'shop_order',
			'status'      => array_values( array_diff( array_keys( wc_get_order_statuses() ), [ 'wc-checkout-draft' ] ) ),
			'limit'       => $limit,
			'page'        => $page,
			'paginate'    => true,
			'orderby'     => 'date',
			'order'       => 'DESC',
		];
	}

	/**
	 * Account URLs of the current language.
	 *
	 * @return array<string,string>
	 */
	private static function urls(): array {
		return [
			'dashboard'    => (string) wc_get_page_permalink( 'myaccount' ),
			'orders'       => (string) wc_get_endpoint_url( 'orders' ),
			'edit_address' => (string) wc_get_endpoint_url( 'edit-address' ),
			'edit_account' => (string) wc_get_endpoint_url( 'edit-account' ),
			'logout'       => (string) wc_logout_url(),
		];
	}

	/**
	 * Name of the billing region.
	 *
	 * @param \WC_Customer $customer Customer.
	 */
	private static function state_name( \WC_Customer $customer ): string {
		$country = (string) $customer->get_billing_country();
		$state   = (string) $customer->get_billing_state();
		$states  = function_exists( 'WC' ) && WC()->countries ? (array) WC()->countries->get_states( $country ) : [];
		return isset( $states[ $state ] ) ? html_entity_decode( (string) $states[ $state ], ENT_QUOTES ) : $state;
	}
}
