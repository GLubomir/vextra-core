<?php
/**
 * Order -> Protovar `POST /orders` payload (TASK-074, ADR-009 section 8). No HTTP, no writes.
 *
 * `lines()` reads the order items + product partner ids; `build()` maps the order to the payload and returns the problems that block
 * sending (UA reasons). `cod_sum` = product lines incl. tax, after discounts and refunds, integer UAH, round half up; shipping is NEVER added.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Checkout\BuyerName;
use Vextra\Core\Checkout\Phone;
use Vextra\Core\Delivery\NovaPoshta\StoreApi;
use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Multilang\StockSync;
use Vextra\Core\Plugin;

final class OrderPayload {

	public const CARRIER     = 'Нова Пошта';
	public const KIND        = 'drop';
	public const MAX_COMMENT = 500;

	/**
	 * Order lines with partner ids.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<int,array{item_id:int,name:string,product_id:int,partner_id:int,qty:int,total:float,missing:bool,alt_ids:array<int,int>}>
	 *         `partner_id` 0 = not a Protovar product, -1 = Protovar variation without a resolvable offer id (blocks: «Потребує уваги»);
	 *         `missing` = the product no longer exists; `alt_ids` = every offer id collapsed into the variation (TASK-077 re-election).
	 */
	public static function lines( \WC_Order $order ): array {
		$out = [];
		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$qty   = (int) $item->get_quantity() + (int) $order->get_qty_refunded_for_item( (int) $item_id ); // Refunded qty is negative.
			$total = (float) $item->get_total() + (float) $item->get_total_tax() - (float) $order->get_total_refunded_for_item( (int) $item_id );
			if ( $qty <= 0 ) {
				continue;
			}
			$product = $item->get_product();
			$out[]   = [
				'item_id'    => (int) $item_id,
				'name'       => (string) $item->get_name(),
				'product_id' => (int) $item->get_product_id(),
				'partner_id' => $product instanceof \WC_Product ? self::partner_id( $product ) : 0,
				'qty'        => $qty,
				'total'      => max( 0.0, $total ),
				'missing'    => ! $product instanceof \WC_Product,
				'alt_ids'    => $product instanceof \WC_Product ? self::alt_ids( $product ) : [],
			];
		}
		return $out;
	}

	/**
	 * Protovar offer id of a product (`_vx_partner_id` = `protovar:<id>`; a variation uses its own winner id, TASK-077, else its parent; a
	 * Protovar variation with neither = -1). The RU twin carries only
	 * `_vx_partner = protovar` (TASK-072): its id is read from the UA translation (Polylang adapter). 0 = none.
	 *
	 * @param \WC_Product $product Product.
	 */
	public static function partner_id( \WC_Product $product ): int {
		if ( $product->get_parent_id() > 0 ) {
			$own = self::parse_partner_id( (string) $product->get_meta( ProductBuilder::META_ID, true ) );
			if ( $own > 0 ) {
				return $own; // TASK-077: the variation's winner offer.
			}
			$parent = wc_get_product( $product->get_parent_id() );
			if ( ! $parent instanceof \WC_Product ) {
				return 0;
			}
			$fallback = self::partner_id( $parent );
			if ( $fallback <= 0 && ProductBuilder::PARTNER === (string) $parent->get_meta( ProductBuilder::META_PARTNER, true ) ) {
				EventLog::add( 'warning', 'order', 'Варіація #' . $product->get_id() . ' товару Protovar без id пропозиції: потребує уваги.', [ 'product' => $parent->get_id() ] );
				return -1;
			}
			if ( $fallback > 0 ) {
				EventLog::add( 'warning', 'order', 'Варіація #' . $product->get_id() . ' без id пропозиції: взято id батьківського товару.', [ 'product' => $parent->get_id() ] );
			}
			return $fallback;
		}
		$raw = (string) $product->get_meta( ProductBuilder::META_ID, true );
		if ( '' === $raw && ProductBuilder::PARTNER === (string) $product->get_meta( ProductBuilder::META_PARTNER, true ) ) {
			$pll = Plugin::instance()->integration( 'polylang' );
			if ( $pll instanceof Polylang && $pll->is_ready() ) {
				$ua  = $pll->translate_post( $product->get_id(), $pll->default_language() );
				$tw  = $ua > 0 && $ua !== $product->get_id() ? wc_get_product( $ua ) : null;
				$raw = $tw instanceof \WC_Product ? (string) $tw->get_meta( ProductBuilder::META_ID, true ) : '';
			}
		}
		return self::parse_partner_id( $raw );
	}

	/**
	 * Every offer id mapped to a Protovar variation (`_vx_partner_ids` of the UA variation; a RU variation reads its UA twin). [] = none.
	 *
	 * @param \WC_Product $product Product / variation.
	 * @return array<int,int>
	 */
	public static function alt_ids( \WC_Product $product ): array {
		if ( $product->get_parent_id() <= 0 ) {
			return [];
		}
		$raw = (string) $product->get_meta( ProductBuilder::META_IDS, true );
		if ( '' === $raw ) {
			$pll = Plugin::instance()->integration( 'polylang' );
			if ( $pll instanceof Polylang && $pll->is_ready() ) {
				foreach ( ( new StockSync( $pll ) )->variation_twins( $product ) as $tid ) {
					$t = wc_get_product( $tid );
					if ( $t instanceof \WC_Product && '' !== (string) $t->get_meta( ProductBuilder::META_IDS, true ) ) {
						$raw = (string) $t->get_meta( ProductBuilder::META_IDS, true );
						break;
					}
				}
			}
		}
		$out = [];
		foreach ( VariableBuilder::ids( $raw ) as $id ) {
			$n = self::parse_partner_id( ProductBuilder::PARTNER . ':' . $id );
			if ( $n > 0 ) {
				$out[] = $n;
			}
		}
		return $out;
	}

	/**
	 * `protovar:123` -> 123, anything else 0.
	 *
	 * @param string $raw Meta value.
	 */
	public static function parse_partner_id( string $raw ): int {
		return 1 === preg_match( '/^protovar:([1-9][0-9]{0,11})$/', trim( $raw ), $m ) ? (int) $m[1] : 0;
	}

	/**
	 * Integer UAH, round half up.
	 *
	 * @param array<int,array{total:float}> $lines Lines.
	 */
	public static function cod_sum( array $lines ): int {
		$sum = 0.0;
		foreach ( $lines as $line ) {
			$sum += (float) $line['total'];
		}
		return (int) round( round( $sum, 2 ), 0, PHP_ROUND_HALF_UP );
	}

	/**
	 * Build the payload from Protovar-only lines.
	 *
	 * @param \WC_Order                                            $order Order.
	 * @param array<int,array{partner_id:int,qty:int,total:float}> $lines Protovar lines (`lines()` filtered by the caller).
	 * @return array{payload:array<string,mixed>,errors:array<int,string>}
	 */
	public static function build( \WC_Order $order, array $lines ): array {
		$errors = [];

		$first = trim( (string) $order->get_shipping_first_name() );
		$last  = trim( (string) $order->get_shipping_last_name() );
		if ( '' === $first . $last ) {
			$first = trim( (string) $order->get_billing_first_name() );
			$last  = trim( (string) $order->get_billing_last_name() );
		}
		$name = trim( preg_replace( '/\s+/u', ' ', $last . ' ' . $first ) ?? '' );
		if ( ! BuyerName::is_valid( $first, $last ) ) {
			$errors[] = 'ім\'я покупця має містити прізвище та ім\'я (≥ 2 слова)';
		}

		$raw_phone = trim( (string) $order->get_shipping_phone() );
		if ( '' === $raw_phone ) {
			$raw_phone = trim( (string) $order->get_billing_phone() );
		}
		$phone = Phone::normalise( $raw_phone );
		if ( null === $phone ) {
			$errors[] = 'телефон покупця не у форматі +380XXXXXXXXX';
		}

		$city   = trim( (string) $order->get_meta( StoreApi::META_CITY, true ) );
		$branch = trim( (string) $order->get_meta( StoreApi::META_WH, true ) );
		if ( '' === $city || '' === $branch ) {
			$errors[] = 'не вибрано місто / відділення Нової Пошти';
		}

		$items = [];
		foreach ( $lines as $line ) {
			$id = (int) $line['partner_id'];
			if ( $id <= 0 ) {
				continue;
			}
			$items[ $id ] = [
				'id'  => $id,
				'qty' => (int) ( $items[ $id ]['qty'] ?? 0 ) + (int) $line['qty'],
			];
		}
		if ( array() === $items ) {
			$errors[] = 'немає товарів Protovar';
		}

		$comment = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $order->get_customer_note() ) ) ?? '' );
		if ( mb_strlen( $comment ) > self::MAX_COMMENT ) {
			$comment = mb_substr( $comment, 0, self::MAX_COMMENT );
		}

		$payload = [
			'external_id' => 'VX-' . $order->get_id(),
			'buyer_name'  => $name,
			'buyer_phone' => (string) $phone,
			'carrier'     => self::CARRIER,
			'city'        => $city,
			'branch'      => $branch,
			'items'       => array_values( $items ),
			'kind'        => self::KIND,
			'cod_sum'     => self::cod_sum( $lines ),
		];
		if ( '' !== $comment ) {
			$payload['comment'] = $comment;
		}

		return [
			'payload' => $payload,
			'errors'  => $errors,
		];
	}
}
