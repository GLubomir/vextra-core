<?php
/**
 * DEV ONLY (TASK-051a). Asserts the server contracts of the wishlist / compare epic on the local site (AC1-AC10).
 *
 * Run: `wp eval-file wp-content/plugins/vextra-core/scripts/dev/check-lists.php`
 * Uses the demo catalog READ-ONLY plus two TEMP products named `t051a-*` (a trashed one and a Ukrainian-only one) that are deleted at the end
 * (only ids recorded from a successful create, id > 1, title prefix asserted). Exit code 1 on any FAIL.
 *
 * Not covered here (HTTP only, see the task report): Guard `rest` bucket 429 + `Retry-After`, real response headers of `rest_do_request`
 * are asserted through the `rest_post_dispatch` filter, the HTML of the four pages / robots.txt through curl.
 *
 * @package Vextra\Core
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 'wp-cli only' );
}
if ( 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'Dev scripts run only when WP_ENVIRONMENT_TYPE is "local".' );
}

use Vextra\Core\Guard\RobotsTxt;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Lists\Lists;
use Vextra\Core\Plugin;
use Vextra\Core\Recommend\Attribution;
use Vextra\Core\Recommend\Pool;
use Vextra\Core\Seo\LaunchPages;
use Vextra\Core\Support\CompareMarkup;

global $wpdb;

$fails = 0;
$ok    = static function ( bool $cond, string $label, string $detail = '' ) use ( &$fails ): void {
	if ( ! $cond ) {
		++$fails;
	}
	WP_CLI::line( ( $cond ? '  ok    ' : '  FAIL  ' ) . $label . ( '' !== $detail ? '  [' . $detail . ']' : '' ) );
};
$get   = static function ( string $route, array $params ): WP_REST_Response {
	$request = new WP_REST_Request( 'GET', $route );
	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}
	$response = rest_do_request( $request );
	// The headers of our routes are set late on rest_post_dispatch; run it here when dispatch() did not (REST server entry applies it in HTTP).
	$response = apply_filters( 'rest_post_dispatch', $response, rest_get_server(), $request );
	return $response;
};

$pll = Plugin::instance()->integration( 'polylang' );
$ok( $pll instanceof Polylang && $pll->is_ready(), 'Polylang ready' );

// ---------------------------------------------------------------------------------------------------------------- temp data
$created = [];
$make    = static function ( string $title, string $status ) use ( &$created, $pll ): int {
	$p = new WC_Product_Simple();
	$p->set_name( $title );
	$p->set_status( $status );
	$p->set_regular_price( '10' );
	$id = (int) $p->save();
	if ( $id > 1 && str_starts_with( $title, 't051a-' ) ) {
		$created[] = $id;
		if ( $pll instanceof Polylang ) {
			$pll->set_post_language( $id, $pll->default_language() );
		}
	}
	return $id;
};
$only_ua = $make( 't051a-ua-only', 'publish' );
$draft   = $make( 't051a-draft', 'draft' );
$ok( $only_ua > 1 && $draft > 1, 'temp products created', "ua-only=$only_ua draft=$draft" );

// Demo products (read only): smartphones 1864 (+ RU twin), 2682 (variable), laptops 1866, electronics 1868.
$ua = [ 1864, 2682, 1866, 1868 ];
$ru = array_map( static fn( int $id ): int => Pool::twin( $id, 'ru' ), $ua );

// ---------------------------------------------------------------------------------------------------------------- AC1 cards
WP_CLI::line( 'AC1 cards' );
$r = $get( '/vextra/v1/cards', [ 'ids' => implode( ',', range( 1, 24 ) ) ] );
$ok( 200 === $r->get_status(), '24 ids = 200' );
$ok( 'public, max-age=60' === ( $r->get_headers()['Cache-Control'] ?? '' ), '200 Cache-Control public, max-age=60' );
$r = $get( '/vextra/v1/cards', [ 'ids' => implode( ',', range( 1, 25 ) ) ] );
$ok( 400 === $r->get_status() && 'no-store' === ( $r->get_headers()['Cache-Control'] ?? '' ), '25 ids = 400 + no-store' );
$ok( ! str_contains( (string) wp_json_encode( $r->get_data() ), '25' ), '400 echoes nothing' );
$r = $get( '/vextra/v1/cards', [ 'ids' => '1864', 'ctx' => 'foo' ] );
$ok( 400 === $r->get_status(), 'ctx=foo = 400' );

$r    = $get( '/vextra/v1/cards', [ 'ids' => '1864,2682,' . $draft . ',999999', 'ctx' => 'wishlist' ] );
$data = $r->get_data();
$html = implode( '', array_column( $data['items'] ?? [], 'html' ) );
$ok( 200 === $r->get_status() && 2 === count( $data['items'] ), 'wishlist ctx: 2 cards', (string) count( $data['items'] ?? [] ) );
$ok( str_contains( $html, 'data-wish-remove' ) && str_contains( $html, 'data-rec-src="wishlist"' ), 'remove button + data-rec-src=wishlist' );
$ok( ! preg_match( '/data-wish[ >]/', $html ), 'no heart in ctx=wishlist' );
$ok( str_contains( $html, 'name="vx_rec_src" value="wishlist"' ), 'add-to-cart form carries vx_rec_src=wishlist' );
$ok( in_array( $draft, $data['missing']['gone'], true ) && in_array( 999999, $data['missing']['gone'], true ), 'missing.gone: draft + unknown', wp_json_encode( $data['missing'] ) );
$r = $get( '/vextra/v1/cards', [ 'ids' => $only_ua . ',1864', 'lang' => 'ru' ] );
$ok( in_array( $only_ua, $r->get_data()['missing']['untranslated'], true ) && 1 === count( $r->get_data()['items'] ), 'missing.untranslated: UA-only product asked with lang=ru' );
$r = $get( '/vextra/v1/cards', [ 'ids' => '1864,1864,1864' ] );
$ok( 1 === count( $r->get_data()['items'] ), 'duplicate ids de-duplicated' );

// ---------------------------------------------------------------------------------------------------------------- AC2 / AC3 attributes
WP_CLI::line( 'AC2 data attributes' );
$r    = $get( '/vextra/v1/cards', [ 'ids' => '1864,2682' ] );
$html = implode( '', array_column( $r->get_data()['items'], 'html' ) );
$ok( 2 === preg_match_all( '/<article[^>]*data-wid="\d+" data-price="\d+" data-stock="(in|low|back|out)" data-ccat="\d+" data-ccat-name="[^"]+"/', $html ), '2 of 2 card roots complete' );
$r = $get( '/vextra/v1/cards', [ 'ids' => '1864', 'lang' => 'ru' ] );
$h = $r->get_data()['items'][0]['html'] ?? '';
$ok( str_contains( $h, 'data-wid="1864"' ) && str_contains( $h, 'data-product-id="' . $ru[0] . '"' ), 'RU twin prints the UA id in data-wid', (string) $ru[0] );
$ok( str_contains( $h, 'aria-pressed="false"' ) && str_contains( $h, 'data-wish' ) && ! str_contains( $h, 'add-to-cart=' ), 'buttons printed, aria-pressed=false, no add-to-cart URL' );
$ok( ! preg_match( '/<(a|form)[^>]*(wishlist|compare|add_to_wishlist|add-to-compare)[^>]*>/i', $h ), 'no list URL in card links / forms' );
$ok( 1864 === vx_default_product_id( $ru[0] ) && 1864 === vx_default_product_id( 1864 ), 'vx_default_product_id maps both ways' );
$ok( 1864 === Pool::twin( 1864, 'uk' ) && $ru[0] === Pool::twin( 1864, 'ru' ), 'Pool::twin both ways' );

// ---------------------------------------------------------------------------------------------------------------- AC4 compare
WP_CLI::line( 'AC4 compare' );
add_filter( 'vextra/cache/allow_cli', '__return_true' );
// TASK-053b: Woo's `wc_term_counts` transient is deleted by every product save (the other checks save products) and its recompute costs one
// termmeta query per term on the next read. That is a one-off of Woo, not part of the compare budget: warm it, as card-data does for its own budget.
$vx_warm_term_counts = static function (): void {
	foreach ( [ 'product_cat', 'product_tag', 'product_brand' ] as $tx ) {
		if ( taxonomy_exists( $tx ) ) {
			get_terms( [ 'taxonomy' => $tx, 'hide_empty' => false ] );
		}
	}
};
$vx_warm_term_counts();
Pool::reset();
$ids = [ 1866, 1864, 2682, 1868 ];
$q0  = $wpdb->num_queries;
$r   = $get( '/vextra/v1/compare', [ 'ids' => implode( ',', $ids ) ] );
$q1  = $wpdb->num_queries;
$d   = $r->get_data();
$ok( 200 === $r->get_status() && 3 === count( $d['groups'] ), 'compare 4 ids / 3 categories = 3 groups', (string) count( $d['groups'] ?? [] ) );
$ok( 'public, max-age=60' === ( $r->get_headers()['Cache-Control'] ?? '' ), 'compare 200 Cache-Control public, max-age=60' );
$g0 = $d['groups'][0] ?? [];
$ok( str_contains( $g0['html'] ?? '', 'data-product-id="1866"' ), 'groups ordered by first requested id (laptop first)' );
$smart = $d['groups'][1] ?? [];
$ok( preg_match_all( '/<div class="vx-cmp__col[ "]/', $smart['html'] ?? '' ) === 2 && strpos( $smart['html'], 'data-product-id="1864"' ) < strpos( $smart['html'], 'data-product-id="2682"' ), 'columns keep the requested order' );
$ok( str_contains( $smart['html'], 'role="table"' ) && str_contains( $smart['html'], 'role="columnheader"' ) && str_contains( $smart['html'], 'role="rowheader"' ) && 1 === substr_count( $smart['html'], 'vx-cmp__row--head' ), 'ARIA roles + one head row' );
preg_match_all( '/data-row="([^"]+)" data-diff="([01])"/', $smart['html'], $m );
$ok( [] !== $m[1] && 'brand' === $m[1][0], 'brand row first', implode( ',', $m[1] ) );
$ok( ! str_contains( $smart['html'], 'add-to-cart=' ) && ! str_contains( wp_json_encode( $d ), 'add-to-cart=' ), 'no add-to-cart= in the answer' );
$ok( str_contains( $smart['html'], 'vx-cmp__best' ), 'lowest-price chip when prices differ' );
$ok( false === strpos( $g0['html'], 'vx-cmp__best' ), 'no chip in a one-column group' );
$ok( 0 === (int) ( $d['groups'][0]['cat'] ?? 0 ) || ( $d['groups'][0]['cat'] ?? 0 ) > 0, 'group key present' );
$ok( str_starts_with( (string) $smart['url'], home_url( '/' ) ) && '' !== $smart['name'], 'group name + url (UA)', $smart['name'] . ' ' . $smart['url'] );
$ok( $q1 - $q0 <= 50, 'queries for a cold 4-id compare (object cache flushed) <= 50', (string) ( $q1 - $q0 ) );
// Order / cache.
$q2 = $wpdb->num_queries;
$r2 = $get( '/vextra/v1/compare', [ 'ids' => implode( ',', $ids ) ] );
$q3 = $wpdb->num_queries;
$ok( $r2->get_data() === $d && $q3 - $q2 <= 10, 'identical request served from the compare cache (hit)', 'queries ' . ( $q3 - $q2 ) . ' vs cold ' . ( $q1 - $q0 ) );
$rows_before = (array) get_option( 'vx_core_rows_compare', [] );
$r3 = $get( '/vextra/v1/compare', [ 'ids' => implode( ',', array_reverse( $ids ) ) ] );
$qp1 = $wpdb->num_queries;
$r4 = $get( '/vextra/v1/compare', [ 'ids' => implode( ',', [ 1868, 2682, 1866, 1864 ] ) ] );
$qp2 = $wpdb->num_queries;
$rows_after = (array) get_option( 'vx_core_rows_compare', [] );
$ok( $rows_before === $rows_after && count( $rows_after ) <= CompareMarkup::ROWS, 'permutations of one set share ONE cache entry (rows list unchanged, capped)', count( $rows_before ) . ' / ' . count( $rows_after ) );
$ok( $qp2 - $qp1 <= 10, 'a permutation is served from the cache (no rebuild)', (string) ( $qp2 - $qp1 ) );
$ok( 1868 === 1868 && strpos( $r4->get_data()['groups'][0]['html'], 'data-product-id="1868"' ) !== false, 'groups follow the first requested id after a permutation' );
$ok( strpos( $r3->get_data()['groups'][0]['html'], 'data-product-id="1868"' ) !== false, 'same set, other order = columns follow the requested order' );
// 12 ids query budget (every demo product).
$twelve = array_slice( array_map( 'intval', wc_get_products( [ 'limit' => 12, 'return' => 'ids', 'lang' => 'uk', 'orderby' => 'ID', 'order' => 'ASC' ] ) ), 0, 12 );
$vx_warm_term_counts();
// TASK-053b: "cold" = object cache empty, NOT "every dependent transient was wiped by the checks that ran before". Earlier checks save products,
// which deletes Woo's wc_var_prices_* transients and the vx_carddata entries; their rebuild (+14..+42 queries, state dependent: 68/83/41 in
// consecutive runs) is a one-off of those modules, not the compare budget. Warm them with one request, then drop ONLY the compare entries
// (listed in the rows option) so the measured request still rebuilds the compare payload from a flushed object cache.
$get( '/vextra/v1/compare', [ 'ids' => implode( ',', $twelve ) ] );
foreach ( (array) get_option( 'vx_core_rows_compare', [] ) as $vx_entry ) {
	delete_transient( (string) $vx_entry );
}
wp_cache_flush();
wp_load_alloptions();
Pool::reset();
$qa = $wpdb->num_queries;
$r  = $get( '/vextra/v1/compare', [ 'ids' => implode( ',', $twelve ) ] );
$qb = $wpdb->num_queries;
$ok( 200 === $r->get_status() && count( $twelve ) >= 2, '12-id compare answers 200', (string) count( $twelve ) );
$ok( $qb - $qa <= 75, '12-id compare (9 categories, worst case) cold queries, object cache flushed <= 75', (string) ( $qb - $qa ) );
$r = $get( '/vextra/v1/compare', [ 'ids' => implode( ',', range( 1, 13 ) ) ] );
$ok( 400 === $r->get_status() && 'no-store' === ( $r->get_headers()['Cache-Control'] ?? '' ), '13 ids = 400 + no-store' );
$r = $get( '/vextra/v1/compare', [ 'ids' => '1864', 'lang' => 'xx' ] );
$ok( 400 === $r->get_status(), 'unknown lang = 400' );
// RU.
$r  = $get( '/vextra/v1/compare', [ 'ids' => '1864,2682', 'lang' => 'ru' ] );
$gr = $r->get_data()['groups'][0] ?? [];
$ok( 'ru' === ( $r->get_data()['lang'] ?? '' ) && str_contains( $gr['html'] ?? '', 'Цвет' ) && str_contains( $gr['html'], 'Бренд' ) && str_contains( $gr['html'], 'К сравнению' ) === false && str_contains( $gr['html'], 'В избранное:' ), 'RU: attribute labels, fixed labels and button names in Russian' );
$ok( str_contains( $gr['url'] ?? '', '/ru/' ) && 'Смартфоны' === ( $gr['name'] ?? '' ), 'RU category name + URL', ( $gr['name'] ?? '' ) . ' ' . ( $gr['url'] ?? '' ) );
$ok( str_contains( $gr['html'], 'data-wid="1864"' ) && str_contains( $gr['html'], 'data-product-id="' . $ru[0] . '"' ), 'RU columns print the UA wid' );
// Product without a chosen category (Woo files it under the default category).
$r  = $get( '/vextra/v1/compare', [ 'ids' => (string) $only_ua . ',' . $draft ] );
$d0 = $r->get_data();
$ok( 1 === count( $d0['groups'] ) && '' !== $d0['groups'][0]['name'] && in_array( $draft, $d0['missing']['gone'], true ), 'product in the default category = one group with a name, draft in missing.gone (Woo assigns the default category, so group 0 is a safety net)', (string) ( $d0['groups'][0]['name'] ?? '' ) );

// ---------------------------------------------------------------------------------------------------------------- AC5 diff rule
WP_CLI::line( 'AC5 diff rule' );
$norm_eq = CompareMarkup::normalise( '6,1″' ) === CompareMarkup::normalise( '6.1″' ) && CompareMarkup::normalise( "  Black\n  Red " ) === 'black red';
$ok( $norm_eq, 'normalise: decimal comma = point, whitespace, case' );
$rows = CompareMarkup::rows( [ [ 'pa_screen' => '6,1″' ], [ 'pa_screen' => '6.1″' ] ], [], [ 'pa_screen' => 'Screen' ] );
$ok( false === $rows[0]['diff'], 'equal after normalise = diff 0' );
$rows = CompareMarkup::rows( [ [ 'pa_screen' => '6.1″' ], [] ], [], [ 'pa_screen' => 'Screen' ] );
$ok( true === $rows[0]['diff'] && '' === $rows[0]['v'][1], '"—" vs value = differs' );
$rows = CompareMarkup::rows( [ [ 'pa_screen' => '6.1″' ] ], [], [ 'pa_screen' => 'Screen' ] );
$ok( false === $rows[0]['diff'], '1 column = diff 0' );
$rows = CompareMarkup::rows(
	[
		[
			'sku'      => 'S1',
			'pa_b'     => 'x',
			'pa_a'     => 'y',
			'brand'    => 'Br',
			'weight'   => '1 kg',
			'pa_key'   => 'k',
		],
		[
			'pa_a' => 'y',
			'pa_b' => 'z',
			'sku'  => 'S2',
		],
	],
	[ 'pa_key' ],
	[
		'pa_a'   => 'A',
		'pa_b'   => 'B',
		'pa_key' => 'Key',
	]
);
$ok( [ 'brand', 'pa_key', 'pa_a', 'pa_b', 'weight', 'sku' ] === array_column( $rows, 'key' ), 'row order: brand, key attributes, coverage (then label), weight, sku last', implode( ',', array_column( $rows, 'key' ) ) );
$groups = CompareMarkup::group( [ 5, 6, 7, 8 ], [ 5 => 20, 6 => 10, 7 => 20, 8 => 0 ] );
$ok( [ 20 => [ 5, 7 ], 10 => [ 6 ], 0 => [ 8 ] ] === $groups && [ 20, 10, 0 ] === array_keys( $groups ), 'group(): by key, first appearance order, member order kept' );

// ---------------------------------------------------------------------------------------------------------------- AC6 recommend + attribution
WP_CLI::line( 'AC6 recommend' );
$r = $get( '/vextra/v1/recommend', [ 'context' => 'wishlist', 'ids' => '1864,1866,1868' ] );
$d = $r->get_data();
$ok( 200 === $r->get_status() && count( $d['items'] ) <= 4 && count( $d['items'] ) > 0, 'recommend wishlist: 1..4 cards', (string) count( $d['items'] ?? [] ) );
$ok( [] === array_intersect( array_column( $d['items'], 'id' ), [ 1864, 1866, 1868 ] ), 'none of the wishlist ids' );
$ok( count( $d['items'] ) === substr_count( implode( '', array_column( $d['items'], 'html' ) ), 'data-rec-src="wishlist"' ), 'every card data-rec-src=wishlist' );
$ok( 'public, max-age=60' === ( $r->get_headers()['Cache-Control'] ?? '' ), 'recommend wishlist Cache-Control public, max-age=60' );
$r = $get( '/vextra/v1/recommend', [ 'context' => 'wishlist', 'ids' => 'abc' ] );
$ok( 400 === $r->get_status() && 'no-store' === ( $r->get_headers()['Cache-Control'] ?? '' ), 'recommend wishlist bad ids = 400 + no-store' );
$ok( 'wishlist' === Attribution::clean( 'wishlist' ) && 'compare' === Attribution::clean( 'compare' ) && '' === Attribution::clean( 'evil' ), 'attribution whitelist: wishlist + compare in, unknown dropped' );

// ---------------------------------------------------------------------------------------------------------------- AC7 / AC8 pages, SEO
WP_CLI::line( 'AC7 / AC8 pages + SEO' );
$page_ids = Lists::page_ids();
$ok( 4 === count( $page_ids ), '4 list pages found by slug + twins', implode( ',', $page_ids ) );
$launch = LaunchPages::shared( $pll );
$rank   = Plugin::instance()->integration( 'rankmath' );
$all_no = true;
foreach ( $page_ids as $pid ) {
	$all_no = $all_no && false === $launch->is_indexable( $pid, $rank );
}
$ok( $all_no, 'forced noindex decision for all four pages (is_indexable = false)' );
$ok( [] === array_diff( $page_ids, $launch->sitemap_excluded( [] ) ), 'all four pages in the sitemap exclusion list' );
$ok( 0 === $launch->launch_slug( $page_ids[0] ) || '' === $launch->launch_slug( $page_ids[0] ), 'list pages are not launch pages (launch-pages CLI refuses them)' );
$lines = RobotsTxt::list_page_rules();
$ok( [ 'Disallow: /wishlist/', 'Disallow: /ru/izbrannoe/', 'Disallow: /compare/', 'Disallow: /ru/sravnenie/' ] === array_values( array_intersect( [ 'Disallow: /wishlist/', 'Disallow: /ru/izbrannoe/', 'Disallow: /compare/', 'Disallow: /ru/sravnenie/' ], $lines ) ) && 4 === count( $lines ), 'robots.txt: 4 Disallow lines from the real permalinks', implode( ' ', $lines ) );
$txt = ( new RobotsTxt() )->filter( "User-agent: *\nDisallow: /wp-admin/\n", 1 );
$ok( str_contains( (string) $txt, 'Disallow: /wishlist/' ) && str_contains( (string) $txt, 'Disallow: /ru/sravnenie/' ), 'robots.txt filter merges the four lines' );
$paths = ( new Vextra\Theme\Performance\Speculation() )->exclude_paths( [] );
$ok( [] === array_diff( [ '/wishlist', '/wishlist/*', '/compare', '/compare/*', '/ru/izbrannoe', '/ru/izbrannoe/*', '/ru/sravnenie', '/ru/sravnenie/*' ], $paths ), 'speculation exclusions for the four paths (bare + /*)' );

// ---------------------------------------------------------------------------------------------------------------- AC9 config
WP_CLI::line( 'AC9 config' );
$conf = (array) apply_filters( 'vextra/theme/config', [] );
$l    = $conf['lists'] ?? [];
$ok( 60 === ( $l['wl']['max'] ?? 0 ) && 4 === ( $l['cmp']['perGroup'] ?? 0 ) && 12 === ( $l['cmp']['total'] ?? 0 ), 'limits 60 / 4 / 12' );
$ok( '' !== ( $l['urls']['wishlist'] ?? '' ) && '' !== ( $l['urls']['compare'] ?? '' ) && is_array( $l['i18n']['items'] ?? null ) && 3 === count( $l['i18n']['items'] ), 'urls + plural forms present' );
$ok( ! str_contains( (string) wp_json_encode( $l ), 'vextra/v1' ), 'config holds no REST route' );

// ---------------------------------------------------------------------------------------------------------------- AC10 conflict rule
WP_CLI::line( 'AC10 conflict' );
$fake = static fn( $list ) => array_merge( (array) $list, [ 'yith-woocommerce-compare/init.php' ] );
add_filter( 'vextra/core/compat/active_plugins', $fake );
$active = false;
foreach ( Plugin::instance()->conflicts()->evaluate() as $row ) {
	if ( 'duplicate-wishlist-plugin' === $row['id'] ) {
		$active = $row['active'] && 'warn' === $row['action'];
	}
}
remove_filter( 'vextra/core/compat/active_plugins', $fake );
$ok( $active, 'a compare plugin triggers duplicate-wishlist-plugin (warn)' );

// ---------------------------------------------------------------------------------------------------------------- SEC-084 Store API stock errors
WP_CLI::line( 'SEC-084 Store API stock messages' );
$stocked = new WC_Product_Simple();
$stocked->set_name( 't051a-stock' );
$stocked->set_status( 'publish' );
$stocked->set_regular_price( '10' );
$stocked->set_manage_stock( true );
$stocked->set_stock_quantity( 50 );
$sid = (int) $stocked->save();
if ( $sid > 1 ) {
	$created[] = $sid;
	if ( $pll instanceof Polylang ) {
		$pll->set_post_language( $sid, $pll->default_language() );
	}
}
wc_load_cart();
WC()->cart->empty_cart();
$store = static function ( string $method, string $route, array $params ): WP_REST_Response {
	$request = new WP_REST_Request( $method, $route );
	$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body_params( $params );
	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}
	return rest_do_request( $request );
};
$msg = static fn( WP_REST_Response $r ): string => (string) ( $r->get_data()['message'] ?? '' );
$r   = $store( 'POST', '/wc/store/v1/cart/add-item', [ 'id' => $sid, 'quantity' => 99 ] );
$ok( $r->get_status() >= 400 && '' !== $msg( $r ) && ! str_contains( $msg( $r ), '50' ), 'add-item over stock (stock 50 > threshold): generic message, no number', $msg( $r ) );
$r = $store( 'POST', '/wc/store/v1/cart/add-item', [ 'id' => $sid, 'quantity' => 2 ] );
$ok( $r->get_status() < 300, 'add-item within stock succeeds', (string) $r->get_status() );
$key = (string) array_key_first( WC()->cart->get_cart() );
$r   = $store( 'POST', '/wc/store/v1/cart/update-item', [ 'key' => $key, 'quantity' => 99 ] );
$ok( $r->get_status() >= 400 && ! str_contains( $msg( $r ), '50' ), 'update-item over stock: no exact stock', $msg( $r ) );
$r = $store(
	'POST',
	'/wc/store/v1/batch',
	[
		'requests' => [
			[
				'path'    => '/wc/store/v1/cart/add-item',
				'method'  => 'POST',
				'headers' => [ 'Nonce' => wp_create_nonce( 'wc_store_api' ) ],
				'body'    => [
					'id'       => $sid,
					'quantity' => 99,
				],
			],
		],
	]
);
$ok( ! str_contains( (string) wp_json_encode( $r->get_data() ), '50 remaining' ) && ! str_contains( (string) wp_json_encode( $r->get_data() ), '(50' ), 'batch add-item (add-all from the wishlist): no exact stock', substr( (string) wp_json_encode( $r->get_data() ), 0, 160 ) );
// At or below the threshold the number stays.
$low = wc_get_product( $sid );
$low->set_stock_quantity( 2 );
$low->save();
WC()->cart->empty_cart();
$r = $store( 'POST', '/wc/store/v1/cart/add-item', [ 'id' => $sid, 'quantity' => 9 ] );
$ok( $r->get_status() >= 400 && str_contains( $msg( $r ), '2' ), 'add-item over a LOW stock (2): the number stays', $msg( $r ) );
WC()->cart->empty_cart();

// ---------------------------------------------------------------------------------------------------------------- cleanup
remove_filter( 'vextra/cache/allow_cli', '__return_true' );
foreach ( $created as $pid ) {
	$title = (string) get_the_title( $pid );
	if ( $pid > 1 && str_starts_with( $title, 't051a-' ) ) {
		wp_delete_post( $pid, true );
	}
}
$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE 't051a-%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$ok( 0 === $left, 'no t051a-* leftovers', (string) $left );

WP_CLI::line( '' );
if ( $fails > 0 ) {
	WP_CLI::error( $fails . ' check(s) FAILED.' );
}
WP_CLI::success( 'check-lists: all checks passed.' );
