<?php
/**
 * Public functions of the Account module for the theme (TASK-052a). The theme wraps every call in `function_exists`.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

use Vextra\Core\Account\Claim;
use Vextra\Core\Account\ClaimRequest;
use Vextra\Core\Account\Config;
use Vextra\Core\Account\Offer;
use Vextra\Core\Account\Presenter;

if ( ! function_exists( 'vx_account_offer' ) ) {
	/**
	 * Thank-you offer data of an order for the current visitor: `eligible`, `state` (`offer`|`sent`), `rest`, `fields`, `order_id`, `nonce`, `text`.
	 * The card is printed only when `eligible`; it never shows whether an account exists. The order key is not included (the form posts the
	 * `key` of the page URL).
	 *
	 * @param mixed $order WC_Order.
	 * @return array<string,mixed>
	 */
	function vx_account_offer( $order ): array {
		return Offer::data( $order );
	}
}

if ( ! function_exists( 'vx_account_claim' ) ) {
	/**
	 * Claim (set-password) page data of this request: `state` (`form`|`invalid`|'' = not a claim page), `action`, `fields`, `token`, `nonce`,
	 * `min_length`, `max_bytes`, `login_url`. Same array as the second argument of the action `vextra/account/claim_form`.
	 *
	 * @return array<string,mixed>
	 */
	function vx_account_claim(): array {
		return Claim::data();
	}
}

if ( ! function_exists( 'vx_account_dashboard' ) ) {
	/**
	 * Dashboard data of a customer (no HTML). See `Account\Presenter::dashboard()`.
	 *
	 * @param int $user_id User (0 = current).
	 * @return array<string,mixed>
	 */
	function vx_account_dashboard( int $user_id = 0 ): array {
		return Presenter::dashboard( $user_id > 0 ? $user_id : get_current_user_id() );
	}
}

if ( ! function_exists( 'vx_account_orders' ) ) {
	/**
	 * Orders page data of a customer (10 per page). See `Account\Presenter::orders()`.
	 *
	 * @param int $page    1-based page.
	 * @param int $user_id User (0 = current).
	 * @return array<string,mixed>
	 */
	function vx_account_orders( int $page = 1, int $user_id = 0 ): array {
		return Presenter::orders( $user_id > 0 ? $user_id : get_current_user_id(), $page );
	}
}

if ( ! function_exists( 'vx_account_form_config' ) ) {
	/**
	 * Field names / numbers the theme forms need: `honeypot` (register form trap field), `password_min` (customers), `password_min_staff`,
	 * `password_max_bytes`, `neutral_text`.
	 *
	 * @return array<string,mixed>
	 */
	function vx_account_form_config(): array {
		return [
			'honeypot'           => Config::honeypot(),
			'password_min'       => Config::get( 'password_min' ),
			'password_min_staff' => Config::get( 'password_min_staff' ),
			'password_max_bytes' => 72,
			'neutral_text'       => ClaimRequest::text(),
		];
	}
}
