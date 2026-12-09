<?php
/**
 * The ONE SQL builder of the text worklist (TASK-083): filters -> joins / where, counters, page ids, keyset batches. Used by the
 * «Тексти» tab, the CSV export and the CLI, so "counters = list = export" holds by construction.
 *
 * Population = product posts (not variations) with status publish / draft / pending / private and `_vx_partner` = protovar. Text state
 * = `_vx_desc_source` (empty / unknown = `feed`, like `TextState::state()`). Gate = `_vx_idx` = 1 (missing = no, like the sitemap rule).
 * Every value reaches SQL through `$wpdb->prepare()` (or is cast to int); the filter array is whitelisted by `normalize()`.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Seo\ProductIndexGate;
use Vextra\Core\Multilang\UntranslatedRu;

final class TextQuery {

	public const PER_PAGES = [ 20, 50, 100 ];
	public const SORTS     = [
		'id_desc'   => 'p.ID DESC',
		'id_asc'    => 'p.ID ASC',
		'name_asc'  => 'p.post_title ASC, p.ID DESC',
		'name_desc' => 'p.post_title DESC, p.ID DESC',
	];

	/**
	 * Product category tree (id => [name, parent, count, description]), one query per request.
	 *
	 * @var array<int,array{name:string,parent:int,count:int,description:string}>|null
	 */
	private static ?array $tree = null;

	/**
	 * Polylang adapter (null = not ready / absent).
	 *
	 * @var Polylang|null
	 */
	private ?Polylang $pll;

	/**
	 * Language slug => term_taxonomy_id (memo).
	 *
	 * @var array<string,int>|null
	 */
	private ?array $lang_tt = null;

	public function __construct( ?Polylang $pll ) {
		$this->pll = $pll;
	}

	/**
	 * Whitelist raw (already unslashed) request values into a filter array.
	 *
	 * @param array<string,mixed> $raw Raw values.
	 * @return array{state:string,thin:string,gate:string,ru:bool,tier:string,cat:int,lang:string,s:string,sort:string}
	 */
	public function normalize( array $raw ): array {
		$str = static fn( string $k ): string => isset( $raw[ $k ] ) && is_scalar( $raw[ $k ] ) ? (string) $raw[ $k ] : '';
		$f   = [
			'state' => '',
			'thin'  => '',
			'gate'  => '',
			'ru'    => false,
			'tier'  => '',
			'cat'   => 0,
			'lang'  => '',
			's'     => '',
			'sort'  => 'id_desc',
		];

		$v = sanitize_key( $str( 'state' ) );
		if ( in_array( $v, TextState::SOURCES, true ) ) {
			$f['state'] = $v;
		}
		foreach ( [ 'thin', 'gate' ] as $k ) {
			$v = sanitize_key( $str( $k ) );
			if ( in_array( $v, [ 'yes', 'no' ], true ) ) {
				$f[ $k ] = $v;
			}
		}
		$f['ru'] = '1' === $str( 'ru' );
		$v       = strtoupper( sanitize_text_field( $str( 'tier' ) ) );
		if ( 'NONE' === $v ) {
			$f['tier'] = 'none';
		} elseif ( in_array( $v, TextState::TIERS, true ) ) {
			$f['tier'] = $v;
		}
		$f['cat'] = absint( $str( 'cat' ) );
		$v        = sanitize_key( $str( 'tl' ) );
		if ( '' !== $v && isset( $this->lang_tt()[ $v ] ) ) {
			$f['lang'] = $v;
		}
		$f['s'] = mb_substr( sanitize_text_field( $str( 's' ) ), 0, 100 );
		$v      = sanitize_key( $str( 'sort' ) );
		if ( isset( self::SORTS[ $v ] ) ) {
			$f['sort'] = $v;
		}
		return $f;
	}

	/**
	 * Per-page value from a request (whitelist 20 / 50 / 100, default 50, never above 100).
	 *
	 * @param mixed $raw Raw value.
	 */
	public static function per_page( $raw ): int {
		$n = is_scalar( $raw ) ? absint( $raw ) : 0;
		if ( in_array( $n, self::PER_PAGES, true ) ) {
			return $n;
		}
		return $n > 100 ? 100 : 50;
	}

	/**
	 * Language slug => term_taxonomy_id of the language terms (empty without Polylang).
	 *
	 * @return array<string,int>
	 */
	public function lang_tt(): array {
		if ( null !== $this->lang_tt ) {
			return $this->lang_tt;
		}
		$this->lang_tt = [];
		if ( null !== $this->pll ) {
			// The adapter's map key is the value `term_relationships` stores for a post (same contract as `Recommend\Pool`): no extra query.
			foreach ( $this->pll->language_term_map() as $term_id => $slug ) {
				$this->lang_tt[ $slug ] = (int) $term_id;
			}
		}
		return $this->lang_tt;
	}

	/**
	 * Language slug by term_taxonomy_id.
	 *
	 * @return array<int,string>
	 */
	public function tt_lang(): array {
		return array_flip( $this->lang_tt() );
	}

	/**
	 * SQL expressions.
	 *
	 * @return array<string,string>
	 */
	private static function expr(): array {
		$states = "'" . implode( "','", array_diff( TextState::SOURCES, [ 'feed' ] ) ) . "'";
		$tiers  = "'" . implode( "','", TextState::TIERS ) . "'";
		return [
			'state'    => "IF(ms.meta_value IN ({$states}),ms.meta_value,'feed')",
			'tier'     => "IF(mt.meta_value IN ({$tiers}),mt.meta_value,'none')",
			'tier_in'  => $tiers,
			'thin_yes' => "(mh.meta_value IS NOT NULL AND mh.meta_value NOT IN ('','0'))",
			'thin_no'  => "(mh.meta_value IS NULL OR mh.meta_value IN ('','0'))",
			'gate_yes' => "mi.meta_value = '1'",
			'gate_no'  => "(mi.meta_value IS NULL OR mi.meta_value <> '1')",
		];
	}

	/**
	 * FROM + WHERE for a filter set.
	 *
	 * @param array<string,mixed> $f    Normalised filters.
	 * @param string[]            $need Extra join aliases (ms, mt, mh, mi, mr, tl).
	 * @return array{0:string,1:array<int,mixed>} SQL (placeholders) and args.
	 */
	private function from_where( array $f, array $need = [] ): array {
		global $wpdb;
		$x = self::expr();
		if ( '' !== $f['state'] ) {
			$need[] = 'ms';
		}
		if ( '' !== $f['tier'] ) {
			$need[] = 'mt';
		}
		if ( '' !== $f['thin'] ) {
			$need[] = 'mh';
		}
		if ( '' !== $f['gate'] ) {
			$need[] = 'mi';
		}
		if ( ! empty( $f['ru'] ) ) {
			$need[] = 'mr';
		}
		if ( '' !== $f['lang'] ) {
			$need[] = 'tl';
		}
		$need = array_unique( $need );

		$sql  = " FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} mp ON mp.post_id = p.ID AND mp.meta_key = %s AND mp.meta_value = %s";
		$args = [ ProductBuilder::META_PARTNER, ProductBuilder::PARTNER ];
		$meta = [
			'ms' => ProductBuilder::META_SOURCE,
			'mt' => TextState::META_TIER,
			'mh' => ProductBuilder::META_THIN,
			'mi' => ProductIndexGate::META,
			'mr' => UntranslatedRu::META,
		];
		foreach ( $meta as $alias => $key ) {
			if ( in_array( $alias, $need, true ) ) {
				$sql   .= " LEFT JOIN {$wpdb->postmeta} {$alias} ON {$alias}.post_id = p.ID AND {$alias}.meta_key = %s";
				$args[] = $key;
			}
		}
		if ( in_array( 'tl', $need, true ) ) {
			$tts  = array_values( $this->lang_tt() );
			$sql .= array() !== $tts
				? " LEFT JOIN {$wpdb->term_relationships} tl ON tl.object_id = p.ID AND tl.term_taxonomy_id IN (" . implode( ',', array_map( 'intval', $tts ) ) . ')'
				: " LEFT JOIN {$wpdb->term_relationships} tl ON 1 = 0";
		}

		// TASK-085: duplicate losers (draft + 301) are not text work: excluded from the worklist, CSV export and counters.
		$sql   .= " LEFT JOIN {$wpdb->postmeta} mg ON mg.post_id = p.ID AND mg.meta_key = %s";
		$args[] = ProductBuilder::META_GROUP_ST;
		$sql   .= " WHERE p.post_type = 'product' AND p.post_status IN ('publish','draft','pending','private') AND ( mg.meta_value IS NULL OR mg.meta_value <> %s )";
		$args[] = DupReview::STATE;
		if ( '' !== $f['state'] ) {
			$sql   .= " AND {$x['state']} = %s";
			$args[] = $f['state'];
		}
		if ( '' !== $f['thin'] ) {
			$sql .= ' AND ' . $x[ 'yes' === $f['thin'] ? 'thin_yes' : 'thin_no' ];
		}
		if ( '' !== $f['gate'] ) {
			$sql .= ' AND ' . $x[ 'yes' === $f['gate'] ? 'gate_yes' : 'gate_no' ];
		}
		if ( ! empty( $f['ru'] ) ) {
			$sql .= " AND mr.meta_value = '1'";
		}
		if ( '' !== $f['tier'] ) {
			if ( 'none' === $f['tier'] ) {
				$sql .= " AND (mt.meta_value IS NULL OR mt.meta_value NOT IN ({$x['tier_in']}))";
			} else {
				$sql   .= ' AND mt.meta_value = %s';
				$args[] = $f['tier'];
			}
		}
		if ( '' !== $f['lang'] ) {
			$sql   .= ' AND tl.term_taxonomy_id = %d';
			$args[] = (int) ( $this->lang_tt()[ $f['lang'] ] ?? 0 );
		}
		if ( (int) $f['cat'] > 0 ) {
			$terms = $this->category_family( (int) $f['cat'] );
			$sql  .= " AND EXISTS (SELECT 1 FROM {$wpdb->term_relationships} tc INNER JOIN {$wpdb->term_taxonomy} ttc ON ttc.term_taxonomy_id = tc.term_taxonomy_id AND ttc.taxonomy = 'product_cat' WHERE tc.object_id = p.ID AND ttc.term_id IN (" . implode( ',', array_map( 'intval', $terms ) ) . '))';
		}
		if ( '' !== $f['s'] ) {
			$sql   .= ' AND p.post_title LIKE %s';
			$args[] = '%' . $wpdb->esc_like( $f['s'] ) . '%';
		}
		return [ $sql, $args ];
	}

	/**
	 * Category + descendants + their translations (a filter by the UA category finds the RU twins too).
	 *
	 * @param int $cat Term id.
	 * @return int[]
	 */
	private function category_family( int $cat ): array {
		$tree = self::tree();
		$ids  = [ $cat ];
		$todo = [ $cat ];
		while ( array() !== $todo ) {
			$cur = array_pop( $todo );
			foreach ( $tree as $id => $t ) {
				if ( $t['parent'] === $cur && ! in_array( $id, $ids, true ) ) {
					$ids[]  = $id;
					$todo[] = $id;
				}
			}
		}
		if ( null !== $this->pll ) {
			foreach ( $ids as $id ) {
				foreach ( $this->pll->term_translations( $id ) as $tr ) {
					if ( (int) $tr > 0 ) {
						$ids[] = (int) $tr;
					}
				}
			}
		}
		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/**
	 * Prepare helper (no args = SQL as is).
	 *
	 * @param string           $sql  SQL with placeholders.
	 * @param array<int,mixed> $args Args.
	 */
	private static function prep( string $sql, array $args ): string {
		global $wpdb;
		return array() === $args ? $sql : (string) $wpdb->prepare( $sql, ...$args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Rows matching the filter (ONE count query).
	 *
	 * @param array<string,mixed> $f Normalised filters.
	 */
	public function total( array $f ): int {
		global $wpdb;
		[ $sql, $args ] = $this->from_where( $f );
		return (int) $wpdb->get_var( self::prep( 'SELECT COUNT(*)' . $sql, $args ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * One page of rows with every list column (ONE query, no per-row meta / object reads afterwards).
	 *
	 * @param array<string,mixed> $f      Normalised filters.
	 * @param int                 $limit  Page size (1..100).
	 * @param int                 $offset Offset.
	 * @return array<int,array{ID:int,title:string,status:string,content:string,state:string,tier:string,thin:bool,gate:bool,ru:bool}>
	 */
	public function page( array $f, int $limit, int $offset ): array {
		global $wpdb;
		$x              = self::expr();
		[ $sql, $args ] = $this->from_where( $f, [ 'ms', 'mt', 'mh', 'mi', 'mr' ] );
		$order          = self::SORTS[ $f['sort'] ] ?? self::SORTS['id_desc'];
		$args[]         = max( 1, min( 100, $limit ) );
		$args[]         = max( 0, $offset );
		$cols           = "p.ID, p.post_title, p.post_status, p.post_content, {$x['state']} AS st, {$x['tier']} AS tr, IF({$x['thin_yes']},1,0) AS thin, IF({$x['gate_yes']},1,0) AS gate, IF(mr.meta_value = '1',1,0) AS ru";
		$out            = [];
		foreach ( (array) $wpdb->get_results( self::prep( 'SELECT ' . $cols . $sql . ' ORDER BY ' . $order . ' LIMIT %d OFFSET %d', $args ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
			$out[] = [
				'ID'      => (int) $r['ID'],
				'title'   => (string) $r['post_title'],
				'status'  => (string) $r['post_status'],
				'content' => (string) $r['post_content'],
				'state'   => (string) $r['st'],
				'tier'    => (string) $r['tr'],
				'thin'    => '1' === (string) $r['thin'],
				'gate'    => '1' === (string) $r['gate'],
				'ru'      => '1' === (string) $r['ru'],
			];
		}
		return $out;
	}

	/**
	 * Keyset batch for the export: `ID, post_title, post_content` of up to `$limit` rows with `ID > $last`, ascending (ONE query).
	 *
	 * @param array<string,mixed> $f     Normalised filters.
	 * @param int                 $last  Last id of the previous batch.
	 * @param int                 $limit Batch size.
	 * @return array<int,array{ID:int,post_title:string,post_content:string}>
	 */
	public function batch( array $f, int $last, int $limit ): array {
		global $wpdb;
		[ $sql, $args ] = $this->from_where( $f );
		$args[]         = $last;
		$args[]         = max( 1, $limit );
		$rows           = (array) $wpdb->get_results( self::prep( 'SELECT p.ID, p.post_title, p.post_content' . $sql . ' AND p.ID > %d ORDER BY p.ID ASC LIMIT %d', $args ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$out            = [];
		foreach ( $rows as $r ) {
			$out[] = [
				'ID'           => (int) $r['ID'],
				'post_title'   => (string) $r['post_title'],
				'post_content' => (string) $r['post_content'],
			];
		}
		return $out;
	}

	/**
	 * Counters of the whole population (four GROUP BY queries): state x language, tier, thin, gate.
	 *
	 * @return array{total:int,state:array<string,array<string,int>>,tier:array<string,int>,thin:array<string,int>,gate:array<string,int>}
	 */
	public function counters(): array {
		global $wpdb;
		$x    = self::expr();
		$base = [
			'state' => '',
			'thin'  => '',
			'gate'  => '',
			'ru'    => false,
			'tier'  => '',
			'cat'   => 0,
			'lang'  => '',
			's'     => '',
			'sort'  => 'id_desc',
		];
		$out  = [
			'total' => 0,
			'state' => [],
			'tier'  => [],
			'thin'  => [
				'yes' => 0,
				'no'  => 0,
			],
			'gate'  => [
				'yes' => 0,
				'no'  => 0,
			],
		];
		$ttl  = $this->tt_lang();

		[ $sql, $args ] = $this->from_where( $base, [ 'ms', 'tl' ] );
		$rows           = (array) $wpdb->get_results( self::prep( "SELECT {$x['state']} AS k, tl.term_taxonomy_id AS l, COUNT(*) AS c" . $sql . ' GROUP BY k, l', $args ), ARRAY_A ); // phpcs:ignore WordPress.DB
		foreach ( $rows as $r ) {
			$lang                                      = '' === (string) $r['l'] || null === $r['l'] ? '' : ( $ttl[ (int) $r['l'] ] ?? '' );
			$out['state'][ (string) $r['k'] ][ $lang ] = ( $out['state'][ (string) $r['k'] ][ $lang ] ?? 0 ) + (int) $r['c'];
		}
		[ $sql, $args ] = $this->from_where( $base, [ 'mt' ] );
		foreach ( (array) $wpdb->get_results( self::prep( "SELECT {$x['tier']} AS k, COUNT(*) AS c" . $sql . ' GROUP BY k', $args ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
			$out['tier'][ (string) $r['k'] ] = (int) $r['c'];
		}
		[ $sql, $args ] = $this->from_where( $base, [ 'mh' ] );
		foreach ( (array) $wpdb->get_results( self::prep( "SELECT IF({$x['thin_yes']},'yes','no') AS k, COUNT(*) AS c" . $sql . ' GROUP BY k', $args ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
			$out['thin'][ (string) $r['k'] ] = (int) $r['c'];
		}
		[ $sql, $args ] = $this->from_where( $base, [ 'mi' ] );
		foreach ( (array) $wpdb->get_results( self::prep( "SELECT IF({$x['gate_yes']},'yes','no') AS k, COUNT(*) AS c" . $sql . ' GROUP BY k', $args ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
			$out['gate'][ (string) $r['k'] ] = (int) $r['c'];
		}
		$out['total'] = $out['gate']['yes'] + $out['gate']['no'];
		return $out;
	}

	/**
	 * Language slug per product id (ONE query; '' = none / no Polylang).
	 *
	 * @param int[] $ids Product ids.
	 * @return array<int,string>
	 */
	public function languages_of( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		$tts = array_values( $this->lang_tt() );
		if ( array() === $ids || array() === $tts ) {
			return [];
		}
		$map = $this->tt_lang();
		$sql = "SELECT object_id, term_taxonomy_id FROM {$wpdb->term_relationships} WHERE object_id IN (" . implode( ',', $ids ) . ') AND term_taxonomy_id IN (' . implode( ',', array_map( 'intval', $tts ) ) . ')';
		$out = [];
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
			$out[ (int) $r['object_id'] ] = $map[ (int) $r['term_taxonomy_id'] ] ?? '';
		}
		return $out;
	}

	/**
	 * Of the given ids: those that are Protovar products in an editable status (ONE query).
	 *
	 * @param int[] $ids Candidate ids.
	 * @return int[]
	 */
	public function protovar_ids( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $i ): bool => $i > 1 ) ) );
		if ( array() === $ids ) {
			return [];
		}
		$sql = "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} mp ON mp.post_id = p.ID AND mp.meta_key = %s AND mp.meta_value = %s LEFT JOIN {$wpdb->postmeta} mg ON mg.post_id = p.ID AND mg.meta_key = %s WHERE p.post_type = 'product' AND p.post_status IN ('publish','draft','pending','private') AND ( mg.meta_value IS NULL OR mg.meta_value <> %s ) AND p.ID IN (" . implode( ',', $ids ) . ')';
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, ProductBuilder::META_PARTNER, ProductBuilder::PARTNER, ProductBuilder::META_GROUP_ST, DupReview::STATE ) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Product category tree (id => name / parent / own count / description), one query per request.
	 *
	 * @return array<int,array{name:string,parent:int,count:int,description:string}>
	 */
	public static function tree(): array {
		global $wpdb;
		if ( null !== self::$tree ) {
			return self::$tree;
		}
		self::$tree = [];
		$rows       = (array) $wpdb->get_results( "SELECT t.term_id, t.name, tt.parent, tt.count, tt.description FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = 'product_cat'", ARRAY_A ); // phpcs:ignore WordPress.DB
		foreach ( $rows as $r ) {
			self::$tree[ (int) $r['term_id'] ] = [
				'name'        => html_entity_decode( (string) $r['name'], ENT_QUOTES, 'UTF-8' ),
				'parent'      => (int) $r['parent'],
				'count'       => (int) $r['count'],
				'description' => (string) $r['description'],
			];
		}
		return self::$tree;
	}

	/**
	 * Reset the request memo (tests, long CLI runs after term changes).
	 */
	public static function reset(): void {
		self::$tree = null;
	}

	/**
	 * Category path «A > B > C» of a term id.
	 *
	 * @param int $term_id Term id.
	 */
	public static function path( int $term_id ): string {
		$tree  = self::tree();
		$parts = [];
		$guard = 0;
		while ( $term_id > 0 && isset( $tree[ $term_id ] ) && $guard++ < 12 ) {
			array_unshift( $parts, $tree[ $term_id ]['name'] );
			$term_id = $tree[ $term_id ]['parent'];
		}
		return implode( ' > ', $parts );
	}

	/**
	 * Primary category of MANY products with ONE query (no term-cache priming, no per-row calls): product id => term id (0 = none).
	 *
	 * @param int[] $ids Product ids.
	 * @return array<int,int>
	 */
	public static function primary_terms( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$out = array_fill_keys( $ids, 0 );
		if ( array() === $ids ) {
			return $out;
		}
		$tree    = self::tree();
		$default = (int) get_option( 'default_product_cat', 0 );
		$sql     = "SELECT tr.object_id, tt.term_id FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat' WHERE tr.object_id IN (" . implode( ',', $ids ) . ')';
		$best    = [];
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB
			$pid   = (int) $r['object_id'];
			$tid   = (int) $r['term_id'];
			$depth = $tid === $default ? -1 : self::depth( $tid, $tree );
			if ( ! isset( $best[ $pid ] ) || $depth > $best[ $pid ][1] || ( $depth === $best[ $pid ][1] && $tid < $best[ $pid ][0] ) ) {
				$best[ $pid ] = [ $tid, $depth ];
			}
		}
		foreach ( $best as $pid => $b ) {
			$out[ $pid ] = $b[0];
		}
		return $out;
	}

	/**
	 * Depth of a category in the tree (root = 0).
	 *
	 * @param int                                                                   $id   Term id.
	 * @param array<int,array{name:string,parent:int,count:int,description:string}> $tree Tree.
	 */
	private static function depth( int $id, array $tree ): int {
		$depth = 0;
		$cur   = $tree[ $id ]['parent'] ?? 0;
		while ( $cur > 0 && $depth < 12 ) {
			++$depth;
			$cur = $tree[ $cur ]['parent'] ?? 0;
		}
		return $depth;
	}

	/**
	 * Primary category of a product: the deepest of its product_cat terms (ties: lowest id), the default category only when nothing else.
	 * Reads the post term cache (prime it with `update_object_term_cache()` for many products).
	 *
	 * @param int $product_id Product id.
	 * @return int Term id, 0 = none.
	 */
	public static function primary_term( int $product_id ): int {
		$terms = get_object_term_cache( $product_id, 'product_cat' ); // Cache read only: no get_post() per row once the page is primed.
		if ( false === $terms ) {
			$terms = get_the_terms( $product_id, 'product_cat' );
		}
		if ( ! is_array( $terms ) || array() === $terms ) {
			return 0;
		}
		$default = (int) get_option( 'default_product_cat', 0 );
		$best    = 0;
		$best_d  = -1;
		$tree    = self::tree();
		foreach ( $terms as $t ) {
			if ( ! $t instanceof \WP_Term ) {
				continue;
			}
			$id    = (int) $t->term_id;
			$depth = $id === $default ? -1 : self::depth( $id, $tree );
			if ( $depth > $best_d || ( $depth === $best_d && $id < $best ) ) {
				$best   = $id;
				$best_d = $depth;
			}
		}
		return $best;
	}
}
