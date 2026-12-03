<?php
/**
 * Cached term-level catalog data (TASK-043b): subcategory pills, back-to-parent, accessory links and the shop-root category cards.
 *
 * One cache entry per (term, language) in the group `catalog-terms` (`Support\Cache::remember`, key includes the language, never
 * cached under WP-CLI), flushed by `Catalog` on product / term / stock changes. Every link is a clean `get_term_link()` URL; only
 * non-empty categories (hierarchical `Seo\TermCounts`) are ever listed (empty ones are noindex and never linked). Counts are returned
 * as data, never put into anchor text (SEO MINOR-6).
 * Row shape: `[ id, name, url, count, thumb_id, thumb_src ]`; `thumb_id` = the term's own `thumbnail_id` (`thumb_src` `term`, wins), else the
 * featured image of the most popular listable in-stock product of the term and its descendants (`product`, TASK-056: `total_sales` desc,
 * `menu_order`, date, id; picked for ALL rows of a bundle in ONE statement), else 0 (`none`). Shop-root cards add `subs` (up to 6 `[ id, name, url ]`, biggest count first) and
 * `subs_total` (all non-empty children, int).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Catalog;

use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Integrations\RankMath\RankMath;
use Vextra\Core\Integrations\WooCommerce\WooCommerce;
use Vextra\Core\Plugin;
use Vextra\Core\Seo\TermCounts;
use Vextra\Core\Support\Cache;

final class TermData {

	public const GROUP = 'catalog-terms';

	private const TTL = HOUR_IN_SECONDS;

	/**
	 * Sub links per shop-root card (TASK-050); the rest is reachable through the "+N" link to the parent.
	 */
	private const SUBS_CAP = 6;

	/**
	 * Hierarchical counts (memoised across calls).
	 *
	 * @var TermCounts|null
	 */
	private static ?TermCounts $counts = null;

	/**
	 * Shared hierarchical term counts.
	 */
	public static function counts(): TermCounts {
		if ( null === self::$counts ) {
			$rank         = Plugin::instance()->integration( 'rankmath' );
			self::$counts = new TermCounts( $rank instanceof RankMath ? $rank : new RankMath() );
			self::$counts->register();
		}
		return self::$counts;
	}

	/**
	 * Current language slug ('' without Polylang).
	 */
	private static function lang(): string {
		$pll = Plugin::instance()->integration( 'polylang' );
		return $pll instanceof Polylang ? $pll->current_language() : '';
	}

	/**
	 * Pills / parent / siblings / accessories of a `product_cat` term in the current language.
	 *
	 * @param int $term_id Term id.
	 * @return array{children:array,siblings:array,parent:?array,accessories:array}
	 */
	public static function bundle( int $term_id ): array {
		$data = Cache::remember(
			self::GROUP,
			'term2:' . self::lang() . ':' . $term_id,
			self::TTL,
			fn(): array => self::build( $term_id, self::lang() )
		);
		return is_array( $data ) ? $data : self::build( $term_id, self::lang() );
	}

	/**
	 * Top-level categories of the current language for the shop root: non-empty, with image id, count, up to 6 sub links (biggest first) and `subs_total`.
	 *
	 * @return array<int,array{id:int,name:string,url:string,count:int,thumb_id:int,subs:array<int,array{id:int,name:string,url:string}>,subs_total:int}>
	 */
	public static function shop_cards(): array {
		$data = Cache::remember( self::GROUP, 'shop:' . self::lang(), self::TTL, static fn(): array => self::build_shop() );
		return is_array( $data ) ? $data : self::build_shop();
	}

	/**
	 * Invalidate everything (language-wide).
	 */
	public static function flush(): void {
		Cache::flush( self::GROUP );
	}

	/**
	 * Row of a term.
	 *
	 * @param \WP_Term $term Term.
	 * @return array{id:int,name:string,url:string,count:int,thumb_id:int,thumb_src:string}|null
	 */
	private static function row( \WP_Term $term ): ?array {
		$url = get_term_link( $term );
		if ( ! is_string( $url ) ) {
			return null;
		}
		$thumb = (int) get_term_meta( (int) $term->term_id, 'thumbnail_id', true );
		return [
			'id'        => (int) $term->term_id,
			'name'      => $term->name,
			'url'       => $url,
			'count'     => self::counts()->count( (int) $term->term_id ),
			'thumb_id'  => $thumb,
			'thumb_src' => $thumb > 0 ? 'term' : 'none',
		];
	}

	/**
	 * Non-empty children of a parent id (0 = top level), default category excluded.
	 *
	 * @param int    $parent_id Parent term id.
	 * @param string $lang      Language slug of the build ('' = the current request language). A background rebuild (Action Scheduler) has no
	 *                          request language, so the shop root passes the language of its cache scope.
	 * @return array<int,array<string,mixed>>
	 */
	private static function children( int $parent_id, string $lang = '' ): array {
		$terms = get_terms(
			[
				'taxonomy'   => 'product_cat',
				'parent'     => $parent_id,
				'hide_empty' => false,
				'exclude'    => self::default_ids(),
				'orderby'    => 'name',
				// Explicit language: the SWR rebuild runs without a request language and listed both languages on the shop root (TASK-043c).
				'lang'       => '' !== $lang ? $lang : self::lang(),
			]
		);
		$out   = [];
		foreach ( is_array( $terms ) ? $terms : [] as $term ) {
			if ( $term instanceof \WP_Term && self::counts()->count( (int) $term->term_id ) > 0 ) {
				$row = self::row( $term );
				if ( null !== $row ) {
					$out[] = $row;
				}
			}
		}
		return $out;
	}

	/**
	 * The default category and its translations (never a pill or a card).
	 *
	 * @return int[]
	 */
	private static function default_ids(): array {
		$default = (int) get_option( 'default_product_cat' );
		$ids     = [ $default ];
		$pll     = Plugin::instance()->integration( 'polylang' );
		if ( $pll instanceof Polylang ) {
			$ids = array_merge( $ids, array_values( $pll->term_translations( $default ) ) );
		}
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Cold build of a term bundle.
	 *
	 * @param int    $term_id Term id.
	 * @param string $lang    Language slug of the cache scope ('' = the current request language). A background (SWR) rebuild has no request
	 *                        language: without it the accessory targets stayed in the default language on the RU category.
	 * @return array{children:array,siblings:array,parent:?array,accessories:array}
	 */
	public static function build( int $term_id, string $lang = '' ): array {
		$term = get_term( $term_id, 'product_cat' );
		$out  = [
			'children'    => [],
			'siblings'    => [],
			'parent'      => null,
			'accessories' => [],
		];
		if ( ! $term instanceof \WP_Term ) {
			return $out;
		}

		$out['children'] = self::children( $term_id, $lang );
		if ( $term->parent > 0 ) {
			$parent = get_term( (int) $term->parent, 'product_cat' );
			if ( $parent instanceof \WP_Term ) {
				$out['parent'] = self::row( $parent );
			}
			if ( array() === $out['children'] ) {
				$out['siblings'] = self::children( (int) $term->parent, $lang );
			}
		}
		self::fill_thumbs( $out );
		$out['accessories'] = AccessoryRules::for_term( $term_id, self::counts(), '' !== $lang ? $lang : self::lang() );
		return $out;
	}

	/**
	 * Photo fallback (TASK-056): rows without an own term image get the featured image of their most popular product. ONE statement for
	 * every row of the bundle (children, siblings, parent), however many there are; nothing is queried when every row has an own image.
	 *
	 * @param array<string,mixed> $out Bundle (by reference).
	 */
	private static function fill_thumbs( array &$out ): void {
		$targets = [];
		foreach ( [ 'children', 'siblings' ] as $key ) {
			foreach ( $out[ $key ] as $row ) {
				if ( 0 === (int) $row['thumb_id'] ) {
					$targets[ (int) $row['id'] ] = true;
				}
			}
		}
		if ( is_array( $out['parent'] ) && 0 === (int) $out['parent']['thumb_id'] ) {
			$targets[ (int) $out['parent']['id'] ] = true;
		}
		if ( array() === $targets ) {
			return;
		}
		$woo = Plugin::instance()->integration( 'woocommerce' );
		if ( ! $woo instanceof WooCommerce || ! $woo->is_available() ) {
			return;
		}
		$subtrees = [];
		foreach ( array_keys( $targets ) as $id ) {
			$subtrees[ $id ] = array_merge( [ $id ], array_map( 'intval', (array) get_term_children( $id, 'product_cat' ) ) );
		}
		$all  = array_unique( array_merge( ...array_values( $subtrees ) ) );
		$pick = self::pick_thumbs( $subtrees, $woo->lookup()->thumbnail_candidates( $all, $woo->hidden_term_tt(), 'yes' === get_option( 'woocommerce_hide_out_of_stock_items' ) ) );

		foreach ( [ 'children', 'siblings' ] as $key ) {
			foreach ( $out[ $key ] as $i => $row ) {
				if ( isset( $pick[ (int) $row['id'] ] ) ) {
					$out[ $key ][ $i ]['thumb_id']  = $pick[ (int) $row['id'] ];
					$out[ $key ][ $i ]['thumb_src'] = 'product';
				}
			}
		}
		if ( is_array( $out['parent'] ) && isset( $pick[ (int) $out['parent']['id'] ] ) ) {
			$out['parent']['thumb_id']  = $pick[ (int) $out['parent']['id'] ];
			$out['parent']['thumb_src'] = 'product';
		}
	}

	/**
	 * Pure picker: the first candidate (candidates arrive ranked best first) whose term belongs to the subtree of a target.
	 *
	 * @param array<int,int[]>                                          $subtrees   Target term id => ids of the term and its descendants.
	 * @param array<int,array{term_id:int,product_id:int,thumb_id:int}> $candidates Ranked rows (best first).
	 * @return array<int,int> Target term id => attachment id (targets without a candidate are absent).
	 */
	public static function pick_thumbs( array $subtrees, array $candidates ): array {
		$owners = [];
		foreach ( $subtrees as $target => $ids ) {
			foreach ( $ids as $id ) {
				$owners[ (int) $id ][] = (int) $target;
			}
		}
		$pick = [];
		foreach ( $candidates as $c ) {
			if ( $c['thumb_id'] <= 0 ) {
				continue;
			}
			foreach ( $owners[ $c['term_id'] ] ?? [] as $target ) {
				if ( ! isset( $pick[ $target ] ) ) {
					$pick[ $target ] = $c['thumb_id'];
				}
			}
			if ( count( $pick ) === count( $subtrees ) ) {
				break;
			}
		}
		return $pick;
	}

	/**
	 * Cold build of the shop-root cards.
	 *
	 * @param string $lang Language slug of the cache scope ('' = the current request language).
	 * @return array<int,array<string,mixed>>
	 */
	public static function build_shop( string $lang = '' ): array {
		$out = [];
		foreach ( self::children( 0, $lang ) as $row ) {
			$all = self::children( (int) $row['id'], $lang );
			// Biggest first (the user-visible reason of the cap); `children()` is name-ordered and usort is stable, so ties stay alphabetical.
			usort( $all, static fn( array $a, array $b ): int => $b['count'] <=> $a['count'] );
			$subs              = array_slice( $all, 0, self::SUBS_CAP );
			$row['subs_total'] = count( $all );
			$row['subs']       = array_map(
				static fn( array $sub ): array => [
					'id'   => $sub['id'],
					'name' => $sub['name'],
					'url'  => $sub['url'],
				],
				$subs
			);
			$out[]             = $row;
		}
		return $out;
	}
}
