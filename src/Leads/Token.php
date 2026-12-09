<?php
/**
 * Stateless time-bound form token (TASK-080a): `<ts>.<hmac24>`, HMAC-SHA256 of `vx-leads|<ts>` with `wp_salt( 'nonce' )`.
 *
 * No cookie, no session, no storage. A token is accepted when it is at least `min_age` seconds old (bots that post at once fail) and at
 * most `ttl` seconds old. It proves only "the form page ran its script", not who the visitor is; the limits decide the rest.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads;

final class Token {

	/**
	 * New token for now.
	 */
	public static function issue(): string {
		$ts = time();
		return $ts . '.' . self::mac( $ts );
	}

	/**
	 * Is the value a genuine token of the allowed age?
	 *
	 * @param mixed $value Posted value.
	 */
	public static function check( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{9,12})\.([0-9a-f]{24})$/', $value, $m ) ) {
			return false;
		}
		$ts = (int) $m[1];
		if ( ! hash_equals( self::mac( $ts ), $m[2] ) ) {
			return false;
		}
		$age = time() - $ts;
		return $age >= Config::get( 'min_age' ) && $age <= Config::get( 'ttl' );
	}

	private static function mac( int $ts ): string {
		return substr( hash_hmac( 'sha256', 'vx-leads|' . $ts, wp_salt( 'nonce' ) ), 0, 24 );
	}
}
