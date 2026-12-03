<?php
/**
 * Entry B of the verified sign-up: "create an account" offer on the thank-you page of a guest order (TASK-052a item 2). Woo's own delayed
 * account creation stays OFF (an oracle). The offer is shown for EVERY eligible guest order, also when an account already exists for the
 * billing e-mail (hiding it would be an oracle for anyone who ordered with a victim's address).
 *
 * Eligible = real `shop_order`, `customer_id` 0, visitor not logged in, order key valid (`hash_equals`). The e-mail is ALWAYS the order's
 * billing e-mail from the database; the visitor types nothing and an `email` parameter is ignored. Submit: REST `POST vextra/v1/account/offer`
 * (JS) or a normal POST of the order-received page (no JS, field `vx_offer`), fields `vx_offer_order`, `vx_offer_key`, `vx_offer_nonce`
 * (stateless form token bound to order id + key). Wrong order / key / non-guest / logged-in = the SAME neutral answer and no mail.
 * Buckets (counted the same whatever the account state): per IP `acct_offer_ip` 10 / h (before anything), per order `acct_offer_order`
 * 3 / 24 h (after the key matched), then `ClaimRequest` (per e-mail 3 / 24 h shared with the register form, store ceiling).
 * No Turnstile (Resolved Q2: the key is a secret, the target is fixed, volume is capped).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

use Vextra\Core\Guard\ClientIp;
use Vextra\Core\Guard\Failsafe;
use Vextra\Core\Guard\RateLimiter;
use Vextra\Core\Guard\Request;
use Vextra\Core\Guard\Responder;
use Vextra\Core\Multilang\OrderLanguage;
use Vextra\Core\Security\Config as SecurityConfig;
use Vextra\Core\Security\Store;

final class Offer {

	public const FIELD_ORDER = 'vx_offer_order';
	public const FIELD_KEY   = 'vx_offer_key';
	public const FIELD_NONCE = 'vx_offer_nonce';
	public const FIELD_SEND  = 'vx_offer';

	/**
	 * Order ids submitted in this request (page POST) -> state `sent`.
	 *
	 * @var array<int,bool>
	 */
	private static array $sent = [];

	public function register(): void {
		add_action( 'template_redirect', [ $this, 'handle_page_post' ], 5 );
	}

	/**
	 * Is the offer shown for this order to this visitor (needs the order key of the request URL).
	 *
	 * @param mixed  $order Order.
	 * @param string $key   Order key ('' = read `key` of the request URL).
	 */
	public static function is_eligible( $order, string $key = '' ): bool {
		if ( ! $order instanceof \WC_Order || $order instanceof \WC_Order_Refund || 'shop_order' !== $order->get_type() || is_user_logged_in() ) {
			return false;
		}
		if ( 0 !== (int) $order->get_customer_id() || ! is_email( (string) $order->get_billing_email() ) || in_array( $order->get_status(), [ 'checkout-draft', 'trash' ], true ) ) {
			return false;
		}
		if ( '' === $key ) {
			$key = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- compared with hash_equals.
		}
		return '' !== $key && hash_equals( (string) $order->get_order_key(), $key );
	}

	/**
	 * Data for the thank-you card (theme). Never contains the order key or the e-mail in clear.
	 *
	 * @param mixed $order Order.
	 * @return array<string,mixed> `eligible`, `state` (`offer`|`sent`), `rest` (route URL), `fields` (names), `order_id`, `nonce`, `text` (neutral answer).
	 */
	public static function data( $order ): array {
		$eligible = self::is_eligible( $order );
		$id       = $order instanceof \WC_Order ? (int) $order->get_id() : 0;
		return [
			'eligible' => $eligible,
			'state'    => $eligible && isset( self::$sent[ $id ] ) ? 'sent' : 'offer',
			'rest'     => $eligible ? rest_url( Rest::NAMESPACE . Rest::OFFER ) : '',
			'fields'   => [
				'order' => self::FIELD_ORDER,
				'key'   => self::FIELD_KEY,
				'nonce' => self::FIELD_NONCE,
				'send'  => self::FIELD_SEND,
			],
			'order_id' => $eligible ? $id : 0,
			'nonce'    => $eligible && $order instanceof \WC_Order ? self::nonce( $order ) : '',
			'text'     => ClaimRequest::text(),
		];
	}

	/**
	 * Form token of an order.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function nonce( \WC_Order $order ): string {
		return Config::token( 'offer|' . (int) $order->get_id() . '|' . substr( hash( 'sha256', (string) $order->get_order_key() ), 0, 16 ) );
	}

	/**
	 * Process one submit. ALWAYS returns normally; the caller answers with ClaimRequest::text().
	 *
	 * @param mixed $order_id Posted order id.
	 * @param mixed $key      Posted order key.
	 * @param mixed $nonce    Posted form token.
	 * @return bool False only for a refused form token (CSRF: no state change; HTTP 403 on REST).
	 */
	public static function submit( $order_id, $key, $nonce ): bool {
		$id  = is_scalar( $order_id ) ? absint( $order_id ) : 0;
		$key = is_string( $key ) ? substr( sanitize_text_field( $key ), 0, 64 ) : '';
		return (bool) Failsafe::run( 'account-offer', static fn(): bool => self::process( $id, $key, $nonce ), true );
	}

	/**
	 * `template_redirect` 5: no-JS POST of the order-received page.
	 */
	public function handle_page_post(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the form token is verified in submit().
		if ( 'POST' !== Request::method() || ! isset( $_POST[ self::FIELD_SEND ] ) || ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}
		$id    = isset( $_POST[ self::FIELD_ORDER ] ) && is_scalar( $_POST[ self::FIELD_ORDER ] ) ? absint( $_POST[ self::FIELD_ORDER ] ) : 0;
		$key   = isset( $_POST[ self::FIELD_KEY ] ) && is_string( $_POST[ self::FIELD_KEY ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD_KEY ] ) ) : '';
		$nonce = isset( $_POST[ self::FIELD_NONCE ] ) && is_string( $_POST[ self::FIELD_NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD_NONCE ] ) ) : '';
		// phpcs:enable
		nocache_headers();
		if ( self::submit( $id, $key, $nonce ) && $id > 0 ) {
			self::$sent[ $id ] = true;
		}
	}

	/**
	 * Work of one submit (inside Failsafe).
	 *
	 * @param int    $id    Order id.
	 * @param string $key   Order key.
	 * @param mixed  $nonce Form token.
	 */
	private static function process( int $id, string $key, $nonce ): bool {
		if ( ! SecurityConfig::is_exempt() && ! RateLimiter::hit( 'acct_offer_ip', Store::subject( ClientIp::get() ), Config::get( 'offer_ip_limit' ), Config::get( 'offer_ip_window' ) )['allowed'] ) {
			Responder::log( 'ip-limit', 'offer', 'account' );
			return true; // Neutral.
		}
		// The token binds the POSTED order id + key (checked before any lookup): a missing / forged token is a CSRF refusal whatever the order is,
		// so the refusal says nothing about the key.
		if ( ! Config::check_token( 'offer|' . $id . '|' . substr( hash( 'sha256', $key ), 0, 16 ), $nonce ) ) {
			return false;
		}
		$order = $id > 0 && function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : false;
		if ( ! self::is_eligible( $order, $key ) ) {
			return true; // Wrong id / key, non-guest, logged in: neutral, no mail.
		}
		if ( ! RateLimiter::hit( 'acct_offer_order', Store::subject( 'o:' . $id ), Config::get( 'offer_order_limit' ), Config::get( 'offer_order_window' ) )['allowed'] ) {
			Responder::log( 'order-limit', 'offer', 'account' );
			return true;
		}
		$lang = sanitize_key( (string) $order->get_meta( OrderLanguage::META, true ) );
		ClaimRequest::submit( strtolower( trim( (string) $order->get_billing_email() ) ), 'offer', '' !== $lang ? $lang : Lang::request(), $id );
		return true;
	}
}
