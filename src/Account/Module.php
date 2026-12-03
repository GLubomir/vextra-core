<?php
/**
 * Account module (TASK-052a): customer accounts server side.
 *
 * - Verified, token-first sign-up with no account-existence oracle: `Register` (Woo register form takeover), `Offer` (thank-you offer),
 *   both through `ClaimRequest` (neutral answer, buckets, ONE queued mail job); `Claim` (claim link GET / set-password POST, user creation,
 *   guest-order linking); `Tokens` (sealed durable rows); `Emails` (UA / RU mails, Woo account mails in the user's language).
 * - `Endpoints` (hidden endpoints, cancel off, one address, headers, safe login redirect), `Passwords` (one rule, edit-account hygiene),
 *   `Presenter` (dashboard / orders data), `HintCookie` (`vx_acct` + `vxConfig.account`), `Wishlist` + `Rest` (offer route; the wishlist
 *   sync route is registered by `Lists\Lists`), `Cli` (`wp vextra account status|purge`).
 * Kill switch: constant `VX_ACCOUNT_DISABLED` or filter `vextra/core/account/enabled`: registration is closed again (`Security\Registration`
 * hides the Woo form and answers a register POST neutrally without creating anything), account pages keep working for existing users, the
 * wishlist route vanishes. Docs: docs/system/modules/account.md (theme repo).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

use Vextra\Core\Contracts\ModuleInterface;
use Vextra\Core\Integrations\WooCommerce\WooCommerce;
use Vextra\Core\Plugin;
use Vextra\Core\Support\Log;

final class Module implements ModuleInterface {

	public const JOB_PURGE = 'vextra/account/purge';

	/**
	 * The module registered in this request.
	 *
	 * @var bool
	 */
	private static bool $active = false;

	public function id(): string {
		return 'account';
	}

	public function is_enabled(): bool {
		$woo = Plugin::instance()->integration( 'woocommerce' );
		return null !== $woo && $woo->is_available() && Config::enabled();
	}

	/**
	 * Did the module register in this request (enabled, not yielded)?
	 */
	public static function active(): bool {
		return self::$active;
	}

	public function register(): void {
		self::$active = true;
		require_once __DIR__ . '/functions.php';

		// Jobs (also under WP-CLI, where Action Scheduler runs them).
		( new ClaimRequest() )->register_jobs();
		( new Emails() )->register();
		add_action( self::JOB_PURGE, [ $this, 'purge' ] );
		// Round 3: the verified claim is the ONLY guest-order linking path; Woo 11's own e-mail verification (prompt, handler, mail, linking) is off
		// in every context (also WP-CLI, where Action Scheduler and password resets may fire its action).
		$woo = Plugin::instance()->integration( 'woocommerce' );
		if ( $woo instanceof WooCommerce ) {
			$woo->disable_customer_email_verification();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			( new Endpoints() )->register_query_vars();
			( new Claim() )->register_jobs();
			( new EmailChange() )->register_jobs();
			( new Cli() )->register();
			return;
		}

		( new Claim() )->register();
		( new EmailChange() )->register();
		( new Register() )->register();
		( new Offer() )->register();
		( new Endpoints() )->register();
		( new Passwords() )->register();
		( new HintCookie() )->register();
		( new Wishlist() )->register();
		( new Rest() )->register_offer();
		add_action( 'admin_init', [ $this, 'schedule' ] );
	}

	/**
	 * Daily purge job (registered once, from an admin request: no front-end query).
	 */
	public function schedule(): void {
		$woo = Plugin::instance()->integration( 'woocommerce' );
		if ( $woo instanceof WooCommerce ) {
			$woo->schedule_daily( self::JOB_PURGE, ClaimRequest::GROUP );
		}
	}

	/**
	 * Job `vextra/account/purge`.
	 */
	public function purge(): void {
		$removed = Tokens::purge();
		if ( $removed > 0 ) {
			Log::info( 'Expired claim rows removed', [ 'count' => $removed ], 'account' );
		}
	}
}
