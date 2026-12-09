<?php
/**
 * Callback requests («Передзвоніть мені», TASK-080a): custom table `{prefix}vx_callbacks` + a tiny repository.
 *
 * A table, not a post type: nothing reaches wp_posts / sitemaps / Rank Math, the "new" counter is one indexed COUNT. Installed with dbDelta
 * (version option `vx_leads_db`), like `Delivery\NovaPoshta\Schema`. The admin list and the 180-day purge of done rows belong to TASK-080b.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads;

final class Callbacks {

	public const VERSION        = 2;
	public const VERSION_OPTION = 'vx_leads_db';
	public const ADMIN_SLUG     = 'vx-callbacks'; // Admin page of TASK-080b (link target of the store e-mail).

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'vx_callbacks';
	}

	/**
	 * Create / upgrade the table when the stored version is older (one autoloaded option read).
	 */
	public static function maybe_install(): void {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) >= self::VERSION ) {
			return;
		}
		self::install();
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  state varchar(10) NOT NULL DEFAULT 'new',
  name varchar(120) NOT NULL DEFAULT '',
  phone varchar(20) NOT NULL DEFAULT '',
  product_id bigint(20) unsigned NOT NULL DEFAULT 0,
  source varchar(10) NOT NULL DEFAULT '',
  lang varchar(5) NOT NULL DEFAULT 'uk',
  page_url varchar(255) NOT NULL DEFAULT '',
  done_at datetime NULL,
  done_by bigint(20) unsigned NULL,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY state_created (state,created_at)
) {$charset};"
		);
		// The e-mail objects read their settings on every request (Woo builds the mailer early): an existing AUTOLOADED option = zero queries (AC14).
		foreach ( [ 'vx_lead_quick', 'vx_lead_callback' ] as $email_id ) {
			add_option( 'woocommerce_' . $email_id . '_settings', [], '', true );
		}
		update_option( self::VERSION_OPTION, self::VERSION, true );
	}

	/**
	 * Insert a request.
	 *
	 * @param array{name:string,phone:string,product_id:int,source:string,lang:string,page_url:string} $row Already validated values.
	 * @return int New id, 0 on failure.
	 */
	public static function create( array $row ): int {
		global $wpdb;
		self::maybe_install();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- our own table.
		$ok = $wpdb->insert(
			self::table(),
			[
				'created_at' => gmdate( 'Y-m-d H:i:s' ),
				'state'      => 'new',
				'name'       => $row['name'],
				'phone'      => $row['phone'],
				'product_id' => $row['product_id'],
				'source'     => $row['source'],
				'lang'       => $row['lang'],
				'page_url'   => substr( $row['page_url'], 0, 255 ),
			],
			[ '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' ]
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Number of requests nobody handled yet.
	 */
	public static function count_new(): int {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE state = %s", 'new' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- our own table.
	}

	/**
	 * One request by id.
	 *
	 * @param int $id Row id.
	 * @return array<string,mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		if ( $id <= 0 ) {
			return null;
		}
		$table = self::table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- our own table.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Row counts per state from ONE grouped query (admin list views).
	 *
	 * @return array{new:int,done:int}
	 */
	public static function count_by_state(): array {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( "SELECT state, COUNT(*) AS n FROM {$table} GROUP BY state", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- our own table, no input.
		$out   = [
			'new'  => 0,
			'done' => 0,
		];
		foreach ( (array) $rows as $row ) {
			if ( isset( $out[ $row['state'] ] ) ) {
				$out[ $row['state'] ] = (int) $row['n'];
			}
		}
		return $out;
	}

	/**
	 * Page of requests, newest first.
	 *
	 * @param array{state?:string,search?:string,per_page?:int,page?:int} $args Filters; state new|done|'' (all).
	 * @return array{rows:array<int,array<string,mixed>>,total:int}
	 */
	public static function list( array $args = [] ): array {
		global $wpdb;
		$table    = self::table();
		$state    = (string) ( $args['state'] ?? '' );
		$search   = trim( (string) ( $args['search'] ?? '' ) );
		$per_page = max( 1, min( 100, absint( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, absint( $args['page'] ?? 1 ) );
		$where    = [ '1=1' ];
		$params   = [];
		if ( in_array( $state, [ 'new', 'done' ], true ) ) {
			$where[]  = 'state = %s';
			$params[] = $state;
		}
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '( name LIKE %s OR phone LIKE %s )';
			$params[] = $like;
			$params[] = $like;
		}
		$cond = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- own table; $cond holds fixed fragments with placeholders only.
		$total_sql = "SELECT COUNT(*) FROM {$table} WHERE {$cond}";
		$total     = (int) $wpdb->get_var( array() === $params ? $total_sql : $wpdb->prepare( $total_sql, $params ) );
		$rows_sql  = "SELECT * FROM {$table} WHERE {$cond} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d";
		$rows      = $wpdb->get_results( $wpdb->prepare( $rows_sql, array_merge( $params, [ $per_page, ( $page - 1 ) * $per_page ] ) ), ARRAY_A );
		// phpcs:enable
		return [
			'rows'  => is_array( $rows ) ? $rows : [],
			'total' => $total,
		];
	}

	/**
	 * Placeholders for an id list.
	 *
	 * @param array<int,int> $ids Ids.
	 * @return array{0:string,1:array<int,int>} SQL fragment, clean ids.
	 */
	private static function in( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		return [ implode( ',', array_fill( 0, count( $ids ), '%d' ) ), $ids ];
	}

	/**
	 * Mark requests done / new again.
	 *
	 * @param array<int,int> $ids   Row ids.
	 * @param string         $state new|done.
	 * @param int            $user  User who did it (kept on done rows).
	 * @return int Rows changed.
	 */
	public static function set_state( array $ids, string $state, int $user = 0 ): int {
		global $wpdb;
		[ $in, $ids ] = self::in( $ids );
		if ( array() === $ids || ! in_array( $state, [ 'new', 'done' ], true ) ) {
			return 0;
		}
		$table = self::table();
		if ( 'done' === $state ) {
			$sql    = "UPDATE {$table} SET state = 'done', done_at = %s, done_by = %d WHERE state = 'new' AND id IN ({$in})";
			$params = array_merge( [ gmdate( 'Y-m-d H:i:s' ), $user ], $ids );
		} else {
			$sql    = "UPDATE {$table} SET state = 'new', done_at = NULL, done_by = NULL WHERE state = 'done' AND id IN ({$in})";
			$params = $ids;
		}
		$n = $wpdb->query( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- own table, placeholders only.
		return false === $n ? 0 : (int) $n;
	}

	/**
	 * Delete DONE rows only (an unhandled request can never be lost this way).
	 *
	 * @param array<int,int> $ids Row ids.
	 * @return int Rows deleted.
	 */
	public static function delete_done( array $ids ): int {
		global $wpdb;
		[ $in, $ids ] = self::in( $ids );
		if ( array() === $ids ) {
			return 0;
		}
		$table = self::table();
		$n     = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE state = 'done' AND id IN ({$in})", $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- own table, placeholders only.
		return false === $n ? 0 : (int) $n;
	}

	/**
	 * Retention: delete done rows handled more than `$days` ago (bounded, one run = at most 500 rows).
	 *
	 * @param int $days Age in days.
	 * @return int Rows deleted.
	 */
	public static function purge( int $days = 180 ): int {
		global $wpdb;
		$table = self::table();
		$limit = gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS );
		$n     = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE state = 'done' AND done_at IS NOT NULL AND done_at < %s LIMIT 500", $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- own table.
		return false === $n ? 0 : (int) $n;
	}
}
