<?php
/**
 * Indexation rule of `product_brand` archives (TASK-064): the ONE predicate behind robots, sitemap and hreflang, so they cannot disagree.
 *
 * A brand archive is indexable only when it is curated: the WordPress term `description` is non-empty (after `wp_strip_all_tags` + trim;
 * the Rank Math term meta description does not count, it is not visible content) AND the term has at least `min_products()` published,
 * catalog-visible, listable products, AND it is not manually noindex (term SEO meta / taxonomy setting). Everything else is
 * `noindex, follow` and out of the sitemap (thin page).
 *
 * Threshold: constant `VX_BRAND_INDEX_MIN_PRODUCTS` (wp-config), then filter `vextra/seo/brand_index_min_products` (wins), default 3,
 * coerced to int >= 1. No code edit needed to change it.
 *
 * Counts: ONE grouped query for every brand term, memoised per request (a sitemap of hundreds of brands costs one query). The memo is
 * dropped when a product or a brand term changes; the Rank Math term sitemap cache of `product_brand` is invalidated at shutdown when
 * the set of indexable terms changed (hash in option, same model as `TermCounts`).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Seo;

use Vextra\Core\Integrations\RankMath\RankMath;
use Vextra\Core\Integrations\WooCommerce\WooCommerce;
use Vextra\Core\Plugin;
use Vextra\Core\Support\Listable;

final class BrandIndexing {

	public const TAXONOMY = 'product_brand';

	public const DEFAULT_MIN = 3;

	public const FILTER = 'vextra/seo/brand_index_min_products';

	private const HASH_OPTION = 'vx_core_seo_brand_index_hash';

	/**
	 * Published listable product count per brand term id (all brand terms), null = not loaded.
	 *
	 * @var array<int,int>|null
	 */
	private static ?array $counts = null;

	/**
	 * Verdict memo: "<term_id>:<min>" => bool.
	 *
	 * @var array<string,bool>
	 */
	private static array $memo = [];

	/**
	 * Hooks registered.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	/**
	 * Shutdown sitemap check queued.
	 *
	 * @var bool
	 */
	private static bool $shutdown_queued = false;

	/**
	 * Rank Math adapter (manual noindex lookup + sitemap invalidation).
	 *
	 * @var RankMath
	 */
	private RankMath $rank_math;

	public function __construct( RankMath $rank_math ) {
		$this->rank_math = $rank_math;
	}

	/**
	 * Invalidation hooks (idempotent).
	 */
	public function register(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;
		add_action( 'set_object_terms', [ $this, 'on_object_terms' ], 10, 4 );
		add_action( 'transition_post_status', [ $this, 'on_transition' ], 10, 3 );
		add_action( 'deleted_post', [ $this, 'on_deleted_post' ] );
		add_action( 'created_' . self::TAXONOMY, [ $this, 'invalidate' ] );
		add_action( 'edited_' . self::TAXONOMY, [ $this, 'invalidate' ] );
		add_action( 'delete_' . self::TAXONOMY, [ $this, 'invalidate' ] );
		add_action( 'vextra/catalog/product_exposure_changed', [ $this, 'invalidate' ] );
	}

	/**
	 * Minimum published products of an indexable brand: constant, then the filter (wins), int >= 1.
	 */
	public static function min_products(): int {
		$min = defined( 'VX_BRAND_INDEX_MIN_PRODUCTS' ) ? (int) constant( 'VX_BRAND_INDEX_MIN_PRODUCTS' ) : self::DEFAULT_MIN;
		/**
		 * Minimum published products of an indexable brand archive.
		 *
		 * @param int $min Default: constant `VX_BRAND_INDEX_MIN_PRODUCTS` or 3.
		 */
		$min = (int) apply_filters( self::FILTER, $min );
		return max( 1, $min );
	}

	/**
	 * Has visible curated text (the WP term description, tags stripped).
	 *
	 * @param \WP_Term $term Term.
	 */
	public static function has_description( \WP_Term $term ): bool {
		return '' !== trim( wp_strip_all_tags( (string) $term->description ) );
	}

	/**
	 * Published listable products of a brand term (its own language twin counts its own products).
	 *
	 * @param int $term_id Term ID.
	 */
	public function product_count( int $term_id ): int {
		return $this->counts()[ $term_id ] ?? 0;
	}

	/**
	 * The indexation verdict of a brand term.
	 *
	 * @param int|\WP_Term $term Term or its id.
	 */
	public function is_indexable( $term ): bool {
		$term = $term instanceof \WP_Term ? $term : get_term( (int) $term, self::TAXONOMY );
		if ( ! $term instanceof \WP_Term || self::TAXONOMY !== $term->taxonomy ) {
			return false;
		}
		$min = self::min_products();
		$key = $term->term_id . ':' . $min;
		if ( ! isset( self::$memo[ $key ] ) ) {
			self::$memo[ $key ] = self::has_description( $term )
				&& $this->product_count( $term->term_id ) >= $min
				&& ! $this->rank_math->is_term_noindex( $term->term_id, self::TAXONOMY );
		}
		return self::$memo[ $key ];
	}

	/**
	 * Every term of a translation group is indexable (hreflang gate: a set with a noindex member is not emitted on any member).
	 *
	 * @param int[] $term_ids Term ids (a group).
	 */
	public function all_indexable( array $term_ids ): bool {
		$term_ids = array_values( array_unique( array_filter( array_map( 'intval', $term_ids ) ) ) );
		if ( [] === $term_ids ) {
			return false;
		}
		foreach ( $term_ids as $id ) {
			if ( ! $this->is_indexable( $id ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Ids of every indexable brand term (all languages), ascending.
	 *
	 * @return int[]
	 */
	public function indexable_ids(): array {
		$ids = [];
		foreach ( array_keys( array_filter( $this->counts() ) ) as $id ) {
			if ( $this->is_indexable( (int) $id ) ) {
				$ids[] = (int) $id;
			}
		}
		sort( $ids );
		return $ids;
	}

	/**
	 * Drop the memo and queue the shutdown sitemap check.
	 */
	public function invalidate(): void {
		self::$counts = null;
		self::$memo   = [];
		if ( ! self::$shutdown_queued ) {
			self::$shutdown_queued = true;
			add_action( 'shutdown', [ $this, 'sync_sitemap' ] );
		}
	}

	/**
	 * Hook: `set_object_terms` (a brand assignment of a product changed).
	 *
	 * @param mixed $object_id Unused.
	 * @param mixed $terms     Unused.
	 * @param mixed $tt_ids    Unused.
	 * @param mixed $taxonomy  Taxonomy.
	 */
	public function on_object_terms( $object_id, $terms, $tt_ids, $taxonomy ): void {
		unset( $object_id, $terms, $tt_ids );
		if ( self::TAXONOMY === $taxonomy ) {
			$this->invalidate();
		}
	}

	/**
	 * Hook: `transition_post_status`.
	 *
	 * @param mixed $new_status New status.
	 * @param mixed $old_status Old status.
	 * @param mixed $post       Post.
	 */
	public function on_transition( $new_status, $old_status, $post ): void {
		if ( $new_status !== $old_status && $post instanceof \WP_Post && 'product' === $post->post_type ) {
			$this->invalidate();
		}
	}

	/**
	 * Hook: `deleted_post`.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public function on_deleted_post( $post_id ): void {
		if ( 'product' === get_post_type( (int) $post_id ) ) {
			$this->invalidate();
		}
	}

	/**
	 * Shutdown: invalidate the Rank Math brand sitemap only when the indexable set changed.
	 */
	public function sync_sitemap(): void {
		$hash = md5( implode( ',', $this->indexable_ids() ) );
		if ( get_option( self::HASH_OPTION, '' ) === $hash ) {
			return;
		}
		if ( false === get_option( self::HASH_OPTION, false ) ) {
			add_option( self::HASH_OPTION, $hash, '', 'no' );
		} else {
			update_option( self::HASH_OPTION, $hash, false );
		}
		$this->rank_math->invalidate_sitemap( self::TAXONOMY );
	}

	/**
	 * One grouped query: published, listable, catalog-visible products per brand term (every brand term, every language).
	 *
	 * @return array<int,int>
	 */
	private function counts(): array {
		if ( null !== self::$counts ) {
			return self::$counts;
		}
		global $wpdb;

		$hidden = 0;
		$woo    = Plugin::instance()->integration( 'woocommerce' );
		if ( $woo instanceof WooCommerce ) {
			$hidden = $woo->hidden_term_tt();
		}
		$not_hidden = $hidden > 0
			? $wpdb->prepare( ' AND NOT EXISTS ( SELECT 1 FROM ' . $wpdb->term_relationships . ' hv WHERE hv.object_id = p.ID AND hv.term_taxonomy_id = %d )', $hidden ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name only.
			: '';

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- table names and our own fragments (`Listable::sql`, a prepared NOT EXISTS) only.
		$sql = $wpdb->prepare(
			'SELECT tt.term_id, COUNT(DISTINCT p.ID) FROM ' . $wpdb->term_taxonomy . ' tt
			INNER JOIN ' . $wpdb->term_relationships . ' tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
			INNER JOIN ' . $wpdb->posts . ' p ON p.ID = tr.object_id AND p.post_type = %s AND p.post_status = %s' . Listable::sql( 'p' ) . $not_hidden . '
			WHERE tt.taxonomy = %s GROUP BY tt.term_id',
			'product',
			'publish',
			self::TAXONOMY
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		$out  = [];
		$rows = $wpdb->get_results( $sql, ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row[0] ] = (int) $row[1];
		}
		self::$counts = $out;
		return $out;
	}
}
