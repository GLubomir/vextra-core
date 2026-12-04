<?php
/**
 * Local-only (TASK-064): brand URLs, brand indexation, brand schema and the SEO riders, asserted against the running site.
 *
 * Run: `wp eval-file wp-content/plugins/vextra-core/scripts/dev/check-brand-seo.php`
 * Prerequisite: `scripts/dev/seed-brand-ru.php` of the theme (RU brand twins) and `wp vextra seo apply-config` (brand sitemap on).
 *
 * Pages are requested over HTTP with the public-preview header (`VX_PUBLIC_PREVIEW_TOKEN` from wp-config, no host/token in this file).
 * The indexation block temporarily sets the WP term description of ONE UA brand and its RU twin (original values recorded, restored in
 * `finally`); nothing is created or deleted. Prints PASS / FAIL rows, exit code 1 on any FAIL.
 *
 * @package Vextra\Core
 */

use Vextra\Core\Seo\BrandIndexing;
use Vextra\Core\Seo\BrandUrls;
use Vextra\Core\Seo\LowercasePaths;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 'wp-cli only' );
}
if ( 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'Dev scripts run only when WP_ENVIRONMENT_TYPE is "local".' );
}

$token = defined( 'VX_PUBLIC_PREVIEW_TOKEN' ) && is_string( VX_PUBLIC_PREVIEW_TOKEN ) ? VX_PUBLIC_PREVIEW_TOKEN : '';
$home  = untrailingslashit( home_url( '/' ) );

$rows = [];
$fail = 0;
$GLOBALS['vx_check_retries'] = 0;
$ok   = static function ( string $label, bool $cond, string $detail = '' ) use ( &$rows, &$fail ): void {
	$rows[] = sprintf( '%s  %s%s', $cond ? 'PASS' : 'FAIL', $label, '' !== $detail && ! $cond ? '  [' . $detail . ']' : '' );
	if ( ! $cond ) {
		++$fail;
	}
};

/**
 * One request, no redirect following.
 *
 * @return array{status:int,body:string,location:string}
 */
$get = static function ( string $url, array $headers = [], bool $preview = true, string $method = 'GET' ) use ( $token ): array {
	if ( $preview && '' !== $token ) {
		$headers['X-VX-Public-Preview'] = $token;
	}
	// The bot guard (ADR-007) may answer 429 on a burst: wait the advertised time and retry (max 3 tries).
	for ( $try = 0; $try < 3; $try++ ) {
		$res = wp_remote_request(
			$url,
			[
				'method'      => $method,
				'timeout'     => 30,
				'redirection' => 0,
				'headers'     => $headers,
			]
		);
		if ( is_wp_error( $res ) || 429 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			break;
		}
		++$GLOBALS['vx_check_retries'];
		sleep( min( 10, max( 1, (int) wp_remote_retrieve_header( $res, 'retry-after' ) ) ) );
	}
	if ( is_wp_error( $res ) ) {
		return [
			'status'   => 0,
			'body'     => $res->get_error_message(),
			'location' => '',
		];
	}
	return [
		'status'   => (int) wp_remote_retrieve_response_code( $res ),
		'body'     => (string) wp_remote_retrieve_body( $res ),
		'location' => (string) wp_remote_retrieve_header( $res, 'location' ),
	];
};

$robots   = static fn( string $html ): string => 1 === preg_match( '/<meta name="robots" content="([^"]*)"/i', $html, $m ) ? $m[1] : '';
$canon    = static fn( string $html ): string => 1 === preg_match( '/<link rel="canonical" href="([^"]*)"/i', $html, $m ) ? $m[1] : '';
$hreflang = static function ( string $html ): array {
	preg_match_all( '/<link rel="alternate" href="([^"]*)" hreflang="([^"]*)"/i', $html, $m, PREG_SET_ORDER );
	$out = [];
	foreach ( $m as $row ) {
		$out[ $row[2] ] = $row[1];
	}
	return $out;
};
$ld = static function ( string $html ): array {
	preg_match_all( '#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $m );
	$out = [];
	foreach ( $m[1] as $json ) {
		$d = json_decode( $json, true );
		if ( is_array( $d ) ) {
			$out[] = $d;
		}
	}
	return $out;
};
$nodes = static function ( array $scripts, string $type ): array {
	$out = [];
	foreach ( $scripts as $d ) {
		foreach ( (array) ( $d['@graph'] ?? [] ) as $n ) {
			if ( is_array( $n ) && in_array( $type, (array) ( $n['@type'] ?? [] ), true ) ) {
				$out[] = $n;
			}
		}
	}
	return $out;
};
$hrefs      = static function ( string $html ): array {
	preg_match_all( '/<a\b[^>]*\bhref="([^"]*)"/i', $html, $m );
	return $m[1];
};
$title_of   = static fn( string $html ): string => 1 === preg_match( '#<title>(.*?)</title>#s', $html, $m ) ? html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) : '';

