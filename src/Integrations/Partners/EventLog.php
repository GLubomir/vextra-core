<?php
/**
 * Partner event log: table `{prefix}vx_partner_log` (Support\Schema), write API, admin query, 30-day prune.
 *
 * Every row passes the Redactor as the last step before the insert. Never throws.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners;

use Vextra\Core\Integrations\Partners\Protovar\Redactor;
use Vextra\Core\Support\Log;
use Vextra\Core\Support\Schema;

final class EventLog {

	public const LEVELS = [ 'debug', 'info', 'warning', 'error' ];
	public const TYPES  = [ 'api', 'feed', 'import', 'pricing', 'sync', 'order', 'webhook', 'system' ];

	public const PRUNE_HOOK = 'vextra_partner_log_prune';
	public const GROUP      = 'vextra-protovar';
	private const KEEP_DAYS = 30;
	private const BATCH     = 1000;
	private const MAX_CTX   = 20480;
	private const MAX_MSG   = 500;

	/**
	 * Add one row.
	 *
	 * @param string              $level    debug|info|warning|error.
	 * @param string              $type     api|feed|pricing|sync|order|webhook|system.
	 * @param string              $message  Short text (truncated to 500).
	 * @param array<string,mixed> $context  Extra data (scrubbed + redacted, JSON capped at 20 KB).
	 * @param int|null            $status   HTTP status.
	 * @param int|null            $ms       Duration.
	 * @param string              $partner  Partner id.
	 * @return int Row id, 0 on failure.
	 */
	public static function add( string $level, string $type, string $message, array $context = [], ?int $status = null, ?int $ms = null, string $partner = 'protovar' ): int {
		try {
			global $wpdb;

			$level   = in_array( $level, self::LEVELS, true ) ? $level : 'info';
			$type    = in_array( $type, self::TYPES, true ) ? $type : 'system';
			$message = self::truncate( (string) Redactor::clean( $message ), self::MAX_MSG );

			$json = '';
			if ( array() !== $context ) {
				$clean = Redactor::clean( Log::scrub( $context ) );
				$json  = (string) wp_json_encode( $clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
				$json  = (string) Redactor::clean( $json );
				if ( strlen( $json ) > self::MAX_CTX ) {
					$json = (string) wp_json_encode( [ 'truncated' => self::truncate( $json, 2000 ) ], JSON_UNESCAPED_UNICODE );
				}
			}

			$suppress = $wpdb->suppress_errors( true );
			$ok       = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				Schema::log_table(),
				[
					'created_at'  => gmdate( 'Y-m-d H:i:s' ),
					'level'       => $level,
					'type'        => $type,
					'partner'     => sanitize_key( $partner ),
					'message'     => $message,
					'context'     => '' === $json ? null : $json,
					'status'      => $status,
					'duration_ms' => $ms,
				],
				[ '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d' ]
			);
			$wpdb->suppress_errors( $suppress );

			if ( false === $ok ) {
				self::fallback( $level, $message );
				return 0;
			}
			return (int) $wpdb->insert_id;
		} catch ( \Throwable $e ) {
			self::fallback( $level, (string) Redactor::clean( $e->getMessage() ) );
			return 0;
		}
	}

	/**
	 * Admin query (prepared; filters allow-listed). Newest first.
	 *
	 * @param array{level?:string,type?:string} $filters  Filters.
	 * @param int                               $page     1-based page.
	 * @param int                               $per_page Page size (max 100).
	 * @return array{rows:array<int,array<string,mixed>>,total:int}
	 */
	public static function query( array $filters, int $page = 1, int $per_page = 50 ): array {
		global $wpdb;

		$table    = Schema::log_table();
		$per_page = max( 1, min( 100, $per_page ) );
		$offset   = max( 0, ( max( 1, $page ) - 1 ) * $per_page );
		$where    = [];
		$args     = [];

		if ( isset( $filters['level'] ) && in_array( $filters['level'], self::LEVELS, true ) ) {
			$where[] = 'level = %s';
			$args[]  = $filters['level'];
		}
		if ( isset( $filters['type'] ) && in_array( $filters['type'], self::TYPES, true ) ) {
			$where[] = 'type = %s';
			$args[]  = $filters['type'];
		}
		$sql_where = array() === $where ? '' : ' WHERE ' . implode( ' AND ', $where );

		$suppress  = $wpdb->suppress_errors( true );
		$count_sql = "SELECT COUNT(*) FROM {$table}{$sql_where}";
		$total     = (int) ( array() === $args ? $wpdb->get_var( $count_sql ) : $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) ); // phpcs:ignore WordPress.DB
		$rows_sql  = "SELECT * FROM {$table}{$sql_where} ORDER BY id DESC LIMIT %d OFFSET %d";
		$rows      = $wpdb->get_results( $wpdb->prepare( $rows_sql, array_merge( $args, [ $per_page, $offset ] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB
		$wpdb->suppress_errors( $suppress );

		return [
			'rows'  => is_array( $rows ) ? $rows : [],
			'total' => $total,
		];
	}

	/**
	 * Delete rows older than 30 days, in batches of 1000 until none are left.
	 *
	 * @return int Deleted rows.
	 */
	public static function prune(): int {
		global $wpdb;

		$table   = Schema::log_table();
		$cut     = gmdate( 'Y-m-d H:i:s', time() - self::KEEP_DAYS * DAY_IN_SECONDS );
		$deleted = 0;
		do {
			$n        = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s LIMIT %d", $cut, self::BATCH ) ); // phpcs:ignore WordPress.DB
			$deleted += $n;
		} while ( self::BATCH === $n );
		return $deleted;
	}

	/**
	 * Schedule the daily prune once (idempotent).
	 */
	public static function ensure_scheduled(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) || ! did_action( 'action_scheduler_init' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::PRUNE_HOOK, [], self::GROUP ) ) {
			as_schedule_recurring_action( time() + 600, DAY_IN_SECONDS, self::PRUNE_HOOK, [], self::GROUP, true );
		}
	}

	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::PRUNE_HOOK, [], self::GROUP );
		}
	}

	private static function truncate( string $text, int $max ): string {
		return mb_strlen( $text ) > $max ? mb_substr( $text, 0, $max - 1 ) . '…' : $text;
	}

	private static function fallback( string $level, string $text ): void {
		if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			error_log( '[vextra-partners] ' . $level . ': ' . $text ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
