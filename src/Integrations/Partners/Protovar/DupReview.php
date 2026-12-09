<?php
/**
 * «Дублікати» (TASK-085): stored duplicate sets, the owner's «не дублікати» pairs, applied losers and the winner failover alerts.
 *
 * The list is NEVER computed on a page view: the Action Scheduler job `vextra/protovar/dups_refresh` (admin «Оновити», queued after every
 * complete sync / import, CLI `dups list --refresh` runs it inline) stores it. Options (autoload no):
 * - `vextra_pv_dup_review` {at, scope, sets: key => set, stats} (DupFinder::build());
 * - `vextra_pv_dup_decisions` {not: ["<low id>-<high id>", ...]} UA product ids, cap 5 000 (oldest dropped first);
 * - `vextra_pv_dup_alerts` {<UA winner id>: {kind: stock|trashed|target, since, logged, losers}}: failover / dead-target alerts. `stock`
 *   (winner out of stock while a loser is in stock) is raised only after it held for `dup_failover_hours` (first_seen persisted); one
 *   Журнал warning per alert signature, dropped when resolved. Nothing here changes a product or a redirect (owner decides: swap).
 * Loser meta (UA + RU twin): `_vx_group_state = duplicate`, `_vx_dup_of` (winner id of the same language), `_vx_dup_of_partner`,
 * `_vx_dup_at`, `_vx_dup_by`, `_vx_dup_from_url` (old path), `_vx_dup_prev_state` (group state before, restored by undo).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;

final class DupReview {

	public const OPTION          = 'vextra_pv_dup_review';
	public const DECISIONS       = 'vextra_pv_dup_decisions';
	public const ALERTS          = 'vextra_pv_dup_alerts';
	public const HOOK            = 'vextra/protovar/dups_refresh';
	public const MAX             = 5000;
	public const FAILOVER_HOURS  = 24;
	public const STATE           = 'duplicate';
	public const META_OF         = '_vx_dup_of';
	public const META_OF_PARTNER = '_vx_dup_of_partner';
	public const META_AT         = '_vx_dup_at';
	public const META_BY         = '_vx_dup_by';
	public const META_FROM       = '_vx_dup_from_url';
	public const META_PREV       = '_vx_dup_prev_state';

	/**
	 * Loser offer ids (memo).
	 *
	 * @var array<string,bool>|null
	 */
	private static ?array $losers = null;

	public function register(): void {
		add_action( self::HOOK, [ $this, 'on_refresh' ] );
	}

	/**
	 * AS: recompute the list + failover alerts.
	 */
	public function on_refresh(): void {
		self::refresh( 'groups', true );
		self::check_alerts();
	}

	/**
	 * Queue one refresh.
	 *
	 * @return string queued|already|unavailable
	 */
	public static function enqueue(): string {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return 'unavailable';
		}
		if ( as_has_scheduled_action( self::HOOK, [], Sync::GROUP ) ) {
			return 'already';
		}
		as_enqueue_async_action( self::HOOK, [], Sync::GROUP, true );
		return 'queued';
	}

	/**
	 * Recompute (DB only).
	 *
	 * @param string $scope groups|all.
	 * @param bool   $store Store the result (scope `all` is never stored: CLI report only).
	 * @return array{at:int,scope:string,sets:array<string,array<string,mixed>>,stats:array<string,int>}
	 */
	public static function refresh( string $scope = 'groups', bool $store = true ): array {
		$scope = in_array( $scope, DupFinder::SCOPES, true ) ? $scope : 'groups';
		$res   = DupFinder::build( DupFinder::collect( $scope ), self::notdup(), $scope );
		$out   = [
			'at'    => time(),
			'scope' => $scope,
			'sets'  => $res['sets'],
			'stats' => $res['stats'],
		];
		if ( $store && 'groups' === $scope ) {
			update_option( self::OPTION, $out, false );
		}
		return $out;
	}

	/**
	 * Stored list.
	 *
	 * @return array{at:int,scope:string,sets:array<string,array<string,mixed>>,stats:array<string,int>}
	 */
	public static function stored(): array {
		$raw = get_option( self::OPTION, [] );
		$raw = is_array( $raw ) ? $raw : [];
		return [
			'at'    => (int) ( $raw['at'] ?? 0 ),
			'scope' => (string) ( $raw['scope'] ?? 'groups' ),
			'sets'  => is_array( $raw['sets'] ?? null ) ? $raw['sets'] : [],
			'stats' => is_array( $raw['stats'] ?? null ) ? $raw['stats'] : [],
		];
	}

	/**
	 * Valid set key format.
	 *
	 * @param mixed $key Key.
	 */
	public static function valid_key( $key ): bool {
		return is_string( $key ) && 1 === preg_match( '/^[a-f0-9]{32}$/', $key );
	}

	/**
	 * Remove one set from the stored list (after apply / «не дублікати»).
	 *
	 * @param string $key Key.
	 */
	public static function forget( string $key ): void {
		$s = self::stored();
		if ( isset( $s['sets'][ $key ] ) ) {
			unset( $s['sets'][ $key ] );
			update_option( self::OPTION, $s, false );
		}
	}

	/**
	 * «Не дублікати» pairs (sanitised).
	 *
	 * @return array<string,bool>
	 */
	public static function notdup(): array {
		$raw = get_option( self::DECISIONS, [] );
		$out = [];
		foreach ( is_array( $raw ) && is_array( $raw['not'] ?? null ) ? $raw['not'] : [] as $p ) {
			if ( is_string( $p ) && 1 === preg_match( '/^(\d+)-(\d+)$/', $p, $m ) && (int) $m[1] > 1 && (int) $m[1] < (int) $m[2] ) {
				$out[ $p ] = true;
			}
		}
		return $out;
	}

	/**
	 * Add / remove «не дублікати» pairs.
	 *
	 * @param string[] $pairs Pair keys.
	 * @param bool     $add   Add (false = remove).
	 * @return int Pairs changed.
	 */
	public static function set_notdup( array $pairs, bool $add ): int {
		$all = self::notdup();
		$n   = 0;
		foreach ( $pairs as $p ) {
			if ( ! is_string( $p ) || 1 !== preg_match( '/^(\d+)-(\d+)$/', $p, $m ) || (int) $m[1] <= 1 || (int) $m[1] >= (int) $m[2] ) {
				continue;
			}
			if ( $add && ! isset( $all[ $p ] ) ) {
				$all[ $p ] = true;
				++$n;
			} elseif ( ! $add && isset( $all[ $p ] ) ) {
				unset( $all[ $p ] );
				++$n;
			}
		}
		if ( $n > 0 ) {
			$list = array_keys( $all );
			if ( count( $list ) > self::MAX ) {
				$list = array_slice( $list, -self::MAX ); // Oldest dropped first.
			}
			update_option( self::DECISIONS, [ 'not' => array_values( $list ) ], false );
		}
		return $n;
	}

	/**
	 * Every pair of a set's member ids.
	 *
	 * @param int[] $ids Ids.
	 * @return string[]
	 */
	public static function pairs_of( array $ids ): array {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		$out = [];
		$n   = count( $ids );
		for ( $i = 0; $i < $n; $i++ ) {
			for ( $j = $i + 1; $j < $n; $j++ ) {
				$out[] = DupFinder::pair( $ids[ $i ], $ids[ $j ] );
			}
		}
		return $out;
	}

	/**
	 * Offer ids of UA losers (state `duplicate`): Grouper treats them as already placed (one query, memoised per request).
	 *
	 * @return array<string,bool>
	 */
	public static function loser_offers(): array {
		if ( null !== self::$losers ) {
			return self::$losers;
		}
		global $wpdb;
		$rows         = (array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT mid.meta_value FROM {$wpdb->postmeta} gs
				INNER JOIN {$wpdb->postmeta} mid ON mid.post_id = gs.post_id AND mid.meta_key = %s
				WHERE gs.meta_key = %s AND gs.meta_value = %s",
				ProductBuilder::META_ID,
				ProductBuilder::META_GROUP_ST,
				self::STATE
			)
		);
		$prefix       = ProductBuilder::PARTNER . ':';
		self::$losers = [];
		foreach ( $rows as $pid ) {
			if ( str_starts_with( (string) $pid, $prefix ) ) {
				self::$losers[ substr( (string) $pid, strlen( $prefix ) ) ] = true;
			}
		}
		return self::$losers;
	}

	/**
	 * Drop the memo (after apply / undo).
	 */
	public static function reset(): void {
		self::$losers = null;
	}

	/**
	 * Is the product a duplicate loser.
	 *
	 * @param \WC_Product $p Product.
	 */
	public static function is_loser( \WC_Product $p ): bool {
		return self::STATE === (string) $p->get_meta( ProductBuilder::META_GROUP_ST, true );
	}

	/**
	 * Applied UA losers grouped by UA winner (one query): winner => [ {id, at, by, from} ].
	 *
	 * @return array<int,array<int,array{id:int,at:int,by:string,from:string}>>
	 */
	public static function applied(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT o.post_id AS id, o.meta_value AS winner, a.meta_value AS at, b.meta_value AS who, f.meta_value AS src
				FROM {$wpdb->postmeta} o
				INNER JOIN {$wpdb->postmeta} mid ON mid.post_id = o.post_id AND mid.meta_key = %s
				INNER JOIN {$wpdb->posts} p ON p.ID = o.post_id AND p.post_type = 'product' AND p.post_status <> 'trash'
				LEFT JOIN {$wpdb->postmeta} a ON a.post_id = o.post_id AND a.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} b ON b.post_id = o.post_id AND b.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} f ON f.post_id = o.post_id AND f.meta_key = %s
				WHERE o.meta_key = %s ORDER BY o.meta_value ASC, o.post_id ASC LIMIT 20000",
				ProductBuilder::META_ID,
				self::META_AT,
				self::META_BY,
				self::META_FROM,
				self::META_OF
			),
			ARRAY_A
		);
		$out  = [];
		foreach ( $rows as $r ) {
			$out[ (int) $r['winner'] ][] = [
				'id'   => (int) $r['id'],
				'at'   => (int) $r['at'],
				'by'   => (string) $r['who'],
				'from' => (string) $r['src'],
			];
		}
		return $out;
	}

	/**
	 * Stored alerts.
	 *
	 * @return array<int,array{kind:string,since:int,logged:int,losers:int[]}>
	 */
	public static function alerts(): array {
		$raw = get_option( self::ALERTS, [] );
		$out = [];
		foreach ( is_array( $raw ) ? $raw : [] as $w => $a ) {
			if ( (int) $w > 1 && is_array( $a ) && in_array( $a['kind'] ?? '', [ 'stock', 'trashed', 'target' ], true ) ) {
				$out[ (int) $w ] = [
					'kind'   => (string) $a['kind'],
					'since'  => (int) ( $a['since'] ?? 0 ),
					'logged' => (int) ( $a['logged'] ?? 0 ),
					'losers' => array_map( 'intval', (array) ( $a['losers'] ?? [] ) ),
				];
			}
		}
		return $out;
	}

	/**
	 * Alerts that need the owner now (stock: held for the threshold; trashed / dead target: immediately).
	 *
	 * @return array<int,array{kind:string,since:int,logged:int,losers:int[]}>
	 */
	public static function active_alerts(): array {
		$hours = self::failover_hours();
		return array_filter( self::alerts(), static fn( array $a ): bool => 'stock' !== $a['kind'] || time() - $a['since'] >= $hours * HOUR_IN_SECONDS );
	}

	/**
	 * Failover threshold in hours (filter `vextra/protovar/dup_failover_hours`, 0..720).
	 */
	public static function failover_hours(): int {
		/**
		 * Hours a winner must be out of stock while a loser is in stock before the «потребує уваги» alert (default 24).
		 *
		 * @param int $hours Hours.
		 */
		return max( 0, min( 720, (int) apply_filters( 'vextra/protovar/dup_failover_hours', self::FAILOVER_HOURS ) ) );
	}

	/**
	 * Failover / dead-target detection over the applied sets (writes only the alerts option + Журнал; never a product or a redirect).
	 *
	 * @return array<int,array{kind:string,since:int,logged:int,losers:int[]}> Active alerts.
	 */
	public static function check_alerts(): array {
		$applied = self::applied();
		$prev    = self::alerts();
		$now     = [];
		$ids     = array_keys( $applied );
		foreach ( $applied as $list ) {
			foreach ( $list as $l ) {
				$ids[] = $l['id'];
			}
		}
		if ( array() !== $ids ) {
			_prime_post_caches( array_values( array_unique( $ids ) ), false, true );
		}
		foreach ( $applied as $w => $losers ) {
			$kind = self::alert_kind( (int) $w, $losers );
			if ( '' === $kind ) {
				continue;
			}
			$old       = $prev[ $w ] ?? null;
			$since     = null !== $old && $old['kind'] === $kind ? $old['since'] : time();
			$now[ $w ] = [
				'kind'   => $kind,
				'since'  => $since,
				'logged' => null !== $old && $old['kind'] === $kind ? $old['logged'] : 0,
				'losers' => array_map( static fn( array $l ): int => $l['id'], $losers ),
			];
		}
		$hours = self::failover_hours();
		foreach ( $now as $w => $a ) {
			$due = 'stock' !== $a['kind'] || time() - $a['since'] >= $hours * HOUR_IN_SECONDS;
			if ( $due && 0 === $a['logged'] ) {
				EventLog::add( 'warning', 'sync', self::alert_text( (int) $w, $a['kind'], $hours ), [ 'product' => (int) $w ] );
				$now[ $w ]['logged'] = 1;
			}
		}
		if ( $now !== $prev ) {
			update_option( self::ALERTS, $now, false );
		}
		return array_filter( $now, static fn( array $a ): bool => 1 === $a['logged'] );
	}

	/**
	 * Alert kind of one applied set ('' = fine).
	 *
	 * @param int                            $winner UA winner.
	 * @param array<int,array<string,mixed>> $losers UA losers.
	 */
	private static function alert_kind( int $winner, array $losers ): string {
		$w = get_post( $winner );
		if ( ! $w instanceof \WP_Post || 'trash' === $w->post_status ) {
			return 'trashed';
		}
		if ( 'publish' !== $w->post_status ) {
			$parent = (int) get_post_meta( $winner, ProductBuilder::META_MERGED, true );
			if ( $parent <= 1 || 'publish' !== get_post_status( $parent ) ) {
				return 'target';
			}
			return ''; // Winner merged into a live parent: the loser 301s follow the parent (single hop).
		}
		if ( 'outofstock' !== (string) get_post_meta( $winner, '_stock_status', true ) ) {
			return '';
		}
		foreach ( $losers as $l ) {
			if ( 'instock' === (string) get_post_meta( (int) $l['id'], '_stock_status', true ) ) {
				return 'stock';
			}
		}
		return '';
	}

	/**
	 * Журнал text of an alert.
	 *
	 * @param int    $winner UA winner.
	 * @param string $kind   Kind.
	 * @param int    $hours  Threshold.
	 */
	public static function alert_text( int $winner, string $kind, int $hours ): string {
		$name = (string) get_the_title( $winner );
		if ( 'stock' === $kind ) {
			return sprintf( 'Дублікати: переможця #%d «%s» немає в наявності понад %d год, а дубль є в наявності. Потребує уваги: за потреби змініть переможця у вкладці «Дублікати».', $winner, $name, $hours );
		}
		if ( 'trashed' === $kind ) {
			return sprintf( 'Дублікати: переможця #%d видалено в кошик — 301 дублів ведуть на сторінку 404. Змініть переможця у вкладці «Дублікати».', $winner );
		}
		return sprintf( 'Дублікати: переможець #%d «%s» не опублікований — 301 дублів ведуть на неактивну сторінку. Змініть переможця або поверніть дублі.', $winner, $name );
	}
}
