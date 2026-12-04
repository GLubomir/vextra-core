<?php
/**
 * `/?lang=ru` leftovers (TASK-064 SEO-012): Polylang answers a request that carries the legacy `lang` query argument with a 301 to
 * `/ru/?lang=ru`. The language already sits in the path, so the argument is dropped from the redirect target (`/ru/`) when the redirect changes the path. Only the public
 * Polylang filter `pll_check_canonical_url`; every other query argument is kept; a request without `lang` is not touched.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Multilang;

final class CleanLangRedirect {

	public function register(): void {
		add_filter( 'pll_check_canonical_url', [ $this, 'filter' ], 20 );
	}

	/**
	 * Remove the `lang` argument from the canonical redirect target.
	 *
	 * @param mixed $url Redirect target (false = no redirect).
	 * @return mixed
	 */
	public function filter( $url ) {
		if ( ! is_string( $url ) || '' === $url || ! str_contains( $url, 'lang=' ) ) {
			return $url;
		}
		// Only a redirect that really changes the path (language switch): a request whose path already is the target is left alone.
		$here = (string) wp_parse_url( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only the path is compared, never output.
		if ( (string) wp_parse_url( $url, PHP_URL_PATH ) === $here ) {
			return $url;
		}
		return remove_query_arg( 'lang', $url );
	}
}
