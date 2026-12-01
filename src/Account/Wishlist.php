<?php
/**
 * Account wishlist storage (TASK-052a item 6): user meta `_vx_wishlist` = list of `{ i, p, s, t }` (i = default-language / UA twin product id,
 * p = price snapshot int, s = stock 0|1, t = unix time), newest first, max 60. Compare is never stored server-side.
 *
 * PATCH semantics: `remove` (ids) first, then `add` entries; per id the entry with the newest `t` wins (last-write-wins, idempotent repeat);
 * an add whose id is not a published, listable product of the default language (Resolver + Listable: draft, private, hidden, protected, unknown,
 * non-product) is dropped and counted in `dropped`; adds beyond the 60 cap are dropped (newest adds first, existing entries never evicted).
 * Two writers are serialised by a MySQL named lock per user. Meta goes with the user (core deletes all user meta on `delete_user`); WP
 * personal-data exporter + eraser `vextra-wishlist`.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

use Vextra\Core\Lists\Resolver;
use Vextra\Core\Recommend\Pool;

final class Wishlist {

	public const META = '_vx_wishlist';
	public const MAX  = 60;

	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', [ $this, 'exporters' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ $this, 'erasers' ] );
	}

	/**
	 * Stored list of a user (sanitised, newest first).
	 *
	 * @param int $user_id User.
	 * @return array<int,array{i:int,p:int,s:int,t:int}>
	 */
	public static function get( int $user_id ): array {
		$raw  = $user_id > 0 ? get_user_meta( $user_id, self::META, true ) : [];
		$list = [];
		foreach ( is_array( $raw ) ? $raw : [] as $row ) {
			$entry = self::entry( $row );
			if ( null !== $entry && ! isset( $list[ $entry['i'] ] ) ) {
				$list[ $entry['i'] ] = $entry;
			}
		}
		return self::sorted( $list );
	}

	/**
	 * Number of stored entries (no product lookup).
	 *
	 * @param int $user_id User.
	 */
	public static function count( int $user_id ): int {
		$raw = $user_id > 0 ? get_user_meta( $user_id, self::META, true ) : [];
		return is_array( $raw ) ? min( self::MAX, count( $raw ) ) : 0;
	}

	/**
	 * Apply a PATCH.
	 *
	 * @param int        $user_id User.
	 * @param array<int> $remove  Ids to remove (any language).
	 * @param array<int> $add     Raw add entries.
	 * @return array{items:array<int,array{i:int,p:int,s:int,t:int}>,count:int,dropped:int}|null Null = could not lock (busy).
	 */
	public static function patch( int $user_id, array $remove, array $add ): ?array {
		global $wpdb;
		$default = Lang::pll() ? (string) Lang::pll()->default_language() : '';

		// Validate adds BEFORE taking the lock (product lookups, one primed pass).
		$entries = [];
		$dropped = 0;
		foreach ( $add as $row ) {
			$entry = self::entry( $row );
			if ( null === $entry ) {
				++$dropped;
				continue;
			}
			$entries[] = $entry;
		}
		$ids      = array_values( array_unique( array_merge( array_column( $entries, 'i' ), array_map( 'absint', $remove ) ) ) );
		$resolved = [] === $ids ? [ 'keep' => [] ] : Resolver::resolve( $ids, $default );
		$keep     = array_flip( $resolved['keep'] );
		$twin     = static function ( int $id ) use ( $default ): int {
			return '' === $default ? $id : Pool::twin( $id, $default );
		};
		$valid    = [];
		foreach ( $entries as $entry ) {
			$ua = $twin( $entry['i'] );
			if ( $ua <= 0 || ! isset( $keep[ $ua ] ) ) {
				++$dropped;
				continue;
			}
			$entry['i'] = $ua;
			if ( ! isset( $valid[ $ua ] ) || $entry['t'] >= $valid[ $ua ]['t'] ) {
				$valid[ $ua ] = $entry;
			}
		}
		$gone = [];
		foreach ( $remove as $id ) {
			$id = absint( $id );
			if ( $id > 0 ) {
				$gone[ $id ] = true;
				$ua          = $twin( $id );
				if ( $ua > 0 ) {
					$gone[ $ua ] = true;
				}
			}
		}

		$lock = 'vx_wl_' . $user_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL named lock, no table access.
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', $lock ) ) ) {
			return null;
		}
		try {
			wp_cache_delete( $user_id, 'user_meta' );
			$list = [];
			foreach ( self::get( $user_id ) as $entry ) {
				if ( ! isset( $gone[ $entry['i'] ] ) ) {
					$list[ $entry['i'] ] = $entry;
				}
			}
			$adds = self::sorted( $valid );
			foreach ( $adds as $entry ) {
				if ( isset( $list[ $entry['i'] ] ) ) {
					if ( $entry['t'] >= $list[ $entry['i'] ]['t'] ) {
						$list[ $entry['i'] ] = $entry; // Last write wins.
					}
					continue;
				}
				if ( count( $list ) >= self::MAX ) {
					++$dropped;
					continue;
				}
				$list[ $entry['i'] ] = $entry;
			}
			$list = self::sorted( $list );
			update_user_meta( $user_id, self::META, $list );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL named lock.
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		return [
			'items'   => $list,
			'count'   => count( $list ),
			'dropped' => $dropped,
		];
	}

	/**
	 * Personal data exporters.
	 *
	 * @param mixed $exporters List.
	 * @return mixed
	 */
	public function exporters( $exporters ) {
		if ( is_array( $exporters ) ) {
			$exporters['vextra-wishlist'] = [
				'exporter_friendly_name' => __( 'Обране (Vextra)', 'vextra-core' ),
				'callback'               => [ $this, 'export' ],
			];
		}
		return $exporters;
	}

	/**
	 * Personal data erasers.
	 *
	 * @param mixed $erasers List.
	 * @return mixed
	 */
	public function erasers( $erasers ) {
		if ( is_array( $erasers ) ) {
			$erasers['vextra-wishlist'] = [
				'eraser_friendly_name' => __( 'Обране (Vextra)', 'vextra-core' ),
				'callback'             => [ $this, 'erase' ],
			];
		}
		return $erasers;
	}

	/**
	 * Export callback.
	 *
	 * @param mixed $email Address.
	 * @param mixed $page  Page.
	 * @return array{data:array<int,mixed>,done:bool}
	 */
	public function export( $email, $page = 1 ): array {
		unset( $page );
		$user = is_string( $email ) ? get_user_by( 'email', $email ) : false;
		$data = [];
		if ( $user instanceof \WP_User ) {
			foreach ( self::get( (int) $user->ID ) as $entry ) {
				$data[] = [
					'group_id'    => 'vextra-wishlist',
					'group_label' => __( 'Обране', 'vextra-core' ),
					'item_id'     => 'vx-wishlist-' . $entry['i'],
					'data'        => [
						[
							'name'  => __( 'Товар', 'vextra-core' ),
							'value' => get_the_title( $entry['i'] ) . ' (#' . $entry['i'] . ')',
						],
						[
							'name'  => __( 'Додано', 'vextra-core' ),
							'value' => gmdate( 'Y-m-d H:i', $entry['t'] ),
						],
					],
				];
			}
		}
		return [
			'data' => $data,
			'done' => true,
		];
	}

	/**
	 * Eraser callback.
	 *
	 * @param mixed $email Address.
	 * @param mixed $page  Page.
	 * @return array{items_removed:bool,items_retained:bool,messages:array<int,string>,done:bool}
	 */
	public function erase( $email, $page = 1 ): array {
		unset( $page );
		$user    = is_string( $email ) ? get_user_by( 'email', $email ) : false;
		$removed = $user instanceof \WP_User && delete_user_meta( (int) $user->ID, self::META );
		return [
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => [],
			'done'           => true,
		];
	}

	/**
	 * One sanitised entry (null = unusable).
	 *
	 * @param mixed $row Raw entry.
	 * @return array{i:int,p:int,s:int,t:int}|null
	 */
	private static function entry( $row ): ?array {
		if ( ! is_array( $row ) || ! isset( $row['i'] ) || ! is_numeric( $row['i'] ) ) {
			return null;
		}
		$id = (int) $row['i'];
		if ( $id <= 0 || $id > 2147483647 ) {
			return null;
		}
		$now = time();
		$t   = isset( $row['t'] ) && is_numeric( $row['t'] ) ? (int) $row['t'] : $now;
		return [
			'i' => $id,
			'p' => isset( $row['p'] ) && is_numeric( $row['p'] ) ? max( 0, min( 1000000000, (int) $row['p'] ) ) : 0,
			's' => ! empty( $row['s'] ) ? 1 : 0,
			't' => max( 0, min( $now + 300, $t ) ),
		];
	}

	/**
	 * Newest first, list form.
	 *
	 * @param array<int,array{i:int,p:int,s:int,t:int}> $entries Entries.
	 * @return array<int,array{i:int,p:int,s:int,t:int}>
	 */
	private static function sorted( array $entries ): array {
		$entries = array_values( $entries );
		usort( $entries, static fn( array $a, array $b ): int => 0 !== ( $b['t'] <=> $a['t'] ) ? $b['t'] <=> $a['t'] : $b['i'] <=> $a['i'] );
		return $entries;
	}
}
