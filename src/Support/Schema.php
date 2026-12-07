<?php
/**
 * Versioned database schema (dbDelta). Option `vextra_core_db_version` holds the installed version.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Support;

final class Schema {

	public const VERSION = '1';
	public const OPTION  = 'vextra_core_db_version';

	/**
	 * Partner event log table name (with prefix).
	 */
	public static function log_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'vx_partner_log';
	}

	/**
	 * Create / update tables and store the version. Idempotent.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$table   = self::log_table();

		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			level varchar(10) NOT NULL DEFAULT 'info',
			type varchar(20) NOT NULL DEFAULT 'system',
			partner varchar(20) NOT NULL DEFAULT '',
			message varchar(500) NOT NULL DEFAULT '',
			context longtext NULL,
			status smallint(6) NULL,
			duration_ms int(11) NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY level_type_created (level,type,created_at)
		) {$charset};"
		);

		update_option( self::OPTION, self::VERSION, true );
	}

	/**
	 * Run install() when the stored version differs (plugin already active: activation hook does not rerun).
	 */
	public static function maybe_upgrade(): void {
		if ( self::VERSION !== (string) get_option( self::OPTION, '' ) ) {
			self::install();
			return;
		}
		// Admin / CLI only (one cheap query): recreate a table that was dropped by hand.
		if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			global $wpdb;
			$table = self::log_table();
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				self::install();
			}
		}
	}
}
