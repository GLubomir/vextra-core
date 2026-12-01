<?php
/**
 * Logged-in hint cookie `vx_acct` + `vxConfig.account` (TASK-052a item 7; pattern of `Cart\CountCookie`).
 *
 * Cookie: value `1` only (no id), NOT HttpOnly (the header script reads it), `SameSite=Lax`, `Secure` on HTTPS, session lifetime, path
 * `COOKIEPATH`. Set on `set_logged_in_cookie`, expired on `clear_auth_cookie` and `wp_logout`; self-heal on a front request (signed in
 * without it -> set; signed out with it -> expired; a visitor without the cookie never gets one). UI hint ONLY: the server never reads it to
 * decide anything, page HTML never depends on it (page caches must bypass `wordpress_logged_in_*` and must not vary on `vx_acct`).
 * Never under WP-CLI, cron, admin screens or once headers are sent.
 *
 * `vxConfig.account` (theme filter `vextra/theme/config`): printed ONLY for a signed-in visitor (never in anonymous HTML):
 * `{ nonce (wp_rest), restUrl (wishlist route, '' when the Lists module is off), wishlistCount, userHash }`; `userHash` = first 16 hex of
 * `hmac_sha256( user id, wp_salt() )` (the client's "owner changed" check), never the numeric id. Nothing for the owner bot.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

use Vextra\Core\Plugin;
use Vextra\Core\Security\OwnerBotRole;

final class HintCookie {

	public const NAME = 'vx_acct';

	/**
	 * Last value written in this request (null = none).
	 *
	 * @var bool|null
	 */
	private static ?bool $last = null;

	public function register(): void {
		add_action( 'set_logged_in_cookie', [ $this, 'on_login' ], 10, 0 );
		add_action( 'clear_auth_cookie', [ $this, 'on_logout' ], 10, 0 );
		add_action( 'wp_logout', [ $this, 'on_logout' ], 10, 0 );
		add_action( 'template_redirect', [ $this, 'heal' ], 0 );
		add_filter( 'vextra/theme/config', [ $this, 'config' ], 20 );
	}

	public function on_login(): void {
		$this->write( true );
	}

	public function on_logout(): void {
		$this->write( false );
	}

	/**
	 * Front request: align the hint with the real session (only when it differs).
	 */
	public function heal(): void {
		$have = isset( $_COOKIE[ self::NAME ] );
		$in   = is_user_logged_in();
		if ( $in && ! $have ) {
			$this->write( true );
		} elseif ( ! $in && $have ) {
			$this->write( false );
		}
	}

	/**
	 * `vextra/theme/config`: account block for signed-in visitors only.
	 *
	 * @param mixed $config Config.
	 * @return mixed
	 */
	public function config( $config ) {
		if ( ! is_array( $config ) || ! is_user_logged_in() ) {
			return $config;
		}
		$user = wp_get_current_user();
		if ( OwnerBotRole::is_bot( $user ) ) {
			return $config;
		}
		$lists             = Plugin::instance()->modules()['lists'] ?? null;
		$lists_on          = null !== $lists && $lists->is_enabled() && ! in_array( 'lists', Plugin::instance()->yielded(), true );
		$config['account'] = [
			'nonce'         => wp_create_nonce( 'wp_rest' ),
			'restUrl'       => $lists_on ? rest_url( Rest::NAMESPACE . Rest::WISHLIST ) : '',
			'wishlistCount' => $lists_on ? Wishlist::count( (int) $user->ID ) : 0,
			'userHash'      => self::user_hash( (int) $user->ID ),
		];
		return $config;
	}

	/**
	 * Opaque, stable per-user hash for the client.
	 *
	 * @param int $user_id User.
	 */
	public static function user_hash( int $user_id ): string {
		return substr( hash_hmac( 'sha256', (string) $user_id, wp_salt() ), 0, 16 );
	}

	/**
	 * Send / expire the cookie (once per value per request).
	 *
	 * @param bool $on Set (true) or expire.
	 */
	private function write( bool $on ): void {
		if ( self::$last === $on || ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron() || ( is_admin() && ! wp_doing_ajax() ) || headers_sent() ) {
			return;
		}
		if ( ! $on && ! isset( $_COOKIE[ self::NAME ] ) && null === self::$last ) {
			return; // Nothing to expire.
		}
		self::$last = $on;
		setcookie(
			self::NAME,
			$on ? '1' : '',
			[
				'expires'  => $on ? 0 : time() - YEAR_IN_SECONDS,
				'path'     => defined( 'COOKIEPATH' ) ? (string) COOKIEPATH : '/',
				'domain'   => defined( 'COOKIE_DOMAIN' ) && is_string( COOKIE_DOMAIN ) ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			]
		);
	}
}
