<?php
/**
 * Product slug rule of the Protovar import (TASK-079, ADR-002 rule 8 amended: products <= 75 chars).
 *
 * One source of the slug logic (importer, variable parents, RU twins, `reslug` migration). Slugs are set ONCE (never touched by sync).
 *
 * Composition: core name -> model code -> colour -> volume -> size, each token only when the name does not already carry it.
 * - core name = the sanitised name WITHOUT parenthetical marketing text (`( ... )`, `[ ... ]`); a bracket holding only a model code
 *   (`(579-230)`) or a quantity (`(4 шт)`) is unwrapped and kept; Cyrillic filler words (`для`, `та`, `з`, `і`, `с`, `из` ...) are dropped
 *   (never latin words / digits, so model codes stay whole);
 * - total <= 75 chars cut on a word boundary: the TOKENS are placed first-class, the name part is the one that is trimmed;
 * - `parent` role = stem only (the variations carry colour / size / volume), no tokens;
 * - transliteration = `Seo\Transliterator` (UA 2010 table for `uk`, RU table for `ru`), tokens are the term NAMES of the product's own language.
 *
 * Uniqueness ladder (deterministic, never WP's `-2`): base -> +vendorCode -> +partner offer id (group key for a parent). A slug is taken when
 * a product of the same language has it in ANY status (drafts, `-merged-` drafts) or a Rank Math redirect has it as source (a new page must
 * not be shadowed by an old 301). Colour / size / volume are already part of `base` (the "+colour/size" step of the spec), a parent skips them.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Integrations\RankMath\RankMath;
use Vextra\Core\Plugin;
use Vextra\Core\Seo\Transliterator;

final class SlugBuilder {

	public const MAX      = 75;
	public const STEP_ID  = 3;
	public const STEP_VND = 2;
	public const STEP_BAD = 9; // Every candidate was taken (logged, WP will add a suffix).

	/**
	 * Cyrillic filler words dropped from the core name (whole words only).
	 */
	public const STOP_WORDS = [ 'і', 'й', 'та', 'з', 'із', 'зі', 'для', 'в', 'у', 'на', 'и', 'с', 'со', 'из' ];

	/**
	 * Polylang adapter.
	 *
	 * @var Polylang
	 */
	private Polylang $pll;

	/**
	 * Transliterator.
	 *
	 * @var Transliterator
	 */
	private Transliterator $t;

	/**
	 * Rank Math adapter (null = none, redirect sources are not checked).
	 *
	 * @var RankMath|null
	 */
	private ?RankMath $rm;

	/**
	 * In-process reservations: lang => slug => true (dry runs, batches).
	 *
	 * @var array<string,array<string,bool>>
	 */
	private array $reserved = [];

	/**
	 * Ladder step of the last resolve().
	 *
	 * @var int
	 */
	private int $last = 0;

	/**
	 * Constructor.
	 *
	 * @param Polylang|null       $pll Polylang adapter.
	 * @param Transliterator|null $t   Transliterator.
	 * @param RankMath|null       $rm  Rank Math adapter (default: the plugin's).
	 */
	public function __construct( ?Polylang $pll = null, ?Transliterator $t = null, ?RankMath $rm = null ) {
		if ( null === $pll ) {
			$p   = Plugin::instance()->integration( 'polylang' );
			$pll = $p instanceof Polylang ? $p : new Polylang();
		}
		if ( null === $rm ) {
			$r  = Plugin::instance()->integration( 'rankmath' );
			$rm = $r instanceof RankMath ? $r : null;
		}
		$this->pll = $pll;
		$this->t   = $t ?? new Transliterator();
		$this->rm  = $rm;
	}

	/**
	 * Ladder step used by the last resolve(): 0 base, 2 +vendorCode, 3 +offer id, 9 nothing free.
	 */
	public function last_step(): int {
		return $this->last;
	}

	/**
	 * Slug tokens of an offer in one language (colour, volume, size, model; '' = none).
	 *
	 * @param OfferDto            $o     Offer.
	 * @param array<string,mixed> $attrs AttributeNormalizer::classify() of the offer.
	 * @param string              $lang  uk|ru.
	 * @return array<string,string>
	 */
	public static function tokens_for_offer( OfferDto $o, array $attrs, string $lang ): array {
		$i   = 'ru' === $lang ? 1 : 0;
		$ax  = Grouper::axes( $o );
		$vol = (array) ( $attrs['global']['volume'] ?? [] );
		return [
			'colour' => ! $ax['multi'] && is_array( $attrs['colour'] ?? null ) ? (string) $attrs['colour'][ $i ] : '',
			'volume' => 1 === count( $vol ) ? (string) ( $vol[0][ $i ] ?? '' ) : '',
			'size'   => is_array( $ax['size'] ) ? (string) $ax['size'][ $i ] : '',
			'model'  => self::model_from_pairs( (array) ( $attrs['local'] ?? [] ) ),
		];
	}

	/**
	 * Model code from `Модель` / `Model` style params.
	 *
	 * @param array<int,array{0:string,1:string}> $pairs [name, value] pairs.
	 */
	public static function model_from_pairs( array $pairs ): string {
		foreach ( $pairs as $pair ) {
			if ( 1 === preg_match( '/^(модель|model|код\s+моделі|код\s+модели)$/iu', trim( (string) ( $pair[0] ?? '' ) ) ) ) {
				$v = trim( (string) ( $pair[1] ?? '' ) );
				if ( '' !== $v && mb_strlen( $v ) <= 30 ) {
					return $v;
				}
			}
		}
		return '';
	}

	/**
	 * Name without marketing parentheses; model codes / quantities in brackets are kept; filler words dropped.
	 *
	 * @param string $name Sanitised name.
	 */
	public function core_source( string $name ): string {
		$s   = (string) preg_replace_callback(
			'/\(([^()]*)\)|\[([^\[\]]*)\]/u',
			static function ( array $m ): string {
				$in = trim( (string) ( $m[1] ?? '' ) !== '' ? $m[1] : ( $m[2] ?? '' ) );
				if ( '' === $in ) {
					return ' ';
				}
				$model = 1 === preg_match( '/^(?=\S*\d)[\p{L}\d][\p{L}\d\-\/._]*$/u', $in );
				$qty   = 1 === preg_match( '/^\d+(?:[.,]\d+)?\s*[\p{L}.]{1,8}$/u', $in );
				return $model || $qty ? ' ' . $in . ' ' : ' ';
			},
			$name
		);
		$out = [];
		foreach ( (array) preg_split( '/\s+/u', trim( $s ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			$bare = mb_strtolower( trim( (string) $w, ",.;:!?\"'«»" ), 'UTF-8' );
			if ( in_array( $bare, self::STOP_WORDS, true ) ) {
				continue;
			}
			$out[] = (string) $w;
		}
		return implode( ' ', $out );
	}

	/**
	 * Ordered candidate slugs [ slug, step ] (pure: no database).
	 *
	 * @param string               $name   Sanitised name (parent: stem).
	 * @param string               $lang   uk|ru.
	 * @param array<string,string> $tokens colour|volume|size|model values of the same language.
	 * @param string               $role   simple|parent.
	 * @param array<string,string> $ids    vendor (vendorCode), offer (partner offer id / group key).
	 * @return array<int,array{0:string,1:int}>
	 */
	public function candidates( string $name, string $lang, array $tokens, string $role, array $ids ): array {
		$core  = $this->t->transliterate( $this->core_source( $name ), $lang, 200 );
		$blank = '' === $core;
		$core  = $blank ? 'tovar' : $core;
		$tail  = [];
		if ( 'parent' !== $role ) {
			$tail = $this->tail( $core, $name, $lang, $tokens, $blank );
		}
		$out = [];
		$vnd = $this->t->transliterate( (string) ( $ids['vendor'] ?? '' ), $lang, 30 );
		$oid = strtolower( (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) preg_replace( '/^protovar:/', '', (string) ( $ids['offer'] ?? '' ) ) ) );
		$oid = substr( $oid, 0, 20 );
		if ( ! $blank ) {
			$out[] = [ $this->fit( $core, $tail, 0 ), 0 ];
		}
		if ( '' !== $vnd && ! $blank && ! $this->has( $core, $vnd ) && ! in_array( $vnd, $tail, true ) ) {
			$out[] = [ $this->fit( $core, array_merge( $tail, [ $vnd ] ), 1 ), self::STEP_VND ];
		}
		if ( '' !== $oid ) {
			$out[] = [ $this->fit( $core, array_merge( $tail, [ $oid ] ), 1 ), self::STEP_ID ];
		}
		if ( $blank ) {
			$out[] = [ $this->fit( $core, $tail, 0 ), 0 ];
		}
		$seen = [];
		$res  = [];
		foreach ( $out as $c ) {
			if ( ! isset( $seen[ $c[0] ] ) ) {
				$seen[ $c[0] ] = true;
				$res[]         = $c;
			}
		}
		return $res;
	}

	/**
	 * First free candidate. Logs the "ugly" steps (vendorCode / offer id) and an exhausted ladder.
	 *
	 * @param string               $name       Sanitised name.
	 * @param string               $lang       uk|ru.
	 * @param array<string,string> $tokens     Tokens.
	 * @param string               $role       simple|parent.
	 * @param array<string,string> $ids        vendor / offer.
	 * @param int                  $exclude_id Post id that may keep its own slug (0 = new product).
	 * @param bool                 $reserve    Remember the result in this process (dry runs).
	 * @param bool                 $quiet      No EventLog lines (dry runs).
	 */
	public function resolve( string $name, string $lang, array $tokens, string $role, array $ids, int $exclude_id = 0, bool $reserve = false, bool $quiet = false ): string {
		$cands = $this->candidates( $name, $lang, $tokens, $role, $ids );
		foreach ( $cands as $c ) {
			if ( $this->taken( $c[0], $lang, $exclude_id ) ) {
				continue;
			}
			$this->last = $c[1];
			if ( $reserve ) {
				$this->reserved[ $lang ][ $c[0] ] = true;
			}
			if ( $c[1] >= self::STEP_VND && ! $quiet ) {
				EventLog::add( 'warning', 'import', sprintf( 'Slug «%s»: назва + колір/розмір збігаються з іншим товаром (імовірний передубль), додано %s.', $c[0], self::STEP_ID === $c[1] ? 'id пропозиції' : 'артикул' ), [ 'product' => $exclude_id ] );
			}
			return $c[0];
		}
		$last       = end( $cands );
		$last       = is_array( $last ) ? $last[0] : 'tovar';
		$this->last = self::STEP_BAD;
		if ( ! $quiet ) {
			EventLog::add( 'error', 'import', sprintf( 'Slug «%s»: усі варіанти зайняті (повторний прогін?), WordPress додасть суфікс.', $last ), [ 'product' => $exclude_id ] );
		}
		return $last;
	}

	/**
	 * What the pre-TASK-079 rule produced for a name: `translit(name, 60)` (the `-N` suffix of WP is checked by the caller).
	 *
	 * @param string $name Name.
	 * @param string $lang uk|ru.
	 */
	public function old_rule( string $name, string $lang ): string {
		$s = $this->t->transliterate( $name, $lang );
		return '' === $s ? 'tovar' : $s;
	}

	/**
	 * Whether a stored slug is output of the old rule (`<old>` or `<old>-N`, N = 2..9).
	 *
	 * @param string   $slug  Current slug.
	 * @param string[] $names Candidate names (title, undecorated title).
	 * @param string   $lang  uk|ru.
	 */
	public function is_old_rule( string $slug, array $names, string $lang ): bool {
		$base = 1 === preg_match( '/^(.+)-[2-9]$/', $slug, $m ) ? $m[1] : '';
		foreach ( $names as $n ) {
			$old = $this->old_rule( (string) $n, $lang );
			if ( $slug === $old || ( '' !== $base && $base === $old ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Token slugs not already present in the core slug (order: model, colour, volume, size).
	 *
	 * @param string               $core   Core slug.
	 * @param string               $name   Name (colour stem check).
	 * @param string               $lang   uk|ru.
	 * @param array<string,string> $tokens Tokens.
	 * @param bool                 $blank  Name gave nothing.
	 * @return string[]
	 */
	private function tail( string $core, string $name, string $lang, array $tokens, bool $blank ): array {
		$tail = [];
		foreach ( [ 'model', 'colour', 'volume', 'size' ] as $k ) {
			$val = trim( (string) ( $tokens[ $k ] ?? '' ) );
			if ( '' === $val ) {
				continue;
			}
			if ( 'colour' === $k && ! $blank && ( AttributeNormalizer::colour_in( $name, $val ) || self::colour_named( $name, $val ) ) ) {
				continue;
			}
			$ts = $this->t->transliterate( $val, $lang, 24 );
			if ( '' === $ts || $this->has( $core, $ts ) || in_array( $ts, $tail, true ) || $this->has( implode( '-', $tail ), $ts ) ) {
				continue;
			}
			// `370 мл` vs `370мл` in the name: compare without hyphens for amounts.
			if ( in_array( $k, [ 'volume', 'size' ], true ) && str_contains( str_replace( '-', '', $core ), str_replace( '-', '', $ts ) ) ) {
				continue;
			}
			$tail[] = $ts;
		}
		return $tail;
	}

	/**
	 * Every word of the colour (normalised 4-letter stem: `серебристый` ~ `серебряного`, `срібний` ~ `срібного`) already stands in the name.
	 *
	 * @param string $name   Name.
	 * @param string $colour Colour term name.
	 */
	private static function colour_named( string $name, string $colour ): bool {
		$norm  = static fn( string $v ): string => (string) preg_replace( '/[иіїы]/u', 'и', str_replace( [ 'ё', 'є' ], 'е', mb_strtolower( $v, 'UTF-8' ) ) );
		$words = array_filter( (array) preg_split( '/[^\p{L}]+/u', $norm( $colour ) ), static fn( $w ): bool => mb_strlen( (string) $w ) >= 3 );
		if ( array() === $words ) {
			return false;
		}
		$hay = ' ' . implode( ' ', (array) preg_split( '/[^\p{L}]+/u', $norm( $name ) ) );
		foreach ( $words as $w ) {
			if ( ! str_contains( $hay, ' ' . mb_substr( (string) $w, 0, min( 4, mb_strlen( (string) $w ) ) ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Hyphen-bounded containment.
	 *
	 * @param string $slug  Slug.
	 * @param string $token Token slug.
	 */
	private function has( string $slug, string $token ): bool {
		return '' !== $token && str_contains( '-' . $slug . '-', '-' . $token . '-' );
	}

	/**
	 * Core + tail within MAX: the name part is trimmed on a word boundary, tail tokens are dropped from the end only when the tail alone
	 * is too long; the last `$keep` tokens (vendorCode / id) are protected.
	 *
	 * @param string   $core Core slug.
	 * @param string[] $tail Tail tokens.
	 * @param int      $keep Protected trailing tokens.
	 */
	private function fit( string $core, array $tail, int $keep ): string {
		$tail  = array_values( $tail );
		$limit = self::MAX - 15;
		$size  = count( $tail );
		$len   = strlen( implode( '-', $tail ) );
		while ( $size > $keep && $len > $limit ) {
			array_splice( $tail, $size - $keep - 1, 1 );
			$size = count( $tail );
			$len  = strlen( implode( '-', $tail ) );
		}
		$tail_s = implode( '-', $tail );
		$budget = self::MAX - ( '' === $tail_s ? 0 : strlen( $tail_s ) + 1 );
		$c      = $this->t->transliterate( $core, 'uk', max( 8, $budget ) );
		if ( strlen( $core ) > max( 8, $budget ) ) {
			$c = (string) preg_replace( '/(?:-\d+)+$/', '', $c ); // The cut left a model-code / number fragment: drop it.
		}
		$c      = '' === $c ? substr( $core, 0, max( 8, $budget ) ) : $c;
		return trim( $c . ( '' === $tail_s ? '' : '-' . $tail_s ), '-' );
	}

	/**
	 * Slug taken: product of the same language in any status, in-process reservation, or a Rank Math redirect source.
	 *
	 * @param string $slug       Slug.
	 * @param string $lang       uk|ru.
	 * @param int    $exclude_id Post id allowed to keep it.
	 */
	private function taken( string $slug, string $lang, int $exclude_id ): bool {
		if ( isset( $this->reserved[ $lang ][ $slug ] ) ) {
			return true;
		}
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_name = %s AND post_status <> 'auto-draft' AND ID <> %d", $slug, $exclude_id )
		);
		foreach ( (array) $ids as $id ) {
			$pl = $this->pll->is_ready() ? $this->pll->post_language( (int) $id ) : '';
			if ( '' === $pl || $pl === $lang ) {
				return true;
			}
		}
		if ( null !== $this->rm && $this->rm->redirections_available() ) {
			$base   = trim( (string) ( function_exists( 'wc_get_permalink_structure' ) ? ( wc_get_permalink_structure()['product_base'] ?? 'product' ) : 'product' ), '/' );
			$base   = '' === $base || str_contains( $base, '%' ) ? 'product' : $base;
			$prefix = $lang === $this->pll->default_language() || '' === $lang ? '' : $lang . '/';
			if ( array() !== $this->rm->find_redirects_from( $prefix . $base . '/' . $slug ) ) {
				return true;
			}
		}
		return false;
	}
}
