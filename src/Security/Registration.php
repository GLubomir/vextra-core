<?php
/**
 * Registration throttle + closed fallback.
 *
 * - Per-IP bucket `sec_register_ip` for registration submits (wp-login.php?action=register while `users_can_register` stays 0, and the Woo
 *   my-account register form). The Woo form is handled by `Account\Register` (TASK-052a: verified, token-first sign-up, no existence oracle),
 *   which counts the same bucket through `ip_retry()`. Over the limit: 429 + Retry-After.
 * - Fallback while the Account module is off (`VX_ACCOUNT_DISABLED`, module yielded, WooCommerce without the module): Woo's register form is
 *   hidden (`woocommerce_enable_myaccount_registration` reads `no`) and a register POST is answered with the same neutral redirect as the
 *   verified flow WITHOUT creating anything (Woo's own handler never runs: it would create the user and answer "already registered").
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Security;

use Vextra\Core\Account\Module as Account;
use Vextra\Core\Guard\ClientIp;
use Vextra\Core\Guard\Failsafe;
use Vextra\Core\Guard\RateLimiter;
use Vextra\Core\Guard\Request;
use Vextra\Core\Guard\Responder;
use Vextra\Core\Plugin;

final class Registration {

	public function register(): void {
		add_action( 'login_form_register', [ $this, 'limit' ] );

		$woo = Plugin::instance()->integration( 'woocommerce' );
		if ( null !== $woo && $woo->is_available() ) {
			add_action( 'wp_loaded', [ $this, 'limit_woo' ], 15 );
			add_filter( 'option_woocommerce_enable_myaccount_registration', [ $this, 'closed_option' ], 99 );
		}
	}

	/**
	 * Seconds to wait when the client is over the register bucket (0 = allowed). Counts one hit.
	 */
	public static function ip_retry(): int {
		return (int) Failsafe::run(
			'register-ip-limit',
			static function (): int {
				if ( Config::is_exempt() ) {
					return 0;
				}
				$hit = RateLimiter::hit( 'sec_register_ip', Store::subject( ClientIp::get() ), Config::get( 'register_ip_limit' ), Config::get( 'register_ip_window' ) );
				return $hit['allowed'] ? 0 : $hit['retry_after'];
			},
			0
		);
	}

	/**
	 * `option_woocommerce_enable_myaccount_registration`: `no` while the verified sign-up is not running.
	 *
	 * @param mixed $value Stored value.
	 * @return mixed
	 */
	public function closed_option( $value ) {
		return Account::active() ? $value : 'no';
	}

	/**
	 * `wp_loaded` priority 15 (before Woo's handler at 20). With the Account module running, its handler (priority 10) already answered and
	 * exited; this only runs for the closed fallback: count, then the neutral redirect, nothing created.
	 */
	public function limit_woo(): void {
		if ( 'POST' !== Request::method() || ! isset( $_POST['register'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- presence check; nothing is processed.
			return;
		}
		$this->limit();
		if ( Account::active() ) {
			return;
		}
		unset( $_POST['register'] ); // Woo's process_registration() must never create a user.
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			wp_safe_redirect( add_query_arg( 'vx-reg', 'sent', wc_get_page_permalink( 'myaccount' ) ), 303 );
			exit;
		}
	}

	/**
	 * Count a registration submit.
	 */
	public function limit(): void {
		if ( 'POST' !== Request::method() ) {
			return;
		}
		$retry = self::ip_retry();
		if ( $retry > 0 ) {
			Responder::rate_limited( $retry, Responder::FORMAT_HTML, 'register', 'security' );
		}
	}
}
