<?php
/**
 * Seo module: indexation, sitemaps, per-language titles, breadcrumbs and Product schema through guarded Rank Math adapters.
 *
 * Rank Math stays the only emitter of `<head>` and JSON-LD; this module only filters its data (ADR-002 s1/s4).
 * Disabled when Rank Math, Polylang or WooCommerce is missing (feature flag filter `vextra/core/seo/enabled`).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Seo;

use Vextra\Core\Catalog\Cli as CatalogCli;
use Vextra\Core\Catalog\SalePage;
use Vextra\Core\Catalog\SaleProducts;
use Vextra\Core\Contracts\ModuleInterface;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Integrations\RankMath\RankMath;
use Vextra\Core\Plugin;

final class Seo implements ModuleInterface {

	public function id(): string {
		return 'seo';
	}

	public function is_enabled(): bool {
		$plugin = Plugin::instance();
		$woo    = $plugin->integration( 'woocommerce' );
		$pll    = $plugin->integration( 'polylang' );
		$rank   = $plugin->integration( 'rankmath' );

		$enabled = null !== $woo && $woo->is_available()
			&& $pll instanceof Polylang && $pll->is_ready()
			&& $rank instanceof RankMath && $rank->is_available();

		/**
		 * Feature flag of the Seo module.
		 *
		 * @param bool $enabled Default: WooCommerce, Polylang and Rank Math available.
		 */
		return (bool) apply_filters( 'vextra/core/seo/enabled', $enabled );
	}

	public function register(): void {
		$plugin = Plugin::instance();
		$pll    = $plugin->integration( 'polylang' );
		$rank   = $plugin->integration( 'rankmath' );
		if ( ! $pll instanceof Polylang || ! $rank instanceof RankMath ) {
			return;
		}

		$counts = new TermCounts( $rank );
		$counts->register();

		// Public slug helper for the theme (heading anchors of the document pages, TASK-047a): `apply_filters( 'vextra/core/seo/slugify', '', $text, $lang, $max )`.
		add_filter(
			'vextra/core/seo/slugify',
			static fn( $slug, $text = '', $lang = 'uk', $max = 60 ): string => ( new Transliterator() )->transliterate( (string) $text, 'ru' === $lang ? 'ru' : 'uk', max( 10, (int) $max ) ),
			10,
			4
		);

		$brands = new BrandIndexing( $rank );
		$brands->register();
		( new BrandUrls() )->register();
		( new LowercasePaths() )->register();
		$product_brand = new ProductBrand( $pll );
		$product_brand->register();

		$launch = LaunchPages::shared( $pll );
		( new Robots( $rank, $counts, $launch, $brands ) )->register();
		( new ProductIndexGate( $pll, $rank ) )->register(); // TASK-081: Protovar PDP index gate (robots, sitemap, hreflang via the predicate).
		$rank->exclude_posts_from_sitemap( [ $launch, 'sitemap_excluded' ] );
		( new Sitemap( $rank, $counts, $pll, $brands ) )->register();

		$templates = new Templates( $pll, $rank );
		$templates->register();
		( new Breadcrumbs( $pll, $rank, $templates ) )->register();
		( new BrandBreadcrumbs( $rank ) )->register();
		( new Schema( $rank, $product_brand ) )->register();
		( new Organization( $rank, $pll ) )->register();
		( new Attributes( $rank ) )->register();
		( new TermRedirects( $rank ) )->register();
		( new PagedGuard() )->register();
		( new NotFoundGuard() )->register();
		( new SalePage( $pll, $rank ) )->register();
		( new SaleProducts() )->register();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			( new Cli( $pll, $rank, $counts, new Transliterator(), $launch ) )->register();
			( new CatalogCli( $pll ) )->register();
		}
	}
}
