<?php
/**
 * Selling price engine (ADR-009 section 5). Partner-agnostic: input = a drop (cost) price, output = an integer UAH price ending in 9.
 *
 * Tiers (default): [0,200) +120 UAH, [200,500) 45 %, [500,1500) 30 %, [1500,5000) 22 %, [5000,inf) 13 %.
 * Smoothing: markup of tier k>1 is never below the markup of the previous tier at its upper bound (no price drops at a boundary).
 * Floor: price >= drop + 1. Rounding: smallest integer >= raw with last digit 9.
 * Overrides (no tiers, no smoothing): product meta `_vx_price_override_type|value` > deepest category override > tiers.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Pricing;

use Vextra\Core\Catalog\TermPair;

final class Engine {

	public const META_TYPE  = '_vx_price_override_type';
	public const META_VALUE = '_vx_price_override_value';
	private const MAX_DROP  = 1000000000.0;

	/**
	 * Compute the selling price.
	 *
	 * @param float          $drop       Drop (cost) price, > 0.
	 * @param int|null       $product_id Product id for overrides (null = tiers only, e.g. preview).
	 * @param Rules|null     $rules      Rules (saved rules when null).
	 * @param array<int,int> $term_ids   Categories for a preview without a product (ignored when a product id is given).
	 * @return array{price:int,markup:float,source:string,rule:string}|\WP_Error source = tiers|category|product.
	 */
	public static function price( float $drop, ?int $product_id = null, ?Rules $rules = null, array $term_ids = [] ): array|\WP_Error {
		if ( ! is_finite( $drop ) || $drop <= 0 || $drop > self::MAX_DROP ) {
			return new \WP_Error( 'vx_price_invalid', 'Дроп-ціна має бути числом більшим за 0.' );
		}
		$rules ??= Rules::load();

		if ( null !== $product_id && $product_id > 0 ) {
			$ov = self::product_override( $product_id );
			if ( null !== $ov ) {
				return self::finish( $drop, self::override_markup( $drop, $ov ), 'product', 'product ' . $ov['type'] . ' ' . self::num( $ov['value'] ) );
			}
			$product  = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;
			$term_ids = $product instanceof \WC_Product ? array_map( 'intval', $product->get_category_ids() ) : [];
		}
		if ( array() !== $term_ids ) {
			$cat = self::category_override( $term_ids, $rules );
			if ( null !== $cat ) {
				return self::finish( $drop, self::override_markup( $drop, $cat['override'] ), 'category', 'category ' . $cat['term'] . ' ' . $cat['override']['type'] . ' ' . self::num( $cat['override']['value'] ) );
			}
		}

		$tiers = $rules->tiers();
		$floor = 0.0; // Smoothing floor S(k-1).
		$last  = count( $tiers ) - 1;
		foreach ( $tiers as $i => $t ) {
			$upper = $t['to'];
			if ( null === $upper || $drop < $upper || $i === $last ) {
				$m = self::tier_markup( $t, $drop );
				if ( $i > 0 ) {
					$m = max( $m, $floor );
				}
				return self::finish( $drop, $m, 'tiers', 'tier ' . ( $i + 1 ) );
			}
			$s     = self::tier_markup( $t, $upper );
			$floor = $i > 0 ? max( $s, $floor ) : $s;
		}
		return new \WP_Error( 'vx_price_no_tier', 'Немає діапазону для ціни.' ); // Unreachable with valid rules.
	}

	/**
	 * Markup of one tier or override at a drop price.
	 *
	 * @param array{type:string,value:float} $o Rule.
	 * @param float                          $d Drop.
	 */
	private static function tier_markup( array $o, float $d ): float {
		return 'percent' === $o['type'] ? $d * $o['value'] / 100 : $o['value'];
	}

	/**
	 * Override markup.
	 *
	 * @param float                          $d  Drop.
	 * @param array{type:string,value:float} $ov Override.
	 */
	private static function override_markup( float $d, array $ov ): float {
		return self::tier_markup( $ov, $d );
	}

	/**
	 * Floor + round-to-9.
	 *
	 * @param float  $drop   Drop.
	 * @param float  $markup Raw markup.
	 * @param string $source Source.
	 * @param string $rule   Rule label.
	 * @return array{price:int,markup:float,source:string,rule:string}
	 */
	private static function finish( float $drop, float $markup, string $source, string $rule ): array {
		$raw = round( $drop + $markup, 2 );
		$raw = max( $raw, $drop + 1 );
		$n   = (int) ceil( $raw );
		$n  += ( 9 - $n % 10 + 10 ) % 10;
		return [
			'price'  => $n,
			'markup' => round( $markup, 2 ),
			'source' => $source,
			'rule'   => $rule,
		];
	}

	/**
	 * Per-product override from the meta (CRUD), or null.
	 *
	 * @param int $product_id Product id.
	 * @return array{type:string,value:float}|null
	 */
	private static function product_override( int $product_id ): ?array {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}
		$type  = (string) $product->get_meta( self::META_TYPE, true );
		$value = $product->get_meta( self::META_VALUE, true );
		if ( ! in_array( $type, [ 'fixed', 'percent' ], true ) || ! is_numeric( $value ) || (float) $value < 0 ) {
			return null;
		}
		return [
			'type'  => $type,
			'value' => (float) $value,
		];
	}

	/**
	 * Deepest category override among the given categories (nearest ancestor with an override per category); ties: lowest term id.
	 * Terms are mapped to their UA source first (RU twins resolve the UA override).
	 *
	 * @param array<int,int> $term_ids Assigned `product_cat` term ids.
	 * @param Rules          $rules    Rules.
	 * @return array{term:int,override:array{type:string,value:float}}|null
	 */
	private static function category_override( array $term_ids, Rules $rules ): ?array {
		$overrides = $rules->categories();
		if ( array() === $overrides ) {
			return null;
		}
		$best = null;
		foreach ( array_unique( array_map( 'intval', $term_ids ) ) as $term_id ) {
			$term_id = TermPair::source( $term_id );
			$chain   = array_merge( [ $term_id ], array_map( 'intval', get_ancestors( $term_id, 'product_cat', 'taxonomy' ) ) );
			foreach ( $chain as $holder ) {
				if ( ! isset( $overrides[ $holder ] ) ) {
					continue;
				}
				$depth = count( get_ancestors( $holder, 'product_cat', 'taxonomy' ) );
				if ( null === $best || $depth > $best['depth'] || ( $depth === $best['depth'] && $holder < $best['term'] ) ) {
					$best = [
						'term'     => $holder,
						'depth'    => $depth,
						'override' => $overrides[ $holder ],
					];
				}
				break; // Nearest holder on this chain.
			}
		}
		return null === $best ? null : [
			'term'     => $best['term'],
			'override' => $best['override'],
		];
	}

	private static function num( float $v ): string {
		return rtrim( rtrim( number_format( $v, 2, '.', '' ), '0' ), '.' );
	}
}
