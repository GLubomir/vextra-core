<?php
/**
 * Order forwarding mode gate (TASK-074, ADR-009 section 8): `off | dry_run | live`, default `dry_run`.
 *
 * `live` needs BOTH the wp-config constant `VX_PROTOVAR_LIVE_ORDERS === true` (never an admin toggle, never stored in the DB) AND an
 * admin confirmation option. Both are re-checked on every send (`live_allowed()`); otherwise `get()` downgrades to `dry_run`.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;

final class Mode {

	public const OPTION  = 'vx_pv_order_mode';
	public const CONFIRM = 'vx_pv_live_confirm';
	public const MODES   = [ 'off', 'dry_run', 'live' ];

	/**
	 * Downgrade already logged in this request.
	 *
	 * @var bool
	 */
	private static bool $logged = false;

	/**
	 * Stored mode (raw admin choice, allow-listed).
	 */
	public static function stored(): string {
		$mode = (string) get_option( self::OPTION, 'dry_run' );
		return in_array( $mode, self::MODES, true ) ? $mode : 'dry_run';
	}

	/**
	 * Effective mode: `live` only when `live_allowed()`, else `dry_run` (downgrade logged once per request).
	 */
	public static function get(): string {
		$mode = self::stored();
		if ( 'live' !== $mode ) {
			return $mode;
		}
		if ( self::live_allowed() ) {
			return 'live';
		}
		if ( ! self::$logged ) {
			self::$logged = true;
			EventLog::add( 'warning', 'order', 'Режим live заблоковано: ' . ( self::constant_on() ? 'немає підтвердження адміністратора' : 'константа VX_PROTOVAR_LIVE_ORDERS не задана' ) . ' — працює dry_run.' );
		}
		return 'dry_run';
	}

	/**
	 * The wp-config constant is exactly boolean true.
	 */
	public static function constant_on(): bool {
		return defined( 'VX_PROTOVAR_LIVE_ORDERS' ) && true === constant( 'VX_PROTOVAR_LIVE_ORDERS' );
	}

	/**
	 * Admin confirmation stored (`{user, at}`).
	 */
	public static function confirmed(): bool {
		$c = get_option( self::CONFIRM );
		return is_array( $c ) && (int) ( $c['user'] ?? 0 ) > 0 && (int) ( $c['at'] ?? 0 ) > 0;
	}

	/**
	 * Real `POST /orders` allowed: constant === true AND confirmation AND stored mode live.
	 */
	public static function live_allowed(): bool {
		return self::constant_on() && self::confirmed() && 'live' === self::stored();
	}

	/**
	 * Save a mode chosen in the admin. `live` is refused without the constant or without the confirmation.
	 *
	 * @param string $mode      Requested mode.
	 * @param bool   $confirmed Checkbox + typed word verified by the caller.
	 * @param int    $user_id   Acting user.
	 * @return string Result code: saved|invalid|live_blocked|live_unconfirmed.
	 */
	public static function save( string $mode, bool $confirmed, int $user_id ): string {
		if ( ! in_array( $mode, self::MODES, true ) ) {
			return 'invalid';
		}
		if ( 'live' === $mode ) {
			if ( ! self::constant_on() ) {
				return 'live_blocked';
			}
			if ( ! $confirmed || $user_id <= 0 ) {
				return 'live_unconfirmed';
			}
			update_option(
				self::CONFIRM,
				[
					'user' => $user_id,
					'at'   => time(),
				],
				false
			);
		} else {
			delete_option( self::CONFIRM );
		}
		update_option( self::OPTION, $mode, false );
		EventLog::add( 'info', 'order', 'Режим пересилання замовлень: ' . $mode, [ 'user' => $user_id ] );
		return 'saved';
	}
}
