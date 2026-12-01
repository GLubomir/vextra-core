<?php
/**
 * Account configuration: every number of the module, the kill switch, the form field names and the stateless form tokens.
 *
 * Numbers: constant `VX_ACCOUNT_<KEY>` (wp-config.php) -> filter `vextra/core/account/limits` -> default. 0 disables a bucket.
 * Kill switch: constant `VX_ACCOUNT_DISABLED` or filter `vextra/core/account/enabled`.
 *
 * Form tokens (`token()` / `check_token()`): HMAC of a context string with `wp_salt( 'nonce' )` and the WordPress nonce tick (12 h, previous tick
 * accepted). They do not depend on the visitor or a Woo session, so a page rendered for a guest and the REST / form POST that follows always
 * agree; every context string names the object it protects (claim token hash, order id + key), so a token is useless for anything else.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

final class Config {

	/**
	 * Default numbers.
	 */
	public const DEFAULTS = [
		'token_ttl'             => 86400, // Claim link lifetime, seconds (single use).
		'email_limit'           => 3,     // Claim mails per (normalised e-mail, client IP) pair per `email_window` (SEC-090: a stranger only burns his own pair).
		'email_window'          => 86400,
		'email_cap'             => 10,    // Claim mails per normalised e-mail across all IPs per `email_window` (nuisance ceiling for one mailbox).
		'dedupe_window'         => 900,   // No new claim mail (and no quota spent) while one went out to the same address this recently (SEC-090).
		'offer_order_limit'     => 3,     // Offer submits per order per `offer_order_window`.
		'offer_order_window'    => 86400,
		'offer_ip_limit'        => 10,    // Offer submits per client IP per hour.
		'offer_ip_window'       => 3600,
		'global_limit'          => 100,   // Claim mails queued per hour for the whole store (ceiling).
		'global_window'         => 3600,
		'wishlist_limit'        => 60,    // Wishlist writes per user per `wishlist_window`.
		'wishlist_window'       => 600,
		'email_change_limit'    => 5,     // Edit-account e-mail change attempts per user per hour.
		'email_change_window'   => 3600,
		'email_change_ip_limit' => 10,  // Edit-account e-mail change requests per client IP per `email_change_window` (SEC-086).
		'min_age'               => 3,     // Register form time trap: seconds between render and submit.
		'password_min'          => 10,    // Customers (Resolved Q5).
		'password_min_staff'    => 12,    // Staff roles.
		'link_batch'            => 100,   // Guest orders linked per run.
	];

	/**
	 * Hidden honeypot field of the register form (filter `vextra/core/account/honeypot_field`).
	 */
	public const HONEYPOT = 'vx_company_site';

	/**
	 * Hidden time-trap field of the register form.
	 */
	public const TIME_FIELD = 'vx_rt';

	/**
	 * Resolved integer for a key (never negative).
	 *
	 * @param string $key Key of self::DEFAULTS.
	 */
	public static function get( string $key ): int {
		$value = self::DEFAULTS[ $key ] ?? 0;

		/**
		 * Filters every Account number.
		 *
		 * @param array<string,int> $limits Key => value (see Config::DEFAULTS).
		 */
		$limits = apply_filters( 'vextra/core/account/limits', self::DEFAULTS );
		if ( is_array( $limits ) && isset( $limits[ $key ] ) && is_numeric( $limits[ $key ] ) ) {
			$value = (int) $limits[ $key ];
		}
		$const = 'VX_ACCOUNT_' . strtoupper( $key );
		if ( defined( $const ) && is_numeric( constant( $const ) ) ) {
			$value = (int) constant( $const );
		}
		return max( 0, $value );
	}

	/**
	 * Kill switch.
	 */
	public static function enabled(): bool {
		$on = ! ( defined( 'VX_ACCOUNT_DISABLED' ) && VX_ACCOUNT_DISABLED );

		/**
		 * Filters whether the Account module is active (verified sign-up, offer, wishlist sync, endpoint rules).
		 *
		 * @param bool $on Default: true unless VX_ACCOUNT_DISABLED is truthy.
		 */
		return (bool) apply_filters( 'vextra/core/account/enabled', $on );
	}

	/**
	 * Name of the honeypot field.
	 */
	public static function honeypot(): string {
		$name = apply_filters( 'vextra/core/account/honeypot_field', self::HONEYPOT );
		$name = is_string( $name ) ? sanitize_key( $name ) : '';
		return '' !== $name ? $name : self::HONEYPOT;
	}

	/**
	 * Stateless form token for a context.
	 *
	 * @param string $context Context naming the protected object.
	 * @param int    $back    Ticks back (0 = current).
	 */
	public static function token( string $context, int $back = 0 ): string {
		$tick = (int) wp_nonce_tick( 'vx-account' ) - $back;
		return substr( hash_hmac( 'sha256', 'vx-account|' . $tick . '|' . $context, wp_salt( 'nonce' ) ), 0, 24 );
	}

	/**
	 * Check a form token (current or previous tick).
	 *
	 * @param string $context Context.
	 * @param mixed  $value   Posted value.
	 */
	public static function check_token( string $context, $value ): bool {
		if ( ! is_string( $value ) || 24 !== strlen( $value ) ) {
			return false;
		}
		return hash_equals( self::token( $context ), $value ) || hash_equals( self::token( $context, 1 ), $value );
	}

	/**
	 * HMAC of a normalised e-mail (throttle keys, queue rows): never the address itself.
	 *
	 * @param string $normalised Normalised address.
	 */
	public static function email_key( string $normalised ): string {
		return hash_hmac( 'sha256', 'vx-acct-mail|' . $normalised, wp_salt( 'auth' ) );
	}
}
