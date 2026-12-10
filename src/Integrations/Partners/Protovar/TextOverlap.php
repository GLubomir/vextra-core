<?php
/**
 * "Too similar" check of a product text (TASK-083, docs/seo/product-descriptions-plan.md §4): shingles = 5 consecutive words of the
 * lower-cased plain text (letters / digits only, multibyte safe, UA + RU). Overlap % = shared shingles / shingles of the NEW text
 * (`null` = "n/a": fewer than 5 words). Compared against (a) `_vx_feed_text` of the same product, (b) our other texts of the same
 * primary category + language (state `ai_draft|reviewed|manual`, newest 200, ONE query per category + language per request),
 * (c) the other rows of the same import file. Threshold 30 % (filter `vextra/core/texts/overlap_threshold`), never blocking.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Polylang\Polylang;

final class TextOverlap {

	public const THRESHOLD   = 30;
	public const WINDOW      = 5;
	public const SIBLING_CAP = 200;

	/**
	 * Sibling shingle sets per `category:lang` (memo): list of [id, name, set].
	 *
	 * @var array<string,array<int,array{0:int,1:string,2:array<int,bool>}>>
	 */
	private static array $siblings = [];

	/**
	 * Number of sibling SQL queries run in this request (tests).
	 *
	 * @var int
	 */
	public static int $sibling_queries = 0;

	/**
	 * Threshold in percent (filtered, 1..100).
	 */
	public static function threshold(): int {
		/**
		 * Overlap percent above which a text is flagged (warning only, never blocking).
		 *
		 * @param int $threshold Default 30.
		 */
		return max( 1, min( 100, (int) apply_filters( 'vextra/core/texts/overlap_threshold', self::THRESHOLD ) ) );
	}

	/**
	 * Shingle set of a plain text (hash => true). Empty set when fewer than 5 words.
	 *
	 * @param string $plain Plain text (any case).
	 * @return array<int,bool>
	 */
	public static function shingles( string $plain ): array {
		$s = mb_strtolower( $plain, 'UTF-8' );
		$s = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s );
		$w = preg_split( '/\s+/u', trim( $s ), -1, PREG_SPLIT_NO_EMPTY );
		$w = is_array( $w ) ? $w : [];
		$n = count( $w );
		if ( $n < self::WINDOW ) {
			return [];
		}
		$out = [];
		for ( $i = 0; $i <= $n - self::WINDOW; ++$i ) {
			$out[ crc32( implode( ' ', array_slice( $w, $i, self::WINDOW ) ) ) ] = true;
		}
		return $out;
	}

	/**
	 * Overlap percent of `$new` inside `$other` (0..100), shared shingles / shingles of the new text.
	 *
	 * @param array<int,bool> $new   Shingles of the new text.
	 * @param array<int,bool> $other Shingles of the compared text.
	 */
	public static function percent( array $new, array $other ): int {
		if ( array() === $new || array() === $other ) {
			return 0;
		}
		$shared = count( array_intersect_key( $new, $other ) );
		return (int) round( 100 * $shared / count( $new ) );
	}

	/**
	 * Closest match of a new text.
	 *
	 * @param string                                             $plain     Plain new text.
	 * @param int                                                $id        Product id (excluded from siblings).
	 * @param string                                             $feed      Stored plain feed text of the product (`_vx_feed_text`, '' = not stored).
	 * @param array<int,array{0:int,1:string,2:array<int,bool>}> $file   Other rows of the same file: [id, name, shingles].
	 * @param ?Polylang                                          $pll       Adapter (language of the siblings).
	 * @return array{pct:?int,id:int,name:string,src:string,feed_known:bool} `pct` null = n/a (< 5 words); src feed|sibling|file|''.
	 */
	public static function check( string $plain, int $id, string $feed = '', array $file = [], ?Polylang $pll = null ): array {
		$set = self::shingles( $plain );
		$res = [
			'pct'        => null,
			'id'         => 0,
			'name'       => '',
			'src'        => '',
			'feed_known' => '' !== $feed,
		];
		if ( array() === $set ) {
			return $res;
		}
		$res['pct'] = 0;
		$best       = static function ( int $pct, int $mid, string $name, string $src ) use ( &$res ): void {
			if ( $pct > (int) $res['pct'] ) {
				$res['pct']  = $pct;
				$res['id']   = $mid;
				$res['name'] = $name;
				$res['src']  = $src;
			}
		};

		if ( '' !== $feed ) {
			$best( self::percent( $set, self::shingles( $feed ) ), $id, '', 'feed' );
		}
		foreach ( self::siblings_of( $id, $pll ) as [ $sid, $sname, $sset ] ) {
			if ( $sid !== $id ) {
				$best( self::percent( $set, $sset ), $sid, $sname, 'sibling' );
			}
		}
		foreach ( $file as [ $fid, $fname, $fset ] ) {
			if ( $fid !== $id ) {
				$best( self::percent( $set, $fset ), $fid, $fname, 'file' );
			}
		}
		return $res;
	}

	/**
	 * Own texts (ai_draft / reviewed / manual) of the same primary category and language, newest 200.
	 *
	 * @param int       $id  Product id (its primary category + language define the group).
	 * @param ?Polylang $pll Adapter.
	 * @return array<int,array{0:int,1:string,2:array<int,bool>}>
	 */
	private static function siblings_of( int $id, ?Polylang $pll ): array {
		global $wpdb;
		$term = TextQuery::primary_term( $id );
		if ( $term <= 0 ) {
			return [];
		}
		$lang = null !== $pll ? $pll->post_language( $id ) : '';
		$key  = $term . ':' . $lang;
		if ( isset( self::$siblings[ $key ] ) ) {
			return self::$siblings[ $key ];
		}
		$join    = '';
		$ordered = [ ProductBuilder::META_PARTNER, ProductBuilder::PARTNER, ProductBuilder::META_SOURCE ];
		if ( '' !== $lang ) {
			$tt = ( new TextQuery( $pll ) )->lang_tt()[ $lang ] ?? 0;
			if ( $tt > 0 ) {
				$join      = " INNER JOIN {$wpdb->term_relationships} tl ON tl.object_id = p.ID AND tl.term_taxonomy_id = %d";
				$ordered[] = $tt;
			}
		}
		$ordered[] = $term;
		$ordered[] = self::SIBLING_CAP;
		++self::$sibling_queries;
		$sql = "SELECT p.ID, p.post_title, p.post_content FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} mp ON mp.post_id = p.ID AND mp.meta_key = %s AND mp.meta_value = %s INNER JOIN {$wpdb->postmeta} ms ON ms.post_id = p.ID AND ms.meta_key = %s AND ms.meta_value IN ('ai_draft','reviewed','manual')"
			. $join
			. " INNER JOIN {$wpdb->term_relationships} tc ON tc.object_id = p.ID INNER JOIN {$wpdb->term_taxonomy} ttc ON ttc.term_taxonomy_id = tc.term_taxonomy_id AND ttc.taxonomy = 'product_cat' AND ttc.term_id = %d"
			. " WHERE p.post_type = 'product' AND p.post_status IN ('publish','draft','pending','private') ORDER BY p.ID DESC LIMIT %d";

		$out = [];
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, ...$ordered ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
			$set = self::shingles( TextState::plain( (string) $r['post_content'] ) );
			if ( array() !== $set ) {
				$out[] = [ (int) $r['ID'], (string) $r['post_title'], $set ];
			}
		}
		self::$siblings[ $key ] = $out;
		return $out;
	}

	/**
	 * Drop the sibling memo (tests; after a long import chunk).
	 */
	public static function reset(): void {
		self::$siblings        = [];
		self::$sibling_queries = 0;
	}
}
