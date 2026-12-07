<?php
/**
 * The ONE brand of a product (TASK-064): terms of `product_brand` assigned to the product, only those of the product's own language
 * (a RU product never shows or links a UA brand term), sorted by `term_id` ascending, the first wins. The visible PDP brand link
 * (theme `ViewModel::brand()`, through filter `vextra/seo/product_brand`) and the Product JSON-LD `brand` use this one resolver,
 * so the visible brand always equals the schema brand.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Seo;

use Vextra\Core\Integrations\Polylang\Polylang;

final class ProductBrand {

	public const FILTER = 'vextra/seo/product_brand';

	/**
	 * Polylang adapter.
	 *
	 * @var Polylang
	 */
	private Polylang $polylang;

	public function __construct( Polylang $polylang ) {
		$this->polylang = $polylang;
	}

	public function register(): void {
		add_filter( self::FILTER, [ $this, 'filter' ], 10, 2 );
	}

	/**
	 * Filter `vextra/seo/product_brand` ( null, $product_id ) => `\WP_Term|null`.
	 *
	 * @param mixed $value      Incoming value (ignored).
	 * @param mixed $product_id Product ID.
	 * @return \WP_Term|null
	 */
	public function filter( $value = null, $product_id = 0 ): ?\WP_Term {
		unset( $value );
		return $this->of( (int) $product_id );
	}

	/**
	 * Brand term of a product, null when none in the product's language.
	 *
	 * @param int $product_id Product ID.
	 */
	public function of( int $product_id ): ?\WP_Term {
		if ( $product_id <= 0 ) {
			return null;
		}
		$terms = get_the_terms( $product_id, BrandIndexing::TAXONOMY );
		if ( ! is_array( $terms ) || [] === $terms ) {
			return null;
		}
		$lang    = $this->polylang->post_language( $product_id );
		$default = $this->polylang->default_language();
		$best    = null;
		foreach ( $terms as $term ) {
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			if ( '' !== $lang ) {
				$tl = $this->polylang->term_language( $term->term_id );
				if ( $tl !== $lang && ! ( '' === $tl && $lang === $default ) ) {
					continue; // A brand of another language is never shown on this product.
				}
			}
			if ( null === $best || $term->term_id < $best->term_id ) {
				$best = $term;
			}
		}
		return $best;
	}

	/**
	 * Plain-text name (entities decoded: the term name is stored HTML-escaped, JSON-LD wants text).
	 *
	 * @param \WP_Term $term Term.
	 */
	public static function plain_name( \WP_Term $term ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $term->name ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
