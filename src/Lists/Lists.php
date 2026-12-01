<?php
/**
 * Lists module (TASK-051a): the server side of the wishlist and compare features. The visitor's lists live in the browser (localStorage, ADR-007:
 * no cookie, no session, no write endpoint); this module only answers read-only requests and owns the page identity.
 *
 * - TASK-052a: `GET|PATCH vextra/v1/lists/wishlist` = account sync of the wishlist (owner-only, `Account\Rest`); compare is never synced.
 * - `CompareRest`: `GET vextra/v1/compare` (grouped, server-rendered comparison tables). The `cards` and `recommend` routes (`ctx=wishlist`,
 *   `context=wishlist`) live in their own modules and share `Lists\Resolver`.
 * - `Cli`: `wp vextra lists setup [--dry-run]` (titles, `[vx_wishlist]` / `[vx_compare]` shortcodes, Rank Math noindex of the four pages).
 * - `page_ids()`: the four list pages (UA `wishlist` + `compare` and their Polylang twins), found by slug + translation, never by a stored id.
 *   Forced `noindex` and the sitemap / hreflang exclusion read the same list through `Seo\LaunchPages`.
 * - `Support\CompareMarkup::register()`: invalidation of the fragment cache.
 * Kill switch: constant `VX_LISTS_DISABLED` (or filter `vextra/core/lists/enabled`): the routes disappear, the pages stay 200.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Lists;

use Vextra\Core\Account\Rest as AccountRest;
use Vextra\Core\Contracts\ModuleInterface;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Integrations\RankMath\RankMath;
use Vextra\Core\Plugin;
use Vextra\Core\Seo\LaunchPages;
use Vextra\Core\Support\CompareMarkup;

final class Lists implements ModuleInterface {

	public function id(): string {
		return 'lists';
	}

	public function is_enabled(): bool {
		$woo     = Plugin::instance()->integration( 'woocommerce' );
		$enabled = null !== $woo && $woo->is_available() && ! ( defined( 'VX_LISTS_DISABLED' ) && VX_LISTS_DISABLED );

		/**
		 * Feature flag of the Lists module.
		 *
		 * @param bool $enabled Default: WooCommerce available and VX_LISTS_DISABLED not set.
		 */
		return (bool) apply_filters( 'vextra/core/lists/enabled', $enabled );
	}

	public function register(): void {
		( new CompareRest() )->register();
		( new AccountRest() )->register_wishlist(); // TASK-052a: account wishlist sync (the route exists only while the Account module runs).
		CompareMarkup::register();
		foreach ( [ 'save_post_page', 'trashed_post', 'untrashed_post', 'deleted_post', 'pll_save_post' ] as $hook ) {
			add_action( $hook, [ LaunchPages::class, 'forget_list_ids' ] );
		}

		$pll = Plugin::instance()->integration( 'polylang' );
		if ( defined( 'WP_CLI' ) && WP_CLI && $pll instanceof Polylang ) {
			$rank = Plugin::instance()->integration( 'rankmath' );
			( new Cli( LaunchPages::shared( $pll ), $rank instanceof RankMath ? $rank : null ) )->register();
		}
	}

	/**
	 * Ids of the four list pages (wishlist + compare, every language), empty when the pages do not exist.
	 *
	 * @return int[]
	 */
	public static function page_ids(): array {
		$pll = Plugin::instance()->integration( 'polylang' );
		return $pll instanceof Polylang ? LaunchPages::shared( $pll )->list_ids() : [];
	}
}
