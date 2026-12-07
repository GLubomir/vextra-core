<?php
/**
 * Nova Poshta directory tables (TASK-073a): cities + warehouses, created through dbDelta with a schema version option.
 *
 * Rows are never deleted by the sync (an order may reference them); a row NP no longer lists is switched to `active = 0`.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Delivery\NovaPoshta;

final class Schema {

	public const VERSION        = 1;
	public const VERSION_OPTION = 'vextra_np_schema';

	public static function cities(): string {
		global $wpdb;
		return $wpdb->prefix . 'vx_np_cities';
	}

	public static function warehouses(): string {
		global $wpdb;
		return $wpdb->prefix . 'vx_np_warehouses';
	}

	/**
	 * Create / upgrade the tables when the stored version is older (one option read per request).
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
		$charset = $wpdb->get_charset_collate();
		$cities  = self::cities();
		$wh      = self::warehouses();

		dbDelta(
			"CREATE TABLE {$cities} (
  ref char(36) NOT NULL,
  name_uk varchar(190) NOT NULL DEFAULT '',
  name_ru varchar(190) NOT NULL DEFAULT '',
  lc_uk varchar(190) NOT NULL DEFAULT '',
  lc_ru varchar(190) NOT NULL DEFAULT '',
  area_ref char(36) NOT NULL DEFAULT '',
  kind varchar(60) NOT NULL DEFAULT '',
  wh_count int(10) unsigned NOT NULL DEFAULT 0,
  active tinyint(1) NOT NULL DEFAULT 1,
  hash char(32) NOT NULL DEFAULT '',
  seen bigint(20) unsigned NOT NULL DEFAULT 0,
  synced_at datetime NULL,
  PRIMARY KEY  (ref),
  KEY lc_uk (lc_uk(60)),
  KEY lc_ru (lc_ru(60)),
  KEY seen (seen)
) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$wh} (
  ref char(36) NOT NULL,
  city_ref char(36) NOT NULL,
  number int(10) unsigned NOT NULL DEFAULT 0,
  type varchar(10) NOT NULL DEFAULT 'branch',
  name_uk varchar(255) NOT NULL DEFAULT '',
  name_ru varchar(255) NOT NULL DEFAULT '',
  active tinyint(1) NOT NULL DEFAULT 1,
  hash char(32) NOT NULL DEFAULT '',
  seen bigint(20) unsigned NOT NULL DEFAULT 0,
  synced_at datetime NULL,
  PRIMARY KEY  (ref),
  KEY city_type (city_ref,type,active,number),
  KEY seen (seen)
) {$charset};"
		);
		update_option( self::VERSION_OPTION, self::VERSION, true );
	}
}
