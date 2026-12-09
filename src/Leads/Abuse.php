<?php
/**
 * Abuse layer shared by both public routes (TASK-080a). Order of checks, cheap first, nothing is written before all pass:
 *
 * `gate()` (before the fields are looked at): IP bucket -> stateless token -> honeypot (silent ok) -> Turnstile (when the adapter is available).
 * `throttle()` (after the fields validated): phone bucket (silent ok) -> dedupe (silent ok) -> global ceiling (429).
 *
 * "Silent ok" = HTTP 200 `{ ok: true }` and nothing created, so a bot or a double-clicker learns nothing. The owner bot skips ONLY Turnstile.
 * No raw IP and no raw phone is stored or logged (keys are HMACs, log events carry names only).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads;

use Vextra\Core\Guard\ClientIp;
use Vextra\Core\Guard\Exempt;
use Vextra\Core\Guard\Failsafe;
use Vextra\Core\Guard\RateLimiter;
use Vextra\Core\Guard\Responder;
use Vextra\Core\Integrations\Turnstile\Turnstile;
use Vextra\Core\Plugin;

final class Abuse {

	public const KINDS = [ 'quick', 'callback' ];

	/**
	 * Limit keys per kind.
	 */
	private const KEYS = [
		'quick'    => [
			'ip' => 'quick_ip',
			'ph' => 'quick_ph',
			'gl' => 'quick_gl',
		],
		'callback' => [
			'ip' => 'cb_ip',
			'ph' => 'cb_ph',
			'gl' => 'cb_gl',
		],
	];

	/**
	 * Phase 1: IP bucket, token, honeypot, Turnstile.
	 *
	 * @param string $kind      `quick` | `callback`.
	 * @param string $honeypot  Value of the honeypot field (must be empty).
	 * @param string $token     Form token.
	 * @param string $turnstile Turnstile response (may be empty).
	 * @return \WP_REST_Response|null Null = passed.
	 */
	public static function gate( string $kind, string $honeypot, string $token, string $turnstile ): ?\WP_REST_Response {
		$keys = self::KEYS[ $kind ] ?? null;
		if ( null === $keys ) {
			return Rest::error( 503, 'unavailable' );
		}
		$ip = RateLimiter::hit( 'leads_' . $keys['ip'], ClientIp::get(), Config::get( $keys['ip'] . '_limit' ), Config::get( $keys['ip'] . '_window' ) );
		if ( ! $ip['allowed'] ) {
			Responder::log( '429', 'leads-' . $kind, 'leads' );
			return Rest::error( 429, 'rate_limited', null, $ip['retry_after'] );
		}
		if ( ! Token::check( $token ) ) {
			return Rest::error( 403, 'bad_token' );
		}
		if ( '' !== $honeypot ) {
			Responder::log( 'honeypot', 'leads-' . $kind, 'leads' );
			return Rest::ok();
		}
		if ( ! self::turnstile_passes( $turnstile, $kind ) ) {
			return Rest::error( 403, 'bad_turnstile' );
		}
		return null;
	}

	/**
	 * Phase 2: phone bucket, dedupe, global ceiling.
	 *
	 * @param string $kind    `quick` | `callback`.
	 * @param string $phone   Normalised phone.
	 * @param string $variant Dedupe discriminator of a quick order: `product|variation|qty` (callbacks: empty = same phone only).
	 * @return \WP_REST_Response|null Null = go on and write.
	 */
	public static function throttle( string $kind, string $phone, string $variant = '' ): ?\WP_REST_Response {
		$keys = self::KEYS[ $kind ] ?? null;
		if ( null === $keys ) {
			return Rest::error( 503, 'unavailable' );
		}
		$key = Config::phone_key( $phone );
		$ph  = RateLimiter::hit( 'leads_' . $keys['ph'], $key, Config::get( $keys['ph'] . '_limit' ), Config::get( $keys['ph'] . '_window' ) );
		if ( ! $ph['allowed'] ) {
			Responder::log( 'phone-limit', 'leads-' . $kind, 'leads' );
			return Rest::ok();
		}
		$dd = RateLimiter::hit( 'leads_dd_' . $kind, $key . '|' . $variant, 1, max( 1, Config::get( 'dedupe_window' ) ) );
		if ( ! $dd['allowed'] ) {
			return Rest::ok();
		}
		$gl = RateLimiter::hit( 'leads_' . $keys['gl'], 'all', Config::get( $keys['gl'] . '_limit' ), Config::get( $keys['gl'] . '_window' ) );
		if ( ! $gl['allowed'] ) {
			Responder::log( '429-global', 'leads-' . $kind, 'leads' );
			Notifier::cap_alert( $kind );
			return Rest::error( 429, 'rate_limited', null, $gl['retry_after'] );
		}
		return null;
	}

	/**
	 * Turnstile verdict (no keys / owner bot = passes; `VX_TURNSTILE_FAIL` is honoured by the adapter's own fail-open / closed policy).
	 *
	 * @param string $token Widget token.
	 * @param string $kind  `quick` | `callback` (= the widget action).
	 */
	private static function turnstile_passes( string $token, string $kind ): bool {
		$ts = Plugin::instance()->integration( 'turnstile' );
		if ( ! $ts instanceof Turnstile || ! $ts->is_available() || Exempt::is_owner_bot() ) {
			return true;
		}
		$action  = 'quick' === $kind ? 'quick' : 'callback';
		$verdict = Failsafe::run(
			'turnstile-verify',
			static fn(): array => $ts->verify( substr( $token, 0, 2100 ), ClientIp::get( false ), $action ),
			[
				'ok'     => true,
				'reason' => 'guard_failed',
			]
		);
		if ( ! empty( $verdict['ok'] ) ) {
			return true;
		}
		Responder::log( 'turnstile-' . (string) ( $verdict['reason'] ?? 'failed' ), $action, 'security' );
		return false;
	}
}
