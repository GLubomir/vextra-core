<?php
/**
 * Uppercase ASCII letters in the request PATH -> one 301 to the lowercase path (TASK-064 SEO-014). `/CATALOG/` answered 200 and
 * `/Catalog/electronics/` 404: case duplicates of a canonical URL. Never touched: the query string (kept byte for byte), `%XX` hex
 * case, non-ASCII bytes.
 *
 * Safety (redirect gate, security review): GET / HEAD only; skips WP-CLI, AJAX, cron, `wp-admin`, `wp-json`, `wp-content`, `wp-includes`,
 * `wp-login.php`, `wp-cron.php`, `xmlrpc.php`, `sitemap*`, `robots.txt`. The Location is `scheme://host[:port]` of `home_url()` (never the Host
 * header) + the normalised path (leading `//` collapsed, so `//Evil.com/` can never become a protocol-relative URL). A request containing
 * a control character, space, `\`, `%0d` or `%0a` is not redirected at all (WordPress answers it). Cost: one regex on `REQUEST_URI`;
 * no query for a lowercase path. Runs on `init` priority 1.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Seo;

final class LowercasePaths {

	private const SKIP = [ 'wp-admin', 'wp-json', 'wp-content', 'wp-includes', 'wp-login.php', 'wp-cron.php', 'xmlrpc.php', 'robots.txt', '.well-known', 'wc-api' ];

	public function register(): void {
		add_action( 'init', [ $this, 'maybe_redirect' ], 1 );
	}

	/**
	 * Redirect when the path has an uppercase ASCII letter.
	 */
	public function maybe_redirect(): void {
		if ( ( defined( 'WP_CLI' ) && WP_CLI ) || 'cli' === PHP_SAPI || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		if ( ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', [ 'GET', 'HEAD' ], true ) ) {
			return;
		}
		$target = self::target( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), (string) get_option( 'home' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw path is validated by the function and never echoed.
		if ( '' === $target ) {
			return;
		}
		header( 'Location: ' . $target, true, 301 );
		header( 'X-Redirect-By: Vextra' );
		exit;
	}

	/**
	 * Absolute lowercase URL for a request URI, '' when nothing must be redirected.
	 *
	 * @param string $uri  Raw `REQUEST_URI` (path + query).
	 * @param string $home Site home URL (scheme + host come from here only).
	 */
	public static function target( string $uri, string $home ): string {
		if ( '' === $uri || '/' !== $uri[0] || 1 === preg_match( '/[\x00-\x20\x7f\\\\]|%0[da]/i', $uri ) ) {
			return '';
		}
		$cut   = strcspn( $uri, '?#' );
		$path  = substr( $uri, 0, $cut );
		$query = substr( $uri, $cut );
		// Percent-encoded hex (`%D0`) is not an uppercase letter of the path: only literal ASCII capitals count.
		if ( 1 !== preg_match( '/[A-Z]/', (string) preg_replace( '/%[0-9A-Fa-f]{2}/', '', $path ) ) ) {
			return '';
		}

		$path  = '/' . ltrim( $path, '/' );
		$parts = wp_parse_url( $home );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}
		$base = trim( (string) ( $parts['path'] ?? '' ), '/' );
		$rest = ltrim( $path, '/' );
		if ( '' !== $base && 0 === stripos( $rest . '/', $base . '/' ) ) {
			$rest = ltrim( substr( $rest, strlen( $base ) ), '/' );
		}
		$first = strtolower( (string) strtok( $rest, '/' ) );
		// Gateway callbacks (`/wc-api/x` or `?wc-api=Name`, the name is case sensitive) and ACME / security.txt paths are never rewritten.
		if ( 1 === preg_match( '/(?:^|[?&])wc-api=/i', $query ) ) {
			return '';
		}
		if ( in_array( $first, self::SKIP, true ) || str_starts_with( $first, 'sitemap' ) || str_starts_with( $first, 'wp-sitemap' ) ) {
			return '';
		}

		$lower  = (string) preg_replace_callback(
			'/%[0-9A-Fa-f]{2}|[A-Z]+/',
			static fn( array $m ): string => '%' === $m[0][0] ? $m[0] : strtolower( $m[0] ),
			$path
		);
		$origin = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		return $origin . $lower . $query;
	}
}
