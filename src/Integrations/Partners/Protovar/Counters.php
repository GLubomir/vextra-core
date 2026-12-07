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
	 * Counters.
	 *
	 * @return array{imported:int,published:int,drafts:int,outofstock:int,thin:int,missing:int,missing_90:int}
	 */
	public static function get(): array {
		global $wpdb;
		$cut = gmdate( 'Y-m-d H:i:s', (int) current_time( 'timestamp' ) - 90 * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- compared with current_time( 'mysql' ) values.
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT COUNT(*) AS imported,
					SUM( p.post_status = 'publish' ) AS published,
					SUM( p.post_status = 'draft' ) AS drafts,
					SUM( l.stock_status = 'outofstock' ) AS outofstock,
					SUM( t.meta_value = '1' ) AS thin,
					SUM( ms.meta_value IS NOT NULL AND ms.meta_value <> '' ) AS missing,
					SUM( ms.meta_value IS NOT NULL AND ms.meta_value <> '' AND ms.meta_value < %s ) AS missing_90
				FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'product' AND p.post_status <> 'trash'
				LEFT JOIN {$wpdb->wc_product_meta_lookup} l ON l.product_id = p.ID
				LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} ms ON ms.post_id = p.ID AND ms.meta_key = %s
				WHERE m.meta_key = %s AND m.meta_value LIKE %s",
				$cut,
				ProductBuilder::META_THIN,
				ProductBuilder::META_MISSING,
				ProductBuilder::META_ID,
				$wpdb->esc_like( ProductBuilder::PARTNER . ':' ) . '%'
			),
			ARRAY_A
		);
		$row = is_array( $row ) ? $row : [];
		$out = [];
		foreach ( [ 'imported', 'published', 'drafts', 'outofstock', 'thin', 'missing', 'missing_90' ] as $k ) {
			$out[ $k ] = (int) ( $row[ $k ] ?? 0 );
		}
		return $out;
	}
}
