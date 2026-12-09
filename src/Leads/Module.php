<?php
/**
 * Leads module (TASK-080a): «Купити в один клік» (a `vx-quick` order: name + phone, the owner completes delivery) and «Передзвоніть мені»
 * (a stored callback request). Public REST + abuse layer + store e-mails + notifier seam. Docs: docs/system/modules/leads.md (theme repo).
 *
 * Kill switch: constant `VX_LEADS_DISABLED` or filter `vextra/core/leads/enabled`. Without WooCommerce the module is off.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads;

use Vextra\Core\Contracts\ModuleInterface;
use Vextra\Core\Leads\Admin\CallbacksPage;
use Vextra\Core\Leads\Admin\Menu;
use Vextra\Core\Leads\Admin\OrderBox;
use Vextra\Core\Leads\Admin\Purge;
use Vextra\Core\Leads\Emails\CallbackEmail;
use Vextra\Core\Leads\Emails\QuickOrderEmail;
use Vextra\Core\Plugin;

final class Module implements ModuleInterface {

	/**
	 * Set by register(): the theme reads it through `vx_leads_enabled()`.
	 *
	 * @var bool
	 */
	private static bool $active = false;

	public function id(): string {
		return 'leads';
	}

	public function is_enabled(): bool {
		$woo = Plugin::instance()->integration( 'woocommerce' );
		return null !== $woo && $woo->is_available() && Config::switched_on();
	}

	/**
	 * Is the module registered in this request?
	 */
	public static function active(): bool {
		return self::$active;
	}

	public function register(): void {
		self::$active = true;
		require_once __DIR__ . '/functions.php';

		( new QuickStatus() )->register();
		( new Rest() )->register();
		( new Notifier() )->register();
		( new Purge() )->register(); // Action Scheduler runs outside wp-admin: the job handler must exist on every request.
		add_filter( 'woocommerce_email_classes', [ self::class, 'emails' ] );

		if ( is_admin() ) { // TASK-080b: admin UI only.
			$page = new CallbacksPage();
			$page->register();
			( new Menu( $page ) )->register();
			( new OrderBox() )->register();
		}

		if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) { // Table install never runs on a guest page view (ADR-004); create() also ensures it.
			add_action( 'init', [ Callbacks::class, 'maybe_install' ], 20 );
		}
	}

	/**
	 * Register the store e-mails (WC_Email is loaded by then).
	 *
	 * @param mixed $emails E-mail objects.
	 * @return mixed
	 */
	public static function emails( $emails ) {
		if ( is_array( $emails ) && class_exists( 'WC_Email' ) ) {
			$emails['VX_Lead_Quick']    = new QuickOrderEmail();
			$emails['VX_Lead_Callback'] = new CallbackEmail();
		}
		return $emails;
	}
}
