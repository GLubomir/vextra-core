<?php
/**
 * Leads configuration (TASK-080a): every number of the module, the kill switch and the honeypot field name.
 *
 * Numbers: constant `VX_LEADS_<KEY>` (wp-config.php) -> filter `vextra/core/leads/limits` -> default. 0 disables a bucket.
 * Kill switch: constant `VX_LEADS_DISABLED` or filter `vextra/core/leads/enabled`.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads;

final class Config {

	/**
	 * Default numbers.
	 */
	public const DEFAULTS = [
		'cfg_limit'       => 60,    // GET /leads/config per client IP per `cfg_window`.
		'cfg_window'      => 600,
		'quick_ip_limit'  => 5,     // Quick orders per client IP per `quick_ip_window`.
		'quick_ip_window' => 600,
		'cb_ip_limit'     => 5,     // Callbacks per client IP per `cb_ip_window`.
		'cb_ip_window'    => 600,
		'quick_ph_limit'  => 5,     // Quick orders per phone per `quick_ph_window` (over = silent ok).
		'quick_ph_window' => 86400,
		'cb_ph_limit'     => 3,     // Callbacks per phone per `cb_ph_window` (over = silent ok).
		'cb_ph_window'    => 86400,
		'quick_gl_limit'  => 60,    // Quick orders for the whole store per `quick_gl_window` (over = 429).
		'quick_gl_window' => 3600,
		'cb_gl_limit'     => 60,    // Callbacks for the whole store per `cb_gl_window` (over = 429).
		'cb_gl_window'    => 3600,
		'dedupe_window'   => 900,   // Same phone (+ same product for quick orders) inside this window = silent ok.
		'min_age'         => 3,     // Token: seconds between GET /leads/config and the POST.
		'ttl'             => 7200,  // Token lifetime, seconds.
		'max_qty'         => 20,    // Highest quantity of a one-click order.
		'max_body'        => 2048,  // Request body cap, bytes (413).
	];

	/**
	 * Hidden honeypot field (JSON key).
	 */
	public const HONEYPOT = 'vx_company_site';

	/**
	 * Resolved integer for a key (never negative).
	 *
	 * @param string $key Key of self::DEFAULTS.
	 */
	public static function get( string $key ): int {
		$value = self::DEFAULTS[ $key ] ?? 0;

		/**
		 * Filters every Leads number.
		 *
		 * @param array<string,int> $limits Key => value (see Config::DEFAULTS).
		 */
		$limits = apply_filters( 'vextra/core/leads/limits', self::DEFAULTS );
		if ( is_array( $limits ) && isset( $limits[ $key ] ) && is_numeric( $limits[ $key ] ) ) {
			$value = (int) $limits[ $key ];
		}
		$const = 'VX_LEADS_' . strtoupper( $key );
		if ( defined( $const ) && is_numeric( constant( $const ) ) ) {
			$value = (int) constant( $const );
		}
		return max( 0, $value );
	}

	/**
	 * Kill switch (without the WooCommerce check, which is the Module's).
	 */
	public static function switched_on(): bool {
		$on = ! ( defined( 'VX_LEADS_DISABLED' ) && VX_LEADS_DISABLED );

		/**
		 * Filters whether the Leads module is active (one-click order + callback requests).
		 *
		 * @param bool $on Default: true unless VX_LEADS_DISABLED is truthy.
		 */
		return (bool) apply_filters( 'vextra/core/leads/enabled', $on );
	}

	/**
	 * Phone hash for throttle / dedupe keys: never the phone itself.
	 *
	 * @param string $phone Normalised phone.
	 */
	public static function phone_key( string $phone ): string {
		return hash_hmac( 'sha256', 'vx-leads-phone|' . $phone, wp_salt( 'auth' ) );
	}
}