// ---------------------------------------------------------------- brand terms (UA + RU twin)
$pairs = [];
$terms = get_terms(
	[
		'taxonomy'   => 'product_brand',
		'hide_empty' => false,
		'lang'       => '',
	]
);
foreach ( (array) $terms as $t ) {
	if ( ! $t instanceof WP_Term ) {
		continue;
	}
	if ( 'uk' === pll_get_term_language( $t->term_id ) ) {
		$ru = (int) pll_get_term( $t->term_id, 'ru' );
		if ( $ru > 0 ) {
			$pairs[ $t->slug ] = [
				'uk' => $t,
				'ru' => get_term( $ru, 'product_brand' ),
			];
		}
	}
}
$ok( 'seed: 6 brand pairs (UA + RU twin)', 6 === count( $pairs ), 'found ' . count( $pairs ) );
if ( [] === $pairs ) {
	WP_CLI::error( 'No brand pairs: run scripts/dev/seed-brand-ru.php of the theme first.' );
}

// ---------------------------------------------------------------- AC1 / AC2 / AC1b: archives
$longest = 0;
foreach ( $pairs as $slug => $pair ) {
	foreach ( [ 'uk', 'ru' ] as $lang ) {
		$term = $pair[ $lang ];
		$url  = (string) get_term_link( $term );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$r    = $get( $url );
		$ok( "$lang $slug: 200 on $path", 200 === $r['status'], (string) $r['status'] );
		$ok( "$lang $slug: path is /brand/ or /ru/brand/, ASCII only", 1 === preg_match( '#^' . ( 'ru' === $lang ? '/ru' : '' ) . '/brand/[a-z0-9-]+/$#', $path ), $path );
		$ok( "$lang $slug: h1 = term name", false !== strpos( $r['body'], '>' . $term->name . '<' ) && 1 === preg_match( '/<h1[^>]*>\s*' . preg_quote( $term->name, '/' ) . '\s*</', $r['body'] ) );
		$ok( "$lang $slug: html lang", false !== strpos( $r['body'], '<html lang="' . ( 'ru' === $lang ? 'ru-RU' : 'uk' ) . '"' ) );
		$c = $canon( $r['body'] );
		$ok( "$lang $slug: canonical absent (noindex) or self", '' === $c || $c === $url, $c );
		$bad = array_filter( $hrefs( $r['body'] ), static fn( $h ): bool => 1 === preg_match( '/[^\x00-\x7F]|%d0|%d1/i', $h ) );
		$ok( "$lang $slug: no Cyrillic href", [] === $bad, implode( ' ', array_slice( $bad, 0, 3 ) ) );
		$bare = array_filter( $hrefs( $r['body'] ), static fn( $h ): bool => 1 === preg_match( '#^(?:https?://[^/]+)?(?:/ru)?/brand/?$#', $h ) );
		$ok( "$lang $slug: no href to the bare brand base", [] === $bare );
		$crumbs = [];
		foreach ( $nodes( $ld( $r['body'] ), 'BreadcrumbList' ) as $n ) {
			foreach ( (array) $n['itemListElement'] as $it ) {
				$crumbs[] = (string) ( $it['item']['name'] ?? '' );
			}
		}
		$ok( "$lang $slug: BreadcrumbList = Home > brand", 2 === count( $crumbs ) && $crumbs[1] === $term->name, implode( ' > ', $crumbs ) );
		$title = $title_of( $r['body'] );
		$longest = max( $longest, mb_strlen( $title ) );
		$ok( "$lang $slug: title <= 60 chars", mb_strlen( $title ) <= 60 && '' !== $title, $title );
		$ok( "$lang $slug: one JSON-LD script", 1 === count( $ld( $r['body'] ) ) );
	}
}

