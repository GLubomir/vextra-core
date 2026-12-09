<?php
/**
 * Product counters of the Protovar import (TASK-072): ONE aggregate SQL over the UA products carrying `_vx_partner_id = protovar:<id>`
 * (no product loop). Used by the admin tab Товари and `wp vextra protovar status`.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

final class Counters {

	/**
	 * Counters. TASK-085: duplicate losers (draft + 301) are counted only in `duplicates`, never in drafts / out of stock / thin / missing.
	 *
	 * @return array{imported:int,published:int,drafts:int,outofstock:int,thin:int,missing:int,missing_90:int,duplicates:int}
	 */
	public static function get(): array {
		global $wpdb;
		$cut = gmdate( 'Y-m-d H:i:s', (int) current_time( 'timestamp' ) - 90 * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- compared with current_time( 'mysql' ) values.
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) AS imported,
					SUM( p.post_status = 'publish' ) AS published,
					SUM( p.post_status = 'draft' AND ( dg.meta_value IS NULL OR dg.meta_value <> %s ) ) AS drafts,
					SUM( l.stock_status = 'outofstock' AND ( dg.meta_value IS NULL OR dg.meta_value <> %s ) ) AS outofstock,
					SUM( t.meta_value = '1' AND ( dg.meta_value IS NULL OR dg.meta_value <> %s ) ) AS thin,
					SUM( ms.meta_value IS NOT NULL AND ms.meta_value <> '' AND ( dg.meta_value IS NULL OR dg.meta_value <> %s ) ) AS missing,
					SUM( ms.meta_value IS NOT NULL AND ms.meta_value <> '' AND ms.meta_value < %s AND ( dg.meta_value IS NULL OR dg.meta_value <> %s ) ) AS missing_90,
					SUM( dg.meta_value = %s ) AS duplicates
				FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'product' AND p.post_status <> 'trash'
				LEFT JOIN {$wpdb->wc_product_meta_lookup} l ON l.product_id = p.ID
				LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} ms ON ms.post_id = p.ID AND ms.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} dg ON dg.post_id = p.ID AND dg.meta_key = %s
				WHERE m.meta_key = %s AND m.meta_value LIKE %s",
				DupReview::STATE,
				DupReview::STATE,
				DupReview::STATE,
				DupReview::STATE,
				$cut,
				DupReview::STATE,
				DupReview::STATE,
				ProductBuilder::META_THIN,
				ProductBuilder::META_MISSING,
				ProductBuilder::META_GROUP_ST,
				ProductBuilder::META_ID,
				$wpdb->esc_like( ProductBuilder::PARTNER . ':' ) . '%'
			),
			ARRAY_A
		);
		$row = is_array( $row ) ? $row : [];
		$out = [];
		foreach ( [ 'imported', 'published', 'drafts', 'outofstock', 'thin', 'missing', 'missing_90', 'duplicates' ] as $k ) {
			$out[ $k ] = (int) ( $row[ $k ] ?? 0 );
		}
		return $out;
	}

	/**
	 * Grouping counters (TASK-077): ONE aggregate SQL for UA parents / UA variations / merged drafts + the cached «Можливі групи» list.
	 *
	 * @return array{parents:int,variations:int,merged:int,doubtful:int,ignored:int,at:int}
	 */
	public static function groups(): array {
		global $wpdb;
		$row      = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT SUM( p.post_type = 'product' AND m.meta_key = %s AND m.meta_value = 'parent' ) AS parents,
					SUM( p.post_type = 'product_variation' AND m.meta_key = %s ) AS variations,
					SUM( p.post_type = 'product' AND m.meta_key = %s AND m.meta_value = 'merged' ) AS merged
				FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_status <> 'trash'
				WHERE m.meta_key IN ( %s, %s )",
				ProductBuilder::META_GROUP_ST,
				ProductBuilder::META_IDS,
				ProductBuilder::META_GROUP_ST,
				ProductBuilder::META_GROUP_ST,
				ProductBuilder::META_IDS
			),
			ARRAY_A
		);
		$row      = is_array( $row ) ? $row : [];
		$list     = GroupReview::stored();
		$doubtful = 0;
		$ignored  = 0;
		$decided  = GroupReview::decisions();
		foreach ( $list['groups'] as $key => $g ) {
			if ( 'ignore' === ( $decided[ (string) $key ] ?? '' ) ) {
				++$ignored;
			} else {
				++$doubtful;
			}
		}
		return [
			'parents'    => (int) ( $row['parents'] ?? 0 ),
			'variations' => (int) ( $row['variations'] ?? 0 ),
			'merged'     => (int) ( $row['merged'] ?? 0 ),
			'doubtful'   => $doubtful,
			'ignored'    => $ignored,
			'at'         => (int) $list['at'],
		];
	}
}
