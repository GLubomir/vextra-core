<?php
/**
 * Untranslated RU product twins (TASK-072, ADR-009 section 4 + SEO review BLOCK 2).
 *
 * ONE predicate: `is_untranslated( $post_id )` = some member of the product's Polylang translation group carries meta
 * `_vx_ru_untranslated = '1'` (the importer sets it on the RU twin). While it is true:
 * - the non-default-language member (RU) gets `noindex, follow` through Rank Math's robots filter (meta tag, never robots.txt);
 * - NO hreflang on any member (`Hreflang::is_suppressed()` asks this class);
 * - the RU URL is dropped from the Rank Math sitemap (`rank_math/sitemap/entry`);
 * - canonical stays self and the language switcher is untouched.
 * Lifting = set the meta to '0' or delete it (translation saved): index + hreflang + sitemap come back in one step; every change of the
 * meta invalidates the stored product sitemap. The stored `rank_math_robots` meta is never used for this (the flag is the single source).
 *
 * Cost: on a singular product request one `get_post_meta` (meta cache of the queried post) + one for the twin; nothing on other pages.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Multilang;

use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Integrations\RankMath\RankMath;

final class UntranslatedRu {

	public const META = '_vx_ru_untranslated';

	/**
	 * Adapter for the static predicate.
	 *
	 * @var Polylang|null
	 */
	private static ?Polylang $pll = null;

	/**
	 * Per-request memo: post id => bool.
	 *
	 * @var array<int,bool>
	 */
	private static array $memo = [];

	/**
	 * Sitemap exclusion set (post ids), built once per sitemap request.
	 *
	 * @var array<int,bool>|null
	 */
	private ?array $excluded = null;

	/**
	 * Rank Math adapter.
	 *
	 * @var RankMath
	 */
	private RankMath $rank_math;

	public function __construct( Polylang $polylang, RankMath $rank_math ) {
		self::$pll       = $polylang;
		$this->rank_math = $rank_math;
	}

	public function register(): void {
		$this->rank_math->filter_robots( [ $this, 'robots' ] );
		$this->rank_math->filter_sitemap_entry( [ $this, 'sitemap_entry' ] );
		add_action( 'added_post_meta', [ $this, 'on_meta' ], 10, 3 );
		add_action( 'updated_post_meta', [ $this, 'on_meta' ], 10, 3 );
		add_action( 'deleted_post_meta', [ $this, 'on_meta' ], 10, 3 );
	}

	/**
	 * Is the product's translation group untranslated (group-level).
	 *
	 * @param int $post_id Product id (any language).
	 */
	public static function is_untranslated( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}
		if ( isset( self::$memo[ $post_id ] ) ) {
			return self::$memo[ $post_id ];
		}
		$ids = [ $post_id ];
		if ( null !== self::$pll ) {
			$ids = array_values( array_unique( array_merge( $ids, array_values( self::$pll->translations( $post_id ) ) ) ) );
		}
		$flag = false;
		foreach ( $ids as $id ) {
			if ( '1' === (string) get_post_meta( (int) $id, self::META, true ) ) {
				$flag = true;
				break;
			}
		}
		self::$memo[ $post_id ] = $flag;
		return $flag;
	}

	/**
	 * Is this post the non-default-language member of an untranslated group.
	 *
	 * @param int $post_id Post id.
	 */
	public static function is_hidden_twin( int $post_id ): bool {
		if ( null === self::$pll || 'product' !== get_post_type( $post_id ) ) {
			return false;
		}
		$lang = self::$pll->post_language( $post_id );
		return '' !== $lang && $lang !== self::$pll->default_language() && self::is_untranslated( $post_id );
	}

	/**
	 * Rank Math robots: `noindex, follow` on the RU member.
	 *
	 * @param mixed $robots Directive map.
	 * @return mixed
	 */
	public function robots( $robots ) {
		if ( ! is_array( $robots ) || ! is_singular( 'product' ) ) {
			return $robots;
		}
		if ( self::is_hidden_twin( (int) get_queried_object_id() ) ) {
			$robots['index']  = 'noindex';
			$robots['follow'] = 'follow';
		}
		return $robots;
	}

	/**
	 * Sitemap entry: drop RU members of untranslated groups.
	 *
	 * @param mixed  $url    Entry.
	 * @param string $type   post|term|user.
	 * @param mixed  $object Object.
	 * @return mixed
	 */
	public function sitemap_entry( $url, $type = '', $object = null ) {
		// Rank Math passes a row object of its own SQL (stdClass with ID + post_type), not a WP_Post.
		if ( 'post' !== $type || ! is_object( $object ) || ! isset( $object->ID ) || 'product' !== ( $object->post_type ?? '' ) ) {
			return $url;
		}
		return isset( $this->excluded()[ (int) $object->ID ] ) ? [] : $url;
	}

	/**
	 * Meta change of the flag: the stored product sitemap is rebuilt, memo cleared.
	 *
	 * @param mixed $meta_id   Meta id(s).
	 * @param mixed $object_id Post id.
	 * @param mixed $meta_key  Key.
	 */
	public function on_meta( $meta_id, $object_id, $meta_key ): void {
		unset( $meta_id );
		if ( self::META !== $meta_key ) {
			return;
		}
		self::$memo     = [];
		$this->excluded = null;
		$this->rank_math->invalidate_sitemap( 'product' );
		unset( $object_id );
	}

	/**
	 * Ids to drop from the sitemap (one meta query + group lookups of the flagged posts only).
	 *
	 * @return array<int,bool>
	 */
	private function excluded(): array {
		if ( null !== $this->excluded ) {
			return $this->excluded;
		}
		global $wpdb;
		$flagged        = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = '1'", self::META ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
		$this->excluded = [];
		if ( array() === $flagged || null === self::$pll ) {
			return $this->excluded;
		}
		self::$pll->prime_posts( $flagged, 'product' );
		$default = self::$pll->default_language();
		foreach ( $flagged as $id ) {
			$group = self::$pll->translations( $id );
			$group = array() === $group ? [ self::$pll->post_language( $id ) => $id ] : $group;
			foreach ( $group as $lang => $member ) {
				if ( (string) $lang !== $default ) {
					$this->excluded[ (int) $member ] = true;
				}
			}
		}
		return $this->excluded;
	}
}