// ---------------------------------------------------------------- AC3 redirects
$first = (string) array_key_first( $pairs );
$enc   = rawurlencode( BrandUrls::LEGACY_BASE );
$r     = $get( $home . '/' . $enc . '/' . $first . '/' );
$ok( 'legacy /бренд/<slug>/ -> single 301 /brand/<slug>/', 301 === $r['status'] && $r['location'] === $home . '/brand/' . $first . '/', $r['status'] . ' ' . $r['location'] );
$r = $get( $home . '/' . $enc . '/' . $first . '/?utm=1' );
$ok( 'legacy redirect drops the query', 301 === $r['status'] && false === strpos( $r['location'], '?' ), $r['location'] );
$r = $get( $home . '/' . $enc . '/' . $first . '/page/2/' );
$ok( 'legacy paged -> /brand/<slug>/page/2/', 301 === $r['status'] && $r['location'] === $home . '/brand/' . $first . '/page/2/', $r['location'] );
$ok( 'legacy unknown brand = 404', 404 === $get( $home . '/' . $enc . '/vxt-nope/' )['status'] );
$ok( '/brand/ = 404', 404 === $get( $home . '/brand/' )['status'] );
$ok( '/ru/brand/ = 404', 404 === $get( $home . '/ru/brand/' )['status'] );
$ok( '/ru/brand/nope/ = 404', 404 === $get( $home . '/ru/brand/vxt-nope/' )['status'] );
$ok( 'legacy_target() unit: unknown slug', '' === BrandUrls::legacy_target( '/' . $enc . '/vxt-nope/' ) );
$ok( 'legacy_target() unit: other path', '' === BrandUrls::legacy_target( '/brand/' . $first . '/' ) );

// ---------------------------------------------------------------- AC4 / AC7b: PDP brand link + JSON-LD + visible
$seen_ids = [];
foreach ( $pairs as $slug => $pair ) {
	foreach ( [ 'uk', 'ru' ] as $lang ) {
		$term = $pair[ $lang ];
		$ids  = get_posts(
			[
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'lang'           => $lang,
				'no_found_rows'  => true,
				'tax_query'      => [  // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					[
						'taxonomy' => 'product_brand',
						'field'    => 'term_id',
						'terms'    => [ $term->term_id ],
					],
				],
			]
		);
		if ( [] === $ids ) {
			$ok( "$lang $slug: has a product", false );
			continue;
		}
		$pid   = (int) $ids[0];
		$seen_ids[] = $pid;
		$r     = $get( (string) get_permalink( $pid ) );
		$brand = [];
		foreach ( $nodes( $ld( $r['body'] ), 'Product' ) as $n ) {
			$brand = (array) ( $n['brand'] ?? [] );
		}
		$ok( "$lang $slug PDP #$pid: JSON-LD brand = term name", ( $brand['@type'] ?? '' ) === 'Brand' && html_entity_decode( (string) ( $brand['name'] ?? '' ), ENT_QUOTES ) === html_entity_decode( $term->name, ENT_QUOTES ), wp_json_encode( $brand ) );
		$link = (string) get_term_link( $term );
		$ok( "$lang $slug PDP: visible brand link = own-language archive", false !== strpos( $r['body'], 'href="' . $link . '"' ), $link );
		$other = (string) get_term_link( $pair['uk' === $lang ? 'ru' : 'uk'] );
		$ok( "$lang $slug PDP: no link to the other-language brand archive", false === strpos( $r['body'], 'href="' . $other . '"' ), $other );
		$ok( "$lang $slug PDP: no Cyrillic brand href", 1 !== preg_match( '#href="[^"]*(?:%d0%b1%d1%80%d0%b5%d0%bd%d0%b4|бренд)#i', $r['body'] ) );
	}
}

