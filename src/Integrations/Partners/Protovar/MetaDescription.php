<?php
/**
 * Meta description of partner products (TASK-072, Architect resolution of the SEO review BLOCK): the Rank Math product template is
 * `%excerpt%`, which falls back to the feed text shared by every shop. For products with `_vx_partner` and no manual Rank Math
 * description this filter (runs after `Seo\Templates`) returns a template WITHOUT feed text:
 * UA "{name} — купити за {price} ₴ в інтернет-магазині {store}. Доставка Новою Поштою, оплата при отриманні."
 * RU "{name} — купить за {price} ₴ в интернет-магазине {store}. Доставка Новой Почтой, оплата при получении."
 * Out of stock: "немає в наявності" / "нет в наличии" instead of the price. Nothing is written to the database.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Integrations\RankMath\RankMath;

final class MetaDescription {

	private const T = [
		'uk' => [
			'price' => '%1$s — купити за %2$s ₴ в інтернет-магазині %3$s. Доставка Новою Поштою, оплата при отриманні.',
			'oos'   => '%1$s — немає в наявності в інтернет-магазині %3$s. Доставка Новою Поштою, оплата при отриманні.',
		],
		'ru' => [
			'price' => '%1$s — купить за %2$s ₴ в интернет-магазине %3$s. Доставка Новой Почтой, оплата при получении.',
			'oos'   => '%1$s — нет в наличии в интернет-магазине %3$s. Доставка Новой Почтой, оплата при получении.',
		],
	];

	/**
	 * Rank Math adapter.
	 *
	 * @var RankMath
	 */
	private RankMath $rank_math;

	/**
	 * Polylang adapter (null = default strings).
	 *
	 * @var Polylang|null
	 */
	private ?Polylang $pll;

	public function __construct( RankMath $rank_math, ?Polylang $pll ) {
		$this->rank_math = $rank_math;
		$this->pll       = $pll;
	}

	public function register(): void {
		$this->rank_math->filter_description( [ $this, 'filter' ] );
	}

	/**
	 * Filter callback.
	 *
	 * @param mixed $description Description.
	 * @return mixed
	 */
	public function filter( $description ) {
		if ( ! is_string( $description ) || ! is_singular( 'product' ) ) {
			return $description;
		}
		$id = (int) get_queried_object_id();
		if ( '' === (string) get_post_meta( $id, ProductBuilder::META_PARTNER, true ) || $this->rank_math->post_has_manual( $id, 'description' ) ) {
			return $description;
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
		if ( ! $product instanceof \WC_Product ) {
			return $description;
		}
		return self::text( $product, null !== $this->pll ? $this->pll->post_language( $id ) : 'uk' );
	}

	/**
	 * Description text for a product in a language.
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $lang    uk|ru.
	 */
	public static function text( \WC_Product $product, string $lang ): string {
		$t     = self::T[ 'ru' === $lang ? 'ru' : 'uk' ];
		$name  = trim( wp_strip_all_tags( (string) $product->get_name() ) );
		$store = wp_strip_all_tags( (string) get_bloginfo( 'name' ) );
		$price = (float) wc_get_price_to_display( $product );
		if ( ! $product->is_in_stock() || $price <= 0 ) {
			return sprintf( $t['oos'], $name, '', $store );
		}
		$decimals = floor( $price ) === $price ? 0 : 2;
		return sprintf( $t['price'], $name, number_format( $price, $decimals, ',', "\u{00A0}" ), $store );
	}
}
