<?php
/**
 * DEV ONLY (TASK-072). Checks of the Protovar importer / sync / RU flag / re-price / admin on the LOCAL site, incl. the fixture-feed
 * sync simulation (AC14) that never touches the partner: every sync here reads local fixture XML through the local-only filter
 * `vextra/protovar/feed_source`.
 *
 * Run: `wp eval-file wp-content/plugins/vextra-core/scripts/dev/check-protovar-72.php [static]`
 *   - `static`: read-only checks (code, sanitiser, imported data, terms, RU flag over HTTP); nothing is written.
 *   - default (full): + fixture sync simulation, publish gating, dump-failure abort, re-price + product override, scheduler, admin
 *     security. Takes 2 DB dumps (re-price) in VX_BACKUP_DIR.
 * Env `VXPV_FEED_DIR=<dir with ua.xml + ru.xml>` = use a cached copy of the real feeds as the fixture base (else the real feeds are
 * downloaded ONCE, read-only). Prerequisite: `wp vextra protovar import` done (the imported products are the subject; they are KEPT).
 *
 * SAFETY: `pre_http_request` blocks every request except the local site, the configured feeds (base read only) and the fake host
 * `t072.invalid` (scripted answers). Temporary products / terms / users carry the prefix `t072` and are deleted by recorded id only.
 * Changed real data (prices, stock, names, slug, lock flag, rules) is restored at the end (fixture base run + explicit restores).
 * Prints only FAIL lines, the AC8 term list and a summary; exit code 1 on any FAIL.
 *
 * @package Vextra\Core
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.DB.DirectDatabaseQuery, WordPress.WP.AlternativeFunctions

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 'wp-cli only' );
}
if ( 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'Dev scripts run only when WP_ENVIRONMENT_TYPE is "local".' );
}

use Vextra\Core\Catalog\TermPair;
use Vextra\Core\Integrations\Partners\Admin\ProductPricingFields;
use Vextra\Core\Integrations\Partners\Admin\ProtovarPage;
use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Partners\Protovar\AttributeNormalizer;
use Vextra\Core\Integrations\Partners\Protovar\CategoryMap;
use Vextra\Core\Integrations\Partners\Protovar\Counters;
use Vextra\Core\Integrations\Partners\Protovar\Feed;
use Vextra\Core\Integrations\Partners\Protovar\Importer;
use Vextra\Core\Integrations\Partners\Protovar\MetaDescription;
use Vextra\Core\Integrations\Partners\Protovar\OfferDto;
use Vextra\Core\Integrations\Partners\Protovar\ProductBuilder;
use Vextra\Core\Integrations\Partners\Protovar\Protovar;
use Vextra\Core\Integrations\Partners\Protovar\Reprice;
use Vextra\Core\Integrations\Partners\Protovar\SlugBuilder;
use Vextra\Core\Integrations\Partners\Protovar\Sync;
use Vextra\Core\Integrations\Partners\Protovar\TextSanitizer;
use Vextra\Core\Multilang\UntranslatedRu;
use Vextra\Core\Pricing\Engine;
use Vextra\Core\Pricing\Rules;
use Vextra\Core\Support\Schema;

global $wpdb;

$static = isset( $args[0] ) && 'static' === $args[0]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
$fails  = 0;
$total  = 0;
$ok     = static function ( bool $cond, string $label ) use ( &$fails, &$total ): void {
	++$total;
	if ( ! $cond ) {
		++$fails;
		echo "FAIL: $label\n";
	}
};
$pll   = \Vextra\Core\Plugin::instance()->integration( 'polylang' );
$log_t = Schema::log_table();
$log0  = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$log_t}" ); // phpcs:ignore WordPress.DB
$demo0 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_vx_demo'" );
$home  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
$src   = rtrim( (string) getenv( 'VXPV_FEED_DIR' ), '/\\' );

// ---------------------------------------------------------------- Restore registry: runs on EVERY exit (success, FAIL exit, fatal),
// so a re-run always starts from clean data (idempotent). Each closure is safe to run twice.
$restore = [];
register_shutdown_function(
	static function () use ( &$restore ): void {
		foreach ( array_reverse( $restore ) as $fn ) {
			try {
				$fn();
			} catch ( \Throwable $e ) {
				echo 'restore error: ' . $e->getMessage() . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		}
		$restore = [];
	}
);
// Self-heal residue of an aborted earlier run: the test slug suffix carries the t072 marker.
foreach ( $wpdb->get_results( "SELECT ID, post_name FROM {$wpdb->posts} WHERE post_type = 'product' AND post_name LIKE '%-t072man'" ) as $row ) {
	wp_update_post(
		[
			'ID'        => (int) $row->ID,
			'post_name' => substr( (string) $row->post_name, 0, -8 ),
		]
	);
}
$orig_breaker = get_option( 'vextra_pv_breaker', null );
$restore[]    = static function () use ( $orig_breaker ): void {
	if ( null === $orig_breaker ) {
		delete_option( 'vextra_pv_breaker' );
	} else {
		update_option( 'vextra_pv_breaker', $orig_breaker, false );
	}
	delete_transient( 'vx_core_pv_overview' );
};

// ---------------------------------------------------------------- HTTP guard.
$allow_feed = false;
$http_log   = [];
$fake       = []; // url => [code, body, headers].
add_filter(
	'pre_http_request',
	static function ( $pre, $req, $url ) use ( &$allow_feed, &$http_log, &$fake, $home ) {
		$host       = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		$http_log[] = [ $host, (int) ( $req['redirection'] ?? -1 ) ];
		if ( isset( $fake[ $url ] ) ) {
			[ $code, $body ] = $fake[ $url ];
			if ( ! empty( $req['filename'] ) ) {
				file_put_contents( $req['filename'], $body );
			}
			return [
				'headers'  => [],
				'body'     => empty( $req['filename'] ) ? $body : '',
				'response' => [
					'code'    => $code,
					'message' => '',
				],
				'cookies'  => [],
				'filename' => $req['filename'] ?? null,
			];
		}
		if ( $host === $home || '127.0.0.1' === $host || $allow_feed ) {
			return $pre; // Local site / private-IP rejection test / base feed read.
		}
		return new WP_Error( 'blocked', 'blocked by check-protovar-72' );
	},
	1,
	3
);
$preview = static function ( string $url ) use ( $home ): string {
	$h = defined( 'VX_PUBLIC_PREVIEW_TOKEN' ) && is_string( VX_PUBLIC_PREVIEW_TOKEN ) ? [ 'X-VX-Public-Preview' => VX_PUBLIC_PREVIEW_TOKEN ] : [];
	$r = wp_remote_get(
		$url,
		[
			'headers'     => $h,
			'timeout'     => 30,
			'redirection' => 0,
		]
	);
	return is_wp_error( $r ) ? '' : (string) wp_remote_retrieve_body( $r );
};

// ---------------------------------------------------------------- AC12 / AC23: static code checks.
$dir = dirname( __DIR__, 2 ) . '/src/Integrations/Partners/Protovar/';
foreach ( [ 'Importer', 'Sync', 'Reprice', 'ProductBuilder', 'Images' ] as $cls ) {
	$code = (string) file_get_contents( $dir . $cls . '.php' );
	$ok( 0 === preg_match( '/wp_delete_post|wp_trash_post|->delete\(|wp_delete_attachment/', $code ), "AC12 no delete/trash call in $cls" );
	$ok( 0 === preg_match( '/rank_math_/', $code ), "SEO no rank_math_* meta write in $cls" );
	$ok( 0 === preg_match( '/_wc_review_count|_wc_average_rating|_wc_rating_count|wp_insert_comment/', $code ), "AC11 no rating/review write in $cls" );
}
$ok( 0 === preg_match( '/wp_defer_term_counting\(\s*true/', (string) file_get_contents( $dir . 'Sync.php' ) ), 'Sync does not defer term counting (breaks Polylang pairs)' );

// ---------------------------------------------------------------- AC9: sanitiser unit checks (incl. negative fixture).
$dirty = "Купуйте на protovar.com.ua, www.site.com або https://evil.example/p?x=1. Тел. +38 (067) 123-45-67, 0671234567, mail a.b@shop.ua. Дроп-ціна, оптом, опт, Протовар, дропшипінг. Оптичний оптимальний ліхтар 18650 3000 mAh, +25...+60 °C, модель 220-240 В <script>alert(1)</script><img src=x onerror=1>";
$clean = TextSanitizer::plain( $dirty );
foreach ( [ 'http', 'www.', 'protovar', 'Протовар', '@', '067', 'Дроп', 'дроп', 'оптом', 'script', 'img' ] as $n ) {
	$ok( false === mb_stripos( $clean, $n ), "AC9 sanitiser strips «{$n}»" );
}
foreach ( [ 'Оптичний', 'оптимальний', '18650 3000 mAh', '+25...+60', '220-240 В' ] as $n ) {
	$ok( false !== mb_strpos( $clean, $n ), "AC9 sanitiser keeps «{$n}» (negative fixture)" );
}
$ok( 'Ліхтар кемпінговий HB-9699' === TextSanitizer::name( 'ЛІХТАР КЕМПІНГОВИЙ ДРОП HB-9699 http://x.y' ), 'AC9 name: supplier word / URL stripped, ALL CAPS -> sentence case, model code kept' );
$html = TextSanitizer::description_html( "Рядок 1\n\nРядок <b>2</b> <img src=x>" );
$ok( false === strpos( $html, '<img' ) && false === strpos( $html, '<b>' ) && false !== strpos( $html, '<p>' ), 'AC9 description = escaped paragraphs, no remote HTML' );
$cl = AttributeNormalizer::classify(
	[
		[ 'Колір', 'Белый, Черный' ],
		[ 'Колір', 'чорний' ],
		[ 'Матеріал', 'Полиэстер' ],
		[ 'Об\'єм, мл', '200' ],
		[ 'Гарантія', '14 днів' ],
		[ 'Постачальник', 'X' ],
		[ 'Вага в упаковці, кг', '0,35' ],
		[ 'Країна-виробник товару', '-' ],
	]
);
$ok( [ 'Білий', 'Чорний' ] === array_column( $cl['global']['color'] ?? [], 0 ), 'AC8 colour split + RU->UA synonyms + dedupe (Белый, Черный, чорний -> Білий, Чорний)' );
$ok( 'Чёрный' === ( $cl['global']['color'][1][1] ?? '' ) && 'Поліестер' === ( $cl['global']['material'][0][0] ?? '' ), 'AC8 RU twin names from the dictionary' );
$ok( '200 мл' === ( $cl['global']['volume'][0][0] ?? '' ) && ! isset( $cl['global']['country'] ), 'AC8 volume unit, `-` dropped' );
$ok( array() === $cl['local'] && 0.35 === ( $cl['package']['weight'] ?? 0 ), 'AC10 Гарантія/Постачальник excluded, package weight -> Woo field' );
$ok( count( AttributeNormalizer::globals() ) <= 6, 'AC8 at most 6 global attributes' );
// SEO round 2: colour words per language, brand aliases, RU attribute labels.
$ok( 'Ліхтар з адаптером рожевий, Чорний' === AttributeNormalizer::fix_colour_words( 'Ліхтар з адаптером рожевый, Черный', 'uk' ) && 'Фонарь чёрный, Белый' === AttributeNormalizer::fix_colour_words( 'Фонарь чорний, Білий', 'ru' ), 'SEO2 colour words normalised per language in names' );
$ok( 'SNT' === AttributeNormalizer::brand( 'S&T' ) && 'Elisey' === AttributeNormalizer::brand( 'Elisey' ), 'SEO2 brand alias S&T -> SNT' );
foreach ( AttributeNormalizer::globals() as $def ) {
	$ok( $def['label'] === $def['label_ru'] || $def['label_ru'] === $pll->translate_string( (string) $def['label'], 'ru' ), "SEO2 RU label of «{$def['label']}» = «{$def['label_ru']}»" );
}

// ---------------------------------------------------------------- Imported data (AC4-AC6, AC9-AC11).
$imp   = new Importer();
$index = $imp->index( true );
$map   = CategoryMap::importable();
$ok( count( $index ) >= 30, 'AC3 imported offers present (' . count( $index ) . ')' );
$rules = Rules::load();
$slugs = [];
$descs = [];
$spot  = 0;
foreach ( $index as $offer => [ $id, $status ] ) {
	if ( 'trash' === $status || 1 === preg_match( '/^t0\d\d/i', (string) get_the_title( $id ) ) || 1 === preg_match( '/^t0\d\d/i', (string) get_post_field( 'post_name', $id ) ) ) {
		continue; // Test fixtures of earlier tasks (t072, t080qa ...) are not catalogue data.
	}
	$p  = wc_get_product( $id );
	if ( ! $p instanceof WC_Product_Simple ) {
		continue; // Variable parents / variations (TASK-081) have their own checks (check-protovar-8x).
	}
	$ru = (int) $pll->translate_post( $id, 'ru' );
	$t  = $ru > 0 ? wc_get_product( $ru ) : null;
	$l  = "#$id";
	$ok( $p instanceof WC_Product_Simple && 'PV-' . $offer === $p->get_sku() && 'protovar' === $p->get_meta( '_vx_partner' ), "AC4 $l simple, SKU PV-<id>, _vx_partner" );
	$cats = $p->get_category_ids();
	$ok( 1 === count( $cats ) && in_array( (int) $cats[0], $map, true ), "AC4 $l one product_cat = mapped term" );
	foreach ( [ '_vx_partner_sku', '_vx_drop_price', '_vx_drop_price_at', '_vx_group_hint', '_vx_stock_synced_at' ] as $k ) {
		$ok( '' !== (string) $p->get_meta( $k ) || '_vx_partner_sku' === $k, "AC4 $l meta $k" );
	}
	$ok( 'feed' === $p->get_meta( '_vx_desc_source' ) && '' === (string) $p->get_meta( '_vx_ru_untranslated' ), "AC4 $l desc source feed, UA not flagged" );
	$len = mb_strlen( trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $p->get_description() ) ) ) );
	$ok( ( $len < 150 ) === ( '1' === (string) $p->get_meta( '_vx_thin' ) ), "AC4 $l _vx_thin iff description < 150 chars ($len)" );
	$drop = (float) $p->get_meta( '_vx_drop_price' );
	$want = Engine::price( $drop, $id, $rules );
	$ok( ! is_wp_error( $want ) && (string) $want['price'] === $p->get_regular_price() && 9 === (int) $p->get_regular_price() % 10 && (float) $p->get_regular_price() >= $drop + 1, "AC4 $l price = Engine, ends in 9, >= drop + 1" );
	$spot += $drop < 200 ? 1 : 0;
	// Slugs.
	$s = $p->get_slug();
	$ok( 1 === preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $s ) && strlen( $s ) <= SlugBuilder::MAX + 5 && ! str_starts_with( $s, 'pv-' ) && false === strpos( $s, (string) $offer ), "AC5 $l slug latin, <= SlugBuilder::MAX (+ WP suffix), no pv-/id ($s)" );
	$slugs[ $s ] = ( $slugs[ $s ] ?? 0 ) + 1;
	// Images.
	$img = array_filter( array_merge( [ (int) $p->get_image_id() ], array_map( 'intval', $p->get_gallery_image_ids() ) ) );
	$ok( 'publish' !== $p->get_status() || array() !== $img, "AC6 $l published product has >= 1 image" );
	$n = 0;
	foreach ( $img as $aid ) {
		++$n;
		$file = wp_basename( (string) get_attached_file( $aid ) );
		$own  = (int) wp_get_post_parent_id( $aid ) === $id;
		$ok( ! $own || 1 === preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*-' . $n . '(-\d+)?\.(webp|jpe?g|png)$/', $file ), "AC6 $l file name <latin slug at import time>-<n> ($file; a later reslug keeps the old file names)" );
		$alt = (string) get_post_meta( $aid, '_wp_attachment_image_alt', true );
		$ok( ! $own || $alt === ( 1 === $n ? $p->get_name() : $p->get_name() . ' – фото ' . $n ), "AC6 $l alt pattern #$n" );
		$meta = wp_get_attachment_metadata( $aid );
		$ok( is_array( $meta ) && ! empty( $meta['width'] ) && ! empty( $meta['height'] ), "AC6 $l attachment width/height" );
	}
	// Sanitised text.
	$txt = wp_strip_all_tags( $p->get_description() );
	foreach ( $p->get_attributes() as $a ) {
		if ( ! $a->is_taxonomy() ) {
			$txt .= ' ' . $a->get_name() . ' ' . implode( ' ', $a->get_options() );
			$ok( 0 === preg_match( '/гарант|дроп|постачальник/iu', $a->get_name() ), "AC10 $l excluded param absent ({$a->get_name()})" );
		}
	}
	$ok( 0 === preg_match( '~https?://|www\.|[\w.+-]+@[\w-]+\.\w|protovar|протовар|(?<![\p{L}])дроп~iu', $txt ) && false === strpos( $p->get_description(), '<img' ), "AC9 $l description/attributes sanitised" );
	$descs[ $id ] = wp_strip_all_tags( $p->get_description() );
	// No rating writes.
	$ok( 0 === (int) $p->get_meta( '_wc_review_count' ) && 0.0 === (float) $p->get_meta( '_wc_average_rating' ) && 0 === (int) get_comments_number( $id ), "AC11 $l no rating/review data" );
	// RU twin.
	$ok( $t instanceof WC_Product && 'ru' === $pll->post_language( $ru ) && '1' === (string) $t->get_meta( '_vx_ru_untranslated' ), "AC4 $l RU twin linked + flagged" );
	if ( $t instanceof WC_Product ) {
		$ok( $t->get_sku() === $p->get_sku() && $t->get_regular_price() === $p->get_regular_price() && $t->get_stock_status() === $p->get_stock_status() && $t->get_status() === $p->get_status(), "AC4 $l RU twin SKU/price/stock/status follow UA" );
		$ok( [ TermPair::in_language( (int) $cats[0], 'ru' ) ] === array_map( 'intval', $t->get_category_ids() ), "AC4 $l RU twin category = RU twin term" );
		$ok( 1 === preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $t->get_slug() ), "AC5 $l RU slug latin" );
		foreach ( $t->get_attributes() as $a ) {
			foreach ( $a->is_taxonomy() ? $a->get_options() : [] as $tid ) {
				$ok( 'ru' === $pll->term_language( (int) $tid ), "AC8 $l RU twin uses RU terms ({$a->get_name()} $tid)" );
			}
		}
	}
}
$ok( $spot >= 1, 'AC4 spot check includes a drop < 200 UAH' );
$ok( max( array_values( $slugs ) ?: [ 1 ] ) === 1, 'AC7 no duplicate UA slugs' );
$ok( 'no' === get_option( 'woocommerce_hide_out_of_stock_items' ), 'AC15 woocommerce_hide_out_of_stock_items = no' );

// ---------------------------------------------------------------- AC8: per-taxonomy term list + duplicate check.
$norm  = static fn( string $s ): string => mb_strtolower( (string) preg_replace( '/[\s\'’ʼ`"]+/u', '', $s ), 'UTF-8' );
$taxes = [];
foreach ( $index as [ $id ] ) {
	foreach ( [ $id, (int) $pll->translate_post( $id, 'ru' ) ] as $pid ) {
		$p = $pid > 0 ? wc_get_product( $pid ) : null;
		if ( ! $p ) {
			continue;
		}
		foreach ( $p->get_attributes() as $a ) {
			if ( $a->is_taxonomy() ) {
				$taxes[ $a->get_name() ] = true;
			}
		}
	}
}
$ok( count( $taxes ) <= 6, 'AC8 imported products use <= 6 pa_* taxonomies (' . implode( ',', array_keys( $taxes ) ) . ')' );
echo "AC8 term list (name [lang, published count]):\n";
foreach ( array_keys( $taxes ) as $tax ) {
	$seen = [];
	$line = [];
	foreach ( get_terms( [ 'taxonomy' => $tax, 'hide_empty' => false, 'lang' => '' ] ) as $term ) {
		$lang = $pll->term_language( (int) $term->term_id );
		$key  = $lang . '|' . $norm( $term->name );
		$ok( ! isset( $seen[ $key ] ), "AC8 $tax no duplicate value «{$term->name}» ($lang)" );
		$seen[ $key ] = true;
		$pair         = 'uk' === $lang ? AttributeNormalizer::normalize( $term->name ) : null;
		$ok( null === $pair || $pair[0] === $term->name, "AC8 $tax UA term is in normalised form «{$term->name}»" );
		$line[] = $term->name . ' [' . $lang . ', ' . (int) $term->count . ']';
	}
	echo '  ' . $tax . ': ' . implode( '; ', $line ) . "\n";
}

// ---------------------------------------------------------------- AC13: RU flag over HTTP (GET only).
$pair_ua = 0;
foreach ( $index as [ $id, $st ] ) {
	if ( 'publish' === $st && $pll->translate_post( $id, 'ru' ) > 0 && 1 !== preg_match( '/^t0\d\d/i', (string) get_the_title( $id ) ) && '1' === (string) get_post_meta( $id, '_vx_idx', true ) ) { // TASK-079/081: a UA twin is indexable only after the text gate (`_vx_idx` = 1).
		$pair_ua = $id;
		break;
	}
}
$pair_ru = (int) $pll->translate_post( $pair_ua, 'ru' );
$u_ua    = (string) get_permalink( $pair_ua );
$u_ru    = (string) get_permalink( $pair_ru );
$alts    = static fn( string $h ): int => (int) preg_match_all( '/<link rel="alternate"[^>]*hreflang=/', $h );
$robots  = static fn( string $h ): string => preg_match( '/<meta name="robots" content="([^"]*)"/', $h, $m ) ? $m[1] : '';
$canon   = static fn( string $h ): string => preg_match( '/<link rel="canonical" href="([^"]*)"/', $h, $m ) ? $m[1] : '';
$in_map  = static function ( string $url ) use ( $preview ): bool {
	$all = '';
	for ( $i = 1; $i <= 3; $i++ ) {
		$all .= $preview( home_url( '/product-sitemap' . $i . '.xml' ) );
	}
	return false !== strpos( $all, '<loc>' . $url . '</loc>' );
};
$check_pair = static function ( bool $flag ) use ( $ok, $preview, $u_ua, $u_ru, $alts, $robots, $canon, $in_map ): void {
	$tag = $flag ? 'flag=1' : 'flag=0';
	$hu  = $preview( $u_ua );
	$hr  = $preview( $u_ru );
	$ok( '' !== $hu && '' !== $hr, "AC13 $tag both PDPs answer" );
	$ok( false !== strpos( $robots( $hu ), 'index' ) && false === strpos( $robots( $hu ), 'noindex' ), "AC13 $tag UA robots index" );
	$ok( $u_ua === $canon( $hu ), "AC13 $tag UA canonical self" );
	if ( $flag ) {
		$ok( false !== strpos( $robots( $hr ), 'noindex' ) && false !== strpos( $robots( $hr ), 'follow' ), "AC13 RU robots noindex, follow" );
		$ok( 0 === $alts( $hu ) && 0 === $alts( $hr ), 'AC13 no hreflang alternates on either twin' );
		$ok( '' === $canon( $hr ) || $u_ru === $canon( $hr ), 'AC13 RU canonical self or absent (Rank Math drops canonical on noindex)' );
		$ok( $in_map( $u_ua ) && ! $in_map( $u_ru ), 'AC13 UA in product sitemap, RU not' );
	} else {
		$ok( false === strpos( $robots( $hr ), 'noindex' ), 'AC13 flag lifted: RU robots index' );
		$ok( 3 === $alts( $hu ) && 3 === $alts( $hr ) && false !== strpos( $hr, 'hreflang="ru-UA"' ) && false !== strpos( $hr, 'hreflang="x-default"' ), 'AC13 flag lifted: hreflang uk + ru-UA + x-default on both' );
		$ok( $u_ru === $canon( $hr ), 'AC13 flag lifted: RU canonical self' );
		$ok( $in_map( $u_ru ), 'AC13 flag lifted: RU back in the sitemap' );
	}
	$ok( false !== strpos( $hu, 'href="' . $u_ru . '"' ) && false !== strpos( $hr, 'href="' . $u_ua . '"' ), "AC13 $tag switcher links to the twin (<a href>)" );
};
if ( $pair_ua > 0 && $pair_ru > 0 ) {
	$check_pair( true );
	$ok( UntranslatedRu::is_untranslated( $pair_ua ) && UntranslatedRu::is_untranslated( $pair_ru ), 'AC13 predicate is group-level' );
	if ( ! $static ) {
		$tw = wc_get_product( $pair_ru );
		$tw->update_meta_data( UntranslatedRu::META, '0' ); // Lifting = the translation is saved.
		$tw->save_meta_data();
		$check_pair( false );
		$tw->update_meta_data( UntranslatedRu::META, '1' );
		$tw->save_meta_data();
		$check_pair( true );
	}
	// Meta description (Architect resolution of the SEO BLOCK).
	$dsc = static fn( string $h ): string => preg_match( '/<meta name="description" content="([^"]*)"/', $h, $m ) ? html_entity_decode( $m[1], ENT_QUOTES, 'UTF-8' ) : '';
	$du  = $dsc( $preview( $u_ua ) );
	$dr  = $dsc( $preview( $u_ru ) );
	$ok( '' !== $du && false === mb_strpos( $descs[ $pair_ua ] ?? 'x', mb_substr( $du, 0, 40 ) ) && false !== mb_strpos( $du, 'купити' ) && false !== mb_strpos( $dr, 'купить' ), 'SEO meta description from the template, not from the feed text (UA + RU)' );
	$all = [];
	foreach ( array_slice( array_keys( $descs ), 0, 40 ) as $pid ) {
		$all[] = MetaDescription::text( wc_get_product( $pid ), 'uk' );
	}
	$ok( count( $all ) === count( array_unique( $all ) ), 'SEO meta description unique per imported product' );
}
// Demo products keep hreflang.
$demo_ids = array_map( 'intval', $wpdb->get_col( "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_vx_demo' WHERE p.post_type = 'product' AND p.post_status = 'publish' ORDER BY p.ID" ) );
$demo_n   = 0;
foreach ( $demo_ids as $did ) {
	if ( $demo_n < 3 && 'uk' === $pll->post_language( $did ) && count( $pll->translations( $did ) ) > 1 && ! UntranslatedRu::is_untranslated( $did ) ) {
		++$demo_n;
		$ok( 3 === $alts( $preview( (string) get_permalink( $did ) ) ), "AC13 translated demo product #$did keeps its hreflang set" );
	}
}
$ok( 3 === $demo_n, 'AC13 three translated demo products checked' );

if ( $static ) {
	echo "\n" . ( $total - $fails ) . "/$total checks passed (static)" . ( $fails > 0 ? ", $fails FAILED" : '' ) . "\n";
	exit( $fails > 0 ? 1 : 0 );
}

// ================================================================ FULL MODE (writes; everything restored at the end).
$cats_orig = get_option( Sync::CATS );
$restore[] = static function () use ( $cats_orig ): void {
	update_option( Sync::CATS, $cats_orig, false );
	delete_option( Sync::LOCK );
};
$tmp_dir   = trailingslashit( get_temp_dir() ) . 'vx-t072-' . wp_generate_password( 6, false );
wp_mkdir_p( $tmp_dir );
$fixture_dir = '';
add_filter(
	'vextra/protovar/feed_source',
	static function ( $path, $label ) use ( &$fixture_dir, &$src ) {
		$d = '' !== $fixture_dir ? $fixture_dir : $src;
		return '' === $d ? $path : $d . '/' . ( 'RU' === $label ? 'ru.xml' : 'ua.xml' );
	},
	10,
	2
);

// Base offers = the imported ones, read once from the (cached) real feed.
$allow_feed = '' === $src;
$feed       = new Feed();
$base       = [];
foreach ( $feed->offers() as $o ) {
	if ( isset( $index[ $o->id ] ) ) {
		$base[ $o->id ] = $o;
	}
}
$cats       = (array) $feed->categories();
// Lights category resolved by NAME (the partner renumbers ids: 188 -> 187 on 2026-12-09); falls back to 188.
$lights = array_search( 'Ліхтарі й аксесуари', $cats, true );
$lights = false === $lights ? '188' : (string) $lights;
$allow_feed = false;
$ok( count( $base ) === count( array_filter( $index, static fn( $r ) => 'trash' !== $r[1] ) ) || count( $base ) > 0, 'base feed read (' . count( $base ) . ' imported offers found)' );

// Vendor -> brand, against the feed (AC10).
foreach ( $base as $o ) {
	$bid = wp_get_object_terms( $index[ $o->id ][0], 'product_brand', [ 'fields' => 'names' ] );
	$ok( ( '' === trim( $o->vendor ) ) === ( array() === $bid ), "AC10 #{$o->id} brand iff vendor" );
}

$write = static function ( string $dir, array $offers, array $cats ): void {
	$x  = static fn( string $s ): string => htmlspecialchars( $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	$ua = '<?xml version="1.0" encoding="UTF-8"?><yml_catalog><shop><categories>';
	$ru = $ua;
	foreach ( $cats as $id => $name ) {
		$ua .= '<category id="' . (int) $id . '">' . $x( (string) $name ) . '</category>';
		$ru .= '<category id="' . (int) $id . '">' . $x( (string) $name ) . '</category>';
	}
	$ua .= '</categories><offers>';
	$ru .= '</categories><offers>';
	foreach ( $offers as $o ) {
		$body = ( $o->price > 0 ? '<price>' . $o->price . '</price>' : '' ) . '<categoryId>' . $x( $o->categoryId ) . '</categoryId>';
		foreach ( $o->pictures as $pic ) {
			$body .= '<picture>' . $x( $pic ) . '</picture>';
		}
		$body .= '<vendorCode>' . $x( $o->vendorCode ) . '</vendorCode>' . ( '' !== $o->vendor ? '<vendor>' . $x( $o->vendor ) . '</vendor>' : '' ) . '<description>' . $x( $o->description ) . '</description>';
		foreach ( $o->params as $pp ) {
			$body .= '<param name="' . $x( $pp[0] ) . '">' . $x( $pp[1] ) . '</param>';
		}
		$head = '<offer id="' . $x( $o->id ) . '" available="' . ( $o->available ? 'true' : 'false' ) . '">';
		$ua  .= $head . '<name>' . $x( $o->nameUa ) . '</name><name_ua>' . $x( $o->nameUa ) . '</name_ua>' . $body . '</offer>';
		$ru  .= $head . '<name>' . $x( $o->nameRu ) . '</name>' . $body . '</offer>';
	}
	wp_mkdir_p( $dir );
	file_put_contents( $dir . '/ua.xml', $ua . '</offers></shop></yml_catalog>' );
	file_put_contents( $dir . '/ru.xml', $ru . '</offers></shop></yml_catalog>' );
};
$with = static function ( OfferDto $o, array $c ): OfferDto {
	$v = get_object_vars( $o );
	$v = array_merge( $v, $c );
	return new OfferDto( $v['id'], $v['nameUa'], $v['nameRu'], (float) $v['price'], (bool) $v['available'], $v['categoryId'], $v['pictures'], $v['vendorCode'], $v['vendor'], $v['description'], $v['params'], (bool) $v['ruMissing'] );
};
$sync = new Sync();
$run  = static function ( string $tag, string $mode = 'sync' ) use ( $sync ) {
	$r = $sync->start( $mode, [ 'inline' => true ] );
	return is_wp_error( $r ) ? $r : (array) $r;
};
$modified = static function () use ( $wpdb, $index ): array {
	$ids = [];
	foreach ( $index as [ $id ] ) {
		$ids[] = (int) $id;
	}
	return $wpdb->get_results( 'SELECT ID, post_modified, post_name FROM ' . $wpdb->posts . ' WHERE ID IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')', OBJECT_K );
};

// ---- AC7: base fixture run = 0 changes.
$fixture_dir = $tmp_dir . '/f0';
$c_sel       = [];
foreach ( [ 151, 152, (int) $lights ] as $cid ) {
	$c_sel[ $cid ] = $cats[ $cid ] ?? ( 'Категорія ' . $cid );
}
$write( $fixture_dir, $base, $c_sel );
$m0  = $modified();
$att = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" );
$r   = $run( 'f0' );
$ok( is_array( $r ) && 'ok' === ( $r['status'] ?? '' ) && 0 === (int) ( $r['created'] ?? -1 ) && 0 === (int) ( $r['updated'] ?? -1 ) && 0 === (int) ( $r['dl'] ?? -1 ) && 0 === (int) ( $r['missing'] ?? -1 ), 'AC7 base sync: 0 creates / updates / downloads / missing' );
$ok( $m0 == $modified() && $att === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" ), 'AC7 base sync: post_modified + attachments unchanged' ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual

// ---- Pick subjects.
$ids_avail = [];
$ids_off   = [];
foreach ( $base as $o ) {
	if ( $o->available ) {
		$ids_avail[] = $o->id;
	} else {
		$ids_off[] = $o->id;
	}
}
$pick_price = '';
foreach ( $ids_avail as $oid ) {
	if ( $base[ $oid ]->price < 200 && $base[ $oid ]->price > 150 ) {
		$pick_price = $oid;
		break;
	}
}
$pick_price = '' !== $pick_price ? $pick_price : $ids_avail[0];
$rest       = array_values( array_diff( $ids_avail, [ $pick_price ] ) );
[ $o_b, $o_d, $o_e, $o_f ] = [ $rest[0], $rest[1], $rest[2], $rest[3] ];
$o_c                       = $ids_off[0] ?? '';
$pid                       = static fn( string $oid ): int => (int) $index[ $oid ][0];
$snap                      = [];
foreach ( array_filter( [ $pick_price, $o_b, $o_c, $o_d, $o_e, $o_f ] ) as $oid ) {
	$p             = wc_get_product( $pid( $oid ) );
	$snap[ $oid ]  = [
		'slug'  => $p->get_slug(),
		'name'  => $p->get_name(),
		'desc'  => $p->get_description(),
		'price' => $p->get_regular_price(),
		'stock' => $p->get_stock_status(),
	];
}
$orig_slug_e = $snap[ $o_e ]['slug'];
$manual_e    = $orig_slug_e . '-t072man';
$restore[]   = static function () use ( $pid, $o_e, $orig_slug_e ): void {
	if ( get_post_field( 'post_name', $pid( $o_e ) ) !== $orig_slug_e ) {
		wp_update_post(
			[
				'ID'        => $pid( $o_e ),
				'post_name' => $orig_slug_e,
			]
		);
	}
};
wp_update_post(
	[
		'ID'        => $pid( $o_e ),
		'post_name' => $manual_e,
	]
);
$pf = wc_get_product( $pid( $o_f ) );
$pf->update_meta_data( ProductBuilder::META_LOCK, '1' );
$pf->save_meta_data();
$restore[] = static function () use ( $pid, $o_f ): void {
	$p = wc_get_product( $pid( $o_f ) );
	if ( $p instanceof WC_Product && '' !== (string) $p->get_meta( ProductBuilder::META_LOCK ) ) {
		$p->delete_meta_data( ProductBuilder::META_LOCK );
		$p->save_meta_data();
	}
};

// ---- t072 offers (new products; pictures reuse already-imported files = no download).
$pics_ok  = $base[ $o_b ]->pictures;
$t072     = [];
$t072[]   = new OfferDto( 't072001', 't072 ЛІХТАР КЕМПІНГОВИЙ ДРОП тест https://evil.example/x', 't072 Фонарь ДРОП тест', 189.0, true, $lights, $pics_ok, 'T072-1', 't072brand', "Опис <script>alert('x')</script> Protovar дроп-ціна. Дзвоніть +380671234567 або пишіть shop@evil.example, сайт www.evil.example. Оптичний оптимальний 18650 3000 mAh.", [ [ 'Колір', 'Черный, Белый' ], [ 'Гарантія', '12 міс' ], [ 'Постачальник', 'X' ], [ 'Матеріал корпуса', 'Пластик https://evil.example' ] ] );
$t072[]   = new OfferDto( 't072002', 't072 Без ціни', 't072 Без цены', 0.0, true, $lights, $pics_ok, 'T072-2', '', 'Опис', [] );
$bad_pics = [ 'https://t072.invalid/a.php', 'https://t072.invalid/b.svg', 'http://t072.invalid/c.webp', 'https://t072.invalid/big.webp', 'https://t072.invalid/redir.webp' ];
$t072[]   = new OfferDto( 't072003', 't072 Без фото', 't072 Без фото RU', 300.0, true, $lights, $bad_pics, 'T072-3', '', 'Опис без фото', [] );
$t072[]   = new OfferDto( 't072004', 't072 Колізія назви', 't072 Коллизия', 250.0, true, '152', $pics_ok, 'T072-4', '', 'Опис', [] );
$t072[]   = new OfferDto( 't072005', 't072 Колізія назви', 't072 Коллизия', 250.0, true, '152', $pics_ok, 'T072-5', '', 'Опис', [] );
$t072[]   = new OfferDto( 't072006', 't072 Не зіставлена', 't072 Не сопоставлена', 250.0, true, '151', $pics_ok, 'T072-6', '', 'Опис', [] );
$fake     = [
	'https://t072.invalid/big.webp'   => [ 200, str_repeat( 'x', Vextra\Core\Integrations\Partners\Protovar\Images::MAX_BYTES + 100 ) ],
	'https://t072.invalid/redir.webp' => [ 301, '' ],
];

add_filter( 'vextra/protovar/image_hosts', static fn( $h ) => array_merge( (array) $h, [ 't072.invalid' ] ) ); // Fake host of the rejected-picture fixtures.
$ok( ! Vextra\Core\Integrations\Partners\Protovar\Images::url_ok( 'https://evil.example/x.webp' ) && Vextra\Core\Integrations\Partners\Protovar\Images::url_ok( 'https://protovar.com.ua/x.webp' ), 'SEC-122 picture host allow-list' );
$f1                = $base;
$f1[ $pick_price ] = $with( $base[ $pick_price ], [ 'price' => 210.0 ] );
$f1[ $o_b ]        = $with( $base[ $o_b ], [ 'available' => false ] );
if ( '' !== $o_c ) {
	$f1[ $o_c ] = $with( $base[ $o_c ], [ 'available' => true ] );
}
unset( $f1[ $o_d ] );
$f1[ $o_e ] = $with(
	$base[ $o_e ],
	[
		'nameUa'      => $base[ $o_e ]->nameUa . ' НОВА t072',
		'description' => 'Новий опис t072. ' . $base[ $o_e ]->description,
	]
);
$f1[ $o_f ] = $with(
	$base[ $o_f ],
	[
		'nameUa'      => $base[ $o_f ]->nameUa . ' НОВА t072',
		'description' => 'Новий опис t072. ' . $base[ $o_f ]->description,
	]
);
foreach ( $t072 as $o ) {
	$f1[ $o->id ] = $o;
}

// ---- AC2: failed dump aborts the import, nothing created.
$fixture_dir = $tmp_dir . '/f1';
$write( $fixture_dir, $f1, $c_sel );
$cnt_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" );
$bad_dump   = static fn() => $tmp_dir . '/missing-dir';
add_filter( 'vextra/protovar/dump_dir', $bad_dump );
$r = $run( 'dump-fail', 'import' );
remove_filter( 'vextra/protovar/dump_dir', $bad_dump );
$ok( is_wp_error( $r ) && 'vx_pv_dump_failed' === $r->get_error_code(), 'AC2 failed dump aborts the import' );
$ok( $cnt_before === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product'" ) && ! Sync::locked(), 'AC2 no product created, lock released' );

// ---- AC14: fixture run 1.
$http_log = [];
$r        = $run( 'f1' );
$ok( is_array( $r ) && 'ok' === ( $r['status'] ?? '' ), 'AC14 fixture sync 1 ok' );
$imp      = new Importer();
$idx      = $imp->index( true );
$test_ids = [];
foreach ( $idx as $oid => [ $id ] ) {
	if ( str_starts_with( (string) $oid, 't072' ) ) {
		$test_ids[ $oid ] = (int) $id;
		$ru               = (int) $pll->translate_post( (int) $id, 'ru' );
		if ( $ru > 1 ) {
			$test_ids[ $oid . '-ru' ] = $ru;
		}
	}
}
$pa = wc_get_product( $pid( $pick_price ) );
$e  = Engine::price( 210.0, $pa->get_id() );
$ok( (string) $e['price'] === $pa->get_regular_price() && '210.00' === (string) $pa->get_meta( '_vx_drop_price' ), 'AC14 price change -> new regular price via Engine (tier crossing 200)' );
$ok( wc_get_product( $pll->translate_post( $pa->get_id(), 'ru' ) )->get_regular_price() === $pa->get_regular_price(), 'AC14 RU twin price follows' );
$pb = wc_get_product( $pid( $o_b ) );
$ok( 'outofstock' === $pb->get_stock_status() && 'publish' === $pb->get_status() && $snap[ $o_b ]['slug'] === $pb->get_slug(), 'AC14 available true->false: outofstock, still published, same URL' );
if ( '' !== $o_c ) {
	$ok( 'instock' === wc_get_product( $pid( $o_c ) )->get_stock_status(), 'AC14 available false->true: instock' );
}
$pd = wc_get_product( $pid( $o_d ) );
$ok( 'outofstock' === $pd->get_stock_status() && 'publish' === $pd->get_status() && '' !== (string) $pd->get_meta( ProductBuilder::META_MISSING ), 'AC14 removed offer: outofstock + _vx_pv_missing_since, still published' );
$ok( 0 < (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$log_t} WHERE id > %d AND message LIKE %s", $log0, '%зник із фіду%' ) ), 'AC14 removed offer logged in Журнал' ); // phpcs:ignore WordPress.DB
$pe = wc_get_product( $pid( $o_e ) );
$ok( false !== strpos( $pe->get_name(), 'НОВА t072' ) && false !== strpos( $pe->get_description(), 'Новий опис t072' ) && $manual_e === $pe->get_slug(), 'AC14/AC5 unlocked content updated, manual slug kept' );
$pf = wc_get_product( $pid( $o_f ) );
$ok( $snap[ $o_f ]['name'] === $pf->get_name() && $snap[ $o_f ]['desc'] === $pf->get_description() && $snap[ $o_f ]['slug'] === $pf->get_slug(), 'AC14 locked product content unchanged' );
// AC15: out-of-stock PDP.
$h = $preview( (string) get_permalink( $pb->get_id() ) );
$ok( '' !== $h && false === strpos( $robots( $h ), 'noindex' ) && (string) get_permalink( $pb->get_id() ) === $canon( $h ), 'AC15 outofstock PDP 200, index, canonical unchanged' );
$ok( false !== mb_strpos( $h, 'Немає в наявності' ) && false !== strpos( $h, 'OutOfStock' ), 'AC15 «Немає в наявності» + JSON-LD OutOfStock' );
// New offers: gating, sanitising, brand, collision.
$n1 = isset( $test_ids['t072001'] ) ? wc_get_product( $test_ids['t072001'] ) : null;
$ok( $n1 instanceof WC_Product && 'publish' === $n1->get_status(), 'AC12 valid new offer published' );
if ( $n1 ) {
	$ok( 0 === preg_match( '~http|evil|дроп|ДРОП~iu', $n1->get_name() . $n1->get_slug() ) && 0 === preg_match( '~https?://|www\.|@|\+380|protovar|<script|дроп~iu', $n1->get_description() ), 'AC9 fixture name/description sanitised (no URL/phone/e-mail/supplier/script)' );
	$ok( false !== mb_strpos( $n1->get_description(), 'Оптичний оптимальний 18650 3000 mAh' ), 'AC9 negative fixture survives in the product' );
	$ok( [ 't072brand' ] === wp_get_object_terms( $n1->get_id(), 'product_brand', [ 'fields' => 'names' ] ), 'AC10 vendor -> product_brand' );
	$cols = wp_get_object_terms( $n1->get_id(), 'pa_color', [ 'fields' => 'names' ] );
	sort( $cols );
	$ok( [ 'Білий', 'Чорний' ] === $cols, 'AC8 fixture colours normalised to existing UA terms' );
	$names = array_map( static fn( $a ) => $a->get_name(), array_values( $n1->get_attributes() ) );
	$ok( ! in_array( 'Гарантія', $names, true ) && ! in_array( 'Постачальник', $names, true ), 'AC10 Гарантія / Постачальник not on the product' );
	$h = $preview( (string) get_permalink( $n1->get_id() ) );
	$ok( false === strpos( $h, "<script>alert('x')" ) && false === strpos( $h, 'evil.example' ), 'AC9 hostile fixture text inert on the PDP' );
}
$ok( ! isset( $test_ids['t072002'] ) && 0 < (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$log_t} WHERE id > %d AND message LIKE %s", $log0, '%t072002%немає ціни%' ) ), 'AC12/AC18 offer without price skipped + logged' ); // phpcs:ignore WordPress.DB
$n3 = isset( $test_ids['t072003'] ) ? wc_get_product( $test_ids['t072003'] ) : null;
$ok( $n3 instanceof WC_Product && 'draft' === $n3->get_status() && '' !== (string) $n3->get_meta( ProductBuilder::META_DRAFT ), 'AC6/AC12 offer without a valid picture -> draft with reason' );
$ok( isset( $test_ids['t072003-ru'] ) && 'draft' === get_post_status( $test_ids['t072003-ru'] ), 'SEO note: RU twin of a draft stays draft' );
$ok( 2 <= (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$log_t} WHERE id > %d AND message LIKE %s", $log0, '%t072003%Фото%' ) ), 'AC6 rejected pictures logged (php/svg/http/oversized/redirect)' ); // phpcs:ignore WordPress.DB
$redir = array_filter( $http_log, static fn( $x ) => 't072.invalid' === $x[0] );
$ok( array() !== $redir && 0 === max( array_column( $redir, 1 ) ), 'AC6 picture fetch with redirection = 0' );
$ok( ! isset( $test_ids['t072006'] ), 'AC12 offer in an unmapped category not imported' );
if ( isset( $test_ids['t072004'], $test_ids['t072005'] ) ) {
	$s4 = get_post_field( 'post_name', $test_ids['t072004'] );
	$s5 = get_post_field( 'post_name', $test_ids['t072005'] );
	$ok( $s5 === $s4 . '-2', "AC5 forced slug collision gets -2 ($s4 / $s5)" );
}

// ---- Fixture run 1 again: 0 changes (draft retry only touches the draft's pictures).
$m1 = $modified();
$r  = $run( 'f1b' );
$ok( is_array( $r ) && 0 === (int) ( $r['created'] ?? -1 ) && 0 === (int) ( $r['updated'] ?? -1 ) && 0 === (int) ( $r['missing'] ?? -1 ), 'AC14 second fixture run: 0 changes' );
$ok( $m1 == $modified(), 'AC7 second run: post_modified unchanged' ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
$ok( (int) ( $r['dl'] ?? 99 ) <= 2, 'AC7 second run: no downloads except the draft retry of the rejected pictures' );

// ---- Fixture run 2: the draft gets a valid picture -> published (UA + RU).
$f2               = $f1;
$f2['t072003']    = $with( $f1['t072003'], [ 'pictures' => $pics_ok ] );
$fixture_dir      = $tmp_dir . '/f2';
$write( $fixture_dir, $f2, $c_sel );
$run( 'f2' );
$ok( 'publish' === get_post_status( $test_ids['t072003'] ?? 0 ) && 'publish' === get_post_status( $test_ids['t072003-ru'] ?? 0 ), 'AC12 fixed draft published by the next sync (UA + RU)' );

// ---- AC16: re-price + product override.
$pre_prices = [];
foreach ( $index as [ $id ] ) {
	$pre_prices[ $id ] = wc_get_product( $id )->get_regular_price();
}
$saved_rules = get_option( Rules::OPTION, null );
$restore[]   = static function () use ( $saved_rules ): void {
	if ( null === $saved_rules ) {
		delete_option( Rules::OPTION );
	} else {
		update_option( Rules::OPTION, $saved_rules, false );
	}
};
$alt         = Rules::defaults()->to_array();
$alt['tiers'][0]['value'] = 150.0; // < 200 UAH tier: +150 instead of +120.
update_option( Rules::OPTION, $alt, false );
$st = ( new Reprice() )->run_inline();
$ok( isset( $st['finished'] ) && (int) $st['changed'] > 0, 'AC16 re-price batch ran (dump first), changed ' . (int) ( $st['changed'] ?? 0 ) );
$bad = 0;
foreach ( $index as [ $id ] ) {
	$p = wc_get_product( $id );
	$e = Engine::price( (float) $p->get_meta( '_vx_drop_price' ), $id );
	if ( (string) $e['price'] !== $p->get_regular_price() || wc_get_product( $pll->translate_post( $id, 'ru' ) )->get_regular_price() !== $p->get_regular_price() ) {
		++$bad;
	}
}
$ok( 0 === $bad, 'AC16 new prices = Engine, RU twins equal UA' );
if ( null === $saved_rules ) {
	delete_option( Rules::OPTION );
} else {
	update_option( Rules::OPTION, $saved_rules, false );
}
( new Reprice() )->run_inline();
$bad = 0;
foreach ( $pre_prices as $id => $price ) {
	$bad += wc_get_product( $id )->get_regular_price() === $price ? 0 : 1;
}
$ok( 0 === $bad, 'AC16 rules restored -> second batch restores the original prices' );
// Product override through the edit-screen handler.
wp_set_current_user( 1 );
$fields = new ProductPricingFields();
$pp     = wc_get_product( $pid( $pick_price ) );
$drop   = (float) $pp->get_meta( '_vx_drop_price' );
$try    = static function ( string $type, string $value ) use ( $fields, $pp ): WC_Product {
	$_POST['_vx_price_override_type']  = $type;
	$_POST['_vx_price_override_value'] = $value;
	$fields->save( $pp );
	unset( $_POST['_vx_price_override_type'], $_POST['_vx_price_override_value'] );
	return $pp;
};
$try( 'fixed', '50' );
$ok( (string) Engine::price( $drop, null, new Rules( [ [ 'from' => 0.0, 'to' => null, 'type' => 'fixed', 'value' => 50.0 ] ] ) )['price'] === $pp->get_regular_price() && 'fixed' === $pp->get_meta( Engine::META_TYPE ), 'AC16 fixed override re-prices immediately' );
$pp->save();
$ok( 'product' === Engine::price( $drop, $pp->get_id() )['source'], 'AC16 precedence: product override wins' );
$try( 'percent', '10' );
$ok( (string) Engine::price( $drop, null, new Rules( [ [ 'from' => 0.0, 'to' => null, 'type' => 'percent', 'value' => 10.0 ] ] ) )['price'] === $pp->get_regular_price(), 'AC16 percent override' );
$try( 'fixed', '0' );
$ok( (float) $pp->get_regular_price() >= $drop + 1 && 9 === (int) $pp->get_regular_price() % 10, 'AC16 below-floor value clamped to drop + 1 (round to 9)' );
$before = $pp->get_regular_price();
foreach ( [ [ 'fixed', '-5' ], [ 'percent', '600' ], [ 'fixed', 'abc' ], [ 'bogus', '1' ] ] as [ $ty, $va ] ) {
	$try( $ty, $va );
	$ok( $before === $pp->get_regular_price(), "AC16 invalid override rejected ($ty $va)" );
}
$try( 'none', '' );
$pp->save();
$ok( '' === (string) $pp->get_meta( Engine::META_TYPE ) && 'product' !== Engine::price( $drop, $pp->get_id() )['source'], 'AC16 override removed -> rules again' );
delete_transient( 'vx_core_pv_override_notice_1' );
wp_set_current_user( 0 );
ob_start();
$GLOBALS['product_object'] = $pp; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
$fields->fields();
$ok( '' === (string) ob_get_clean(), 'AC16 override fields hidden without edit_products' );

// ---- AC17: scheduler, lock, counters.
Sync::ensure_scheduled();
$rec = as_get_scheduled_actions(
	[
		'hook'     => Sync::HOOK,
		'args'     => [],
		'group'    => Sync::GROUP,
		'status'   => ActionScheduler_Store::STATUS_PENDING,
		'per_page' => 10,
	]
);
$ok( 1 === count( $rec ) && reset( $rec )->get_schedule() instanceof ActionScheduler_IntervalSchedule && 2 * HOUR_IN_SECONDS === (int) reset( $rec )->get_schedule()->get_recurrence(), 'AC17 exactly one recurring vextra_pv_feed_sync (2 h)' );
$a1 = Sync::enqueue_now();
$a2 = Sync::enqueue_now();
$ok( 'queued' === $a1 && 'already' === $a2, "AC17 «Оновити зараз» enqueues once ($a1/$a2)" );
as_unschedule_action( Sync::HOOK, [ 'manual' ], Sync::GROUP ); // Never let it run against the real partner here (args-matched: the recurring one stays).
add_option(
	Sync::LOCK,
	[
		'run' => 't072',
		'at'  => time(),
	],
	'',
	false
);
$ok( 'busy' === Sync::enqueue_now() && is_wp_error( $sync->start( 'sync', [ 'inline' => true ] ) ), 'AC17 lock blocks a second run' );
$ok( as_has_scheduled_action( Sync::HOOK, [], Sync::GROUP ), 'AC17 recurring sync still scheduled after the manual one was removed' );
update_option(
	Sync::LOCK,
	[
		'run' => 't072',
		'at'  => time() - 31 * MINUTE_IN_SECONDS,
	],
	false
);
$ok( ! Sync::locked(), 'AC17 stale lock (> 30 min) released' );
delete_option( Sync::LOCK );
$c   = Counters::get();
$sql = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_vx_partner_id' AND m.meta_value LIKE 'protovar:%' AND p.post_type = 'product' AND p.post_status <> 'trash'" );
$thn = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} m JOIN {$wpdb->postmeta} t ON t.post_id = m.post_id AND t.meta_key = '_vx_thin' AND t.meta_value = '1' JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_status <> 'trash' WHERE m.meta_key = '_vx_partner_id' AND m.meta_value LIKE 'protovar:%'" );
$ok( $sql === $c['imported'] && $thn === $c['thin'], 'AC17 counters match a SQL count of the meta' );

// ---- AC18: feed fetch hardening.
$fixture_dir = '';
$src_saved   = $src;
$src         = '';
$set         = static fn( $v, $n ) => 'FEED_URL' === $n ? 'http://t072.invalid/feed.xml' : ( 'FEED_URL_RU' === $n ? '' : $v );
add_filter( 'vextra/protovar/setting', $set, 99, 2 );
$http_log = [];
$res      = ( new Feed() )->categories();
$ok( is_wp_error( $res ) && 'vx_pv_feed_scheme' === $res->get_error_code() && array() === $http_log, 'AC18 http:// feed rejected without a request' );
remove_filter( 'vextra/protovar/setting', $set, 99 );
$set = static fn( $v, $n ) => 'FEED_URL' === $n ? 'https://t072.invalid/feed.xml' : ( 'FEED_URL_RU' === $n ? '' : $v );
add_filter( 'vextra/protovar/setting', $set, 99, 2 );
$fake['https://t072.invalid/feed.xml'] = [ 301, '' ];
$http_log                              = [];
$res                                   = ( new Feed() )->categories();
$ok( is_wp_error( $res ) && false !== strpos( $res->get_error_message(), '301' ) && 0 === ( $http_log[0][1] ?? -1 ), 'AC18 301 redirect = failure, redirection 0' );
remove_filter( 'vextra/protovar/setting', $set, 99 );
$set = static fn( $v, $n ) => 'FEED_URL' === $n ? 'https://127.0.0.1/feed.xml' : ( 'FEED_URL_RU' === $n ? '' : $v );
add_filter( 'vextra/protovar/setting', $set, 99, 2 );
$res = ( new Feed() )->categories();
$ok( is_wp_error( $res ), 'AC18 private IP refused by wp_safe_remote_get' );
remove_filter( 'vextra/protovar/setting', $set, 99 );
if ( 'Windows' !== PHP_OS_FAMILY ) {
	$perm = null;
	$set  = static fn( $v, $n ) => 'FEED_URL' === $n ? 'https://t072.invalid/perm.xml' : ( 'FEED_URL_RU' === $n ? '' : $v );
	add_filter( 'vextra/protovar/setting', $set, 99, 2 );
	add_filter(
		'pre_http_request',
		static function ( $pre, $req ) use ( &$perm ) {
			if ( ! empty( $req['filename'] ) && is_file( $req['filename'] ) ) {
				$perm = fileperms( $req['filename'] ) & 0777;
			}
			return $pre;
		},
		0,
		2
	);
	( new Feed() )->categories();
	remove_filter( 'vextra/protovar/setting', $set, 99 );
	$ok( 0600 === $perm, 'AC18 temp feed file 0600 while it exists' );
} else {
	echo "NOTE: AC18 0600 permission check skipped on Windows (umask/chmod are no-ops on NTFS); code path: Feed::download umask(0077)+chmod.\n";
}
$src = $src_saved;

// ---- AC19: admin-post security + escaping + secret scan.
add_filter(
	'wp_die_handler',
	static function () {
		return static function ( $message, $title = '', $a = [] ) {
			throw new RuntimeException( 'die:' . (int) ( is_array( $a ) ? ( $a['response'] ?? 0 ) : 0 ) );
		};
	}
);
add_filter(
	'wp_redirect',
	static function ( $loc ) {
		throw new RuntimeException( 'redirect:' . $loc );
	},
	-1000
);
$page = new ProtovarPage( new Protovar() );
$sub  = wp_insert_user(
	[
		'user_login' => 't072-sub-' . wp_generate_password( 5, false, false ),
		'user_pass'  => wp_generate_password(),
		'role'       => 'subscriber',
	]
);
$cus  = wp_insert_user(
	[
		'user_login' => 't072-cus-' . wp_generate_password( 5, false, false ),
		'user_pass'  => wp_generate_password(),
		'role'       => 'customer',
	]
);
$call = static function ( string $m ) use ( $page ): string {
	try {
		$page->$m();
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	}
	return 'none';
};
$handlers = [
	'handle_save_map'  => 'vextra_pv_save_map',
	'handle_import'    => 'vextra_pv_import',
	'handle_sync_now'  => 'vextra_pv_sync_now',
	'handle_reprice'   => 'vextra_pv_reprice',
];
foreach ( [ $sub, $cus ] as $uid ) {
	if ( is_wp_error( $uid ) ) {
		$ok( false, 'AC19 temp user created' );
		continue;
	}
	wp_set_current_user( (int) $uid );
	foreach ( $handlers as $m => $act ) {
		$_REQUEST['_wpnonce'] = wp_create_nonce( $act );
		$ok( 'die:403' === $call( $m ), "AC19 $m -> 403 for " . ( $uid === $sub ? 'subscriber' : 'customer' ) );
	}
}
wp_set_current_user( 1 );
foreach ( $handlers as $m => $act ) {
	unset( $_REQUEST['_wpnonce'] );
	$ok( 'die:403' === $call( $m ), "AC19 $m -> 403 without nonce" );
	$_REQUEST['_wpnonce'] = wp_create_nonce( 'vextra_pv_check' );
	$ok( 'die:403' === $call( $m ), "AC19 $m -> 403 with a foreign nonce" );
}
// Mapping handler: invalid term rejected, valid save persists.
$map_before                = get_option( CategoryMap::OPTION );
$_REQUEST['_wpnonce']      = wp_create_nonce( 'vextra_pv_save_map' );
$_POST['map']              = [ '999999' => [ 'term' => '159', 'import' => '1' ] ]; // RU term = invalid.
$res                       = $call( 'handle_save_map' );
$ok( false !== strpos( $res, 'map_invalid' ) && get_option( CategoryMap::OPTION ) === $map_before, 'AC1 RU / invalid term rejected with a notice' );
$_POST['map'] = [ '999999' => [ 'term' => '', 'import' => '1' ] ];
$ok( false !== strpos( $call( 'handle_save_map' ), 'map_invalid' ), 'AC1 import without a term rejected' );
$_POST['map'] = [ '152' => [ 'term' => '28', 'import' => '1' ] ];
$ok( false !== strpos( $call( 'handle_save_map' ), 'map_saved' ) && 28 === ( CategoryMap::all()['152']['term'] ?? 0 ), 'AC1 valid mapping saves' );
unset( $_POST['map'], $_REQUEST['_wpnonce'] );
// Hostile strings are escaped; no secret in the rendered admin.
$cats_opt = get_option( Sync::CATS );
$hostile  = '<script>alert(1)</script>"\'' . str_repeat( 'Ж', 5000 );
$tmp_cats = is_array( $cats_opt ) ? $cats_opt : [ 'at' => time(), 'cats' => [] ];
$tmp_cats['cats']['888888'] = [ $hostile, 1 ];
update_option( Sync::CATS, $tmp_cats, false );
EventLog::add( 'error', 'import', 'Hostile t072 ' . $hostile );
$out = '';
set_transient( // Огляд would call /me + /balance: the HTTP guard blocks them and the breaker would count 5 failures (test residue).
	'vx_core_pv_overview',
	[
		'name'    => 't072',
		'status'  => 'ok',
		'balance' => [],
	],
	60
);
foreach ( [ 'categories', 'products', 'log', 'overview', 'pricing' ] as $tab ) {
	$_GET['tab'] = $tab;
	ob_start();
	$page->render();
	$out .= (string) ob_get_clean();
}
unset( $_GET['tab'] );
update_option( Sync::CATS, $cats_opt, false );
$ok( false === strpos( $out, '<script>alert(1)' ), 'AC19 hostile partner/log strings escaped in Категорії / Товари / Журнал' );
$secret = 0;
foreach ( [ 'API_KEY', 'FEED_URL', 'FEED_URL_RU' ] as $k ) {
	$v = Protovar::setting( $k );
	if ( '' !== $v && ( false !== strpos( $out, $v ) || false !== strpos( $out, substr( $v, 0, 24 ) ) ) ) {
		++$secret;
	}
}
$ok( 0 === $secret, 'AC19 no secret / feed URL in the rendered admin' );
$logs = (string) $wpdb->get_var( $wpdb->prepare( "SELECT GROUP_CONCAT(CONCAT(message, ' ', COALESCE(context,'')) SEPARATOR ' ') FROM {$log_t} WHERE id > %d", $log0 ) ); // phpcs:ignore WordPress.DB
foreach ( [ 'FEED_URL', 'FEED_URL_RU', 'API_KEY' ] as $k ) {
	$v = Protovar::setting( $k );
	$ok( '' === $v || false === strpos( $logs, substr( $v, 0, 24 ) ), "AC19 no $k fragment in the log rows of this run" );
}
foreach ( [ $sub, $cus ] as $uid ) {
	$u = is_wp_error( $uid ) ? null : get_userdata( (int) $uid );
	if ( $u && (int) $uid > 1 && str_starts_with( $u->user_login, 't072-' ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( (int) $uid );
	}
}
wp_set_current_user( 0 );

// ================================================================ Restore + cleanup (recorded ids only).
wp_update_post(
	[
		'ID'        => $pid( $o_e ),
		'post_name' => $orig_slug_e,
	]
);
$pf = wc_get_product( $pid( $o_f ) );
$pf->delete_meta_data( ProductBuilder::META_LOCK );
$pf->save_meta_data();
$fixture_dir = $tmp_dir . '/f0';
$r           = $run( 'restore' ); // Base data again: price, stock, names, the removed offer returns. t072 products get "missing".
$ok( is_array( $r ) && 'ok' === ( $r['status'] ?? '' ), 'restore run ok' );
foreach ( $snap as $oid => $s ) {
	$p = wc_get_product( $pid( $oid ) );
	$ok( $s['name'] === $p->get_name() && $s['price'] === $p->get_regular_price() && $s['stock'] === $p->get_stock_status() && $s['slug'] === $p->get_slug() && '' === (string) $p->get_meta( ProductBuilder::META_MISSING ), "restore #$oid back to base data" );
}
$brand_terms = [];
foreach ( $test_ids as $key => $id ) {
	foreach ( wp_get_object_terms( $id, 'product_brand', [ 'fields' => 'ids' ] ) as $tid ) {
		$brand_terms[] = (int) $tid;
	}
}
foreach ( $test_ids as $key => $id ) {
	$p = wc_get_product( $id );
	if ( $id > 1 && $p instanceof WC_Product && 0 === stripos( $p->get_name(), 't072' ) ) {
		wp_delete_post( $id, true );
	} else {
		$ok( false, "cleanup skipped #$id (prefix assertion)" );
	}
}
foreach ( array_unique( $brand_terms ) as $tid ) {
	$t = get_term( $tid, 'product_brand' );
	if ( $tid > 1 && $t instanceof WP_Term && 0 === strpos( $t->name, 't072' ) ) {
		wp_delete_term( $tid, 'product_brand' );
	}
}
update_option( Sync::CATS, $cats_orig, false ); // Fixture runs stored only the fixture categories.
// Log rows of this run (incl. the hostile one).
$wpdb->query( $wpdb->prepare( "DELETE FROM {$log_t} WHERE id > %d", $log0 ) ); // phpcs:ignore WordPress.DB
foreach ( [ 'f0', 'f1', 'f2' ] as $d ) {
	foreach ( [ 'ua.xml', 'ru.xml' ] as $f ) {
		wp_delete_file( $tmp_dir . '/' . $d . '/' . $f );
	}
	@rmdir( $tmp_dir . '/' . $d ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
}
@rmdir( $tmp_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
$ok( $demo0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_vx_demo'" ), 'AC22 demo products untouched' );
$ok( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE 't072%' AND post_type IN ( 'product', 'attachment' )" ), 'AC22 no t072 product left, no shared picture renamed to a t072 title' );
$ok( '' !== $preview( home_url( '/' ) ) && '' !== $preview( home_url( '/ru/' ) ), 'AC22 / and /ru/ render' );

echo "\n" . ( $total - $fails ) . "/$total checks passed" . ( $fails > 0 ? ", $fails FAILED" : '' ) . "\n";
if ( $fails > 0 ) {
	exit( 1 );
}