// ---------------------------------------------------------------- AC7 / AC8 schema riders
$var = $get( $home . '/product/demo-pdp-variable/' );
$p   = $nodes( $ld( $var['body'] ), 'Product' );
$pg  = $nodes( $ld( $var['body'] ), 'ProductGroup' );
$top = $p[0] ?? ( $pg[0] ?? [] );
$ok( 'variable PDP: brand on the Product/ProductGroup node', ( $top['brand']['@type'] ?? '' ) === 'Brand', wp_json_encode( $top['brand'] ?? null ) );
foreach ( (array) ( $top['hasVariant'] ?? [] ) as $i => $variant ) {
	if ( ! empty( $variant['offers'] ) ) {
		$ok( "variable PDP: hasVariant[$i] carries brand", ( $variant['brand']['@type'] ?? '' ) === 'Brand' );
	}
}
$ok( 'variable PDP: category has no &gt; / &amp;', ! isset( $top['category'] ) || ( false === strpos( (string) $top['category'], '&gt;' ) && false === strpos( (string) $top['category'], '&amp;' ) ), (string) ( $top['category'] ?? '' ) );
$seller = $top['offers']['seller'] ?? [];
$org    = $nodes( $ld( $var['body'] ), 'Organization' );
$org_id = $home . '/#organization';
$ok( 'seller = {"@id": home#organization} only', [ '@id' => $org_id ] === $seller, wp_json_encode( $seller ) );
$ok( 'exactly one Organization node with that @id and a name', 1 === count( array_filter( $org, static fn( $n ): bool => ( $n['@id'] ?? '' ) === $org_id && ! empty( $n['name'] ) ) ) );

$simple = $get( $home . '/product/demo-tovar-06/' );
$sp     = $nodes( $ld( $simple['body'] ), 'Product' )[0] ?? [];
$ok( 'simple PDP: seller by @id', [ '@id' => $org_id ] === ( $sp['offers']['seller'] ?? [] ) );

// A product without a brand term has no `brand` key (recorded product, term list restored).
$nob = get_posts(
	[
		'post_type'      => 'product',
		'post_status'    => 'publish',
		'posts_per_page' => 40,
		'fields'         => 'ids',
		'lang'           => 'uk',
		'no_found_rows'  => true,
	]
);
$nobrand = 0;
foreach ( $nob as $pid ) {
	if ( ! has_term( '', 'product_brand', (int) $pid ) ) {
		$nobrand = (int) $pid;
		break;
	}
}
if ( $nobrand > 0 ) {
	$r  = $get( (string) get_permalink( $nobrand ) );
	$np = $nodes( $ld( $r['body'] ), 'Product' )[0] ?? [];
	$ok( "PDP without brand #$nobrand: no brand key", ! isset( $np['brand'] ) );
} else {
	$rows[] = 'SKIP  PDP without brand (every sampled product has a brand)';
}

$ru_home = $get( $home . '/ru/' );
$ws      = $nodes( $ld( $ru_home['body'] ), 'WebSite' )[0] ?? [];
$ok( 'RU home WebSite @id /ru/#website', ( $ws['@id'] ?? '' ) === $home . '/ru/#website', (string) ( $ws['@id'] ?? '' ) );
$ok( 'RU home SearchAction target /ru/?s=', ( $ws['potentialAction']['target'] ?? '' ) === $home . '/ru/?s={search_term_string}', (string) ( $ws['potentialAction']['target'] ?? '' ) );
$ok( 'RU home page isPartOf follows the new WebSite @id', false !== strpos( $ru_home['body'], '"isPartOf":{"@id":"' . str_replace( '/', '\/', $home . '/ru/#website' ) . '"}' ) || false !== strpos( $ru_home['body'], '"isPartOf":{"@id":"' . $home . '/ru/#website"}' ) );
$ua_home = $get( $home . '/' );
$ws_ua   = $nodes( $ld( $ua_home['body'] ), 'WebSite' )[0] ?? [];
$ok( 'UA home WebSite unchanged', ( $ws_ua['@id'] ?? '' ) === $home . '/#website' && ( $ws_ua['potentialAction']['target'] ?? '' ) === $home . '/?s={search_term_string}' );

