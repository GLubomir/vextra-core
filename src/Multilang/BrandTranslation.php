<?php
/**
 * Translation of WooCommerce brands (TASK-064): `product_brand` becomes a Polylang-translatable taxonomy (terms get language twins, a
 * product points at the twin of its own language, `get_term_link()` of a RU brand is `/ru/brand/<slug>/`).
 *
 * Owner of brand translation = this class (config as code: no manual "Custom post types and Taxonomies" checkbox; same model as
 * `AttributeTranslation`). Only the public Polylang filter `pll_get_taxonomies`. The `/ru/` prefix of the archive comes from Polylang's
 * rewrite rules once the taxonomy is translatable (`wp rewrite flush` after the first deploy).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Multilang;

final class BrandTranslation {

	public const TAXONOMY = 'product_brand';

	public function register(): void {
		add_filter( 'pll_get_taxonomies', [ $this, 'taxonomies' ], 10, 2 );
	}

	/**
	 * Brands are translatable (forced on, hidden from the Polylang settings list).
	 *
	 * @param mixed $taxonomies  Taxonomy slugs (key = value).
	 * @param mixed $is_settings True when the list is built for the settings screen.
	 * @return mixed
	 */
	public function taxonomies( $taxonomies, $is_settings = false ) {
		if ( ! is_array( $taxonomies ) || $is_settings ) {
			return $taxonomies;
		}
		$taxonomies[ self::TAXONOMY ] = self::TAXONOMY;
		return $taxonomies;
	}
}
