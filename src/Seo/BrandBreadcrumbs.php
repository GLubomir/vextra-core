<?php
/**
 * Brand breadcrumbs (TASK-064): the brand archive has no parent page (`/brand/` and `/ru/brand/` are 404 by design), so the trail of a
 * brand archive is `Home > Brand name` only, and no crumb of any page (PDP included) may link to the bare brand base. Applies to the
 * visible trail and the BreadcrumbList JSON-LD (Rank Math builds both from the same crumb array).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Seo;

use Vextra\Core\Integrations\RankMath\RankMath;

final class BrandBreadcrumbs {

	/**
	 * Rank Math adapter.
	 *
	 * @var RankMath
	 */
	private RankMath $rank_math;

	public function __construct( RankMath $rank_math ) {
		$this->rank_math = $rank_math;
	}

	public function register(): void {
		$this->rank_math->filter_breadcrumb_items( [ $this, 'items' ] );
	}

	/**
	 * Crumb array filter.
	 *
	 * @param mixed $crumbs Crumbs (Rank Math: `[ label, url, ... ]` each).
	 * @return mixed
	 */
	public function items( $crumbs ) {
		if ( ! is_array( $crumbs ) || [] === $crumbs ) {
			return $crumbs;
		}
		$crumbs = array_values(
			array_filter(
				$crumbs,
				fn( $crumb ): bool => ! ( is_array( $crumb ) && isset( $crumb[1] ) && is_string( $crumb[1] ) && $this->is_bare_base( $crumb[1] ) )
			)
		);
		if ( is_tax( BrandIndexing::TAXONOMY ) && count( $crumbs ) > 2 ) {
			$crumbs = [ $crumbs[0], $crumbs[ count( $crumbs ) - 1 ] ]; // Home > Brand name.
		}
		return $crumbs;
	}

	/**
	 * Whether a URL is the bare brand base (`/brand/`, `/ru/brand/`, any language prefix).
	 *
	 * @param string $url Crumb URL.
	 */
	private function is_bare_base( string $url ): bool {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$home = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
		if ( '' !== $home && str_starts_with( $path, $home ) ) {
			$path = substr( $path, strlen( $home ) );
		}
		return 1 === preg_match( '#^(?:/[a-z]{2})?/' . preg_quote( BrandUrls::BASE, '#' ) . '/?$#i', $path );
	}
}