// ---------------------------------------------------------------- AC5 / AC5b: indexation (descriptions temporarily set, restored)
$test_slug = (string) array_key_first( $pairs );
$uk_term   = $pairs[ $test_slug ]['uk'];
$ru_term   = $pairs[ $test_slug ]['ru'];
$orig      = [
	$uk_term->term_id => (string) $uk_term->description,
	$ru_term->term_id => (string) $ru_term->description,
];
$sitemap_locs = static function () use ( $get, $home ): array {
	$r = $get( $home . '/product_brand-sitemap.xml' );
	preg_match_all( '#<loc>([^<]+)</loc>#', $r['body'], $m );
	return $m[1];
};
try {
	foreach ( $orig as $id => $_ ) {
		wp_update_term( $id, 'product_brand', [ 'description' => '' ] );
	}
	$uk_url = (string) get_term_link( $uk_term );
	$ru_url = (string) get_term_link( $ru_term );
	$r      = $get( $uk_url );
	$ok( 'AC5: no description => noindex, follow', 'noindex, follow' === $robots( $r['body'] ), $robots( $r['body'] ) );
	$ok( 'AC5: no hreflang on a noindex brand', [] === $hreflang( $r['body'] ) );
	$ok( 'AC5: noindex brand absent from the sitemap', ! in_array( $uk_url, $sitemap_locs(), true ) && ! in_array( $ru_url, $sitemap_locs(), true ) );
	$noprev = $get( $uk_url, [], false );
	$ok( 'sitemap index announces no brand sitemap while no brand is indexable', false === strpos( $get( $home . '/sitemap_index.xml' )['body'], 'product_brand-sitemap.xml' ) );
	$ok( 'private site (no preview header) stays noindex', false !== strpos( $robots( $noprev['body'] ), 'noindex' ) );

	wp_update_term( $uk_term->term_id, 'product_brand', [ 'description' => 'Опис бренду для перевірки TASK-064.' ] );
	$r = $get( $uk_url );
	$ok( 'AC5: description + >= 3 products => index, follow', 0 === strpos( $robots( $r['body'] ), 'index, follow' ), $robots( $r['body'] ) );
	$ok( 'AC5: indexable brand has a self canonical', $canon( $r['body'] ) === $uk_url );
	$locs = $sitemap_locs();
	$ok( 'AC5: indexable UA brand listed in the sitemap', in_array( $uk_url, $locs, true ) );
	$ok( 'sitemap index announces the brand sitemap once a brand is indexable', false !== strpos( $get( $home . '/sitemap_index.xml' )['body'], 'product_brand-sitemap.xml' ) );
	$ok( 'AC5b: RU twin without description not listed', ! in_array( $ru_url, $locs, true ) );
	$rr = $get( $ru_url );
	$ok( 'AC5b: RU twin without description = noindex', false !== strpos( $robots( $rr['body'] ), 'noindex' ), $robots( $rr['body'] ) );
	$ok( 'AC5b: no hreflang on either member', [] === $hreflang( $r['body'] ) && [] === $hreflang( $rr['body'] ) );

	wp_update_term( $ru_term->term_id, 'product_brand', [ 'description' => 'Описание бренда для проверки TASK-064.' ] );
	$r  = $get( $uk_url );
	$rr = $get( $ru_url );
	$expect = [
		'uk'        => $uk_url,
		'ru-UA'     => $ru_url,
		'x-default' => $uk_url,
	];
	$ok( 'AC5b: both indexable => hreflang uk/ru-UA/x-default on the UA page', $expect === $hreflang( $r['body'] ), wp_json_encode( $hreflang( $r['body'] ) ) );
	$ok( 'AC5b: reciprocal set on the RU page', $expect === $hreflang( $rr['body'] ), wp_json_encode( $hreflang( $rr['body'] ) ) );
	$locs = $sitemap_locs();
	$ok( 'AC5b: both listed in the sitemap', in_array( $uk_url, $locs, true ) && in_array( $ru_url, $locs, true ) );

	$f = $get( $uk_url . '?orderby=price' );
	$ok( 'AC6: facet/sort URL = noindex, no canonical, no hreflang', 'noindex, follow' === $robots( $f['body'] ) && '' === $canon( $f['body'] ) && [] === $hreflang( $f['body'] ), $robots( $f['body'] ) );
	$f = $get( $uk_url . '?filter_brand=' . $test_slug );
	$ok( 'AC6: ?filter_brand= = noindex', 'noindex, follow' === $robots( $f['body'] ) );
	$count = (int) ( new BrandIndexing( Vextra\Core\Plugin::instance()->integration( 'rankmath' ) ) )->product_count( $uk_term->term_id );
	$per   = (int) apply_filters( 'loop_shop_per_page', (int) get_option( 'posts_per_page', 12 ) );
	if ( $count > $per ) {
		$p2 = $get( $uk_url . 'page/2/' );
		$ok( 'AC6: page 2 = index, self canonical', 0 === strpos( $robots( $p2['body'] ), 'index' ) && $canon( $p2['body'] ) === $uk_url . 'page/2/', $robots( $p2['body'] ) . ' ' . $canon( $p2['body'] ) );
	} else {
		$rows[] = sprintf( 'SKIP  AC6 page 2 (%s has %d products, %d per page)', $test_slug, $count, $per );
	}

	// Threshold through the filter (no code edit): in-process verdicts.
	$idx   = new BrandIndexing( Vextra\Core\Plugin::instance()->integration( 'rankmath' ) );
	$count = $idx->product_count( $uk_term->term_id );
	$ok( 'rule: min default is 3', 3 === BrandIndexing::min_products() );
	$raise = static fn(): int => $count + 1;
	add_filter( BrandIndexing::FILTER, $raise );
	$ok( 'rule: description + fewer than min products => not indexable', false === $idx->is_indexable( get_term( $uk_term->term_id, 'product_brand' ) ) );
	remove_filter( BrandIndexing::FILTER, $raise );
	$lower = static fn(): int => $count;
	add_filter( BrandIndexing::FILTER, $lower );
	$ok( 'rule: threshold lowered by filter => indexable', true === $idx->is_indexable( get_term( $uk_term->term_id, 'product_brand' ) ) );
	remove_filter( BrandIndexing::FILTER, $lower );
	$zero = static fn(): int => -5;
	add_filter( BrandIndexing::FILTER, $zero );
	$ok( 'rule: min coerced to >= 1', 1 === BrandIndexing::min_products() );
	remove_filter( BrandIndexing::FILTER, $zero );
	$ok( 'rule: tag-only description is empty', false === BrandIndexing::has_description( new WP_Term( (object) [ 'description' => '<p> </p>' ] ) ) );
} finally {
	foreach ( $orig as $id => $desc ) {
		if ( $id > 1 ) {
			wp_update_term( (int) $id, 'product_brand', [ 'description' => $desc ] );
		}
	}
}

