<?php
/**
 * Index gate of Protovar product pages (TASK-081, docs/seo/product-descriptions-plan.md section 6, owner decisions 1a + 4a).
 *
 * ONE fail-closed predicate `is_indexable( $post_id )` (pattern `LaunchPages::is_indexable()` + `Multilang\UntranslatedRu`):
 * - not a Protovar product (no `_vx_partner = protovar`) -> true (demo / manual catalogue untouched);
 * - UA product / variable parent: text approved in the box (`reviewed|manual` + reviewer) -> true; otherwise ALL of: plain text >= MIN_CHARS,
 *   >= MIN_PARAMS usable attributes, >= MIN_PICTURES pictures, and not tier T1 (T1 waits for its own text);
 * - RU twin: UA member indexable AND `UntranslatedRu` flag off AND the twin's own state approved (`reviewed|manual` + reviewer).
 * Stock is never considered. The result is denormalised into `_vx_idx` ('1'|'0') of the product post (written with plain post meta, never
 * `$product->save()`): recomputed on every save of a Protovar product, on state / tier / lock / flag meta changes, by the migration
 * `wp vextra protovar text-state` (thresholds changed through the filter = re-run it); when the UA member changes the twin is recomputed too.
 * Readers (robots, hreflang) use the stored value (one cached meta read); a Protovar product without it is computed live (fail closed, not
 * stored from a read request).
 *
 * Outputs (only through the Rank Math adapter): robots gets `noindex, follow` ADDED (never `index`: other noindex sources keep winning),
 * the product is dropped from the Rank Math sitemap where `_vx_partner` is set and `_vx_idx` is not '1' (one SQL per sitemap request,
 * fail closed for rows without the meta), the stored product sitemap is invalidated when a value changes, hreflang asks
 * `group_indexable()` (a non-indexable member drops the pair). Canonical stays self. Rank Math per-post robots meta is never used.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Seo;

use Vextra\Core\Integrations\Partners\Protovar\DupReview;
use Vextra\Core\Integrations\Partners\Protovar\ProductBuilder;
use Vextra\Core\Integrations\Partners\Protovar\TextState;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Integrations\RankMath\RankMath;
use Vextra\Core\Multilang\UntranslatedRu;

final class ProductIndexGate {

	public const META          = '_vx_idx';
	public const MIN_CHARS     = ProductBuilder::THIN_CHARS;
	public const MIN_PARAMS    = 3;
	public const MIN_PICTURES  = 2;
	public const FILTER        = 'vextra/core/seo/product_gate_thresholds';
	private const WATCHED_META = [ ProductBuilder::META_SOURCE, TextState::META_TIER, TextState::META_LOCK_TEXT, TextState::META_REVIEWER, ProductBuilder::META_RU ];

	/**
	 * Polylang adapter (static for the predicate; null = gate not wired).
	 *
	 * @var Polylang|null
	 */
	private static ?Polylang $pll = null;

	/**
	 * Rank Math adapter (static for the invalidation).
	 *
	 * @var RankMath|null
	 */
	private static ?RankMath $rank = null;

	/**
	 * Per-request memo post id => bool.
	 *
	 * @var array<int,bool>
	 */
	private static array $memo = [];

	/**
	 * Sitemap exclusion set (post ids), built once per sitemap request.
	 *
	 * @var array<int,bool>|null
	 */
	private static ?array $excluded = null;

	/**
	 * Nesting depth of product saves / batches (meta hook stays quiet while > 0; the closing recompute runs once).
	 *
	 * @var int
	 */
	private static int $depth = 0;

	public function __construct( Polylang $pll, RankMath $rank ) {
		self::$pll  = $pll;
		self::$rank = $rank;
	}

	public function register(): void {
		$rank = self::$rank;
		if ( null === $rank ) {
			return;
		}
		$rank->filter_robots( [ $this, 'robots' ] );
		$rank->filter_sitemap_entry( [ $this, 'sitemap_entry' ] );
		add_action( 'woocommerce_before_product_object_save', [ $this, 'before_save' ] );
		add_action( 'woocommerce_after_product_object_save', [ $this, 'after_save' ] );
		add_action( 'added_post_meta', [ $this, 'on_meta' ], 10, 3 );
		add_action( 'updated_post_meta', [ $this, 'on_meta' ], 10, 3 );
		add_action( 'deleted_post_meta', [ $this, 'on_meta' ], 10, 3 );
	}

	/**
	 * Gate wired (Seo module active).
	 */
	public static function is_wired(): bool {
		return null !== self::$pll;
	}

	/**
	 * Is the product page indexable (stored value, live fallback; fails closed).
	 *
	 * @param int $post_id Product id (any language).
	 */
	public static function is_indexable( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}
		if ( isset( self::$memo[ $post_id ] ) ) {
			return self::$memo[ $post_id ];
		}
		try {
			if ( ! self::is_protovar( $post_id ) ) {
				$res = true;
			} else {
				$stored = (string) get_post_meta( $post_id, self::META, true );
				$res    = '' !== $stored ? '1' === $stored : self::compute( $post_id );
			}
		} catch ( \Throwable $e ) {
			$res = false;
		}
		self::$memo[ $post_id ] = $res;
		return $res;
	}

	/**
	 * Every member of the product's translation group is indexable (hreflang rule).
	 *
	 * @param int $post_id Product id.
	 */
	public static function group_indexable( int $post_id ): bool {
		try {
			$ids = [ $post_id ];
			if ( null !== self::$pll ) {
				$ids = array_values( array_unique( array_merge( $ids, array_map( 'intval', array_values( self::$pll->translations( $post_id ) ) ) ) ) );
			}
			foreach ( $ids as $id ) {
				if ( ! self::is_indexable( (int) $id ) ) {
					return false;
				}
			}
			return true;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Live evaluation (no stored value read). Throws are the caller's problem: `is_indexable()` / `refresh()` catch and fail closed.
	 *
	 * @param int              $post_id Product id.
	 * @param \WC_Product|null $product Fresh object when the caller has one.
	 */
	public static function compute( int $post_id, ?\WC_Product $product = null ): bool {
		if ( ! self::is_protovar( $post_id, $product ) ) {
			return true;
		}
		$p = $product ?? wc_get_product( $post_id );
		if ( ! $p instanceof \WC_Product ) {
			return false;
		}
		if ( DupReview::STATE === (string) $p->get_meta( ProductBuilder::META_GROUP_ST, true ) ) {
			return false; // TASK-085: duplicate loser (draft + 301) — never indexable (UA and RU twin carry the state).
		}
		$pll     = self::$pll;
		$default = null !== $pll ? $pll->default_language() : '';
		$lang    = null !== $pll ? $pll->post_language( $post_id ) : '';
		if ( null !== $pll && '' !== $lang && $lang !== $default ) {
			$ua = $pll->translate_post( $post_id, $default );
			return $ua > 0 && $ua !== $post_id && self::is_indexable( $ua )
				&& ! UntranslatedRu::is_untranslated( $post_id )
				&& TextState::is_approved( $p );
		}
		if ( TextState::is_approved( $p ) ) {
			return true;
		}
		$t = self::thresholds();
		if ( 'T1' === (string) $p->get_meta( TextState::META_TIER, true ) ) {
			return false;
		}
		if ( TextState::plain_length( (string) $p->get_description( 'edit' ) ) < $t['min_chars'] ) {
			return false;
		}
		if ( self::params( $p ) < $t['min_params'] ) {
			return false;
		}
		return self::pictures( $p ) >= $t['min_pictures'];
	}

	/**
	 * Recompute and store `_vx_idx`. When the value changes: product sitemap invalidated, the RU twin(s) recomputed.
	 *
	 * @param int              $post_id Product id.
	 * @param \WC_Product|null $product Fresh object when available.
	 * @param bool             $cascade Recompute the translations when the value changed.
	 * @return bool|null New value; null = not a Protovar product / not stored.
	 */
	public static function refresh( int $post_id, ?\WC_Product $product = null, bool $cascade = true ): ?bool {
		if ( $post_id <= 1 || ! self::is_protovar( $post_id, $product ) ) {
			return null;
		}
		try {
			$new = self::compute( $post_id, $product );
		} catch ( \Throwable $e ) {
			$new = false;
		}
		$old        = (string) get_post_meta( $post_id, self::META, true );
		$val        = $new ? '1' : '0';
		self::$memo = [];
		if ( $old === $val ) {
			return $new;
		}
		update_post_meta( $post_id, self::META, $val ); // phpcs:ignore WordPress.DB.SlowDBQuery -- denormalised flag, single row.
		self::$excluded = null;
		if ( null !== self::$rank ) {
			self::$rank->invalidate_sitemap( 'product' );
		}
		if ( $cascade && null !== self::$pll ) {
			foreach ( self::$pll->translations( $post_id ) as $id ) {
				if ( (int) $id !== $post_id ) {
					self::refresh( (int) $id, null, false );
				}
			}
		}
		return $new;
	}

	/**
	 * Run meta writes without per-meta recompute, then recompute once.
	 *
	 * @param int      $post_id Product id.
	 * @param callable $writes  Callback doing the writes.
	 */
	public static function batch( int $post_id, callable $writes ): void {
		++self::$depth;
		try {
			$writes();
		} finally {
			self::$depth = max( 0, self::$depth - 1 );
		}
		self::refresh( $post_id );
	}

	/**
	 * Effective thresholds (filtered, sanitised).
	 *
	 * @return array{min_chars:int,min_params:int,min_pictures:int}
	 */
	public static function thresholds(): array {
		$def = [
			'min_chars'    => self::MIN_CHARS,
			'min_params'   => self::MIN_PARAMS,
			'min_pictures' => self::MIN_PICTURES,
		];
		$res = apply_filters( self::FILTER, $def );
		$res = is_array( $res ) ? $res : $def;
		foreach ( $def as $k => $v ) {
			$res[ $k ] = isset( $res[ $k ] ) ? max( 0, (int) $res[ $k ] ) : $v;
		}
		return [
			'min_chars'    => $res['min_chars'],
			'min_params'   => $res['min_params'],
			'min_pictures' => $res['min_pictures'],
		];
	}

	/**
	 * Usable params: visible (or variation-axis) attributes with a non-empty value. Package fields are Woo dimensions, not attributes.
	 *
	 * @param \WC_Product $p Product.
	 */
	public static function params( \WC_Product $p ): int {
		$n = 0;
		foreach ( $p->get_attributes( 'edit' ) as $a ) {
			if ( ! $a instanceof \WC_Product_Attribute || ( ! $a->get_visible() && ! $a->get_variation() ) ) {
				continue;
			}
			$vals = array_filter( array_map( static fn( $v ): string => trim( (string) $v ), (array) $a->get_options() ), static fn( string $v ): bool => '' !== $v && '0' !== $v );
			if ( array() !== $vals ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Pictures: featured + gallery ids.
	 *
	 * @param \WC_Product $p Product.
	 */
	public static function pictures( \WC_Product $p ): int {
		$n = $p->get_image_id( 'edit' ) ? 1 : 0;
		return $n + count( array_filter( array_map( 'intval', (array) $p->get_gallery_image_ids( 'edit' ) ) ) );
	}

	/**
	 * Rank Math robots: ADD `noindex, follow` when the page fails the gate (never forces `index`).
	 *
	 * @param mixed $robots Directive map.
	 * @return mixed
	 */
	public function robots( $robots ) {
		if ( ! is_array( $robots ) || ! is_singular( 'product' ) ) {
			return $robots;
		}
		if ( ! self::is_indexable( (int) get_queried_object_id() ) ) {
			$robots['index']  = 'noindex';
			$robots['follow'] = 'follow';
		}
		return $robots;
	}

	/**
	 * Sitemap entry: drop Protovar products that are not stored as indexable.
	 *
	 * @param mixed  $url    Entry.
	 * @param string $type   post|term|user.
	 * @param mixed  $object Row object of Rank Math's own query.
	 * @return mixed
	 */
	public function sitemap_entry( $url, $type = '', $object = null ) {
		if ( 'post' !== $type || ! is_object( $object ) || ! isset( $object->ID ) || 'product' !== ( $object->post_type ?? '' ) ) {
			return $url;
		}
		return isset( self::excluded()[ (int) $object->ID ] ) ? [] : $url;
	}

	/**
	 * Before a product save.
	 */
	public function before_save(): void {
		++self::$depth;
	}

	/**
	 * After a product save: recompute Protovar products (every save, not only text writes).
	 *
	 * @param mixed $product Product object.
	 */
	public function after_save( $product ): void {
		self::$depth = max( 0, self::$depth - 1 );
		if ( ! $product instanceof \WC_Product || 'variation' === $product->get_type() || $product->get_id() <= 1 ) {
			return;
		}
		self::refresh( $product->get_id(), $product );
	}

	/**
	 * State / tier / lock / reviewer / RU flag changed outside a product save (CLI, direct meta write): recompute once.
	 *
	 * @param mixed $meta_id   Meta id(s).
	 * @param mixed $object_id Post id.
	 * @param mixed $meta_key  Key.
	 */
	public function on_meta( $meta_id, $object_id, $meta_key ): void {
		unset( $meta_id );
		if ( 0 !== self::$depth || ! in_array( $meta_key, self::WATCHED_META, true ) ) {
			return;
		}
		self::$memo = [];
		if ( 'product' === get_post_type( (int) $object_id ) ) {
			self::refresh( (int) $object_id );
		}
	}

	/**
	 * Product ids that must not be in the sitemap: Protovar products whose `_vx_idx` is not '1' (missing counts as not indexable).
	 *
	 * @return array<int,bool>
	 */
	private static function excluded(): array {
		if ( null !== self::$excluded ) {
			return self::$excluded;
		}
		global $wpdb;
		$ids            = (array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- prepared below.
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pv ON pv.post_id = p.ID AND pv.meta_key = %s AND pv.meta_value = %s
				LEFT JOIN {$wpdb->postmeta} ix ON ix.post_id = p.ID AND ix.meta_key = %s
				WHERE p.post_type = 'product' AND ( ix.meta_value IS NULL OR ix.meta_value <> '1' )",
				ProductBuilder::META_PARTNER,
				ProductBuilder::PARTNER,
				self::META
			)
		);
		self::$excluded = array_fill_keys( array_map( 'intval', $ids ), true );
		return self::$excluded;
	}

	/**
	 * Protovar product (meta `_vx_partner`).
	 *
	 * @param int              $post_id Id.
	 * @param \WC_Product|null $product Object when known.
	 */
	private static function is_protovar( int $post_id, ?\WC_Product $product = null ): bool {
		$v = null !== $product ? (string) $product->get_meta( ProductBuilder::META_PARTNER, true ) : (string) get_post_meta( $post_id, ProductBuilder::META_PARTNER, true );
		return ProductBuilder::PARTNER === $v;
	}
}
