<?php
/**
 * Entry A of the verified sign-up: the Woo register form on the account page (TASK-052a items 1 + 9).
 *
 * `wp_loaded` priority 10 takes over every register POST (`register` + `email`, Woo nonce `woocommerce-register`) BEFORE Woo's
 * `process_registration` (20): Woo's handler never sees the POST, so no user is ever created here. Order of checks:
 * 1. Woo nonce (invalid = nothing happens, like Woo);
 * 2. per-IP bucket `sec_register_ip` (5 / h, Security config) -> generic 429 page, same for every address;
 * 3. honeypot (field `Config::honeypot()`) and time trap (`vx_rt`, signed render time, >= 3 s) -> the NEUTRAL answer, nothing queued;
 * 4. e-mail format (ASCII, <= 100, `is_email`) -> inline error (depends on the typed text only);
 * 5. Turnstile action `register` when keys exist (`Security\TurnstileForms::verify_form()`) -> inline challenge error, nothing queued;
 * 6. `ClaimRequest::submit()` (e-mail bucket, ceiling, queue) -> 303 to `<account page>?vx-reg=sent` (neutral text), whatever happened.
 * Steps 4-6 render the account page in the same POST (notices in memory: a guest gets no session cookie).
 * The form gets the honeypot + time-trap fields through `woocommerce_register_form`; the theme (052b) styles / hides them.
 * Query flags shown as Woo notices on the account page: `vx-reg=sent` (neutral text), `vx-claimed=1` ("Акаунт створено. Увійдіть.").
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

use Vextra\Core\Guard\Request;
use Vextra\Core\Guard\Responder;
use Vextra\Core\Security\Registration;
use Vextra\Core\Security\TurnstileForms;

final class Register {

	public function register(): void {
		add_action( 'wp_loaded', [ $this, 'handle' ], 10 );
		add_action( 'woocommerce_register_form', [ $this, 'fields' ], 5 );
		add_action( 'template_redirect', [ $this, 'flag_notices' ], 3 );
	}

	/**
	 * `wp_loaded` 10: the register POST.
	 */
	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the Woo nonce is verified first.
		if ( 'POST' !== Request::method() || ! isset( $_POST['register'], $_POST['email'] ) ) {
			return;
		}
		$nonce = '';
		foreach ( [ 'woocommerce-register-nonce', '_wpnonce' ] as $field ) {
			if ( isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ) {
				$nonce = sanitize_text_field( wp_unslash( $_POST[ $field ] ) );
				break;
			}
		}
		if ( ! wp_verify_nonce( $nonce, 'woocommerce-register' ) ) {
			unset( $_POST['register'] ); // Woo would ignore it too; nothing happens.
			return;
		}
		nocache_headers();

		$retry = Registration::ip_retry();
		if ( $retry > 0 ) {
			Responder::rate_limited( $retry, Responder::FORMAT_HTML, 'register', 'security' );
		}

		$trap = Config::honeypot();
		$time = isset( $_POST[ Config::TIME_FIELD ] ) && is_string( $_POST[ Config::TIME_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ Config::TIME_FIELD ] ) ) : '';
		$bot  = ( isset( $_POST[ $trap ] ) && '' !== $_POST[ $trap ] ) || ! $this->time_ok( $time );
		if ( $bot ) {
			Responder::log( 'trap', 'register', 'account' );
			$this->neutral();
		}

		$email = ClaimRequest::clean( wp_unslash( $_POST['email'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated strictly by clean() (ASCII, sanitize_email equality, is_email).
		// phpcs:enable
		unset( $_POST['register'] ); // Woo's handler must never run, whatever comes next.
		if ( '' === $email ) {
			wc_add_notice( esc_html( ClaimRequest::format_text() ), 'error' );
			return;
		}

		$challenge = TurnstileForms::verify_form( 'register' );
		if ( null !== $challenge ) {
			wc_add_notice( esc_html( (string) $challenge->get_error_message() ), 'error' );
			return;
		}

		ClaimRequest::submit( $email, 'register', Lang::request() );
		$this->neutral();
	}

	/**
	 * `woocommerce_register_form` 5: honeypot + time trap (hidden from people and assistive tech by the field attributes; the theme hides the row).
	 */
	public function fields(): void {
		if ( is_user_logged_in() ) {
			return;
		}
		$now = time();
		printf(
			'<div class="vx-hp" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden;"><label for="vx-hp-field">%1$s</label><input type="text" id="vx-hp-field" name="%2$s" value="" tabindex="-1" autocomplete="off"></div><input type="hidden" name="%3$s" value="%4$s">',
			esc_html__( 'Не заповнюйте це поле', 'vextra-core' ),
			esc_attr( Config::honeypot() ),
			esc_attr( Config::TIME_FIELD ),
			esc_attr( $now . '.' . $this->sign( $now ) )
		);
	}

	/**
	 * `template_redirect` 3: query flags of the account page shown as Woo notices (fixed texts, nothing echoed from the URL).
	 */
	public function flag_notices(): void {
		if ( ! function_exists( 'is_account_page' ) || ! is_account_page() || is_user_logged_in() || ! function_exists( 'wc_add_notice' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display flags compared with constants.
		if ( isset( $_GET['vx-reg'] ) && 'sent' === $_GET['vx-reg'] ) {
			wc_add_notice( esc_html( ClaimRequest::text() ), 'success' );
		}
		if ( isset( $_GET['vx-claimed'] ) && '1' === $_GET['vx-claimed'] ) {
			wc_add_notice( esc_html__( 'Акаунт створено. Увійдіть.', 'vextra-core' ), 'success' );
		}
		// phpcs:enable
	}

	/**
	 * The neutral answer: 303 to the account page of the request language with `vx-reg=sent`.
	 */
	private function neutral(): never {
		wp_safe_redirect( add_query_arg( 'vx-reg', 'sent', Lang::account_url( Lang::request() ) ), 303 );
		exit;
	}

	/**
	 * Time trap: signed render timestamp at least `min_age` seconds and at most a day old.
	 *
	 * @param mixed $value Posted `vx_rt`.
	 */
	private function time_ok( $value ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{9,11})\.([a-f0-9]{16})$/', $value, $m ) ) {
			return false;
		}
		$at  = (int) $m[1];
		$age = time() - $at;
		return hash_equals( $this->sign( $at ), $m[2] ) && $age >= Config::get( 'min_age' ) && $age <= DAY_IN_SECONDS;
	}

	private function sign( int $at ): string {
		return substr( hash_hmac( 'sha256', 'vx-register-time|' . $at, wp_salt( 'nonce' ) ), 0, 16 );
	}
}
