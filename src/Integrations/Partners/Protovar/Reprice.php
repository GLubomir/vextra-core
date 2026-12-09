<?php
/**
 * Re-price batch (TASK-072, ADR-009 section 5): after the pricing rules are saved or reset, every imported product
 * (`_vx_drop_price` > 0) gets `Engine::price( drop, product )` (product override > category > tiers). Action Scheduler
 * `vextra_pv_reprice`, 100 products per action, DB dump `protovar-reprice` in the first action (abort when it fails).
 * Only the regular price is written and only when it changed; the RU twin follows through `Multilang\ProductSync`.
 * A rule change while a run is pending sets a flag; the run then starts once more from the beginning with the newest rules.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Pricing\Engine;
use Vextra\Core\Pricing\Rules;

final class Reprice {

	public const HOOK   = 'vextra_pv_reprice';
	public const AGAIN  = 'vextra_pv_reprice_again';
	public const STATS  = 'vextra_pv_reprice_stats';
	public const BATCH  = 100;
	private const GROUP = EventLog::GROUP;

	public function register(): void {
		add_action( self::HOOK, [ $this, 'on_action' ], 10, 1 );
	}

	/**
	 * Queue a re-price (once; a pending run is flagged to restart).
	 *
	 * @return string queued|again|unavailable
	 */
	public static function enqueue(): string {
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return 'unavailable';
		}
		if ( as_has_scheduled_action( self::HOOK, null, self::GROUP ) ) {
			update_option( self::AGAIN, 1, false );
			return 'again';
		}
		as_enqueue_async_action( self::HOOK, [ 0 ], self::GROUP );
		return 'queued';
	}

	/**
	 * AS callback.
	 *
	 * @param mixed $after Last processed product id (0 = new run).
	 */
	public function on_action( $after = 0 ): void {
		$next = $this->batch( (int) $after );
		if ( null !== $next && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, [ $next ], self::GROUP );
		}
	}

	/**
	 * One batch. Returns the next cursor or null when done (or aborted).
	 *
	 * @param int $after Last product id of the previous batch (0 = start: dump first).
	 */
	public function batch( int $after ): ?int {
		if ( 0 === $after ) {
			delete_option( self::AGAIN );
			$dump = Sync::dump( 'protovar-reprice' );
			if ( is_wp_error( $dump ) ) {
				EventLog::add( 'error', 'pricing', 'Перерахунок цін скасовано: не вдалося зробити резервну копію БД (' . $dump->get_error_message() . ').' );
				return null;
			}
			update_option(
				self::STATS,
				[
					'started' => time(),
					'checked' => 0,
					'changed' => 0,
					'errors'  => 0,
				],
				false
			);
		}
		$stats = get_option( self::STATS, [] );
		$stats = is_array( $stats ) ? $stats : [];
		$ids   = $this->ids( $after );
		$rules = Rules::load();
		$last  = $after;
		foreach ( $ids as $id ) {
			$last = $id;
			$p    = wc_get_product( $id );
			if ( ! $p instanceof \WC_Product ) {
				continue;
			}
			$stats['checked'] = (int) ( $stats['checked'] ?? 0 ) + 1;
			$drop             = (float) $p->get_meta( ProductBuilder::META_DROP, true );
			$r                = $drop > 0 ? Engine::price( $drop, $p->get_parent_id() > 0 ? $p->get_parent_id() : $id, $rules ) : null; // TASK-077: a variation is priced by its parent (override + category).
			if ( null === $r || is_wp_error( $r ) ) {
				$stats['errors'] = (int) ( $stats['errors'] ?? 0 ) + 1;
				continue;
			}
			if ( (string) $r['price'] === (string) $p->get_regular_price( 'edit' ) ) {
				continue;
			}
			$p->set_regular_price( (string) $r['price'] );
			$p->save();
			$stats['changed'] = (int) ( $stats['changed'] ?? 0 ) + 1;
		}
		update_option( self::STATS, $stats, false );
		if ( count( $ids ) >= self::BATCH ) {
			return $last;
		}
		$stats['finished'] = time();
		update_option( self::STATS, $stats, false );
		EventLog::add( 'info', 'pricing', sprintf( 'Перерахунок цін: перевірено %d, змінено %d, помилок %d.', (int) $stats['checked'], (int) $stats['changed'], (int) $stats['errors'] ) );
		if ( get_option( self::AGAIN ) && function_exists( 'as_enqueue_async_action' ) ) {
			delete_option( self::AGAIN );
			as_enqueue_async_action( self::HOOK, [ 0 ], self::GROUP );
		}
		return null;
	}

	/**
	 * Run the whole re-price inline (CLI).
	 *
	 * @return array<string,mixed> Stats.
	 */
	public function run_inline(): array {
		$next = $this->batch( 0 );
		while ( null !== $next ) {
			$next = $this->batch( $next );
		}
		$stats = get_option( self::STATS, [] );
		return is_array( $stats ) ? $stats : [];
	}

	/**
	 * Next product ids with a drop price (UA products of the importer, ordered by id).
	 *
	 * @param int $after Cursor.
	 * @return array<int,int>
	 */
	private function ids( int $after ): array {
		global $wpdb;
		$ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type IN ( 'product', 'product_variation' ) AND p.post_status IN ( 'publish', 'draft', 'pending', 'private' ) AND p.ID > %d AND CAST( m.meta_value AS DECIMAL(14,2) ) > 0 ORDER BY p.ID ASC LIMIT %d",
				ProductBuilder::META_DROP,
				$after,
				self::BATCH
			)
		);
		return array_map( 'intval', (array) $ids );
	}
}
