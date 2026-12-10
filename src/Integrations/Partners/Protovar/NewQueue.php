<?php
/**
 * Pace of NEW Protovar offers (TASK-082): daily cap + per-run chunk, deterministic queue order, the SQL day counter and the queue
 * snapshot for the admin card. Used by `Sync::start()` (every trigger), CLI `queue` and `Admin\ProtovarPage`. Registers no hooks.
 *
 * Unit = offer (UA simple product / UA variation + its RU twin + pictures). A NEW unit is: a single row of an import-ON category whose
 * offer is in neither index (and has a price); a new clean group (`p = 0`, never split, costs its new offers); one new offer joining an
 * EXISTING variable parent (costs 1; a deferred one is simply left out of the run, the parent's known offers keep syncing).
 * Everything else (updates, missing marks, merges of already imported products) passes through untouched.
 *
 * Queue order (recomputed from the feed on every run, nothing stored): (1) category position in `CategoryMap::importable()`;
 * (2) units whose best member passes the TASK-081 gate inputs (pictures, plain description length, usable params; thresholds of
 * `ProductIndexGate::thresholds()`) first; (3) longer description first (group = longest member); (4) offer id ascending (group =
 * smallest member id).
 *
 * Budget of a run = min( chunk, cap - created today ); `ignore_cap` (CLI only) drops the daily part, the chunk stays. A unit that does
 * not fit waits (smaller units behind it may go first). Never-starve rule: the FIRST unit of a run may exceed the chunk, and the first
 * unit of the day (nothing created today) may exceed the remaining cap. Cap 0 = new creations paused.
 * Day counter = SQL truth: `_vx_pv_created_day` (site-local `Y-m-d`) on every new UA simple product / UA variation.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Seo\ProductIndexGate;

final class NewQueue {

	public const OPTION_CAP = 'vextra_pv_daily_cap';
	public const STATS      = 'vextra_pv_queue_stats';
	public const MAX_CAP    = 5000;
	public const MAX_CHUNK  = 500;

	/**
	 * Site-local day `Y-m-d` (filter `vextra/protovar/today` lets tests simulate midnight).
	 */
	public static function today(): string {
		$def = (string) wp_date( 'Y-m-d' );
		/**
		 * Day used for the new-product counter.
		 *
		 * @param string $day Site-local `Y-m-d`.
		 */
		$day = apply_filters( 'vextra/protovar/today', $def );
		return is_string( $day ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ? $day : $def;
	}

	/**
	 * Saved daily cap (option, 0..5000; default Sync::DAILY_CAP).
	 */
	public static function stored_cap(): int {
		$raw = get_option( self::OPTION_CAP, null );
		if ( null === $raw || false === $raw || '' === $raw || ! is_numeric( $raw ) ) {
			return Sync::DAILY_CAP;
		}
		return max( 0, min( self::MAX_CAP, (int) $raw ) );
	}

	/**
	 * Effective daily cap (filter has the final say; 0 = paused).
	 */
	public static function cap(): int {
		/**
		 * New Protovar offers per site day (0 = creation of new products paused).
		 *
		 * @param int $cap Saved option or Sync::DAILY_CAP.
		 */
		return max( 0, (int) apply_filters( 'vextra/protovar/daily_cap', self::stored_cap() ) );
	}

	/**
	 * New offers per run (filter, clamp 1..500). A positive $override (CLI `--chunk`) replaces the filtered value.
	 *
	 * @param int $override CLI override (0 = none).
	 */
	public static function chunk( int $override = 0 ): int {
		if ( $override > 0 ) {
			return max( 1, min( self::MAX_CHUNK, $override ) );
		}
		/**
		 * New Protovar offers per run (clamped 1..500).
		 *
		 * @param int $chunk Sync::NEW_PER_RUN.
		 */
		return max( 1, min( self::MAX_CHUNK, (int) apply_filters( 'vextra/protovar/new_per_run', Sync::NEW_PER_RUN ) ) );
	}

	/**
	 * Admin input -> cap. Null = invalid (not an integer or negative); values above 5000 are clamped.
	 *
	 * @param mixed $raw Raw input (already unslashed).
	 * @return array{0:int,1:bool}|null [value, clamped].
	 */
	public static function parse_cap( $raw ): ?array {
		$s = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		if ( '' === $s || 1 !== preg_match( '/^\d{1,9}$/', $s ) ) {
			return null;
		}
		$n = (int) $s;
		return [ min( self::MAX_CAP, $n ), $n > self::MAX_CAP ];
	}

	/**
	 * UA simple products + UA variations stamped with the day (one query). TASK-085: duplicate losers (draft + 301) are not counted.
	 *
	 * @param string $day `Y-m-d` ('' = today()).
	 */
	public static function created_today( string $day = '' ): int {
		global $wpdb;
		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type IN ( 'product', 'product_variation' ) AND p.post_status <> 'trash'
				LEFT JOIN {$wpdb->postmeta} dg ON dg.post_id = m.post_id AND dg.meta_key = %s
				WHERE m.meta_key = %s AND m.meta_value = %s AND ( dg.meta_value IS NULL OR dg.meta_value <> %s )",
				ProductBuilder::META_GROUP_ST,
				ProductBuilder::META_CREATED_DAY,
				'' !== $day ? $day : self::today(),
				DupReview::STATE
			)
		);
	}

	/**
	 * Split the grouping plan of a run into what runs now and what waits.
	 *
	 * @param array<int,array{0:array<int,mixed>,1:int}>           $rows   Run rows (offer array, term).
	 * @param array<int,array<string,mixed>>                       $units  Grouper::plan() units.
	 * @param array<string,mixed>                                  $index  Importer::index() (offer id => row).
	 * @param array<string,mixed>                                  $vindex VariableBuilder::index() (offer id => row).
	 * @param array<int,string>                                    $cats   Category order (keys of CategoryMap::importable()).
	 * @param array{cap:int,created:int,chunk:int,ignore_cap:bool} $limits Limits.
	 * @param callable|null                                        $replan fn( int[] row indexes ): units — known members of a deferred new group.
	 * @return array{units:array<int,array<string,mixed>>,queue:array<int,array<string,mixed>>,stats:array<string,mixed>}
	 */
	public static function select( array $rows, array $units, array $index, array $vindex, array $cats, array $limits, ?callable $replan = null ): array {
		$known = static fn( string $id ): bool => isset( $index[ $id ] ) || isset( $vindex[ $id ] );
		$id_of = static fn( int $ri ): string => (string) ( $rows[ $ri ][0][0] ?? '' );
		$fresh = static fn( int $ri ): bool => ! $known( $id_of( $ri ) ) && (float) ( $rows[ $ri ][0][3] ?? 0 ) > 0;
		$rank  = array_flip( array_map( 'strval', array_values( $cats ) ) );
		$queue = [];
		foreach ( array_values( $units ) as $pos => $u ) {
			$r = array_map( 'intval', (array) ( $u['r'] ?? [] ) );
			if ( 'g' !== ( $u['t'] ?? '' ) ) {
				$ri = (int) ( $r[0] ?? 0 );
				if ( (int) ( $rows[ $ri ][1] ?? 0 ) > 0 && $fresh( $ri ) ) {
					$queue[] = self::item( $pos, 's', [ $ri ], [ $ri ], $rows, $rank );
				}
				continue;
			}
			$new = array_values( array_filter( $r, $fresh ) );
			if ( array() === $new ) {
				continue;
			}
			if ( (int) ( $u['p'] ?? 0 ) > 0 ) {
				foreach ( $new as $ri ) {
					$queue[] = self::item( $pos, 'v', [ $ri ], [ $ri ], $rows, $rank );
				}
				continue;
			}
			$queue[] = self::item( $pos, 'g', $r, $new, $rows, $rank );
		}
		usort( $queue, [ self::class, 'compare' ] );

		$cap     = max( 0, (int) $limits['cap'] );
		$created = max( 0, (int) $limits['created'] );
		$chunk   = max( 1, (int) $limits['chunk'] );
		$ignore  = ! empty( $limits['ignore_cap'] );
		$day     = $ignore ? PHP_INT_MAX : max( 0, $cap - $created );
		$taken   = 0;
		foreach ( $queue as $k => $q ) {
			$cost     = (int) $q['cost'];
			$chunk_ok = $taken + $cost <= $chunk || 0 === $taken;
			$day_ok   = $ignore || ( $cap > 0 && ( $taken + $cost <= $day || ( 0 === $created && 0 === $taken ) ) );
			$take     = $chunk_ok && $day_ok;
			if ( $take ) {
				$taken += $cost;
			}
			$queue[ $k ]['take'] = $take;
		}

		// Rebuild the run units in plan order: pass-through units unchanged, new units only when taken.
		$by_pos = [];
		foreach ( $queue as $q ) {
			$by_pos[ (int) $q['pos'] ][] = $q;
		}
		$out = [];
		foreach ( array_values( $units ) as $pos => $u ) {
			if ( ! isset( $by_pos[ $pos ] ) ) {
				$out[] = $u;
				continue;
			}
			$items = $by_pos[ $pos ];
			$kind  = (string) $items[0]['kind'];
			if ( 's' === $kind || 'g' === $kind ) {
				if ( ! empty( $items[0]['take'] ) ) {
					$out[] = $u;
				} elseif ( 'g' === $kind && null !== $replan ) {
					// Deferred new group that also holds already imported offers: those keep syncing as if the new ones were not in the feed yet.
					$old = array_values( array_diff( array_map( 'intval', (array) $u['r'] ), array_map( 'intval', (array) $items[0]['new'] ) ) );
					$old = array_values( array_filter( $old, static fn( int $ri ): bool => $known( $id_of( $ri ) ) ) );
					if ( array() !== $old ) {
						foreach ( (array) $replan( $old ) as $nu ) {
							$out[] = $nu;
						}
					}
				}
				continue;
			}
			// New offers of an existing parent: deferred ones are left out; the parent unit stays while it has members.
			$drop = [];
			foreach ( $items as $q ) {
				if ( empty( $q['take'] ) ) {
					$drop[ (int) $q['r'][0] ] = true;
				}
			}
			$u['r'] = array_values( array_filter( array_map( 'intval', (array) $u['r'] ), static fn( int $ri ): bool => ! isset( $drop[ $ri ] ) ) );
			if ( array() !== $u['r'] ) {
				$out[] = $u;
			}
		}

		$stats = [
			'cap'           => $cap,
			'created_today' => $created,
			'chunk'         => $chunk,
			'ignore_cap'    => $ignore,
			'remaining'     => $ignore ? null : max( 0, $cap - $created ),
			'total_offers'  => 0,
			'total_units'   => count( $queue ),
			'take_offers'   => 0,
			'take_units'    => 0,
			'queued_offers' => 0,
			'queued_units'  => 0,
			'by_category'   => [],
			'all_category'  => [],
		];
		foreach ( $queue as $q ) {
			$cost                          = (int) $q['cost'];
			$cat                           = (string) $q['cat'];
			$stats['total_offers']        += $cost;
			$stats['all_category'][ $cat ] = ( $stats['all_category'][ $cat ] ?? 0 ) + $cost;
			if ( ! empty( $q['take'] ) ) {
				$stats['take_offers'] += $cost;
				++$stats['take_units'];
				continue;
			}
			$stats['queued_offers'] += $cost;
			++$stats['queued_units'];
			$stats['by_category'][ $cat ] = ( $stats['by_category'][ $cat ] ?? 0 ) + $cost;
		}
		return [
			'units' => $out,
			'queue' => $queue,
			'stats' => $stats,
		];
	}

	/**
	 * Keep only the rows referenced by the units and renumber the unit row indexes (the run file stays small).
	 *
	 * @param array<int,mixed>               $rows  Rows.
	 * @param array<int,array<string,mixed>> $units Units.
	 * @return array{0:array<int,mixed>,1:array<int,array<string,mixed>>}
	 */
	public static function compact( array $rows, array $units ): array {
		$map  = [];
		$keep = [];
		foreach ( $units as $i => $u ) {
			$r = [];
			foreach ( (array) ( $u['r'] ?? [] ) as $ri ) {
				$ri = (int) $ri;
				if ( ! isset( $map[ $ri ] ) ) {
					$map[ $ri ] = count( $keep );
					$keep[]     = $rows[ $ri ];
				}
				$r[] = $map[ $ri ];
			}
			$units[ $i ]['r'] = $r;
		}
		return [ $keep, array_values( $units ) ];
	}

	/**
	 * Estimated days to clear the queue (null when nothing is queued or the cap is 0).
	 *
	 * @param int $queued Queued offers.
	 * @param int $cap    Daily cap.
	 */
	public static function days( int $queued, int $cap ): ?int {
		return $queued > 0 && $cap > 0 ? (int) ceil( $queued / $cap ) : null;
	}

	/**
	 * Store the queue snapshot of a real run (option, autoload off): { at, queued_offers, queued_units, by_category }.
	 *
	 * @param array<string,mixed> $stats select()['stats'].
	 */
	public static function save_snapshot( array $stats ): void {
		$cats = [];
		foreach ( (array) ( $stats['by_category'] ?? [] ) as $cat => $n ) {
			$cat = (string) $cat;
			if ( 1 === preg_match( '/^\d{1,12}$/', $cat ) || '?' === $cat ) {
				$cats[ $cat ] = (int) $n;
			}
		}
		update_option(
			self::STATS,
			[
				'at'            => time(),
				'queued_offers' => (int) ( $stats['queued_offers'] ?? 0 ),
				'queued_units'  => (int) ( $stats['queued_units'] ?? 0 ),
				'by_category'   => $cats,
			],
			false
		);
	}

	/**
	 * Stored snapshot (null = no real run yet).
	 *
	 * @return array{at:int,queued_offers:int,queued_units:int,by_category:array<string,int>}|null
	 */
	public static function snapshot(): ?array {
		$s = get_option( self::STATS, null );
		if ( ! is_array( $s ) || ! isset( $s['at'] ) ) {
			return null;
		}
		return [
			'at'            => (int) $s['at'],
			'queued_offers' => (int) ( $s['queued_offers'] ?? 0 ),
			'queued_units'  => (int) ( $s['queued_units'] ?? 0 ),
			'by_category'   => array_map( 'intval', (array) ( $s['by_category'] ?? [] ) ),
		];
	}

	/**
	 * Gate inputs of one offer array (feed data only, no queries): pictures, plain description length, usable params.
	 *
	 * @param array<int,mixed> $a Offer array (Sync::offer_to_array()).
	 * @return array{pass:bool,len:int}
	 */
	public static function gate_inputs( array $a ): array {
		$t      = ProductIndexGate::thresholds();
		$pics   = count( array_filter( array_unique( array_map( 'strval', (array) ( $a[6] ?? [] ) ) ), [ Images::class, 'url_ok' ] ) );
		$len    = TextSanitizer::length( (string) ( $a[9] ?? '' ) );
		$params = [];
		foreach ( (array) ( $a[10] ?? [] ) as $p ) {
			if ( is_array( $p ) ) {
				$params[] = [ (string) ( $p[0] ?? '' ), (string) ( $p[1] ?? '' ) ];
			}
		}
		$cl = AttributeNormalizer::classify( $params );
		$np = count( (array) $cl['global'] ) + count( (array) $cl['local'] );
		return [
			'pass' => $pics >= $t['min_pictures'] && $len >= $t['min_chars'] && $np >= $t['min_params'],
			'len'  => $len,
		];
	}

	/**
	 * Queue item with its order key.
	 *
	 * @param int                                        $pos     Unit position.
	 * @param string                                     $kind    s|g|v.
	 * @param int[]                                      $members Row indexes of the unit.
	 * @param int[]                                      $fresh_rows Row indexes of its new offers.
	 * @param array<int,array{0:array<int,mixed>,1:int}> $rows    Rows.
	 * @param array<string,int>                          $rank    Category => position.
	 * @return array<string,mixed>
	 */
	private static function item( int $pos, string $kind, array $members, array $fresh_rows, array $rows, array $rank ): array {
		$pass = false;
		$len  = 0;
		$min  = '';
		$cat  = '';
		$ids  = [];
		foreach ( $members as $ri ) {
			$a     = (array) ( $rows[ $ri ][0] ?? [] );
			$id    = (string) ( $a[0] ?? '' );
			$g     = self::gate_inputs( $a );
			$pass  = $pass || $g['pass'];
			$len   = max( $len, $g['len'] );
			$cat   = '' === $cat ? (string) ( $a[5] ?? '' ) : $cat;
			$ids[] = $id;
			if ( '' === $min || self::id_cmp( $id, $min ) < 0 ) {
				$min = $id;
			}
		}
		return [
			'pos'  => $pos,
			'kind' => $kind,
			'r'    => $members,
			'new'  => $fresh_rows,
			'cost' => count( $fresh_rows ),
			'cat'  => '' === $cat ? '?' : $cat,
			'rank' => $rank[ $cat ] ?? PHP_INT_MAX,
			'gate' => $pass,
			'len'  => $len,
			'min'  => $min,
			'ids'  => $ids,
			'take' => false,
		];
	}

	/**
	 * Queue order: category position, gate pass first, longer text first, smallest offer id.
	 *
	 * @param array<string,mixed> $a Item.
	 * @param array<string,mixed> $b Item.
	 */
	public static function compare( array $a, array $b ): int {
		$k = [ (int) $a['rank'], $a['gate'] ? 0 : 1, - (int) $a['len'] ] <=> [ (int) $b['rank'], $b['gate'] ? 0 : 1, - (int) $b['len'] ];
		if ( 0 !== $k ) {
			return $k;
		}
		$k = self::id_cmp( (string) $a['min'], (string) $b['min'] );
		return 0 !== $k ? $k : (int) $a['pos'] <=> (int) $b['pos'];
	}

	/**
	 * Offer id ascending (numeric ids by length first, then text).
	 *
	 * @param string $a Id.
	 * @param string $b Id.
	 */
	private static function id_cmp( string $a, string $b ): int {
		$k = strlen( $a ) <=> strlen( $b );
		return 0 !== $k ? $k : strcmp( $a, $b );
	}
}
