<?php
/**
 * Brand archive URLs (TASK-064, ADR-002 s11).
 *
 * 1. Rewrite base of the WooCommerce `product_brand` taxonomy = `brand` in code (filter `register_taxonomy_product_brand`; Woo would
 *    otherwise use its locale-translated default `бренд`, or the `woocommerce_brand_permalink` option). The base is shared by both
 *    languages: Polylang adds the language prefix (`/brand/<slug>/`, `/ru/brand/<slug>/`). A bare `/brand/` has no archive and stays a 404.
 * 2. Legacy permanent redirect: `/бренд/<slug>/` (raw or percent-encoded, optional `/page/N/`) -> 301 to the term's current URL. UA only
 *    (`/ru/бренд/` never existed). Code handler, not Rank Math DB rows (environment state, lost on a fresh database); KEEP it for at
 *    least a year. Runs on `template_redirect` only for a request that WordPress already answers with 404, GET/HEAD only. The destination is
 *    built from `get_term_link()` of an existing term (same host, never from the request), the query string is dropped, one hop.
 *
 * After a change of the base run `wp rewrite flush` once (deploy step, docs/system/modules/seo-urls.md).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Seo;

final class BrandUrls {

	public const BASE = 'brand';

	/**
	 * The previous (locale-translated) base.
	 */
	public const LEGACY_BASE = 'бренд';

	public function register(): void {
		add_filter( 'register_taxonomy_product_brand', [ $this, 'taxonomy_args' ] );
		add_action( 'template_redirect', [ $this, 'legacy_redirect' ], 1 );
	}

	/**
	 * Force the rewrite base.
	 *
	 * @param mixed $args Taxonomy args.
	 * @return mixed
	 */
	public function taxonomy_args( $args ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		$rewrite = isset( $args['rewrite'] ) && is_array( $args['rewrite'] ) ? $args['rewrite'] : [];
		/**
		 * Rewrite base of the brand archives (default `brand`, lowercase latin).
		 *
		 * @param string $base Base slug.
		 */
		$rewrite['slug'] = sanitize_title( (string) apply_filters( 'vextra/seo/brand_base', self::BASE ) );
		if ( '' === $rewrite['slug'] ) {
			$rewrite['slug'] = self::BASE;
		}
		$rewrite['with_front'] = false;
		$args['rewrite']       = $rewrite;
		return $args;
	}

	/**
	 * `/бренд/<slug>/[page/N/]` -> 301 to the brand archive.
	 */
	public function legacy_redirect(): void {
		if ( ! is_404() || ! in_array( $_SERVER['REQUEST_METHOD'] ?? 'GET', [ 'GET', 'HEAD' ], true ) ) {
			return;
		}
		$target = self::legacy_target( (string) wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- raw path is validated by the function and never echoed.
		if ( '' === $target ) {
			return;
		}
		wp_safe_redirect( $target, 301, 'Vextra' );
		exit;
	}

	/**
	 * Destination of a legacy brand path, '' when the path is not one or the brand does not exist.
	 *
	 * @param string $request_uri Raw `REQUEST_URI`.
	 */
	public static function legacy_target( string $request_uri ): string {
		$path = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
		$path = rawurldecode( $path );
		if ( 1 !== preg_match( '#^' . preg_quote( self::path_prefix(), '#' ) . '/' . preg_quote( self::LEGACY_BASE, '#' ) . '/([^/]+)/?(?:page/([0-9]{1,4})/?)?$#u', $path, $m ) ) {
			return '';
		}
		$slug = sanitize_title( $m[1] );
		if ( '' === $slug ) {
			return '';
		}
		$term = get_term_by( 'slug', $slug, BrandIndexing::TAXONOMY );
		if ( ! $term instanceof \WP_Term ) {
			return '';
		}
		$url = get_term_link( $term );
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}
		$page = isset( $m[2] ) ? (int) $m[2] : 0;
		return $page > 1 ? trailingslashit( $url ) . 'page/' . $page . '/' : $url;
	}

	/**
	 * Path of the site home without a trailing slash ('' for a root install).
	 */
	private static function path_prefix(): string {
		return untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
	}
}
