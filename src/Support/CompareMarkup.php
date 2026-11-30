<?php
/**
 * Compare fragments of the theme for the REST route `compare` (TASK-051a): groups products by their deepest category, builds the attribute rows
 * (key attributes of the category first, then the others by coverage, weight / dimensions, SKU last), flags the rows that differ and renders every
 * group through the theme component `compare-table` in the request language (same locale switch as `CardMarkup`). Without the theme
 * (`vx_component()` missing) every `html` is ''.
 *
 * Pure helpers (unit-tested by `scripts/dev/check-lists.php`): `normalise()`, `group()`, `rows()`. Everything else reads primed caches
 * (one post / meta / term cache read for the whole id list), so the query count does not grow with the number of products.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Support;

use Vextra\Core\Catalog\AccessoryRules;
use Vextra\Core\Catalog\FilterAttributes;
use Vextra\Core\Catalog\TermData;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Multilang\AttributeTranslation;
use Vextra\Core\Plugin;

final class CompareMarkup {

	/**
	 * Cache group, TTL (seconds) of a fragment and number of rows shown before the expander.
	 */
	public const GROUP    = 'compare';
	public const TTL      = 300;
	public const MAX_ROWS = 12;

	/**
	 * Flush the fragment cache whenever a product, its stock, a term or an attribute changes (one hook set, owned here).
	 */
	public static function register(): void {
		$flush = static function (): void {
			Cache::flush( self::GROUP );
		};
		foreach ( [
			'woocommerce_new_product',
			'woocommerce_update_product',
			'woocommerce_delete_product',
			'woocommerce_trash_product',
			'woocommerce_product_set_stock',
			'woocommerce_variation_set_stock',
			'woocommerce_scheduled_sales',
			'woocommerce_attribute_updated',
			'woocommerce_attribute_deleted',
			'edited_term',
			'created_term',
			'delete_term',
			Listable::CHANGED,
		] as $hook ) {
			add_action( $hook, $flush );
		}
	}

	/**
	 * Comparison key of a cell value: trimmed, lower-cased, whitespace collapsed, decimal comma = point ("6,1″" equals "6.1″").
	 *
	 * @param string $value Cell text.
	 */
	public static function normalise( string $value ): string {
		$value = mb_strtolower( trim( $value ) );
		$value = (string) preg_replace( '/\s+/u', ' ', $value );
		return (string) preg_replace( '/(\d),(\d)/', '$1.$2', $value );
	}

	/**
	 * Group product ids by category key, groups ordered by their first product, products in the given order.
	 *
	 * @param int[]          $ids    Product ids in the requested order.
	 * @param array<int,int> $key_of Product id => group key (canonical category id, 0 = none).
	 * @return array<int,int[]> Group key => ids.
	 */
	public static function group( array $ids, array $key_of ): array {
		$groups = [];
		foreach ( $ids as $id ) {
			$groups[ (int) ( $key_of[ $id ] ?? 0 ) ][] = (int) $id;
		}
		return $groups;
	}

	/**
	 * Attribute rows of a group.
	 *
	 * @param array<int,array<string,string>> $cols     Per column (requested order): row key => display text (missing / '' = no value).
	 * @param string[]                        $key_attr Key attribute taxonomies of the category, saved order.
	 * @param array<string,string>            $labels   Row key => label for every attribute row (`pa_*`), already in the render language.
	 * @param array<string,int>               $position Attribute taxonomy => position (the Woo attribute order, the `menu_order` tie-break).
	 * @return array<int,array{key:string,label:string,kind:string,values:string[],v:string[],diff:bool}>
	 */
	public static function rows( array $cols, array $key_attr, array $labels, array $position = [] ): array {
		$has   = [];
		$count = [];
		foreach ( $cols as $col ) {
			foreach ( $col as $key => $text ) {
				if ( '' !== trim( (string) $text ) ) {
					$has[ $key ]   = true;
					$count[ $key ] = ( $count[ $key ] ?? 0 ) + 1;
				}
			}
		}

		$order = [];
		if ( isset( $has['brand'] ) ) {
			$order[] = 'brand';
		}
		foreach ( $key_attr as $key ) {
			if ( isset( $has[ $key ] ) && ! in_array( $key, $order, true ) ) {
				$order[] = $key;
			}
		}
		$others = array_values( array_filter( array_keys( $has ), static fn( $key ): bool => str_starts_with( (string) $key, 'pa_' ) && ! in_array( $key, $order, true ) ) );
		usort(
			$others,
			static function ( $a, $b ) use ( $count, $position, $labels ): int {
				return [ -$count[ $a ], $position[ $a ] ?? PHP_INT_MAX, $labels[ $a ] ?? $a ] <=> [ -$count[ $b ], $position[ $b ] ?? PHP_INT_MAX, $labels[ $b ] ?? $b ];
			}
		);
		$order = array_merge( $order, $others );
		foreach ( [ 'weight', 'dimensions', 'sku' ] as $fixed ) {
			if ( isset( $has[ $fixed ] ) ) {
				$order[] = $fixed;
			}
		}

		$rows   = [];
		$single = count( $cols ) < 2;
		foreach ( $order as $key ) {
			$values = [];
			$norm   = [];
			foreach ( $cols as $col ) {
				$text     = trim( (string) ( $col[ $key ] ?? '' ) );
				$values[] = $text;
				$norm[]   = self::normalise( $text );
			}
			$rows[] = [
				'key'    => (string) $key,
				'label'  => (string) ( $labels[ $key ] ?? '' ),
				'kind'   => str_starts_with( (string) $key, 'pa_' ) ? 'attr' : 'fixed',
				'values' => $values,
				'v'      => $norm,
				'diff'   => ! $single && count( array_unique( $norm ) ) > 1,
			];
		}
		return $rows;
	}

	/**
	 * Groups of a product list, ready for the REST answer: `[ { cat, name, url, count, html, accessories } ]`.
	 *
	 * @param int[]  $ids  Product ids of the request language, requested order, already filtered (published, listable).
	 * @param string $lang Request language slug.
	 * @return array<int,array<string,mixed>>
	 */
	public static function build( array $ids, string $lang ): array {
		if ( array() === $ids ) {
			return [];
		}
		$key = md5( implode( ',', self::sorted( $ids ) ) . '|' . $lang );
		$set = Cache::remember( self::GROUP, 's:' . $key, self::TTL, fn() => self::fresh( $ids, $lang ) );
		if ( is_array( $set ) && ( $set['order'] ?? '' ) === implode( ',', $ids ) ) {
			return $set['groups'];
		}
		// Same set in another order: the columns follow the requested order, so it has its own (TTL-bound) entry.
		$set = Cache::remember( self::GROUP, 'o:' . $key . ':' . md5( implode( ',', $ids ) ), self::TTL, fn() => self::fresh( $ids, $lang ) );
		return is_array( $set ) ? $set['groups'] : self::fresh( $ids, $lang )['groups'];
	}

	/**
	 * Sorted copy.
	 *
	 * @param int[] $ids Ids.
	 * @return int[]
	 */
	public static function sorted( array $ids ): array {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Uncached build.
	 *
	 * @param int[]  $ids  Ids in the requested order.
	 * @param string $lang Language slug.
	 * @return array{order:string,groups:array<int,array<string,mixed>>}
	 */
	private static function fresh( array $ids, string $lang ): array {
		$switched = CardMarkup::switch_locale( $lang );
		$groups   = [];
		try {
			_prime_post_caches( $ids, true, true );
			update_object_term_cache( $ids, 'product' );
			update_meta_cache( 'post', $ids );

			$cat_of = [];
			foreach ( $ids as $id ) {
				$cat_of[ $id ] = self::deepest_category( $id );
			}
			$key_of = array_map( static fn( array $c ): int => $c['key'], $cat_of );
			$labels = FilterAttributes::all();
			$pos    = array_flip( array_keys( $labels ) );

			foreach ( self::group( $ids, $key_of ) as $key => $members ) {
				$first = $cat_of[ $members[0] ];
				$cols  = [];
				foreach ( $members as $id ) {
					$cols[] = self::values( $id );
				}
				$key_attr = $first['term'] > 0 ? FilterAttributes::for_term( $first['term'] ) : [];
				$row_lbls = [];
				foreach ( $cols as $col ) {
					foreach ( array_keys( $col ) as $row_key ) {
						if ( str_starts_with( (string) $row_key, 'pa_' ) && ! isset( $row_lbls[ $row_key ] ) ) {
							$source               = $labels[ $row_key ] ?? ( function_exists( 'wc_attribute_label' ) ? (string) wc_attribute_label( (string) $row_key ) : (string) $row_key );
							$row_lbls[ $row_key ] = AttributeTranslation::label( $source, $lang );
						}
					}
				}
				$rows = self::rows( $cols, $key_attr, $row_lbls, $pos );

				$name = 0 === $key ? (string) apply_filters( 'vextra/lists/other_group_name', 'Other' ) : $first['name'];
				$html = '';
				if ( function_exists( 'vx_component' ) ) {
					ob_start();
					vx_component(
						'compare-table',
						[
							'name'  => $name,
							'ids'   => $members,
							'rows'  => $rows,
							'eager' => 0 === count( $groups ) ? 2 : 0, // The first group's first two header images are above the fold.
						]
					);
					$html = trim( (string) ob_get_clean() );
				}
				$accessories = '';
				if ( $first['term'] > 0 && function_exists( 'vx_component' ) ) {
					$items = AccessoryRules::for_term( $first['term'], TermData::counts(), $lang ); // Rules only: the pills / siblings of TermData::build() are not needed here.
					if ( array() !== $items ) {
						ob_start();
						vx_component(
							'accessory-links',
							[
								'items' => $items,
								'term'  => $name,
							]
						);
						$accessories = trim( (string) ob_get_clean() );
					}
				}
				$groups[] = [
					'cat'         => $key,
					'name'        => $name,
					'url'         => 0 === $key ? self::catalog_url( $lang ) : (string) ( $first['url'] ?? '' ),
					'count'       => count( $members ),
					'html'        => $html,
					'accessories' => $accessories,
				];
			}
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
		return [
			'order'  => implode( ',', $ids ),
			'groups' => $groups,
		];
	}

	/**
	 * Deepest `product_cat` of a product (ties: lowest term id): own term id, canonical key (default-language term), name, URL.
	 *
	 * @param int $id Product id.
	 * @return array{term:int,key:int,name:string,url:string}
	 */
	private static function deepest_category( int $id ): array {
		$best  = null;
		$depth = -1;
		$terms = get_the_terms( $id, 'product_cat' );
		foreach ( is_array( $terms ) ? $terms : [] as $term ) {
			$d = count( get_ancestors( (int) $term->term_id, 'product_cat', 'taxonomy' ) );
			if ( $d > $depth || ( $d === $depth && null !== $best && (int) $term->term_id < (int) $best->term_id ) ) {
				$best  = $term;
				$depth = $d;
			}
		}
		if ( null === $best ) {
			return [
				'term' => 0,
				'key'  => 0,
				'name' => '',
				'url'  => '',
			];
		}
		$pll = Plugin::instance()->integration( 'polylang' );
		$key = (int) $best->term_id;
		if ( $pll instanceof Polylang && $pll->is_ready() ) {
			$def = $pll->translate_term( $key, $pll->default_language() );
			$key = $def > 0 ? $def : $key;
		}
		$url = get_term_link( $best );
		return [
			'term' => (int) $best->term_id,
			'key'  => $key,
			'name' => (string) $best->name,
			'url'  => is_string( $url ) ? $url : '',
		];
	}

	/**
	 * Row key => display text of one product (reads primed caches only).
	 *
	 * @param int $id Product id.
	 * @return array<string,string>
	 */
	private static function values( int $id ): array {
		$out = [];
		if ( taxonomy_exists( 'product_brand' ) ) {
			$out['brand'] = self::term_names( $id, 'product_brand' );
		}
		foreach ( get_object_taxonomies( 'product' ) as $taxonomy ) {
			if ( str_starts_with( $taxonomy, 'pa_' ) ) {
				$out[ $taxonomy ] = self::term_names( $id, $taxonomy );
			}
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
		if ( $product instanceof \WC_Product ) {
			if ( $product->has_weight() && function_exists( 'wc_format_weight' ) ) {
				$out['weight'] = wp_strip_all_tags( (string) wc_format_weight( $product->get_weight() ) );
			}
			if ( $product->has_dimensions() && function_exists( 'wc_format_dimensions' ) ) {
				$out['dimensions'] = wp_strip_all_tags( (string) wc_format_dimensions( $product->get_dimensions( false ) ) );
			}
			$out['sku'] = (string) $product->get_sku();
		}
		return array_filter( $out, static fn( string $text ): bool => '' !== trim( $text ) );
	}

	/**
	 * Comma-joined term names of a product (object term cache, no query).
	 *
	 * @param int    $id       Product id.
	 * @param string $taxonomy Taxonomy.
	 */
	private static function term_names( int $id, string $taxonomy ): string {
		$terms = get_the_terms( $id, $taxonomy );
		if ( ! is_array( $terms ) ) {
			return '';
		}
		return implode( ', ', array_map( static fn( \WP_Term $term ): string => $term->name, $terms ) );
	}

	/**
	 * Catalog (shop page) URL in a language.
	 *
	 * @param string $lang Language slug.
	 */
	private static function catalog_url( string $lang ): string {
		$page = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0;
		$pll  = Plugin::instance()->integration( 'polylang' );
		if ( $page > 0 && $pll instanceof Polylang && $pll->is_ready() ) {
			$twin = $pll->translate_post( $page, $lang );
			$page = $twin > 0 ? $twin : $page;
		}
		$url = $page > 0 ? get_permalink( $page ) : '';
		return is_string( $url ) && '' !== $url ? $url : home_url( '/' );
	}
}
