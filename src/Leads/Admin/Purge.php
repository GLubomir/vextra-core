<?php
/**
 * Retention (TASK-080b): done callbacks older than 180 days are deleted by a daily Action Scheduler job (same scheduling helper as
 * `Catalog::schedule_purge`). Bounded: `Callbacks::purge()` deletes at most 500 rows per run. New (unhandled) rows are never purged.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads\Admin;

use Vextra\Core\Integrations\WooCommerce\WooCommerce;
use Vextra\Core\Leads\Callbacks;
use Vextra\Core\Plugin;

final class Purge {

	public const HOOK = 'vextra/leads/purge';
	public const DAYS = 180;

	public function register(): void {
		add_action( 'action_scheduler_init', [ self::class, 'schedule' ] );
		add_action( self::HOOK, [ self::class, 'run' ] );
	}

	public static function schedule(): void {
		$woo = Plugin::instance()->integration( 'woocommerce' );
		if ( $woo instanceof WooCommerce ) {
			$woo->schedule_daily( self::HOOK, 'vextra' );
		}
	}

	public static function run(): void {
		Callbacks::purge( self::DAYS );
	}
}
