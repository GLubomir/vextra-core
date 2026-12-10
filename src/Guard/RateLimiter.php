<?php
/**
 * Fixed-window per-subject counter. Storage: external object cache when present (no database write per request),
 * otherwise a short-lived transient (`vx_guard_*`, expires with the window).
 *
 * Atomicity (SEC-045, SEC-116): with a persistent object cache the counter is a separate entry advanced by `wp_cache_incr()` after an
 * `wp_cache_add()` (add-then-increment: Redis INCR / Memcached incr are atomic, so a parallel burst cannot overshoot the limit by
 * more than the requests already in flight). Without a persistent cache the counter is ONE atomic SQL upsert (increment inside
 * `ON DUPLICATE KEY UPDATE`) + one read: parallel requests cannot overshoot the limit.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Guard;

final class RateLimiter {

	private const GROUP = 'vx_guard';

	/**
	 * Register one hit and tell whether it is still inside the limit.
	 *
	 * @param string $bucket  Bucket name (`ajax`, `coupon`, `rest`, `search`).
	 * @param string $subject Usually the client IP.
	 * @param int    $limit   Hits per window; 0 disables the bucket (always allowed).
	 * @param int    $window  Window in seconds.
	 * @return array{allowed:bool,retry_after:int,remaining:int}
	 */
	public static function hit( string $bucket, string $subject, int $limit, int $window ): array {
		if ( $limit <= 0 || $window <= 0 ) {
			return [
				'allowed'     => true,
				'retry_after' => 0,
				'remaining'   => PHP_INT_MAX,
			];
		}

		$now = time();
		$key = $bucket . ':' . md5( $subject );
		if ( wp_using_ext_object_cache() ) {
			$atomic = self::hit_atomic( $key, $limit, $window, $now );
			if ( null !== $atomic ) {
				return $atomic;
			}
		}
		if ( ! wp_using_ext_object_cache() ) {
			$state = self::hit_sql( $key, $window, $now );
		} else {
			$state = self::read( $key );
			if ( ! is_array( $state ) || ! isset( $state[0], $state[1] ) || (int) $state[1] <= $now ) {
				$state = [ 0, $now + $window ];
			}
			++$state[0];
			self::write( $key, $state, max( 1, (int) $state[1] - $now ) );
		}

		$allowed = (int) $state[0] <= $limit;
		return [
			'allowed'     => $allowed,
			'retry_after' => $allowed ? 0 : max( 1, (int) $state[1] - $now ),
			'remaining'   => max( 0, $limit - (int) $state[0] ),
		];
	}

	/**
	 * Atomic counter without an object cache (SEC-116): ONE upsert increments the count inside SQL (or opens a new window when the stored one
	 * has ended), then ONE read returns the state. Stored value = `count:window_end` (plain string, so SQL can do the arithmetic).
	 * Old serialized rows (pre TASK-087) do not match the pattern and simply open a fresh window.
	 *
	 * @param string $key    Entry key.
	 * @param int    $window Window seconds.
	 * @param int    $now    Current timestamp.
	 * @return array{0:int,1:int} [ count, window end ].
	 */
	private static function hit_sql( string $key, int $window, int $now ): array {
		global $wpdb;
		$name  = self::option_name( $key );
		$fresh = '1:' . ( $now + $window );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = IF(option_value REGEXP '^[0-9]+:[0-9]+$' AND CAST(SUBSTRING_INDEX(option_value, ':', -1) AS UNSIGNED) > %d, CONCAT(CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) + 1, ':', SUBSTRING_INDEX(option_value, ':', -1)), VALUES(option_value))", $name, $fresh, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$state = self::read_sql( $name );
		return is_array( $state ) ? $state : [ 1, $now + $window ];
	}

	/**
	 * Add-then-increment counter on a persistent object cache. Null = the backend refused (caller uses the legacy path).
	 *
	 * @param string $key    Entry key.
	 * @param int    $limit  Hits per window.
	 * @param int    $window Window seconds.
	 * @param int    $now    Current timestamp.
	 * @return array{allowed:bool,retry_after:int,remaining:int}|null
	 */
	private static function hit_atomic( string $key, int $limit, int $window, int $now ): ?array {
		$end = wp_cache_get( $key . ':e', self::GROUP );
		if ( is_numeric( $end ) && (int) $end <= $now ) {
			// Window over but the counter outlived it by a tick: start a new one.
			wp_cache_delete( $key . ':e', self::GROUP );
			wp_cache_delete( $key . ':n', self::GROUP );
		}
		wp_cache_add( $key . ':e', $now + $window, self::GROUP, $window );
		wp_cache_add( $key . ':n', 0, self::GROUP, $window );
		$count = wp_cache_incr( $key . ':n', 1, self::GROUP );
		if ( false === $count ) {
			return null;
		}
		$end     = wp_cache_get( $key . ':e', self::GROUP );
		$left    = is_numeric( $end ) ? max( 1, (int) $end - $now ) : $window;
		$allowed = (int) $count <= $limit;
		return [
			'allowed'     => $allowed,
			'retry_after' => $allowed ? 0 : $left,
			'remaining'   => max( 0, $limit - (int) $count ),
		];
	}

	/**
	 * Read a bucket without counting a hit (lock checks, status output).
	 *
	 * @param string $bucket  Bucket name.
	 * @param string $subject Subject.
	 * @param int    $limit   Hits per window (as passed to hit()); 0 = bucket disabled.
	 * @return array{count:int,remaining:int,retry_after:int} `retry_after` is the seconds left in the window (0 when no window is open).
	 */
	public static function peek( string $bucket, string $subject, int $limit ): array {
		$key   = $bucket . ':' . md5( $subject );
		$state = self::read( $key );
		$now   = time();
		if ( wp_using_ext_object_cache() && ! is_array( $state ) ) {
			$count = wp_cache_get( $key . ':n', self::GROUP );
			$end   = wp_cache_get( $key . ':e', self::GROUP );
			$state = is_numeric( $count ) && is_numeric( $end ) ? [ (int) $count, (int) $end ] : null;
		}
		if ( $limit <= 0 || ! is_array( $state ) || ! isset( $state[0], $state[1] ) || (int) $state[1] <= $now ) {
			return [
				'count'       => 0,
				'remaining'   => $limit > 0 ? $limit : PHP_INT_MAX,
				'retry_after' => 0,
			];
		}
		return [
			'count'       => (int) $state[0],
			'remaining'   => max( 0, $limit - (int) $state[0] ),
			'retry_after' => max( 1, (int) $state[1] - $now ),
		];
	}

	/**
	 * Drop a bucket entry (tests, owner-requested resets).
	 *
	 * @param string $bucket  Bucket name.
	 * @param string $subject Subject.
	 */
	public static function reset( string $bucket, string $subject ): void {
		$key = $bucket . ':' . md5( $subject );
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $key, self::GROUP );
			wp_cache_delete( $key . ':n', self::GROUP );
			wp_cache_delete( $key . ':e', self::GROUP );
			return;
		}
		delete_option( self::option_name( $key ) );
		delete_transient( self::transient_name( $key ) );
	}

	/**
	 * Stored state.
	 *
	 * @param string $key Entry key.
	 * @return mixed
	 */
	private static function read( string $key ) {
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_get( $key, self::GROUP );
		}
		return self::read_sql( self::option_name( $key ) );
	}

	/**
	 * Direct read of one option row: `get_option()` of a missing / non-autoloaded option costs the same single query but would go through the option cache the writes bypass.
	 *
	 * @param string $name Option name.
	 * @return array{0:int,1:int}|false [ count, window end ] while the window is open.
	 */
	private static function read_sql( string $name ) {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! is_string( $raw ) || ! preg_match( '/^(\d+):(\d+)$/', $raw, $m ) || (int) $m[2] <= time() ) {
			return false;
		}
		return [ (int) $m[1], (int) $m[2] ];
	}

	/**
	 * Store state.
	 *
	 * @param string           $key   Entry key.
	 * @param array<int,mixed> $state [ count, reset timestamp ].
	 * @param int              $ttl   Seconds left in the window.
	 */
	private static function write( string $key, array $state, int $ttl ): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_set( $key, $state, self::GROUP, $ttl );
			return;
		}
		// Without an object cache hit() uses hit_sql(); this plain-string write is kept for any other caller (same `count:end` format).
		unset( $ttl );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", self::option_name( $key ), (int) $state[0] . ':' . (int) $state[1] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Option name of a bucket entry (no object cache).
	 *
	 * @param string $key Entry key.
	 */
	private static function option_name( string $key ): string {
		return 'vx_guard_rl_' . md5( $key );
	}

	/**
	 * Delete the expired entries of the option store (daily job, bounded). No-op with an object cache.
	 *
	 * @return int Rows removed.
	 */
	public static function purge_expired(): int {
		if ( wp_using_ext_object_cache() ) {
			return 0;
		}
		global $wpdb;
		$gone = 0;
		$now  = time();
		$like = $wpdb->esc_like( 'vx_guard_rl_' ) . '%';
		$last = 0;
		for ( $batch = 0; $batch < 5; $batch++ ) {
			// Deterministic order + keyset paging: old rows cannot be starved by live ones that sort first (SEC-115).
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_id, option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND option_id > %d ORDER BY option_id ASC LIMIT 2000", $like, $last ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! is_array( $rows ) || array() === $rows ) {
				break;
			}
			$dead = [];
			foreach ( $rows as $row ) {
				$last = (int) $row['option_id'];
				if ( preg_match( '/^\d+:(\d+)$/', (string) $row['option_value'], $m ) ) {
					$end = (int) $m[1];
				} else { // Legacy serialized row.
					$state = maybe_unserialize( $row['option_value'] );
					$end   = is_array( $state ) && isset( $state[1] ) ? (int) $state[1] : 0;
				}
				if ( $end <= $now ) {
					$dead[] = (string) $row['option_name'];
				}
			}
			if ( array() !== $dead ) {
				$in    = implode( ',', array_fill( 0, count( $dead ), '%s' ) );
				$gone += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN ($in)", $dead ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders
			}
			if ( count( $rows ) < 2000 ) {
				break;
			}
		}
		return $gone;
	}
	private static function transient_name( string $key ): string {
		return 'vx_guard_' . md5( $key );
	}
}