// ---------------------------------------------------------------- AC10 lowercase paths
foreach (
	[
		[ '/CATALOG/', '/catalog/' ],
		[ '/Catalog/electronics/?Orderby=Price&A=B', '/catalog/electronics/?Orderby=Price&A=B' ],
		[ '/RU/', '/ru/' ],
		[ '/RU/catalog/', '/ru/catalog/' ],
		[ '/%D0%91rand/X/', '/%D0%91rand/x/' ],
		[ '//Evil.com/X', '/evil.com/x' ],
	] as [ $in, $want ]
) {
	$t = LowercasePaths::target( $in, home_url() );
	$ok( "lowercase unit $in", $home . $want === $t, $t );
}
foreach ( [ '/catalog/', '/%D0%B1%D1%80%D0%B5%D0%BD%D0%B4/acme/', '/wp-json/Wp/V2/', '/.well-known/Acme-Challenge/Tok', '/WC-API/Gateway_X/', '/Pay/?wc-api=WC_Gateway_X', '/wp-admin/Index.php', '/wp-content/uploads/Foo.PNG', '/sitemap_index.xml', '/Sitemap.xml', '/robots.txt', '/WP-Login.php', "/a%0aX/", '/a%0DX/', '/a\\X/', '/a b/X', '' ] as $in ) {
	$ok( "lowercase unit untouched: $in", '' === LowercasePaths::target( $in, home_url() ), LowercasePaths::target( $in, home_url() ) );
}
$parts = wp_parse_url( LowercasePaths::target( '//Evil.com/X', home_url() ) );
$ok( 'lowercase Location host = site host', ( $parts['host'] ?? '' ) === wp_parse_url( home_url(), PHP_URL_HOST ) );
$r = $get( $home . '/CATALOG/' );
$ok( 'HTTP /CATALOG/ = single 301 /catalog/', 301 === $r['status'] && $r['location'] === $home . '/catalog/', $r['status'] . ' ' . $r['location'] );
$r = $get( $home . '/Catalog/electronics/?a=B' );
$ok( 'HTTP /Catalog/electronics/?a=B keeps the query', 301 === $r['status'] && $r['location'] === $home . '/catalog/electronics/?a=B', $r['location'] );
$r = $get( $home . '/RU/' );
$ok( 'HTTP /RU/ = 301 /ru/', 301 === $r['status'] && $r['location'] === $home . '/ru/', $r['location'] );
$r = $get( $home . '/RU/catalog/' );
$ok( 'HTTP /RU/catalog/ = 301 lowercase', 301 === $r['status'] && $r['location'] === $home . '/ru/catalog/', $r['location'] );
$ok( 'HTTP /catalog/ stays 200', 200 === $get( $home . '/catalog/' )['status'] );
$ok( 'HTTP /sitemap_index.xml untouched', 200 === $get( $home . '/sitemap_index.xml' )['status'] );
$ok( 'HTTP /robots.txt untouched', 200 === $get( $home . '/robots.txt' )['status'] );
$ok( 'HTTP /wp-json/ not redirected', 301 !== $get( $home . '/WP-JSON/' )['status'] );
$ok( 'HTTP POST /CATALOG/ not redirected', 301 !== $get( $home . '/CATALOG/', [], true, 'POST' )['status'] );

