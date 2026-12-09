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
}
