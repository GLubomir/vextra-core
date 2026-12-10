<?php
/**
 * Duplicate offers detector (TASK-085): the same product listed by the partner under 2+ offer ids among imported Protovar products.
 *
 * DB data only (never the feed). Candidates: published UA simple Protovar products (`_vx_partner_id = protovar:<id>`; RU twins carry no
 * offer id) whose `_vx_group_state` is `doubtful` or `ignored` (scope `groups`); CLI-only scope `all` adds products without a group state
 * (compared by brand + normalised full name + category). Parents, variations, `merged` and `duplicate` products and drafts are never
 * candidates. Pair tiers (same normalised full name AND same brand required):
 * - `exact`: equal attribute signature (every `pa_*` + local attribute, vendor-code fields ignored) AND equal package (Woo weight / l / w / h);
 * - `likely`: equal attribute signature without dimension / weight / package attributes OR >= 1 shared picture (`_vx_src_sha1`) among the
 *   first 3 pictures of both.
 * Sets = connected components of the pairs minus the owner's «не дублікати» pairs; > MAX_SET members = `big` (listed, never applied).
 * Winner suggestion (pure, `suggest()`): in stock > passes the index gate > more pictures > longer plain text > lower price > older id.
 * collect() = 4 bulk queries (candidates + text length, their meta, their terms, picture sha1s); no per-product object load.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Plugin;
use Vextra\Core\Seo\ProductIndexGate;

final class DupFinder {

	public const MAX_SET   = 10;
	public const MAX_ROWS  = 5000;
	public const SCOPES    = [ 'groups', 'all' ];
	public const TIERS     = [ 'exact', 'likely' ];
	private const DIM_RE   = '/довжин|длин|ширин|висот|высот|глибин|глубин|товщин|толщин|габарит|ваг[аи]|вес\b|діаметр|диаметр|упаков|об\'?єм упак/u';
	private const VCODE_RE = '/артикул|код товар|код виробник|код производител|vendor\s*code|^sku$|^код$/u';
	private const PKG_META = [ '_weight', '_length', '_width', '_height' ];

	/**
	 * Normalised full name: plain (TextSanitizer), lower case, letters + digits only (colour / size words kept).
	 *
	 * @param string $name Name.
	 */
	public static function norm_name( string $name ): string {
		$s = mb_strtolower( TextSanitizer::name( $name ), 'UTF-8' );
		$s = str_replace( [ 'ё', '’', 'ʼ', '\'', '`' ], [ 'е', '', '', '', '' ], $s );
		$s = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s );
		return trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
	}

	/**
	 * Normalised attribute value.
	 *
	 * @param string $v Value.
	 */
	public static function norm_value( string $v ): string {
		$v = mb_strtolower( TextSanitizer::value( $v, 300 ), 'UTF-8' );
		$v = str_replace( [ '’', 'ʼ', '`', 'ё' ], [ '\'', '\'', '\'', 'е' ], $v );
		return trim( (string) preg_replace( '/\s+/u', ' ', $v ) );
	}

	/**
	 * Whether an attribute label is a dimension / weight / package field (ignored by the `likely` tier).
	 *
	 * @param string $label Label (any case).
	 */
	public static function is_dimension( string $label ): bool {
		return 1 === preg_match( self::DIM_RE, mb_strtolower( $label, 'UTF-8' ) );
	}

	/**
	 * Whether an attribute label is a vendor-code field (ignored by both tiers).
	 *
	 * @param string $label Label.
	 */
	public static function is_vendor_code( string $label ): bool {
		return 1 === preg_match( self::VCODE_RE, mb_strtolower( trim( $label ), 'UTF-8' ) );
	}

	/**
	 * Signatures of a params map (`label => normalised value`).
	 *
	 * @param array<string,string> $params Params.
	 * @param array<string,string> $pkg    Package fields (Woo dims) `key => value`.
	 * @return array{exact:string,likely:string}
	 */
	public static function signatures( array $params, array $pkg ): array {
		$all  = [];
		$soft = [];
		foreach ( $params as $label => $value ) {
			$label = mb_strtolower( (string) $label, 'UTF-8' );
			if ( self::is_vendor_code( $label ) ) {
				continue;
			}
			$all[ $label ] = (string) $value;
			if ( ! self::is_dimension( $label ) ) {
				$soft[ $label ] = (string) $value;
			}
		}
		ksort( $all );
		ksort( $soft );
		$p = [];
		foreach ( self::PKG_META as $k ) {
			$v       = (string) ( $pkg[ $k ] ?? '' );
			$p[ $k ] = '' === $v ? '' : (string) (float) $v;
		}
		return [
			'exact'  => md5( (string) wp_json_encode( [ $all, $p ] ) ),
			'likely' => md5( (string) wp_json_encode( $soft ) ),
		];
	}

	/**
	 * Tier of a pair ('' = not duplicates).
	 *
	 * @param array<string,mixed> $a Row.
	 * @param array<string,mixed> $b Row.
	 */
	public static function tier( array $a, array $b ): string {
		if ( '' === (string) $a['nname'] || (string) $a['nname'] !== (string) $b['nname'] || (string) $a['brand'] !== (string) $b['brand'] ) {
			return '';
		}
		if ( (string) $a['sig_exact'] === (string) $b['sig_exact'] ) {
			return 'exact';
		}
		if ( (string) $a['sig_likely'] === (string) $b['sig_likely'] ) {
			return 'likely';
		}
		$sa = array_slice( (array) $a['sha'], 0, 3 );
		$sb = array_slice( (array) $b['sha'], 0, 3 );
		return array() !== array_intersect( $sa, $sb ) ? 'likely' : '';
	}

	/**
	 * Pair key `<low id>-<high id>`.
	 *
	 * @param int $a Id.
	 * @param int $b Id.
	 */
	public static function pair( int $a, int $b ): string {
		return min( $a, $b ) . '-' . max( $a, $b );
	}

	/**
	 * Set key = md5 of the sorted UA product ids.
	 *
	 * @param int[] $ids Ids.
	 */
	public static function key( array $ids ): string {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		sort( $ids );
		return md5( implode( ',', $ids ) );
	}

	/**
	 * Winner suggestion: in stock > index gate > more pictures > longer text > lower price > older (lower) id.
	 *
	 * @param array<int|string,array<string,mixed>> $members Rows.
	 */
	public static function suggest( array $members ): int {
		$list = array_values( $members );
		usort( $list, [ self::class, 'compare' ] );
		return (int) ( $list[0]['id'] ?? 0 );
	}

	/**
	 * Comparator of suggest() (better first).
	 *
	 * @param array<string,mixed> $a Row.
	 * @param array<string,mixed> $b Row.
	 */
	public static function compare( array $a, array $b ): int {
		return [ 'instock' === ( $b['stock'] ?? '' ), (int) ( $b['idx'] ?? 0 ), (int) ( $b['pics'] ?? 0 ), (int) ( $b['text'] ?? 0 ), - (float) ( $b['price'] ?? 0 ), - (int) ( $b['id'] ?? 0 ) ]
			<=> [ 'instock' === ( $a['stock'] ?? '' ), (int) ( $a['idx'] ?? 0 ), (int) ( $a['pics'] ?? 0 ), (int) ( $a['text'] ?? 0 ), - (float) ( $a['price'] ?? 0 ), - (int) ( $a['id'] ?? 0 ) ];
	}

	/**
	 * Build the sets from candidate rows (pure).
	 *
	 * @param array<int,array<string,mixed>> $rows   UA id => row.
	 * @param array<string,bool>             $notdup Pair key => true (owner said «не дублікати»).
	 * @param string                         $scope  groups|all.
	 * @return array{sets:array<string,array<string,mixed>>,stats:array<string,int>}
	 */
	public static function build( array $rows, array $notdup, string $scope = 'groups' ): array {
		$buckets = [];
		foreach ( $rows as $id => $r ) {
			if ( '' === (string) $r['nname'] ) {
				continue;
			}
			$b               = (string) $r['brand'] . '|' . (string) $r['nname'] . ( 'all' === $scope && '' === (string) $r['gkey'] ? '|c' . (int) $r['cat'] : '' );
			$buckets[ $b ][] = (int) $id;
		}
		$parent = [];
		$find   = static function ( int $x ) use ( &$parent ): int {
			while ( $parent[ $x ] !== $x ) {
				$parent[ $x ] = $parent[ $parent[ $x ] ];
				$x            = $parent[ $x ];
			}
			return $x;
		};
		$edges  = [];
		foreach ( $buckets as $ids ) {
			$n = count( $ids );
			if ( $n < 2 ) {
				continue;
			}
			for ( $i = 0; $i < $n; $i++ ) {
				for ( $j = $i + 1; $j < $n; $j++ ) {
					$a = $ids[ $i ];
					$b = $ids[ $j ];
					if ( isset( $notdup[ self::pair( $a, $b ) ] ) ) {
						continue;
					}
					$t = self::tier( $rows[ $a ], $rows[ $b ] );
					if ( '' === $t ) {
						continue;
					}
					$parent[ $a ]                ??= $a;
					$parent[ $b ]                ??= $b;
					$edges[ self::pair( $a, $b ) ] = $t;
					$ra                            = $find( $a );
					$rb                            = $find( $b );
					if ( $ra !== $rb ) {
						$parent[ max( $ra, $rb ) ] = min( $ra, $rb );
					}
				}
			}
		}
		$comp = [];
		foreach ( array_keys( $parent ) as $id ) {
			$comp[ $find( (int) $id ) ][] = (int) $id;
		}
		$sets  = [];
		$stats = [
			'candidates' => count( $rows ),
			'sets'       => 0,
			'exact'      => 0,
			'likely'     => 0,
			'big'        => 0,
			'losers'     => 0,
		];
		foreach ( $comp as $ids ) {
			sort( $ids );
			$tier = 'exact';
			foreach ( $edges as $pk => $t ) {
				[ $a ] = array_map( 'intval', explode( '-', $pk ) );
				if ( 'likely' === $t && in_array( $a, $ids, true ) ) {
					$tier = 'likely';
					break;
				}
			}
			$members = [];
			foreach ( $ids as $id ) {
				$members[ $id ] = self::public_row( $rows[ $id ] );
			}
			$big = count( $ids ) > self::MAX_SET;
			$key = self::key( $ids );
			$sug = self::suggest( $members );
			$gw  = self::gate_warning( $members, $sug );

			$sets[ $key ] = self::with_shared(
				[
					'key'       => $key,
					'tier'      => $tier,
					'big'       => $big,
					'members'   => $members,
					'suggested' => $sug,
					'diff'      => self::diff( $ids, $rows ),
					'gate_warn' => $gw,
					'groups'    => array_values( array_unique( array_filter( array_map( static fn( int $i ): string => (string) $rows[ $i ]['gkey'], $ids ) ) ) ),
				]
			);
			++$stats['sets'];
			++$stats[ $tier ];
			$stats['big']    += $big ? 1 : 0;
			$stats['losers'] += count( $ids ) - 1;
		}
		uasort(
			$sets,
			static fn( array $a, array $b ): int => [ 'exact' === $b['tier'], count( $b['members'] ), (string) $a['key'] ] <=> [ 'exact' === $a['tier'], count( $a['members'] ), (string) $b['key'] ]
		);
		return [
			'sets'  => $sets,
			'stats' => $stats,
		];
	}

	/**
	 * Winner fails the index gate while at least one other member passes it (SEO: excluded from bulk, per-set confirm).
	 *
	 * @param array<int|string,array<string,mixed>> $members Rows.
	 * @param int                                   $winner  Winner id.
	 */
	public static function gate_warning( array $members, int $winner ): bool {
		if ( ! isset( $members[ $winner ] ) || 1 === (int) $members[ $winner ]['idx'] ) {
			return false;
		}
		foreach ( $members as $id => $m ) {
			if ( (int) $id !== $winner && 1 === (int) $m['idx'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Labels of the params whose values differ inside a set (shown on the card, SEO finding 4).
	 *
	 * @param int[]                          $ids  Ids.
	 * @param array<int,array<string,mixed>> $rows Rows.
	 * @return string[]
	 */
	private static function diff( array $ids, array $rows ): array {
		$labels = [];
		foreach ( $ids as $id ) {
			foreach ( array_keys( (array) $rows[ $id ]['params'] ) as $l ) {
				$labels[ (string) $l ] = true;
			}
			foreach ( (array) $rows[ $id ]['pkg'] as $k => $v ) {
				$labels[ 'pkg:' . $k ] = true;
			}
		}
		$out = [];
		foreach ( array_keys( $labels ) as $l ) {
			$vals = [];
			foreach ( $ids as $id ) {
				$vals[] = str_starts_with( $l, 'pkg:' ) ? (string) (float) ( $rows[ $id ]['pkg'][ substr( $l, 4 ) ] ?? 0 ) : (string) ( $rows[ $id ]['params'][ $l ] ?? '' );
			}
			if ( count( array_unique( $vals ) ) > 1 ) {
				$out[] = str_starts_with( $l, 'pkg:' ) ? self::pkg_label( substr( $l, 4 ) ) : $l;
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 12 );
	}

	/**
	 * Package field label.
	 *
	 * @param string $k Meta key.
	 */
	private static function pkg_label( string $k ): string {
		$map = [
			'_weight' => 'вага упаковки',
			'_length' => 'довжина упаковки',
			'_width'  => 'ширина упаковки',
			'_height' => 'висота упаковки',
		];
		return $map[ $k ] ?? $k;
	}

	/**
	 * Stored member row (evidence only; signatures and params dropped).
	 *
	 * @param array<string,mixed> $r Row.
	 * @return array<string,mixed>
	 */
	private static function public_row( array $r ): array {
		return [
			'id'     => (int) $r['id'],
			'offer'  => (string) $r['offer'],
			'name'   => mb_substr( (string) $r['name'], 0, 200 ),
			'price'  => (float) $r['price'],
			'stock'  => (string) $r['stock'],
			'pics'   => (int) $r['pics'],
			'shared' => 0,
			'sha'    => array_slice( (array) $r['sha'], 0, 3 ),
			'text'   => (int) $r['text'],
			'idx'    => (int) $r['idx'],
			'url'    => (string) $r['url'],
			'cat'    => (int) $r['cat'],
			'gkey'   => (string) $r['gkey'],
			'thumb'  => (int) $r['thumb'],
			'ru'     => (int) $r['ru'],
		];
	}

	/**
	 * Shared-picture count per member (pictures of the first 3 that another member also has).
	 *
	 * @param array<string,mixed> $set Set.
	 * @return array<string,mixed>
	 */
	public static function with_shared( array $set ): array {
		$count = [];
		foreach ( (array) $set['members'] as $m ) {
			foreach ( array_unique( (array) $m['sha'] ) as $s ) {
				$count[ $s ] = ( $count[ $s ] ?? 0 ) + 1;
			}
		}
		foreach ( $set['members'] as $id => $m ) {
			$n = 0;
			foreach ( array_unique( (array) $m['sha'] ) as $s ) {
				$n += ( $count[ $s ] ?? 0 ) > 1 ? 1 : 0;
			}
			$set['members'][ $id ]['shared'] = $n;
			unset( $set['members'][ $id ]['sha'] );
		}
		return $set;
	}

	/**
	 * Candidate rows from the DB (4 bulk queries + term / post cache priming for permalinks and twins).
	 *
	 * @param string $scope groups|all.
	 * @return array<int,array<string,mixed>> UA id => row.
	 */
	public static function collect( string $scope = 'groups' ): array {
		global $wpdb;
		$states = 'all' === $scope ? "( gs.meta_value IS NULL OR gs.meta_value IN ( '', 'doubtful', 'ignored' ) )" : "gs.meta_value IN ( 'doubtful', 'ignored' )";
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $states is one of two literals; $in = intval'ed ids.
		$base = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, CHAR_LENGTH( p.post_content ) AS len, mid.meta_value AS pid
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} mid ON mid.post_id = p.ID AND mid.meta_key = %s AND mid.meta_value LIKE %s
				LEFT JOIN {$wpdb->postmeta} gs ON gs.post_id = p.ID AND gs.meta_key = %s
				WHERE p.post_type = 'product' AND p.post_status = 'publish' AND {$states}
				ORDER BY p.ID ASC LIMIT %d",
				ProductBuilder::META_ID,
				$wpdb->esc_like( ProductBuilder::PARTNER . ':' ) . '%',
				ProductBuilder::META_GROUP_ST,
				self::MAX_ROWS
			),
			ARRAY_A
		);
		if ( array() === $base ) {
			return [];
		}
		$rows = [];
		foreach ( $base as $b ) {
			$id          = (int) $b['ID'];
			$rows[ $id ] = [
				'id'         => $id,
				'offer'      => substr( (string) $b['pid'], strlen( ProductBuilder::PARTNER . ':' ) ),
				'name'       => (string) $b['post_title'],
				'nname'      => self::norm_name( (string) $b['post_title'] ),
				'text'       => (int) $b['len'],
				'brand'      => '',
				'params'     => [],
				'pkg'        => [],
				'price'      => 0.0,
				'stock'      => '',
				'pics'       => 0,
				'sha'        => [],
				'idx'        => 0,
				'url'        => '',
				'cat'        => 0,
				'gkey'       => '',
				'thumb'      => 0,
				'ru'         => 0,
				'sig_exact'  => '',
				'sig_likely' => '',
			];
		}
		$ids   = array_keys( $rows );
		$keys  = array_merge( [ '_price', '_stock_status', '_thumbnail_id', '_product_image_gallery', '_product_attributes', ProductIndexGate::META, ProductBuilder::META_GROUP_KEY ], self::PKG_META );
		$first = [];
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$in    = implode( ',', array_map( 'intval', $chunk ) );
			$kin   = "'" . implode( "','", array_map( 'esc_sql', $keys ) ) . "'";
			$metas = (array) $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$in}) AND meta_key IN ({$kin})", ARRAY_A ); // phpcs:ignore WordPress.DB
			foreach ( $metas as $m ) {
				$id = (int) $m['post_id'];
				$v  = (string) $m['meta_value'];
				switch ( (string) $m['meta_key'] ) {
					case '_price':
						$rows[ $id ]['price'] = (float) $v;
						break;
					case '_stock_status':
						$rows[ $id ]['stock'] = $v;
						break;
					case '_thumbnail_id':
						$rows[ $id ]['thumb'] = (int) $v;
						break;
					case '_product_image_gallery':
						$rows[ $id ]['gallery'] = array_values( array_filter( array_map( 'intval', explode( ',', $v ) ) ) );
						break;
					case '_product_attributes':
						$attrs = maybe_unserialize( $v );
						foreach ( is_array( $attrs ) ? $attrs : [] as $a ) {
							if ( is_array( $a ) && empty( $a['is_taxonomy'] ) && '' !== (string) ( $a['name'] ?? '' ) ) {
								$rows[ $id ]['params'][ mb_strtolower( TextSanitizer::value( (string) $a['name'], 100 ), 'UTF-8' ) ] = self::norm_value( (string) ( $a['value'] ?? '' ) );
							}
						}
						break;
					case ProductIndexGate::META:
						$rows[ $id ]['idx'] = '1' === $v ? 1 : 0;
						break;
					case ProductBuilder::META_GROUP_KEY:
						$rows[ $id ]['gkey'] = Grouper::valid_key( $v ) ? $v : '';
						break;
					default:
						$rows[ $id ]['pkg'][ (string) $m['meta_key'] ] = $v;
				}
			}
			$terms = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB
				"SELECT tr.object_id, tt.taxonomy, tt.term_id, tt.parent, t.name FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				WHERE tr.object_id IN ({$in}) AND ( tt.taxonomy IN ( 'product_brand', 'product_cat' ) OR tt.taxonomy LIKE 'pa\\_%' )
				ORDER BY t.name ASC",
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $terms as $t ) {
				$id  = (int) $t['object_id'];
				$tax = (string) $t['taxonomy'];
				if ( 'product_brand' === $tax ) {
					$rows[ $id ]['brand'] = '' === $rows[ $id ]['brand'] ? self::norm_value( (string) $t['name'] ) : $rows[ $id ]['brand'];
				} elseif ( 'product_cat' === $tax ) {
					if ( 0 === $rows[ $id ]['cat'] || (int) $t['parent'] > 0 ) {
						$rows[ $id ]['cat'] = (int) $t['term_id']; // Deepest-ish: a child term wins over a root term.
					}
				} else {
					$label                           = mb_strtolower( function_exists( 'wc_attribute_label' ) ? (string) wc_attribute_label( $tax ) : $tax, 'UTF-8' );
					$prev                            = (string) ( $rows[ $id ]['params'][ $label ] ?? '' );
					$rows[ $id ]['params'][ $label ] = ( '' === $prev ? '' : $prev . '|' ) . self::norm_value( (string) $t['name'] );
				}
			}
		}
		foreach ( $rows as $id => $r ) {
			$first[ $id ]        = array_slice( array_values( array_unique( array_filter( array_merge( [ (int) $r['thumb'] ], (array) ( $r['gallery'] ?? [] ) ) ) ) ), 0, 3 );
			$rows[ $id ]['pics'] = count( array_unique( array_filter( array_merge( [ (int) $r['thumb'] ], (array) ( $r['gallery'] ?? [] ) ) ) ) );
			unset( $rows[ $id ]['gallery'] );
		}
		$atts = array() === $first ? [] : array_values( array_unique( array_merge( ...array_values( $first ) ) ) );
		$sha  = [];
		foreach ( array_chunk( $atts, 1000 ) as $chunk ) {
			$in = implode( ',', array_map( 'intval', $chunk ) );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s AND post_id IN ({$in})", Images::SHA_META ), ARRAY_A ) as $s ) { // phpcs:ignore WordPress.DB
				$sha[ (int) $s['post_id'] ] = (string) $s['meta_value'];
			}
		}
		$pll = Plugin::instance()->integration( 'polylang' );
		$pll = $pll instanceof Polylang && $pll->is_ready() ? $pll : null;
		if ( null !== $pll ) {
			$pll->prime_posts( $ids, 'product' );
		} else {
			_prime_post_caches( $ids, false, false );
		}
		foreach ( $rows as $id => $r ) {
			$rows[ $id ]['sha']        = array_values( array_filter( array_map( static fn( int $a ): string => (string) ( $sha[ $a ] ?? '' ), $first[ $id ] ) ) );
			$sig                       = self::signatures( (array) $r['params'], (array) $r['pkg'] );
			$rows[ $id ]['sig_exact']  = $sig['exact'];
			$rows[ $id ]['sig_likely'] = $sig['likely'];
			$rows[ $id ]['url']        = (string) get_permalink( $id );
			$ru                        = null !== $pll ? $pll->translate_post( $id, 'ru' ) : 0;
			$rows[ $id ]['ru']         = $ru > 1 && $ru !== $id ? $ru : 0;
		}
		return $rows;
	}
}
