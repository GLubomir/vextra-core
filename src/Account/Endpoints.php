<?php
/**
 * Account endpoint behaviour (TASK-052a items 4 + 8, hooks only; labels / titles / markup are the theme's).
 *
 * - Visible: dashboard, orders, view-order, edit-address, edit-account, logout. `downloads`, `payment-methods` (+ add / delete / default
 *   payment method) are removed from `woocommerce_account_menu_items` AND `woocommerce_get_query_vars`, so their URLs are not endpoints: a
 *   real WordPress 404 (after the rewrite flush of `wp vextra cart apply-config`; until then a request matched by a stale rule is turned into
 *   the same 404 here, never a thin 200 / redirect).
 * - View-order title: "Order #N" only for an order the visitor may view (Woo prints it for any existing id: existence leak, AC11).
 * - Re-order (`?order_again=`, Resolved Q3 exception: logged-in, own completed orders): an order the visitor may not re-order is dropped before Woo.
 * - Order cancel off: `woocommerce_valid_order_statuses_for_cancel` = [] (Woo's `?cancel_order=` GET does nothing).
 * - One address: `edit-address` (empty / shipping) always means billing, so `/edit-address/` IS the form; the phone goes through
 *   `Checkout\Phone::normalise()` like at checkout.
 * - Headers (`template_redirect` 1, before Woo's reset-link redirect): every account page `Cache-Control: private, no-store, max-age=0` +
 *   `X-Robots-Tag: noindex`; token pages (claim link / claim POST, reset key / bridge) also `Referrer-Policy: no-referrer`.
 * - Login redirect: same-host only (`woocommerce_login_redirect`): absolute foreign URLs, `//host`, backslashes and control characters fall back
 *   to the account page; a `redirect_to` of the account URL is carried into Woo's login form as its `redirect` field.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

use Vextra\Core\Checkout\Phone;

final class Endpoints {

	/**
	 * Woo query-var keys that are not endpoints of this store.
	 */
	public const HIDDEN = [ 'downloads', 'payment-methods', 'add-payment-method', 'delete-payment-method', 'set-default-payment-method' ];

	/**
	 * A stale rewrite rule matched a hidden endpoint in this request.
	 *
	 * @var bool
	 */
	private bool $stale = false;

	/**
	 * The query-var filter alone (also under WP-CLI: a rewrite flush run from the CLI must not re-create the hidden endpoints).
	 */
	public function register_query_vars(): void {
		add_filter( 'woocommerce_get_query_vars', [ $this, 'query_vars' ], 20 );
	}

	public function register(): void {
		add_filter( 'woocommerce_account_menu_items', [ $this, 'menu_items' ], 20 );
		$this->register_query_vars();
		add_filter( 'woocommerce_valid_order_statuses_for_cancel', '__return_empty_array', 99 );
		add_action( 'parse_request', [ $this, 'parse_request' ], 20 );
		add_action( 'wp', [ $this, 'force_404' ], 1 );
		add_filter( 'redirect_canonical', [ $this, 'no_guess' ], 1 );
		add_filter( 'do_redirect_guess_404_permalink', [ $this, 'no_guess_404' ], 20 );
		add_action( 'template_redirect', [ $this, 'headers' ], 1 );
		add_filter( 'woocommerce_my_account_get_addresses', [ $this, 'addresses' ], 20 );
		add_filter( 'woocommerce_process_myaccount_field_billing_phone', [ $this, 'phone' ], 20 );
		add_filter( 'woocommerce_login_redirect', [ $this, 'login_redirect' ], 99, 1 );
		add_action( 'woocommerce_login_form_end', [ $this, 'redirect_field' ] );
		add_filter( 'woocommerce_endpoint_view-order_title', [ $this, 'view_order_title' ], 20, 1 );
		add_action( 'wp_loaded', [ $this, 'order_again_guard' ], 1 );
		add_action( 'wp_loaded', [ $this, 'scalar_fields' ], 0 );
		add_filter( 'woocommerce_my_account_my_orders_query', [ $this, 'orders_page' ], 20 );
	}

	/**
	 * Menu without downloads / payment methods.
	 *
	 * @param mixed $items Items.
	 * @return mixed
	 */
	public function menu_items( $items ) {
		if ( is_array( $items ) ) {
			unset( $items['downloads'], $items['payment-methods'] );
		}
		return $items;
	}

	/**
	 * Query vars without the hidden endpoints.
	 *
	 * @param mixed $vars Key => slug.
	 * @return mixed
	 */
	public function query_vars( $vars ) {
		if ( is_array( $vars ) ) {
			foreach ( self::HIDDEN as $key ) {
				unset( $vars[ $key ] );
			}
		}
		return $vars;
	}

	/**
	 * `parse_request` 20: a stale rule of a hidden endpoint (before the rewrite flush) + one address.
	 *
	 * @param mixed $wp WP.
	 */
	public function parse_request( $wp ): void {
		if ( ! $wp instanceof \WP ) {
			return;
		}
		$matched = (string) $wp->matched_query;
		if ( '' !== $matched && function_exists( 'WC' ) && isset( WC()->query ) && is_array( WC()->query->query_vars ) ) {
			foreach ( self::HIDDEN as $key ) {
				$slug = (string) ( WC()->query->query_vars[ $key ] ?? $key );
				if ( '' !== $slug && 1 === preg_match( '/(^|&)' . preg_quote( $slug, '/' ) . '=/', $matched ) ) {
					$this->stale = true;
					break;
				}
			}
		}
		if ( isset( $wp->query_vars['edit-address'] ) ) {
			$value    = sanitize_title( (string) $wp->query_vars['edit-address'] );
			$shipping = function_exists( 'wc_edit_address_i18n' ) ? (string) wc_edit_address_i18n( 'shipping' ) : 'shipping';
			if ( '' === $value || 'shipping' === $value || $shipping === $value ) {
				$wp->query_vars['edit-address'] = function_exists( 'wc_edit_address_i18n' ) ? (string) wc_edit_address_i18n( 'billing' ) : 'billing';
			}
		}
	}

	/**
	 * `wp` 1: real 404 for a hidden endpoint matched by a stale rule.
	 */
	public function force_404(): void {
		if ( ! $this->stale ) {
			return;
		}
		global $wp_query;
		if ( $wp_query instanceof \WP_Query ) {
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
		}
	}

	/**
	 * `redirect_canonical`: no canonical / guessed redirect for a hidden endpoint (a 404 stays a 404).
	 *
	 * @param mixed $url Redirect target.
	 * @return mixed
	 */
	public function no_guess( $url ) {
		return $this->stale ? false : $url;
	}

	/**
	 * `do_redirect_guess_404_permalink`: a URL below the account page that is not an endpoint (`/my-account/downloads/`) is a real 404, never
	 * a guessed redirect back to the account page.
	 *
	 * @param mixed $guess Core default.
	 * @return mixed
	 */
	public function no_guess_404( $guess ) {
		if ( $this->stale ) {
			return false;
		}
		$base = (int) get_option( 'woocommerce_myaccount_page_id', 0 );
		if ( $base <= 0 ) {
			return $guess;
		}
		$path = trim( (string) wp_parse_url( (string) get_permalink( $base ), PHP_URL_PATH ), '/' );
		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? trim( (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ), '/' ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- path compared only.
		$uri  = (string) preg_replace( '#^[a-z]{2,3}/#', '', $uri );
		return '' !== $path && str_starts_with( $uri . '/', $path . '/' ) ? false : $guess;
	}

	/**
	 * `template_redirect` 1: private / noindex headers of every account page; no referrer on token pages.
	 */
	public function headers(): void {
		if ( headers_sent() || ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
			return;
		}
		nocache_headers();
		header( 'Cache-Control: private, no-store, max-age=0' );
		header( 'X-Robots-Tag: noindex' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence of token parameters only.
		$token_page = Claim::active() || isset( $_GET[ Claim::PARAM ] ) || isset( $_GET[ EmailChange::PARAM ] ) || isset( $_GET['key'] ) || isset( $_GET['reset-token'] ) || isset( $_GET['show-reset-form'] );
		if ( $token_page ) {
			header( 'Referrer-Policy: no-referrer' );
		}
	}

	/**
	 * `woocommerce_endpoint_view-order_title`: Woo prints "Order #N" for ANY existing order id, also one the visitor may not view (IDOR existence
	 * leak). Not viewable / missing = the same empty title (Woo then shows its "invalid order" notice for both).
	 *
	 * @param mixed $title Title.
	 * @return mixed
	 */
	public function view_order_title( $title ) {
		global $wp;
		$id = $wp instanceof \WP && isset( $wp->query_vars['view-order'] ) ? absint( $wp->query_vars['view-order'] ) : 0;
		return $id > 0 && current_user_can( 'view_order', $id ) ? $title : ''; // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce meta capability (own order).
	}

	/**
	 * Account / auth form fields that must be strings. An array (`email[]=`) would make Woo / core re-fill code warn (`Array to string`).
	 */
	private const SCALAR_FIELDS = [ 'email', 'username', 'password', 'user_login', 'register', 'login', 'redirect', '_wpnonce', 'woocommerce-register-nonce', 'woocommerce-login-nonce', 'woocommerce-lost-password-nonce', 'woocommerce-reset-password-nonce', 'save-account-details-nonce', 'woocommerce-edit-address-nonce', 'account_email', 'account_first_name', 'account_last_name', 'account_display_name', 'password_current', 'password_1', 'password_2', 'pass1', 'pass2', 'reset_key', 'reset_login', 'vx_claim', 'vx_claim_nonce', 'vx_offer_order', 'vx_offer_key', 'vx_offer_nonce', 'action' ];

	/**
	 * `wp_loaded` 0 (SEC-092): an array where a form expects a string is emptied before any handler or template reads it.
	 */
	public function scalar_fields(): void {
		if ( is_admin() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification -- values are only emptied, never used.
		foreach ( self::SCALAR_FIELDS as $field ) {
			if ( isset( $_POST[ $field ] ) && ! is_scalar( $_POST[ $field ] ) ) {
				$_POST[ $field ] = '';
			}
			if ( isset( $_GET[ $field ] ) && ! is_scalar( $_GET[ $field ] ) ) {
				$_GET[ $field ] = '';
			}
			if ( isset( $_REQUEST[ $field ] ) && ! is_scalar( $_REQUEST[ $field ] ) ) {
				$_REQUEST[ $field ] = '';
			}
		}
		// phpcs:enable
	}

	/**
	 * `wp_loaded` 1 (before Woo loads the cart at 10): a re-order of an order the visitor may not re-order is dropped here. Woo refuses it too, but
	 * its refusal returns nothing to a `foreach` (PHP warning in Woo 11.3); Woo's nonce check still applies to the allowed ones.
	 */
	public function order_again_guard(): void {
		if ( ! isset( $_GET['order_again'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Woo verifies its nonce; this only refuses.
			return;
		}
		$id = is_scalar( $_GET['order_again'] ) ? absint( $_GET['order_again'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $id <= 0 || ! is_user_logged_in() || ! current_user_can( 'order_again', $id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce meta capability (own order).
			unset( $_GET['order_again'] );
		}
	}

	/**
	 * `woocommerce_my_account_my_orders_query`: Woo turns a non-numeric orders value (`/orders/page/2/`, `/orders/abc/`) into page 0, i.e.
	 * `LIMIT -10, 10` (SQL error in Woo 11.3). Page < 1 = page 1.
	 *
	 * @param mixed $args Query args.
	 * @return mixed
	 */
	public function orders_page( $args ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		if ( ! isset( $args['page'] ) || (int) $args['page'] < 1 ) {
			$args['page'] = 1;
		}
		if ( self::orders_template_uses_presenter() ) {
			// Woo runs this query BEFORE loading `myaccount/orders.php` and hands the result to the template; a template that renders from
			// `vx_account_orders()` ignores it, so Woo only needs the total (2 cheap queries instead of loading and priming a page of orders).
			$args['return'] = 'ids';
			$args['limit']  = 1;
		}
		return $args;
	}

	/**
	 * Does the located `myaccount/orders.php` render from the presenter (`vx_account_orders()`)? Read once per request; filter
	 * `vextra/core/account/orders_template_uses_presenter` overrides. A third-party override using Woo's `$customer_orders` keeps the full query.
	 */
	public static function orders_template_uses_presenter(): bool {
		static $uses = null;
		if ( null === $uses ) {
			$file = function_exists( 'wc_locate_template' ) ? (string) wc_locate_template( 'myaccount/orders.php' ) : '';
			$code = '' !== $file && is_readable( $file ) && ! str_starts_with( wp_normalize_path( $file ), wp_normalize_path( WP_PLUGIN_DIR ) ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local template file, read once.
			$uses = str_contains( $code, 'vx_account_orders(' ) && ! str_contains( $code, '$customer_orders' );

			/**
			 * Whether the account orders template renders from `vx_account_orders()` (Woo's own pre-query is then reduced to the total).
			 *
			 * @param bool $uses Detected from the located template.
			 */
			$uses = (bool) apply_filters( 'vextra/core/account/orders_template_uses_presenter', $uses );
		}
		return $uses;
	}

	/**
	 * Billing only.
	 *
	 * @param mixed $addresses Key => label.
	 * @return mixed
	 */
	public function addresses( $addresses ) {
		if ( is_array( $addresses ) && isset( $addresses['billing'] ) ) {
			return [ 'billing' => $addresses['billing'] ];
		}
		return $addresses;
	}

	/**
	 * Account address form: phone normalised like the checkout (invalid -> one error notice).
	 *
	 * @param mixed $value Posted phone.
	 * @return mixed
	 */
	public function phone( $value ) {
		if ( ! is_string( $value ) || '' === trim( $value ) ) {
			return $value;
		}
		$norm = Phone::normalise( $value );
		if ( null === $norm ) {
			if ( function_exists( 'wc_add_notice' ) ) {
				wc_add_notice( esc_html( Phone::message() ), 'error' );
			}
			return $value;
		}
		return $norm;
	}

	/**
	 * `woocommerce_login_redirect`: same-host targets only.
	 *
	 * @param mixed $redirect Target.
	 * @return string
	 */
	public function login_redirect( $redirect ): string {
		$safe = is_string( $redirect ) ? self::safe_target( $redirect ) : '';
		return '' !== $safe ? $safe : (string) wc_get_page_permalink( 'myaccount' );
	}

	/**
	 * `woocommerce_login_form_end`: carry a same-host `redirect_to` of the account URL into Woo's `redirect` field.
	 */
	public function redirect_field(): void {
		$raw  = isset( $_GET['redirect_to'] ) && is_string( $_GET['redirect_to'] ) ? esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- validated below, only echoed escaped.
		$safe = '' !== $raw ? self::safe_target( $raw ) : '';
		if ( '' !== $safe ) {
			printf( '<input type="hidden" name="redirect" value="%s">', esc_attr( $safe ) );
		}
	}

	/**
	 * A same-host absolute URL or a root-relative path; '' for anything else.
	 *
	 * @param string $url Candidate.
	 */
	public static function safe_target( string $url ): string {
		$url = trim( $url );
		if ( '' === $url || 1 === preg_match( '/[\x00-\x1F\x7F\\\\]/', $url ) || str_starts_with( $url, '//' ) ) {
			return '';
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}
		if ( isset( $parts['scheme'] ) && ! in_array( strtolower( (string) $parts['scheme'] ), [ 'http', 'https' ], true ) ) {
			return '';
		}
		if ( isset( $parts['host'] ) ) {
			$home = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			if ( strtolower( (string) $parts['host'] ) !== $home || ! isset( $parts['scheme'] ) ) {
				return '';
			}
		} elseif ( ! str_starts_with( $url, '/' ) || isset( $parts['scheme'] ) ) {
			return '';
		}
		return (string) wp_validate_redirect( $url, '' );
	}
}
