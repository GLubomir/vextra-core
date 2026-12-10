<?php
/**
 * Anti-framing headers on every response (SEC-149): `X-Frame-Options: SAMEORIGIN` + `Content-Security-Policy: frame-ancestors 'self'`.
 *
 * Not a full CSP: only the `frame-ancestors` directive. When another `Content-Security-Policy` header is already queued the directive is
 * merged into it (never a second header, an existing `frame-ancestors` is left alone). Filter `vextra/security/frame_ancestors` (default
 * `'self'`) extends the allowed ancestors; when it differs from `'self'` `X-Frame-Options` is omitted (it cannot express a list, CSP wins
 * in every current browser). Sent on `init` (earliest, covers redirects), `send_headers` (front, merges later CSP), `admin_init`, `login_init` and `rest_pre_serve_request` (REST ends before
 * `send_headers`). The Customizer / theme preview / Query Monitor frames are same-origin, so they keep working. Core already sends
 * `X-Frame-Options` in admin and login; the identical header is replaced, never repeated.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Security;

final class FrameHeaders {

	public function register(): void {
		add_action( 'init', [ $this, 'send' ], 1 ); // Covers the wp-admin login redirect and anything that ends before send_headers.
		add_action( 'send_headers', [ $this, 'send' ], 99 );
		add_action( 'admin_init', [ $this, 'send' ], 99 );
		add_action( 'login_init', [ $this, 'send' ], 99 );
		add_filter( 'rest_pre_serve_request', [ $this, 'on_rest' ], 1, 1 );
	}

	/**
	 * REST filter passthrough: send, return the value untouched.
	 *
	 * @param mixed $served Served flag.
	 * @return mixed
	 */
	public function on_rest( $served ) {
		$this->send();
		return $served;
	}

	/**
	 * Send both headers (idempotent).
	 */
	public function send(): void {
		if ( headers_sent() ) {
			return;
		}
		$ancestors = $this->ancestors();
		if ( "'self'" === $ancestors ) {
			header( 'X-Frame-Options: SAMEORIGIN', true );
		}
		$existing = '';
		foreach ( headers_list() as $line ) {
			if ( 0 === stripos( $line, 'Content-Security-Policy:' ) ) {
				$existing = trim( substr( $line, strlen( 'Content-Security-Policy:' ) ) );
				break;
			}
		}
		if ( '' === $existing ) {
			header( 'Content-Security-Policy: frame-ancestors ' . $ancestors, true );
			return;
		}
		if ( ! preg_match( '/(^|;)\s*frame-ancestors\b/i', $existing ) ) {
			header( 'Content-Security-Policy: ' . rtrim( $existing, "; \t" ) . '; frame-ancestors ' . $ancestors, true );
		}
	}

	/**
	 * Sanitised ancestors source list.
	 */
	private function ancestors(): string {
		/**
		 * Allowed frame ancestors (CSP source list).
		 *
		 * @param string $sources Default `'self'`.
		 */
		$v = (string) apply_filters( 'vextra/security/frame_ancestors', "'self'" );
		$v = trim( (string) preg_replace( '/[^A-Za-z0-9\x20\'.:\/*_-]/', '', $v ) );
		return '' === $v ? "'self'" : $v;
	}
}
