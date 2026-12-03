<?php
/**
 * Page cleanup (TASK-057 G2 + G4), CLI only (`wp vextra seo cleanup-pages`), idempotent, validate-everything-then-write.
 *
 * G2: the WooCommerce default page `refund_returns` (an untranslated draft duplicating `warranty`) is retired: a 301 (Rank Math
 *     Redirections, created through the adapter) from its old path to the UA `warranty` page is written and VERIFIED first, then the page
 *     goes to the trash (never force-deleted), the Woo option reference is dropped and menu items pointing at it are removed.
 * G4: the blog placeholder pages (UA slug `blog` + its Polylang twins) stay published but leave every menu, are `noindex, follow` (Rank
 *     Math post meta `rank_math_robots`) and out of the Rank Math sitemap (noindex pages are excluded by Rank Math itself and by Seo\Sitemap).
 *
 * Targets are resolved at RUN TIME (Woo option + slug + Polylang group), never by numeric id, so the command is safe on production where
 * ids differ. Every id is asserted (post type, slug, parent, language) before the first write; any mismatch aborts with no change.
 * Menu items are deleted only from the list "type=post_type, object=page, object_id in targets" collected across ALL nav menus.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Seo;

use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Integrations\RankMath\RankMath;

final class PageCleanup {

	public const REFUND_SLUG   = 'refund_returns';
	public const WARRANTY_SLUG = 'warranty';
	public const BLOG_SLUG     = 'blog';
	public const REFUND_OPTION = 'woocommerce_refund_returns_page_id';

	/**
	 * Polylang adapter.
	 *
	 * @var Polylang
	 */
	private Polylang $polylang;

	/**
	 * Rank Math adapter.
	 *
	 * @var RankMath
	 */
	private RankMath $rank_math;

	/**
	 * Page finder (UA slug, default language).
	 *
	 * @var LaunchPages
	 */
	private LaunchPages $launch;

	public function __construct( Polylang $polylang, RankMath $rank_math, LaunchPages $launch ) {
		$this->polylang  = $polylang;
		$this->rank_math = $rank_math;
		$this->launch    = $launch;
	}

	/**
	 * Run both cleanups.
	 *
	 * @param bool $dry Plan only, write nothing.
	 * @return array{ok:bool,lines:string[],errors:string[]} Machine-readable `key=value` lines; `ok` false = aborted before any write.
	 */
	public function run( bool $dry ): array {
		$lines  = [];
		$errors = [];

		$refund = $this->plan_refund( $lines, $errors );
		$blog   = $this->plan_blog( $lines, $errors );
		if ( [] !== $errors ) {
			return [
				'ok'     => false,
				'lines'  => $lines,
				'errors' => $errors,
			];
		}
		$plan = [
			'refund' => $refund,
			'blog'   => $blog,
		];

		if ( [] === $plan['refund']['actions'] && [] === $plan['blog']['actions'] ) {
			$lines[] = 'result=already done (nothing to change)';
			return [
				'ok'     => true,
				'lines'  => $lines,
				'errors' => [],
			];
		}

		if ( $dry ) {
			$lines[] = 'mode=dry-run (nothing written)';
			return [
				'ok'     => true,
				'lines'  => array_merge( $lines, $this->describe( $plan ) ),
				'errors' => [],
			];
		}

		$lines[] = 'mode=apply';
		$this->apply_refund( $refund, $lines, $errors );
		if ( [] === $errors ) {
			$this->apply_blog( $blog, $lines );
		}
		// Rank Math caches the sitemap XML: drop the page sitemap so a removed / noindex page is not listed from the cache.
		$this->rank_math->invalidate_sitemap( 'page' );
		$lines[] = 'sitemap_cache=page invalidated';

		return [
			'ok'     => [] === $errors,
			'lines'  => $lines,
			'errors' => $errors,
		];
	}

	/**
	 * Plan lines of a dry run.
	 *
	 * @param array<string,array<string,mixed>> $plan Plans.
	 * @return string[]
	 */
	private function describe( array $plan ): array {
		$out = [];
		foreach ( $plan['refund']['actions'] as $action ) {
			$out[] = 'would=' . $action;
		}
		foreach ( $plan['blog']['actions'] as $action ) {
			$out[] = 'would=' . $action;
		}
		return $out;
	}

	// ---------------------------------------------------------------------------------------------------------------------------------
	// G2.
	// ---------------------------------------------------------------------------------------------------------------------------------

	/**
	 * Assert that a post is the WooCommerce default refund page we may retire. Pure (testable with a synthetic post).
	 *
	 * @param \WP_Post|null $post      Candidate.
	 * @param int           $option_id Value of the Woo option `woocommerce_refund_returns_page_id`.
	 * @return string Error text, '' when the post is the page.
	 */
	public static function refund_mismatch( ?\WP_Post $post, int $option_id ): string {
		if ( null === $post ) {
			return 'refund page: post not found';
		}
		if ( 'page' !== $post->post_type ) {
			return sprintf( 'refund page: post %d is a "%s", not a page', $post->ID, $post->post_type );
		}
		if ( $option_id > 0 && $option_id !== (int) $post->ID ) {
			return sprintf( 'refund page: Woo option says %d but resolved post is %d', $option_id, $post->ID );
		}
		if ( self::REFUND_SLUG !== $post->post_name ) {
			return sprintf( 'refund page: post %d has slug "%s", expected "%s"', $post->ID, $post->post_name, self::REFUND_SLUG );
		}
		if ( 0 !== (int) $post->post_parent ) {
			return sprintf( 'refund page: post %d has a parent page', $post->ID );
		}
		return '';
	}

	/**
	 * Assert that a post is a valid 301 destination. Pure (testable with a synthetic post).
	 *
	 * @param \WP_Post|null $dest      Destination candidate.
	 * @param int           $source_id Source page id.
	 * @return string Error text, '' when valid.
	 */
	public static function destination_mismatch( ?\WP_Post $dest, int $source_id ): string {
		if ( null === $dest ) {
			return 'destination: warranty page not found';
		}
		if ( 'page' !== $dest->post_type || self::WARRANTY_SLUG !== $dest->post_name ) {
			return sprintf( 'destination: post %d is not the page "%s"', $dest->ID, self::WARRANTY_SLUG );
		}
		if ( 'publish' !== $dest->post_status ) {
			return sprintf( 'destination: "%s" is not published (status %s), refusing the redirect', self::WARRANTY_SLUG, $dest->post_status );
		}
		if ( $source_id > 0 && $source_id === (int) $dest->ID ) {
			return 'destination: equals the source page (loop)';
		}
		return '';
	}

	/**
	 * Local path of a URL: starts with exactly one `/`, no scheme / host / backslash / control characters.
	 *
	 * @param string $url Absolute URL of this site.
	 * @return string '' when unusable.
	 */
	public static function safe_path( string $url ): string {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! is_string( $path ) || '' === $path || '/' !== $path[0] || str_starts_with( $path, '//' ) || str_contains( $path, '\\' ) || str_contains( $path, '://' ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $path ) ) {
			return '';
		}
		return $path;
	}

	/**
	 * Plan G2.
	 *
	 * @param string[] $lines  Output lines (appended).
	 * @param string[] $errors Errors (appended).
	 * @return array{actions:string[],post:?\WP_Post,dest:?\WP_Post,source:string,dest_url:string,redirect:bool,menu:int[]}
	 */
	private function plan_refund( array &$lines, array &$errors ): array {
		$plan = [
			'actions'  => [],
			'post'     => null,
			'dest'     => null,
			'source'   => self::REFUND_SLUG,
			'dest_url' => '',
			'redirect' => false,
			'menu'     => [],
		];

		$option_id = absint( get_option( self::REFUND_OPTION ) );
		$post      = $option_id > 0 ? get_post( $option_id ) : null;
		if ( null === $post ) {
			$found = get_posts(
				[
					'post_type'      => 'page',
					'name'           => self::REFUND_SLUG,
					'post_status'    => [ 'publish', 'draft', 'pending', 'private', 'future' ],
					'posts_per_page' => 1,
					'lang'           => '',
					'no_found_rows'  => true,
				]
			);
			$post  = $found[0] ?? null;
		}
		if ( null === $post ) {
			$lines[] = 'refund_returns=already done (no page, no Woo option)';
			return $plan;
		}
		if ( 'trash' === $post->post_status ) {
			$lines[] = sprintf( 'refund_returns=already done (page %d in trash)', $post->ID );
			if ( $option_id > 0 ) {
				$plan['actions'][] = 'drop Woo option ' . self::REFUND_OPTION;
			}
			$plan['post'] = $post;
			return $plan;
		}

		$mismatch = self::refund_mismatch( $post, $option_id );
		if ( '' !== $mismatch ) {
			$errors[] = $mismatch;
			return $plan;
		}
		$lang = $this->polylang->post_language( (int) $post->ID );
		if ( '' !== $lang && $lang !== $this->polylang->default_language() ) {
			$errors[] = sprintf( 'refund page: post %d is in language "%s", expected the default language', $post->ID, $lang );
			return $plan;
		}
		$twins = array_diff( $this->polylang->translations( (int) $post->ID ), [ (int) $post->ID ] );
		if ( [] !== $twins ) {
			$errors[] = sprintf( 'refund page: unexpected translations (%s), review manually', implode( ',', $twins ) );
			return $plan;
		}

		$dest = $this->launch->find( self::WARRANTY_SLUG ) > 0 ? get_post( $this->launch->find( self::WARRANTY_SLUG ) ) : null;
		$dest = $dest instanceof \WP_Post ? $dest : null;
		$err  = self::destination_mismatch( $dest, (int) $post->ID );
		if ( '' !== $err ) {
			$errors[] = $err;
			return $plan;
		}
		$dest_url  = (string) get_permalink( $dest );
		$dest_path = self::safe_path( $dest_url );
		if ( '' === $dest_path ) {
			$errors[] = 'destination: permalink is not a local path';
			return $plan;
		}
		if ( ! $this->rank_math->redirections_available() ) {
			$errors[] = 'Rank Math Redirections module is not available: refusing to trash the page without its 301';
			return $plan;
		}

		// Source = the public path of the page (the permalink of a draft is ?page_id=, so it is built from the slug).
		$source_path = self::safe_path( home_url( user_trailingslashit( self::REFUND_SLUG ) ) );
		$source      = trim( $source_path, '/' );
		$source      = $this->strip_home_path( $source );
		if ( '' === $source ) {
			$errors[] = 'source: could not build the old path';
			return $plan;
		}
		if ( trim( $dest_path, '/' ) === trim( $source_path, '/' ) ) {
			$errors[] = 'redirect: source equals destination (loop)';
			return $plan;
		}
		// Loop / chain guard: nothing may redirect FROM the destination path.
		$from_dest = $this->rank_math->find_redirects_from( $this->strip_home_path( trim( $dest_path, '/' ) ) );
		if ( [] !== $from_dest ) {
			$errors[] = 'redirect: a Rank Math redirect already starts at the warranty path (loop / chain), resolve it first';
			return $plan;
		}

		$existing = $this->rank_math->find_redirects_from( $source );
		if ( count( $existing ) > 1 ) {
			$errors[] = 'redirect: more than one Rank Math redirect with the source "' . $source . '", resolve it first';
			return $plan;
		}
		if ( 1 === count( $existing ) ) {
			if ( untrailingslashit( $existing[0]['url_to'] ) !== untrailingslashit( $dest_url ) || 301 !== (int) $existing[0]['header_code'] ) {
				$errors[] = 'redirect: a different Rank Math redirect already owns "' . $source . '", resolve it first';
				return $plan;
			}
			$plan['redirect'] = true;
		} else {
			$plan['actions'][] = sprintf( 'create 301 /%s/ -> %s', $source, $dest_path );
		}

		$plan['source']   = $source;
		$plan['post']     = $post;
		$plan['dest']     = $dest;
		$plan['dest_url'] = $dest_url;
		$plan['menu']     = array_map( static fn( \WP_Post $i ): int => (int) $i->ID, $this->menu_items( [ (int) $post->ID ] ) );

		$plan['actions'][] = sprintf( 'trash page %d (slug %s, status %s)', $post->ID, $post->post_name, $post->post_status );
		$plan['actions'][] = 'drop Woo option ' . self::REFUND_OPTION;
		foreach ( $plan['menu'] as $item ) {
			$plan['actions'][] = 'delete menu item ' . $item;
		}
		$lines[] = sprintf( 'refund_returns=page %d slug %s status %s source /%s/ destination %s', $post->ID, $post->post_name, $post->post_status, $source, $dest_path );
		return $plan;
	}

	/**
	 * Rank Math sources are relative to the site root: cut the path of a sub-directory install off the front.
	 *
	 * @param string $path Path without outer slashes.
	 */
	private function strip_home_path( string $path ): string {
		$base = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( '' !== $base && str_starts_with( $path, $base . '/' ) ) {
			return substr( $path, strlen( $base ) + 1 );
		}
		return $path === $base ? '' : $path;
	}

	/**
	 * Apply G2: redirect first (verified), then trash.
	 *
	 * @param array<string,mixed> $plan   Plan of plan_refund().
	 * @param string[]            $lines  Output lines.
	 * @param string[]            $errors Errors.
	 */
	private function apply_refund( array $plan, array &$lines, array &$errors ): void {
		$post = $plan['post'];
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( 'trash' === $post->post_status ) {
			if ( absint( get_option( self::REFUND_OPTION ) ) > 0 ) {
				delete_option( self::REFUND_OPTION );
				$lines[] = 'woo_option=dropped';
			}
			return;
		}

		if ( ! $plan['redirect'] ) {
			$id = $this->rank_math->add_redirect( (string) $plan['source'], (string) $plan['dest_url'], 301, 'exact' );
			if ( $id <= 0 ) {
				$errors[] = 'redirect: Rank Math refused to write the redirect, page NOT trashed';
				return;
			}
			$lines[] = 'redirect=created id ' . $id;
		}
		$check = $this->rank_math->find_redirects_from( (string) $plan['source'] );
		if ( 1 !== count( $check ) || untrailingslashit( $check[0]['url_to'] ) !== untrailingslashit( (string) $plan['dest_url'] ) ) {
			$errors[] = 'redirect: verification failed (expected exactly one rule to the warranty page), page NOT trashed';
			return;
		}
		$lines[] = 'redirect=verified (1 rule, 301, exact)';

		// Menu items first (by recorded id), then the page.
		foreach ( $this->menu_items( [ (int) $post->ID ] ) as $item ) {
			$this->delete_menu_item( $item, $lines );
		}
		if ( ! wp_trash_post( (int) $post->ID ) || 'trash' !== get_post_status( (int) $post->ID ) ) {
			$errors[] = sprintf( 'page %d could not be trashed', $post->ID );
			return;
		}
		$lines[] = sprintf( 'page=%d trashed', $post->ID );
		delete_option( self::REFUND_OPTION );
		$lines[] = 'woo_option=dropped';
	}

	// ---------------------------------------------------------------------------------------------------------------------------------
	// G4.
	// ---------------------------------------------------------------------------------------------------------------------------------

	/**
	 * Plan G4.
	 *
	 * @param string[] $lines  Output lines (appended).
	 * @param string[] $errors Errors (appended).
	 * @return array{actions:string[],ids:int[],menu:int[],noindex:int[]}
	 */
	private function plan_blog( array &$lines, array &$errors ): array {
		$plan = [
			'actions' => [],
			'ids'     => [],
			'menu'    => [],
			'noindex' => [],
		];
		$ua   = $this->launch->find( self::BLOG_SLUG );
		if ( $ua <= 0 ) {
			$lines[] = 'blog_placeholders=already done (no page with slug "' . self::BLOG_SLUG . '")';
			return $plan;
		}
		$group = $this->polylang->translations( $ua );
		$group = [] !== $group ? $group : [ $this->polylang->default_language() => $ua ];
		$ids   = [];
		foreach ( $group as $lang => $id ) {
			$post = get_post( (int) $id );
			if ( ! $post instanceof \WP_Post || 'page' !== $post->post_type ) {
				$errors[] = sprintf( 'blog: post %d (%s) is not a page', (int) $id, (string) $lang );
				continue;
			}
			if ( (int) $id === $ua && self::BLOG_SLUG !== $post->post_name ) {
				$errors[] = sprintf( 'blog: post %d has slug "%s", expected "%s"', $ua, $post->post_name, self::BLOG_SLUG );
				continue;
			}
			if ( 'trash' === $post->post_status ) {
				continue;
			}
			$ids[] = (int) $id;
		}
		if ( ! array_key_exists( 'ru', $group ) ) {
			$lines[] = 'warning=blog RU twin missing, UA only';
		}
		if ( [] !== $errors ) {
			return $plan;
		}

		$plan['ids']  = $ids;
		$plan['menu'] = array_map( static fn( \WP_Post $i ): int => (int) $i->ID, $this->menu_items( $ids ) );
		foreach ( $plan['menu'] as $item ) {
			$plan['actions'][] = 'delete menu item ' . $item;
		}
		foreach ( $ids as $id ) {
			if ( ! $this->rank_math->is_post_noindex( $id ) ) {
				$plan['noindex'][] = $id;
				$plan['actions'][] = 'noindex page ' . $id;
			}
		}
		$lines[] = 'blog_placeholders=pages ' . implode( ',', $ids ) . ' menu_items ' . ( [] === $plan['menu'] ? 'none' : implode( ',', $plan['menu'] ) );
		return $plan;
	}

	/**
	 * Apply G4.
	 *
	 * @param array<string,mixed> $plan  Plan of plan_blog().
	 * @param string[]            $lines Output lines.
	 */
	private function apply_blog( array $plan, array &$lines ): void {
		foreach ( $this->menu_items( $plan['ids'] ) as $item ) {
			$this->delete_menu_item( $item, $lines );
		}
		foreach ( $plan['noindex'] as $id ) {
			$this->rank_math->set_post_noindex( (int) $id );
			$lines[] = sprintf( 'page=%d noindex=%s', $id, $this->rank_math->is_post_noindex( (int) $id ) ? 'yes' : 'NO' );
		}
	}

	// ---------------------------------------------------------------------------------------------------------------------------------
	// Menus.
	// ---------------------------------------------------------------------------------------------------------------------------------

	/**
	 * Menu items of ALL nav menus pointing at one of the pages (`type=post_type`, `object=page`, `object_id` in ids), de-duplicated.
	 *
	 * @param int[] $page_ids Page ids.
	 * @return \WP_Post[] Nav menu item posts.
	 */
	public function menu_items( array $page_ids ): array {
		$page_ids = array_values( array_filter( array_map( 'intval', $page_ids ), static fn( int $id ): bool => $id > 0 ) );
		$out      = [];
		if ( [] === $page_ids ) {
			return $out;
		}
		foreach ( wp_get_nav_menus() as $menu ) {
			$items = wp_get_nav_menu_items( $menu->term_id, [ 'post_status' => 'any' ] );
			foreach ( is_array( $items ) ? $items : [] as $item ) {
				if ( 'post_type' === $item->type && 'page' === $item->object && in_array( (int) $item->object_id, $page_ids, true ) ) {
					$out[ (int) $item->ID ] = $item;
				}
			}
		}
		return array_values( $out );
	}

	/**
	 * Delete one collected menu item (asserted: nav_menu_item, id > 1).
	 *
	 * @param \WP_Post $item  Menu item from menu_items().
	 * @param string[] $lines Output lines.
	 */
	private function delete_menu_item( \WP_Post $item, array &$lines ): void {
		if ( (int) $item->ID <= 1 || 'nav_menu_item' !== get_post_type( (int) $item->ID ) ) {
			$lines[] = 'warning=skipped menu item ' . (int) $item->ID . ' (not a nav_menu_item)';
			return;
		}
		if ( false !== wp_delete_post( (int) $item->ID, true ) ) {
			$lines[] = sprintf( 'menu_item=%d deleted (object %d)', $item->ID, (int) $item->object_id );
		}
	}
}