// ---------------------------------------------------------------- AC9 switcher + ?lang
foreach ( [ '/catalog/electronics/page/2/', '/aktsii/page/2/' ] as $path ) {
	$r = $get( $home . $path );
	if ( 404 === $r['status'] ) {
		$rows[] = "SKIP  AC9 $path (no page 2)";
		continue;
	}
	$switch = array_filter( $hrefs( $r['body'] ), static fn( $h ): bool => 1 === preg_match( '#/ru/[^"]*/page/2/$#', $h ) );
	$ok( "AC9 $path: language switcher links the RU twin of page 2", [] !== $switch );
}
$r = $get( $home . '/?lang=ru' );
$ok( 'AC9: /?lang=ru 301 target has no lang argument', 301 === $r['status'] && false === strpos( $r['location'], 'lang=' ), $r['location'] );

// ---------------------------------------------------------------- AC11 titles
$titles = [];
foreach ( [ '/?s=nordix', '/ru/?s=nordix', '/my-account/', '/my-account/orders/', '/my-account/edit-address/billing/', '/my-account/edit-account/', '/my-account/lost-password/', '/ru/my-account/', '/ru/my-account/orders/', '/ru/my-account/lost-password/' ] as $path ) {
	$r = $get( $home . $path );
	$titles[ $path ] = $title_of( $r['body'] );
	$ok( "title $path is set and not the generic page title", '' !== $titles[ $path ] && false === strpos( $titles[ $path ], 'Каталог товар' ), $titles[ $path ] );
}
$account = array_filter( $titles, static fn( $k ): bool => false !== strpos( $k, 'my-account' ), ARRAY_FILTER_USE_KEY );
$ok( 'account endpoint titles are unique per language', count( $account ) === count( array_unique( $account ) ), implode( ' | ', $account ) );
$ok( 'search titles reflect the query (UA + RU)', false !== strpos( $titles['/?s=nordix'], 'nordix' ) && false !== strpos( $titles['/ru/?s=nordix'], 'nordix' ) && $titles['/?s=nordix'] !== $titles['/ru/?s=nordix'] );
$r = $get( $home . '/?s=' . rawurlencode( '<script>alert(1)</script>' ) );
$ok( 'search title never carries a raw <', false === strpos( $title_of( $r['body'] ), '<' ) && false === strpos( $r['body'], '<title><' ), $title_of( $r['body'] ) );
$r = $get( $home . '/?s=' . rawurlencode( str_repeat( 'x', 120 ) ) );
$ok( 'search title query capped', mb_strlen( $title_of( $r['body'] ) ) <= 80, (string) mb_strlen( $title_of( $r['body'] ) ) );

// ---------------------------------------------------------------- AC12 header search select
$r  = $get( $home . '/ru/' );
$ok( 'RU search select has no "Без категорії"/"Без категории"', ! preg_match( '#<option[^>]*>\s*Без категори#u', $r['body'] ) );
$ua = $get( $home . '/' );
$ok( 'UA search select has no default category either', ! preg_match( '#<option[^>]*>\s*Без категорії#u', $ua['body'] ) );

echo implode( "\n", $rows ) . "\n";
if ( $fail > 0 ) {
	WP_CLI::error( sprintf( '%d check(s) FAILED', $fail ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', count( array_filter( $rows, static fn( $r ): bool => 0 === strpos( $r, 'PASS' ) ) ) ) );
