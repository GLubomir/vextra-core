<?php
/**
 * DEV ONLY (TASK-077). Checks of the Protovar variant grouping on the LOCAL site: pure gate checks (research examples, edges) and a
 * fixture-feed simulation that never touches the partner (local-only filter `vextra/protovar/feed_source`).
 *
 * Run: `VXPV_FEED_DIR=<dir with ua.xml + ru.xml> wp eval-file wp-content/plugins/vextra-core/scripts/dev/check-protovar-77.php [static|keep|cleanup]`
 *   - `keep`: full run, the t077 parents stay for PDP / admin checks; `cleanup` removes them later (recorded ids, option `vx_t077_ids`).
 *   - `static`: read-only (code grep, Grouper gate on the research examples + edges, decisions sanitising). Nothing is written.
 *   - default (full): + fixture sync runs in mapped category 152: clean colour group with a duplicate listing (collapse + winner),
 *     size group (`pa_rozmir`), doubtful group -> «Не групувати», simple products that become a clean group -> merge + 301 (SEO BLOCK
 *     edge: «stem» + «stem colour», parent slug = stem, no `-2`, no loop), joining / vanishing offer, availability flip (re-election),
 *     group that stops being clean, idempotent run, admin handler security, t077- order dry-run payload (variation offer id).
 * VXPV_FEED_DIR is required for the full mode: the imported base offers are read from that cached copy (the real feed is never
 * downloaded here). Pictures of the t077 offers reuse already imported files (no download).
 *
 * SAFETY: `pre_http_request` blocks every request except the local site. A DB dump is taken by the first merge (Merger::ensure_dump).
 * Test products / orders carry the prefix `t077` and are deleted by recorded id only (id > 1 + prefix asserted); their redirects are
 * removed by recorded source. Options touched (decisions, review list) are restored. Exit code 1 on any FAIL.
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

use Vextra\Core\Integrations\Partners\Admin\ProtovarPage;
use Vextra\Core\Integrations\Partners\Protovar\Feed;
use Vextra\Core\Integrations\Partners\Protovar\GroupReview;
use Vextra\Core\Integrations\Partners\Protovar\Grouper;
use Vextra\Core\Integrations\Partners\Protovar\Importer;
use Vextra\Core\Integrations\Partners\Protovar\Merger;
use Vextra\Core\Integrations\Partners\Protovar\OfferDto;
use Vextra\Core\Integrations\Partners\Protovar\OrderPayload;
use Vextra\Core\Integrations\Partners\Protovar\PreFlight;
use Vextra\Core\Integrations\Partners\Protovar\ProductBuilder;
use Vextra\Core\Integrations\Partners\Protovar\Sync;
use Vextra\Core\Integrations\Partners\Protovar\VariableBuilder;
use Vextra\Core\Pricing\Engine;
use Vextra\Core\Pricing\Rules;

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
$o = static function ( string $id, string $name, float $price, bool $av, string $cat, array $params, array $pics = [ 'https://protovar.com.ua/img/x.webp' ], string $ru = '' ): OfferDto {
	return new OfferDto( $id, $name, '' !== $ru ? $ru : $name, $price, $av, $cat, $pics, '', '', 'Опис', $params, false );
};
$pkg = [ [ 'Вага в упаковці, кг', '0,2' ], [ 'Висота в упаковці (см)', '10' ], [ 'Ширина в упаковці (см)', '10' ], [ 'Глибина в упаковці (см)', '10' ], [ 'Гарантія', '14 днів' ] ];

// ================================================================ STATIC.
foreach ( [ 'Grouper', 'VariableBuilder', 'Merger', 'GroupReview' ] as $cls ) {
	$code = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Integrations/Partners/Protovar/' . $cls . '.php' );
	$ok( 0 === preg_match( '/wp_delete_post|wp_trash_post|->delete\(|wp_delete_attachment/', $code ), "AC5 no delete/trash call in $cls" );
}
$code = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Integrations/Partners/Admin/GroupsTab.php' );
$ok( 0 === preg_match( '/wp_delete_post|wp_trash_post/', $code ), 'AC5 no delete in GroupsTab' );

// AC1 research examples (real feed data, trimmed to the params that matter).
$ex1 = [ $o( '140361992', 'Коло для плавання надувне Пончик 60см MVB-BT-6500-60 Блакитний', 183, true, '3', array_merge( [ [ 'Тип', 'Надувні кола' ], [ 'Колір', 'Блакитний' ] ], $pkg ) ), $o( '140367720', 'Коло для плавання надувне Пончик 60см MVB-BT-6500-60 Зелений', 183, true, '3', array_merge( [ [ 'Тип', 'Надувні кола' ], [ 'Колір', 'Зелений' ] ], $pkg ) ) ];
$ex2 = [ $o( '96733499', 'Форма баскетбольна дитяча NBA клуб Valle 35 BA-3836 M Чорно-помаранчевий', 459, true, '5', array_merge( [ [ 'Розмір', 'M' ], [ 'Колір', 'Чорний з жовтогарячим' ] ], $pkg ) ), $o( '97899742', 'Форма баскетбольна дитяча NBA клуб Valle 35 BA-3836 XL Чорно-помаранчевий', 459, false, '5', array_merge( [ [ 'Розмір', 'XL' ], [ 'Колір', 'Чорний з жовтогарячим' ] ], $pkg ) ) ];
$ex3 = [ $o( '109591112', 'Надувний жилет для плавання Вісімка ПВХ з морським принтом MVB-BT-6528-L Блакитний', 349, true, '3', [ [ 'Тип', 'Жилети для плавання' ], [ 'Колір', 'блакитний з морським принтом, блакитний з морським принтом' ], [ 'Ширина в упаковці (см)', '15' ], [ 'Глибина в упаковці (см)', '10' ] ] ), $o( '109591117', 'Надувний жилет для плавання Вісімка ПВХ з морським принтом MVB-BT-6528-L Рожевий', 349, true, '3', [ [ 'Тип', 'Жилети для плавання' ], [ 'Колір', 'рожевий з морським принтом, блакитний з морським принтом' ], [ 'Ширина в упаковці (см)', '10' ], [ 'Глибина в упаковці (см)', '15' ] ] ) ];
$ex5 = [ $o( '97656603', 'Пляшка для олії скляна з дозатором 550 мл (011AW-1) з принтом', 183, true, '1', [ [ 'Матеріал кришки', 'Метал' ], [ 'Об\'єм', '550 мл' ], [ 'Тип', 'Пляшка' ], [ 'Колір', 'Різнобарвний' ] ] ), $o( '97661006', 'Пляшка для олії скляна з дозатором 550 мл (011AW-2) з принтом', 183, true, '1', [ [ 'Матеріал кришки', 'Метал' ], [ 'Об\'єм', '550 мл' ], [ 'Тип', 'Пляшка' ], [ 'Колір', 'Різнобарвний' ] ] ), $o( '67192868', 'Пляшка для олії скляна з дозатором 550 мл (011AW-1) з принтом', 183, false, '1', [ [ 'Колір', 'Різнобарвний' ] ] ) ];
$ex6 = [ $o( '97713814', 'Пляшка для олії та оцту 750мл 7-581', 266, true, '1', [ [ 'Колір', 'Черный' ], [ 'Країна-виробник товару', 'Туреччина' ], [ 'Гарантія', '14 днів' ] ] ), $o( '96516607', 'Пляшка для олії та оцту 750мл 7-581', 266, false, '1', [ [ 'Колір', 'Чорний' ] ] ) ];
$ex7 = [ $o( '107579386', 'Медаль спортивна зі стрічкою двоколірна SP-Sport Плавання C-4848 Золотий', 76, true, '25', $pkg ), $o( '106416551', 'Медаль спортивна зі стрічкою двоколірна SP-Sport Плавання C-4848 Золотий', 76, false, '25', [ [ 'Матеріал', 'Метал' ], [ 'Колір', 'Золотистий' ] ] ) ];
$ex9 = [ $o( '138047361', 'Гаманець жіночий екошкіра стильний молочний (808-2)', 262, true, '69', [ [ 'Застібка', 'Кнопки' ], [ 'Колір', 'Молочний' ] ] ), $o( '137664923', 'Гаманець жіночий екошкіра стильний світлий сірий (1910-2)', 400, true, '69', [ [ 'Застібка', 'Магніти' ], [ 'Колір', 'Світлий сірий' ] ] ) ];
foreach ( [ 'ex1' => [ $ex1, 'clean' ], 'ex2' => [ $ex2, 'clean' ], 'ex3' => [ $ex3, 'clean' ], 'ex5' => [ $ex5, 'doubtful' ], 'ex6' => [ $ex6, 'doubtful' ], 'ex7' => [ $ex7, 'doubtful' ], 'ex9' => [ $ex9, 'doubtful' ] ] as $label => [ $list, $want ] ) {
	$keys = array_unique( array_map( [ Grouper::class, 'key' ], $list ) );
	$a    = Grouper::assess( $list );
	$ok( ( 'ex9' === $label || 1 === count( $keys ) ) && $want === $a['state'], "AC1 research $label = $want (got {$a['state']}: " . Grouper::reasons_text( $a['reasons'] ) . ')' );
}
$a1 = Grouper::assess( $ex1 );
$ok( 'Коло для плавання надувне Пончик 60см MVB-BT-6500-60' === $a1['stem'] && [ 'color' ] === $a1['axes'], 'AC1 ex1 stem without colour, colour axis' );
$a2 = Grouper::assess( $ex2 );
$ok( [ 'size' ] === $a2['axes'] && ! str_contains( $a2['stem'], ' M ' ) && ! str_contains( $a2['stem'], 'XL' ), 'AC1 ex2 size axis, size removed from the stem' );
$ok( str_contains( Grouper::reasons_text( Grouper::assess( $ex6 )['reasons'] ), 'дублі' ), 'AC1 ex6 Черный/Чорний = same colour -> duplicate listing' );

// Edges (pure).
$g = static fn( string $id, string $n, array $p, bool $av = true, float $pr = 100 ): OfferDto => new OfferDto( $id, $n, $n, $pr, $av, '9', [ 'https://protovar.com.ua/img/x.webp' ], '', '', 'Опис', $p, false );
$ok( 'clean' === Grouper::assess( [ $g( '1', 'Чашка кавова Ранок червона', [ [ 'Колір', 'Червоний' ] ] ), $g( '2', 'Чашка кавова Ранок чорна', [ [ 'Колір', 'Черный' ] ] ) ] )['state'], 'Edge colour only (RU spelling Черный normalised)' );
$ok( 'clean' === Grouper::assess( [ $g( '1', 'Футболка базова S', [ [ 'Розмір', 'S' ] ] ), $g( '2', 'Футболка базова 2XL', [ [ 'Розмір', '2xl' ] ] ) ] )['state'], 'Edge size only' );
$both = Grouper::assess( [ $g( '1', 'Футболка базова S чорна', [ [ 'Розмір', 'S' ], [ 'Колір', 'Чорний' ] ] ), $g( '2', 'Футболка базова M біла', [ [ 'Розмір', 'M' ], [ 'Колір', 'Білий' ] ] ) ] );
$ok( 'clean' === $both['state'] && 2 === count( $both['axes'] ), 'Edge colour + size' );
$ok( in_array( 'axis_missing:color', Grouper::assess( [ $g( '1', 'Чашка кавова Ранок червона', [ [ 'Колір', 'Червоний' ] ] ), $g( '2', 'Чашка кавова Ранок', [] ) ] )['reasons'], true ), 'Edge variation value missing on one offer -> doubtful' );
$ok( in_array( 'generic', Grouper::assess( [ $g( '1', 'Кабель червоний', [ [ 'Колір', 'Червоний' ] ] ), $g( '2', 'Кабель чорний', [ [ 'Колір', 'Чорний' ] ] ) ] )['reasons'], true ), 'SEO stem gate: one-word stem = doubtful' );
$big = [];
for ( $i = 1; $i <= 31; $i++ ) {
	$big[] = $g( (string) $i, 'Шкарпетки базові ' . ( 20 + $i ), [ [ 'Розмір', (string) ( 20 + $i ) ] ] );
}
$ok( in_array( 'too_many', Grouper::assess( $big )['reasons'], true ) && 'clean' === Grouper::assess( array_slice( $big, 0, 30 ) )['state'], 'Edge group of 30 clean, 31 refused' );
$dup = Grouper::assess( [ $g( '100', 'Чашка кавова Ранок червона', [ [ 'Колір', 'Червоний' ] ], true ), $g( '101', 'Чашка кавова Ранок червона', [ [ 'Колір', 'Червоний' ] ], false ), $g( '102', 'Чашка кавова Ранок чорна', [ [ 'Колір', 'Чорний' ] ] ) ] );
$ok( 'clean' === $dup['state'] && 2 === count( $dup['units'] ), 'AC2 duplicate listing collapses inside a clean group' );
$ok( '100' === Grouper::elect( [ '100' => true, '101' => false ] ) && '101' === Grouper::elect( [ '100' => false, '101' => false ] ) && '99' === Grouper::elect( [ '99' => true, '100' => false ] ), 'AC2 winner: available newest, else newest' );
$ok( Grouper::valid_key( md5( 'x' ) ) && ! Grouper::valid_key( 'x' ) && ! Grouper::valid_key( strtoupper( md5( 'x' ) ) ), 'Security: group key format' );
$long = str_repeat( 'Дуже довга назва товару ', 6 );
$ok( mb_strlen( Grouper::stem_ua( $g( '1', $long . ' червона', [ [ 'Колір', 'Червоний' ] ] ) ) ) >= 100, 'Edge long stem kept (slug truncated by the TASK-072 slug rule)' );

if ( $static ) {
	echo "\n" . ( $total - $fails ) . "/$total checks passed (static)" . ( $fails > 0 ? ", $fails FAILED" : '' ) . "\n";
	exit( $fails > 0 ? 1 : 0 );
}

// ================================================================ FULL MODE.
$mode  = (string) ( $args[0] ?? '' ); // '' (full, cleans up) | keep (full, test data kept for PDP / admin checks) | cleanup.
$track = static function ( string $kind, array $ids ): void {
	$all          = (array) get_option( 'vx_t077_ids', [] );
	$all[ $kind ] = array_values( array_unique( array_merge( (array) ( $all[ $kind ] ?? [] ), $ids ) ) );
	update_option( 'vx_t077_ids', $all, false );
};
$cleanup = static function (): array {
	$all  = (array) get_option( 'vx_t077_ids', [] );
	$done = [ 0, 0, 0 ];
	foreach ( (array) ( $all['orders'] ?? [] ) as $oid ) {
		$ord = wc_get_order( (int) $oid );
		if ( (int) $oid > 1 && $ord instanceof WC_Order && 0 === strpos( (string) $ord->get_billing_first_name(), 't077-' ) ) {
			$ord->delete( true );
			++$done[0];
		}
	}
	$rm = \Vextra\Core\Plugin::instance()->integration( 'rankmath' );
	foreach ( (array) ( $all['sources'] ?? [] ) as $src ) {
		foreach ( $rm->find_redirects_from( (string) $src ) as $row ) {
			$rm->delete_redirect( (int) $row['id'] ); // Only recorded t077 sources.
			++$done[1];
		}
	}
	$posts = array_map( 'intval', (array) ( $all['posts'] ?? [] ) );
	usort( $posts, static fn( int $a, int $b ): int => ( 'product_variation' === get_post_type( $b ) ) <=> ( 'product_variation' === get_post_type( $a ) ) );
	foreach ( $posts as $pid ) {
		$p = get_post( $pid );
		if ( $pid <= 1 || ! $p instanceof WP_Post ) {
			continue;
		}
		$own = 0 === stripos( $p->post_title, 't077' ) || ( 'product_variation' === $p->post_type && ( 0 === stripos( (string) get_the_title( $p->post_parent ), 't077' ) || ! get_post( $p->post_parent ) ) );
		if ( ! $own ) {
			echo "cleanup skipped #$pid (prefix assertion)\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			continue;
		}
		if ( 'attachment' === $p->post_type ) {
			wp_delete_attachment( $pid, true );
		} else {
			wp_delete_post( $pid, true );
		}
		++$done[2];
	}
	delete_option( 'vx_t077_ids' );
	return $done;
};
if ( 'cleanup' === $mode ) {
	[ $o1, $o2, $o3 ] = $cleanup();
	WP_CLI::success( "Removed: orders $o1, redirects $o2, posts $o3." );
	return;
}
$src = rtrim( (string) getenv( 'VXPV_FEED_DIR' ), '/\\' );
if ( '' === $src || ! is_file( $src . '/ua.xml' ) ) {
	WP_CLI::error( 'Full mode needs VXPV_FEED_DIR (cached copy of the feeds).' );
}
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
$home     = (string) wp_parse_url( home_url(), PHP_URL_HOST );
$http_out = 0;
add_filter(
	'pre_http_request',
	static function ( $pre, $req, $url ) use ( $home, &$http_out ) {
		$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		if ( $host === $home || '127.0.0.1' === $host ) {
			return $pre;
		}
		++$http_out;
		return new WP_Error( 'blocked', 'blocked by check-protovar-77' );
	},
	1,
	3
);
foreach ( [ GroupReview::DECISIONS, GroupReview::OPTION, Sync::CATS, Sync::STATS ] as $opt ) {
	$orig      = get_option( $opt, null );
	$restore[] = static function () use ( $opt, $orig ): void {
		null === $orig ? delete_option( $opt ) : update_option( $opt, $orig, false );
	};
}
$restore[] = static fn() => delete_option( Sync::LOCK );
$log0      = (int) $wpdb->get_var( 'SELECT COALESCE(MAX(id),0) FROM ' . \Vextra\Core\Support\Schema::log_table() );
$att0      = (int) $wpdb->get_var( "SELECT COALESCE(MAX(ID),0) FROM {$wpdb->posts}" );
$demo0     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_vx_demo'" );

$tmp = trailingslashit( get_temp_dir() ) . 'vx-t077-' . wp_generate_password( 6, false );
wp_mkdir_p( $tmp );
$fixture = '';
add_filter(
	'vextra/protovar/feed_source',
	static function ( $path, $label ) use ( &$fixture, $src ) {
		$d = '' !== $fixture ? $fixture : $src;
		return $d . '/' . ( 'RU' === $label ? 'ru.xml' : 'ua.xml' );
	},
	10,
	2
);
$imp   = new Importer();
$index = $imp->index( true );
$base  = [];
$feed0 = new Feed();
foreach ( $feed0->offers() as $of ) {
	if ( isset( $index[ $of->id ] ) ) {
		$base[ $of->id ] = $of;
	}
}
$catn = (array) $feed0->categories(); // Real names: a renamed mapped category is not imported (name guard).
$ok( count( $base ) > 0, 'base offers read from VXPV_FEED_DIR (' . count( $base ) . ')' );
$pics = [];
foreach ( $base as $b ) {
	foreach ( $b->pictures as $u ) {
		$pics[] = $u; // Already imported files: no download.
	}
}
$write = static function ( string $dir, array $offers ) use ( $catn ): void {
	$x  = static fn( string $s ): string => htmlspecialchars( $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	$ua = '<?xml version="1.0" encoding="UTF-8"?><yml_catalog><shop><categories>';
	foreach ( [ 152, 187, 188 ] as $cid ) {
		$ua .= '<category id="' . $cid . '">' . $x( (string) ( $catn[ $cid ] ?? 'Категорія ' . $cid ) ) . '</category>';
	}
	$ua .= '</categories><offers>';
	$ru = $ua;
	foreach ( $offers as $of ) {
		$body = ( $of->price > 0 ? '<price>' . $of->price . '</price>' : '' ) . '<categoryId>' . $x( $of->categoryId ) . '</categoryId>';
		foreach ( $of->pictures as $pic ) {
			$body .= '<picture>' . $x( $pic ) . '</picture>';
		}
		$body .= '<vendorCode>' . $x( $of->vendorCode ) . '</vendorCode>' . ( '' !== $of->vendor ? '<vendor>' . $x( $of->vendor ) . '</vendor>' : '' ) . '<description>' . $x( $of->description ) . '</description>';
		foreach ( $of->params as $pp ) {
			$body .= '<param name="' . $x( $pp[0] ) . '">' . $x( $pp[1] ) . '</param>';
		}
		$head = '<offer id="' . $x( $of->id ) . '" available="' . ( $of->available ? 'true' : 'false' ) . '">';
		$ua  .= $head . '<name>' . $x( $of->nameUa ) . '</name><name_ua>' . $x( $of->nameUa ) . '</name_ua>' . $body . '</offer>';
		$ru  .= $head . '<name>' . $x( $of->nameRu ) . '</name>' . $body . '</offer>';
	}
	wp_mkdir_p( $dir );
	file_put_contents( $dir . '/ua.xml', $ua . '</offers></shop></yml_catalog>' );
	file_put_contents( $dir . '/ru.xml', $ru . '</offers></shop></yml_catalog>' );
};
$with = static function ( OfferDto $of, array $c ): OfferDto {
	$v = array_merge( get_object_vars( $of ), $c );
	return new OfferDto( $v['id'], $v['nameUa'], $v['nameRu'], (float) $v['price'], (bool) $v['available'], $v['categoryId'], $v['pictures'], $v['vendorCode'], $v['vendor'], $v['description'], $v['params'], (bool) $v['ruMissing'] );
};
$sync = new Sync();
$n    = 0;
$run  = static function ( array $offers ) use ( $sync, $write, $tmp, &$fixture, &$n ) {
	$fixture = $tmp . '/f' . ( ++$n );
	$write( $fixture, $offers );
	$r = $sync->start( 'sync', [ 'inline' => true ] );
	if ( is_wp_error( $r ) && 'vx_pv_attributes_created' === $r->get_error_code() ) {
		$r = $sync->start( 'sync', [ 'inline' => true ] ); // pa_rozmir created on the first run.
	}
	return is_wp_error( $r ) ? $r : (array) $r;
};
$desc = 'Тестовий опис товару t077 для перевірки групування варіацій: достатньо довгий текст, щоб товар не був позначений як короткий опис, і без контактів.';
$id   = static fn( int $n ): string => (string) ( 907700000000 + $n );
$pa   = static fn( int $i ): array => [ $pics[ $i % max( 1, count( $pics ) ) ] ];
$mk   = static fn( int $n, string $ua, string $ru, float $price, bool $av, array $params, int $pic ) => new OfferDto( $id( $n ), $ua, $ru, $price, $av, '152', $pa( $pic ), 'T077-' . $n, '', $desc, $params, false );
$cup  = [ [ 'Матеріал', 'Кераміка' ] ];

// Run 1: clean colour group A (A2 + A3 = duplicate listing, A3 newer + unavailable), size group S, doubtful group C, simples B (doubtful).
$A1 = $mk( 1, 't077 Чашка тестова Пончик Блакитний', 't077 Чашка тестовая Пончик Голубой', 150, true, array_merge( $cup, [ [ 'Колір', 'Блакитний' ] ] ), 0 );
$A2 = $mk( 2, 't077 Чашка тестова Пончик Зелений', 't077 Чашка тестовая Пончик Зелёный', 160, true, array_merge( $cup, [ [ 'Колір', 'Зелений' ] ] ), 1 );
$A3 = $mk( 3, 't077 Чашка тестова Пончик Зелений', 't077 Чашка тестовая Пончик Зелёный', 170, false, array_merge( $cup, [ [ 'Колір', 'Зелений' ] ] ), 2 );
$S1 = $mk( 11, 't077 Футболка тестова базова M', 't077 Футболка тестовая базовая M', 300, true, [ [ 'Розмір', 'M' ] ], 3 );
$S2 = $mk( 12, 't077 Футболка тестова базова XL', 't077 Футболка тестовая базовая XL', 320, true, [ [ 'Розмір', 'XL' ] ], 4 );
$C1 = $mk( 21, 't077 Келих тестовий Ранок червоний', 't077 Бокал тестовый Утро красный', 200, true, [ [ 'Колір', 'Червоний' ], [ 'Країна-виробник товару', 'Китай' ] ], 5 );
$C2 = $mk( 22, 't077 Келих тестовий Ранок чорний', 't077 Бокал тестовый Утро черный', 200, true, [ [ 'Колір', 'Чорний' ], [ 'Країна-виробник товару', 'Польща' ] ], 6 );
$B1 = $mk( 31, 't077 Кухоль тестовий керамічний', 't077 Кружка тестовая керамическая', 120, true, array_merge( $cup, [ [ 'Колір', 'Червоний' ], [ 'Країна-виробник товару', 'Китай' ] ] ), 7 );
$B2 = $mk( 32, 't077 Кухоль тестовий керамічний синій', 't077 Кружка тестовая керамическая синяя', 125, true, array_merge( $cup, [ [ 'Колір', 'Синій' ], [ 'Країна-виробник товару', 'Польща' ] ] ), 8 );
$feed1 = $base + array_column( array_map( static fn( $x ) => [ $x->id, $x ], [ $A1, $A2, $A3, $S1, $S2, $C1, $C2, $B1, $B2 ] ), 1, 0 );

// Recorded ids (option `vx_t077_ids`, so `cleanup` mode can finish an aborted / `keep` run): products, variations, RU media copies,
// orders, redirect sources. Ids come ONLY from our own fixture offers (importer index, group keys, their twins / children).
$pll   = \Vextra\Core\Plugin::instance()->integration( 'polylang' );
$keys  = array_unique( array_map( [ Grouper::class, 'key' ], [ $A1, $S1, $B1, $C1 ] ) );
$offs  = array_map( static fn( $x ) => $x->id, [ $A1, $A2, $A3, $S1, $S2, $C1, $C2, $B1, $B2 ] );
$offs  = array_merge( $offs, [ $id( 4 ) ] );
$record = static function () use ( $offs, $keys, $pll, $att0, $track ): void {
	$ids = [];
	foreach ( ( new Importer() )->index( true ) as $oid => $row ) {
		if ( in_array( (string) $oid, $offs, true ) ) {
			$ids[] = (int) $row[0];
		}
	}
	$parents = VariableBuilder::parents();
	foreach ( $keys as $k ) {
		if ( isset( $parents[ $k ] ) ) {
			$ids[] = (int) $parents[ $k ];
		}
	}
	global $wpdb;
	foreach ( $offs as $oid ) { // Merged drafts: their offer id moved to `_vx_merged_partner_id`.
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", ProductBuilder::META_MERGED_ID, 'protovar:' . $oid ) ) as $pid ) {
			$ids[] = (int) $pid;
		}
	}
	foreach ( $ids as $pid ) {
		$ru = (int) $pll->translate_post( $pid, 'ru' );
		if ( $ru > 1 && $ru !== $pid ) {
			$ids[] = $ru;
		}
	}
	$all = [];
	foreach ( array_unique( $ids ) as $pid ) {
		$all[] = $pid;
		$p     = wc_get_product( $pid );
		if ( $p instanceof WC_Product_Variable ) {
			foreach ( $p->get_children() as $c ) {
				$all[] = (int) $c;
			}
		}
		if ( $p instanceof WC_Product ) {
			foreach ( array_merge( [ (int) $p->get_image_id() ], array_map( 'intval', $p->get_gallery_image_ids() ) ) as $aid ) {
				if ( $aid > $att0 ) {
					$all[] = $aid; // RU media copy created during this run.
				}
			}
		}
	}
	$track( 'posts', $all );
};

$ok( 'clean' === Grouper::assess( [ $A1, $A2, $A3 ] )['state'] && 'doubtful' === Grouper::assess( [ $C1, $C2 ] )['state'] && 'doubtful' === Grouper::assess( [ $B1, $B2 ] )['state'], 'fixture gate: A clean, C + B doubtful' );
$r1 = $run( $feed1 );
$record();
$ok( is_array( $r1 ) && 'ok' === ( $r1['status'] ?? '' ) && 2 === (int) ( $r1['grouped'] ?? 0 ), 'AC6 run 1 ok, 2 variable products created (' . wp_json_encode( is_array( $r1 ) ? array_intersect_key( $r1, array_flip( [ 'grouped', 'variations', 'created', 'error', 'group_error' ] ) ) : $r1->get_error_message() ) . ')' );
$parents = VariableBuilder::parents();
$ka      = Grouper::key( $A1 );
$ks      = Grouper::key( $S1 );
$pa_id   = (int) ( $parents[ $ka ] ?? 0 );
$ps_id   = (int) ( $parents[ $ks ] ?? 0 );
$pA      = wc_get_product( $pa_id );
$ok( $pA instanceof WC_Product_Variable && 'publish' === $pA->get_status() && 't077 Чашка тестова Пончик' === $pA->get_name(), 'AC3 parent A variable, published, title = stem (' . ( $pA instanceof WC_Product ? $pA->get_status() . ' / ' . $pA->get_name() . ' / ' . get_post_meta( $pa_id, ProductBuilder::META_DRAFT, true ) : 'none' ) . ')' );
if ( $pA instanceof WC_Product_Variable ) {
	$ok( ! preg_match( '/blakytn|zelen|pv-|9077/', $pA->get_slug() ) && str_contains( $pA->get_slug(), 'chashka' ), 'AC3 slug = transliterated stem (' . $pA->get_slug() . ')' );
	$ok( 2 === count( $pA->get_children() ), 'AC2 duplicate listing -> ONE variation (2 children)' );
	$ok( 1 === count( $pA->get_category_ids() ) && (int) $pA->get_image_id() > 0 && isset( $pA->get_attributes()['pa_color'] ) && $pA->get_attributes()['pa_color']->get_variation(), 'AC3 one category, image, pa_color variation attribute' );
	$ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND ( meta_key LIKE 'rank_math%%' OR meta_key IN ( '_wc_average_rating', '_wc_review_count' ) AND meta_value NOT IN ( '0', '' ) )", $pa_id ) ), 'AC3 no rank_math_* / rating meta' );
	$green = null;
	foreach ( $pA->get_children() as $cid ) {
		$v = wc_get_product( $cid );
		$e = Engine::price( (float) $v->get_meta( ProductBuilder::META_DROP ), $pa_id, Rules::load() );
		$ok( 'PV-' === substr( (string) $v->get_sku(), 0, 3 ) && is_array( $e ) && (string) $e['price'] === (string) $v->get_regular_price() && str_ends_with( (string) $v->get_regular_price(), '9' ) && (int) $v->get_image_id() > 0, "AC3 variation #$cid SKU, own price (Engine, ends in 9), image" );
		if ( str_contains( (string) $v->get_meta( ProductBuilder::META_IDS ), $id( 3 ) ) ) {
			$green = $v;
		}
	}
	$ok( $green instanceof WC_Product && 'protovar:' . $id( 2 ) === $green->get_meta( ProductBuilder::META_ID ) && 2 === count( VariableBuilder::ids( (string) $green->get_meta( ProductBuilder::META_IDS ) ) ) && 'instock' === $green->get_stock_status(), 'AC2 duplicate: winner = available id, both ids mapped' );
	$ru = (int) pll_get_post( $pa_id, 'ru' );
	$rp = $ru > 0 ? wc_get_product( $ru ) : null;
	$ok( $rp instanceof WC_Product_Variable && 2 === count( $rp->get_children() ) && '1' === (string) $rp->get_meta( ProductBuilder::META_RU ) && 't077 Чашка тестовая Пончик' === $rp->get_name(), 'AC4 RU variable twin with 2 variations, untranslated flag, RU stem title (' . ( $rp instanceof WC_Product ? count( $rp->get_children() ) . ' / ' . $rp->get_name() : 'none ' . $ru ) . ')' );
	if ( $rp instanceof WC_Product_Variable ) {
		$rv = wc_get_product( $rp->get_children()[0] );
		$ok( $rv instanceof WC_Product && '' !== (string) $rv->get_sku() && '' !== (string) $rv->get_meta( ProductBuilder::META_ID ), 'AC4 RU variation: SKU + partner id' );
		$audit = ( new \Vextra\Core\Multilang\StockSync( \Vextra\Core\Plugin::instance()->integration( 'polylang' ) ) )->audit( $pA );
		$ok( array() === $audit, 'AC4 stock-audit: 0 problems for the group (' . wp_json_encode( $audit ) . ')' );
	}
}
$pS = wc_get_product( $ps_id );
$ok( $pS instanceof WC_Product_Variable && isset( $pS->get_attributes()['pa_rozmir'] ) && $pS->get_attributes()['pa_rozmir']->get_variation(), 'AC3 size group uses pa_rozmir as variation attribute' );
$ok( ! in_array( 'pa_rozmir', array_keys( \Vextra\Core\Catalog\FilterAttributes::facetable() ), true ) && ( ! taxonomy_exists( 'pa_rozmir' ) || false === get_taxonomy( 'pa_rozmir' )->public ) && 0 === (int) $wpdb->get_var( "SELECT attribute_public FROM {$wpdb->prefix}woocommerce_attribute_taxonomies WHERE attribute_name = 'rozmir'" ), 'Q2 pa_rozmir: not a facet, not public' );
$c1 = $imp->index( true )[ $id( 21 ) ][0] ?? 0;
$ok( $c1 > 0 && 'doubtful' === get_post_meta( $c1, ProductBuilder::META_GROUP_ST, true ) && '' !== get_post_meta( $c1, ProductBuilder::META_GROUP_WHY, true ), 'AC6 doubtful member stays simple with key + reason' );
$review = GroupReview::stored();
$kc     = Grouper::key( $C1 );
$ok( isset( $review['groups'][ $kc ] ) && str_contains( Grouper::reasons_text( $review['groups'][ $kc ]['reasons'] ), 'Країна' ), 'AC7 doubtful list stored by the sync (reason: Країна)' );
$b1 = (int) ( $imp->index()[ $id( 31 ) ][0] ?? 0 );
$b2 = (int) ( $imp->index()[ $id( 32 ) ][0] ?? 0 );
$b1_ru = (int) pll_get_post( $b1, 'ru' );
$b2_ru = (int) pll_get_post( $b2, 'ru' );
$u_b1  = (string) get_permalink( $b1 );
$u_b2  = (string) get_permalink( $b2 );
$u_b2r = (string) get_permalink( $b2_ru );
$u_b1r = (string) get_permalink( $b1_ru );

// Admin security (handlers): no capability -> 403, bad nonce -> 403, forged key -> 403.
$page = new ProtovarPage( new \Vextra\Core\Integrations\Partners\Protovar\Protovar() );
$die  = static function ( callable $fn ): int {
	$code = 0;
	$h    = static function () use ( &$code ) {
		return static function ( $msg, $title = '', $args = [] ) use ( &$code ) {
			$code = (int) ( is_array( $args ) ? ( $args['response'] ?? 500 ) : 500 );
			throw new \RuntimeException( 'died' );
		};
	};
	add_filter( 'wp_die_handler', $h, 99 );
	try {
		$fn();
	} catch ( \Throwable $e ) {
		unset( $e );
	}
	remove_filter( 'wp_die_handler', $h, 99 );
	return $code;
};
$user0 = get_current_user_id();
wp_set_current_user( 0 );
$_POST    = [ 'key' => $kc, '_wpnonce' => 'x' ];
$_REQUEST = $_POST;
$ok( 403 === $die( [ $page, 'handle_group_ignore' ] ), 'AC7 no capability -> 403' );
$admins = get_users(
	[
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	]
);
wp_set_current_user( (int) ( $admins[0] ?? 0 ) );
$ok( 403 === $die( [ $page, 'handle_group_ignore' ] ), 'AC7 bad nonce -> 403' );
$_POST['_wpnonce']    = wp_create_nonce( 'vextra_pv_group_merge' );
$_POST['key']         = md5( 'forged' );
$_REQUEST             = $_POST;
$ok( 403 === $die( [ $page, 'handle_group_merge' ] ), 'AC7 forged group key -> 403' );
wp_set_current_user( $user0 );
$_POST    = [];
$_REQUEST = [];

// «Не групувати» on C; run 2: B becomes clean (Країна equal) -> merge of existing simples + 301s; C stays simple.
GroupReview::decide( $kc, 'ignore' );
$B2b   = $with( $B2, [ 'params' => array_merge( $cup, [ [ 'Колір', 'Синій' ], [ 'Країна-виробник товару', 'Китай' ] ] ) ] );
$C2b   = $with( $C2, [ 'params' => [ [ 'Колір', 'Чорний' ], [ 'Країна-виробник товару', 'Китай' ] ] ] ); // C would now be clean, but is ignored.
$feed2 = array_merge( $feed1, [ $B2->id => $B2b, $C2->id => $C2b ] );
$dump0 = (int) get_option( Merger::DUMP_OPTION, 0 );
$r2    = $run( $feed2 );
$record();
$kb  = Grouper::key( $B1 );
$pb  = (int) ( VariableBuilder::parents()[ $kb ] ?? 0 );
$pB  = wc_get_product( $pb );
$ok( is_array( $r2 ) && 2 === (int) ( $r2['merged'] ?? 0 ) && $pB instanceof WC_Product_Variable && 'publish' === $pB->get_status(), 'AC5 run 2 merged the 2 existing simples into a published parent' );
$ok( (int) get_option( Merger::DUMP_OPTION, 0 ) > 0, 'AC5 DB dump taken before the first merge (or by an earlier import)' . ( $dump0 > 0 ? ' [already set]' : '' ) );
$ok( 'draft' === get_post_status( $b1 ) && 'draft' === get_post_status( $b2 ) && 'draft' === get_post_status( $b1_ru ) && 'draft' === get_post_status( $b2_ru ) && (int) get_post_meta( $b1, ProductBuilder::META_MERGED, true ) === $pb && '' === (string) get_post_meta( $b1, ProductBuilder::META_ID, true ), 'AC5 merged simples (UA + RU) = drafts with _vx_merged_into, offer id moved' );
if ( $pB instanceof WC_Product ) {
	$ok( 't077-kukhol-testovyi-keramichnyi' === $pB->get_slug() || ( str_starts_with( $pB->get_slug(), 't077-kukhol' ) && ! preg_match( '/-\d+$/', $pB->get_slug() ) ), 'SEO BLOCK: parent takes the clean stem slug, no -2 (' . $pB->get_slug() . ')' );
	$ok( str_contains( (string) get_post_field( 'post_name', $b1 ), '-merged-' . $b1 ), 'SEO BLOCK: merged draft slug freed (<slug>-merged-<id>)' );
}
$head = static function ( string $url ): array {
	$r = wp_remote_head(
		$url,
		[
			'redirection' => 0,
			'timeout'     => 20,
		]
	);
	return is_wp_error( $r ) ? [ 0, '' ] : [ (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_header( $r, 'location' ) ];
};
$ru_pb = (int) pll_get_post( $pb, 'ru' );
foreach ( [ [ $u_b2, (string) get_permalink( $pb ), 'UA' ], [ $u_b2r, (string) get_permalink( $ru_pb ), 'RU' ] ] as [ $from, $to, $lang ] ) {
	[ $code, $loc ] = $head( $from );
	$ok( 301 === $code && untrailingslashit( $loc ) === untrailingslashit( $to ), "AC5 $lang merged URL 301 -> parent ($code)" );
	[ $c2 ] = $head( $to );
	$ok( 200 === $c2, "AC5 $lang parent answers 200 (single hop)" );
}
[ $c_same ] = $head( $u_b1 );
$ok( 200 === $c_same && untrailingslashit( $u_b1 ) === untrailingslashit( (string) get_permalink( $pb ) ), 'SEO BLOCK: «stem» simple URL == parent URL -> no redirect, 200, no loop' );
$rm      = \Vextra\Core\Plugin::instance()->integration( 'rankmath' );
$srcs    = [ Merger::path( $u_b2 ), Merger::path( $u_b2r ), Merger::path( $u_b1r ) ];
$track( 'sources', $srcs );
$ok( 1 === count( $rm->find_redirects_from( Merger::path( $u_b2 ) ) ) && 0 === count( $rm->find_redirects_from( Merger::path( $u_b1 ) ) ), 'AC5 exactly one redirect per source; none for source == destination' );
$c1 = $imp->index( true )[ $id( 21 ) ][0] ?? 0;
$ok( $c1 > 0 && 'simple' === WC_Product_Factory::get_product_type( $c1 ) && 'ignored' === get_post_meta( $c1, ProductBuilder::META_GROUP_ST, true ), 'AC7 «Не групувати»: clean-again group C NOT merged by the sync' );

// Run 3: A4 joins (new colour), A1 vanishes; run 4 idempotent.
$A4    = $mk( 4, 't077 Чашка тестова Пончик Жовтий', 't077 Чашка тестовая Пончик Жёлтый', 155, true, array_merge( $cup, [ [ 'Колір', 'Жовтий' ] ] ), 9 );
$feed3 = $feed2;
unset( $feed3[ $A1->id ] );
$feed3[ $A4->id ] = $A4;
$url_a            = (string) get_permalink( $pa_id );
$r3               = $run( $feed3 );
$record();
$pA = wc_get_product( $pa_id );
$a1 = null;
$a4 = null;
foreach ( $pA->get_children() as $cid ) {
	$v = wc_get_product( $cid );
	$a1 = str_contains( (string) $v->get_meta( ProductBuilder::META_IDS ), $id( 1 ) ) ? $v : $a1;
	$a4 = str_contains( (string) $v->get_meta( ProductBuilder::META_IDS ), $id( 4 ) ) ? $v : $a4;
}
$ok( $a4 instanceof WC_Product && 3 === count( $pA->get_children() ) && $url_a === (string) get_permalink( $pa_id ) && 'variable' === $pA->get_type(), 'AC6 joining offer -> new variation, parent URL / type unchanged' );
$ok( $a1 instanceof WC_Product && 'outofstock' === $a1->get_stock_status() && '' !== (string) $a1->get_meta( ProductBuilder::META_MISSING ) && 'publish' === $pA->get_status() && $pA->is_in_stock(), 'AC6 vanished offer -> variation outofstock + missing flag, parent published + purchasable' );
$rpa = wc_get_product( (int) pll_get_post( $pa_id, 'ru' ) );
$ok( $rpa instanceof WC_Product_Variable && 3 === count( $rpa->get_children() ), 'AC6 new variation has its RU twin' );
$mod = static fn( int $pid ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_modified FROM {$wpdb->posts} WHERE ID = %d", $pid ) );
$m3  = [ $mod( $pa_id ), $mod( $pb ), $mod( $ps_id ) ];
$skus0 = (int) $wpdb->get_var( "SELECT COUNT(*) - COUNT(DISTINCT sku) FROM {$wpdb->wc_product_meta_lookup} l INNER JOIN {$wpdb->posts} p ON p.ID = l.product_id WHERE l.sku LIKE 'PV-9077%' AND p.post_type = 'product_variation' AND p.post_parent IN ( SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE 't077%' AND post_type = 'product' AND ID IN ( " . implode( ',', array_map( 'intval', [ $pa_id, $pb, $ps_id ] ) ) . ' ) )' );
$r4  = $run( $feed3 );
$ok( is_array( $r4 ) && 0 === (int) ( $r4['updated'] ?? -1 ) + (int) ( $r4['created'] ?? 0 ) + (int) ( $r4['variations'] ?? 0 ) + (int) ( $r4['merged'] ?? 0 ) && 0 === (int) ( $r4['dl'] ?? -1 ), 'AC6 run 4 = 0 changes, 0 downloads (' . wp_json_encode( is_array( $r4 ) ? array_intersect_key( $r4, array_flip( [ 'updated', 'created', 'variations', 'merged', 'dl', 'missing' ] ) ) : [] ) . ')' );
$ok( $m3 === [ $mod( $pa_id ), $mod( $pb ), $mod( $ps_id ) ], 'SEO: parents post_modified unchanged on the idempotent run' );
$ok( 0 === $skus0, 'AC6 no duplicate SKUs among the UA variations' );

// Run 5: availability flip -> re-election + re-price.
$feed5               = $feed3;
$feed5[ $A2->id ]    = $with( $A2, [ 'available' => false ] );
$feed5[ $A3->id ]    = $with( $A3, [ 'available' => true ] );
$r5                  = $run( $feed5 );
$green               = null;
foreach ( wc_get_product( $pa_id )->get_children() as $cid ) {
	$v     = wc_get_product( $cid );
	$green = str_contains( (string) $v->get_meta( ProductBuilder::META_IDS ), $id( 3 ) ) ? $v : $green;
}
$e170 = Engine::price( 170.0, $pa_id, Rules::load() );
$ok( $green instanceof WC_Product && 'protovar:' . $id( 3 ) === $green->get_meta( ProductBuilder::META_ID ) && is_array( $e170 ) && (string) $e170['price'] === (string) $green->get_regular_price() && 'instock' === $green->get_stock_status(), 'AC2 availability flip re-elects the other id and re-prices' );
$ok( 1 === count( array_filter( array_map( static fn( $c ) => (string) wc_get_product( $c )->get_meta( ProductBuilder::META_IDS ), wc_get_product( $pa_id )->get_children() ), static fn( $s ) => str_contains( $s, $id( 2 ) ) || str_contains( $s, $id( 3 ) ) ) ), 'AC2 PDP never shows two identical variations (one green variation)' );

// AC10: t077 orders (dry-run payload, no HTTP).
$http0  = $http_out;
$mk_order = static function ( WC_Product $v ) use ( $track ) {
	$ord = wc_create_order();
	if ( is_wp_error( $ord ) ) {
		return null;
	}
	$track( 'orders', [ $ord->get_id() ] );
	$ord->add_product( $v, 2 );
	$ord->set_billing_first_name( 't077-Тест' );
	$ord->set_billing_last_name( 'Покупець' );
	$ord->set_payment_method( 'cod' );
	$ord->calculate_totals( false );
	$ord->save();
	return $ord;
};
$ord = $mk_order( $green );
$ln  = $ord ? OrderPayload::lines( $ord ) : [];
$ok( 1 === count( $ln ) && (int) $id( 3 ) === $ln[0]['partner_id'] && 2 === $ln[0]['qty'] && abs( $ln[0]['total'] - 2 * (float) $green->get_regular_price() ) < 0.01, 'AC10 UA variation line: winner offer id, qty, price' );
$built = $ord ? OrderPayload::build( $ord, $ln ) : [ 'payload' => [ 'items' => [] ] ];
$ok( [ [ 'id' => (int) $id( 3 ), 'qty' => 2 ] ] === $built['payload']['items'], 'AC10 dry-run payload items = variation offer id' );
$ru_green = null;
foreach ( $rpa->get_children() as $cid ) {
	$c = wc_get_product( $cid );
	if ( (string) $c->get_sku() === (string) $green->get_sku() ) {
		$ru_green = $c;
	}
}
$ord_ru = $ru_green ? $mk_order( $ru_green ) : null;
$ln_ru  = $ord_ru ? OrderPayload::lines( $ord_ru ) : [];
$ok( 1 === count( $ln_ru ) && (int) $id( 3 ) === $ln_ru[0]['partner_id'] && in_array( (int) $id( 2 ), $ln_ru[0]['alt_ids'], true ), 'AC10 RU variation line: same offer id, alternatives from the UA twin' );
$compact = [
	[
		'id'        => (int) $id( 3 ),
		'available' => false,
		'drop'      => 170,
	],
	[
		'id'        => (int) $id( 2 ),
		'available' => true,
		'drop'      => 160,
	],
];
$re = PreFlight::reelect( $ln, $compact );
$ok( (int) $id( 2 ) === $re[0]['partner_id'], 'AC10 pre-flight re-elects the current winner when the stored one is unavailable' );
$green->delete_meta_data( ProductBuilder::META_ID );
$green->save_meta_data();
$ln2 = OrderPayload::lines( $ord );
$ok( -1 === $ln2[0]['partner_id'] && str_contains( implode( ' ', PreFlight::check( $ln2, [], 0 ) ), 'без id пропозиції' ), 'AC10 variation without offer id blocks pre-flight («Потребує уваги»)' );
$ok( 'dry_run' === \Vextra\Core\Integrations\Partners\Protovar\Mode::get() && ! defined( 'VX_PROTOVAR_LIVE_ORDERS' ) && $http0 === $http_out, 'AC10 mode dry_run, live constant untouched, 0 partner HTTP requests' );

// Run 6: group A stops being clean (A4 gets another Матеріал) -> parent kept, warning logged.
$feed6            = $feed5;
$feed6[ $A4->id ] = $with( $A4, [ 'params' => [ [ 'Матеріал', 'Скло' ], [ 'Колір', 'Жовтий' ] ] ] );
$kids0            = count( wc_get_product( $pa_id )->get_children() );
$run( $feed6 );
$log_t = \Vextra\Core\Support\Schema::log_table();
$ok( 'variable' === wc_get_product( $pa_id )->get_type() && $kids0 === count( wc_get_product( $pa_id )->get_children() ) && 0 < (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$log_t} WHERE id > %d AND level = 'warning' AND message LIKE %s", $log0, '%перестала бути чистою%' ) ), 'AC6 group no longer clean: parent kept, Журнал warning' );

// Merger without Rank Math Redirections: refuses (no draft without a redirect).
$m = new Merger( null, null, false );
$ok( is_wp_error( $m->precheck( [ (int) ( $imp->index( true )[ $id( 22 ) ][0] ?? 0 ) ] ) ), 'Edge Redirections OFF -> merge refused with a clear error' );

// Cleanup: base data back, t077 data removed by recorded id.
$fixture = '';
foreach ( glob( $tmp . '/f*/*.xml' ) ?: [] as $f ) {
	wp_delete_file( $f );
}
foreach ( glob( $tmp . '/f*' ) ?: [] as $d ) {
	@rmdir( $d ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
}
@rmdir( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
foreach ( array_reverse( $restore ) as $fn ) {
	$fn();
}
$restore = [];
if ( 'keep' === $mode ) {
	foreach ( [ $pa_id, $ps_id, $pb ] as $p ) {
		WP_CLI::log( 'KEPT parent #' . $p . ' ' . get_permalink( $p ) . ' | RU ' . get_permalink( (int) pll_get_post( $p, 'ru' ) ) );
	}
	WP_CLI::log( 'Remove later: wp eval-file ' . basename( __FILE__ ) . ' cleanup' );
	echo "
" . ( $total - $fails ) . "/$total checks passed" . ( $fails > 0 ? ", $fails FAILED" : '' ) . "
"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	return;
}
$cleanup();
$wpdb->query( $wpdb->prepare( "DELETE FROM {$log_t} WHERE id > %d AND message LIKE %s", $log0, '%t077%' ) );
$ok( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE 't077%' AND post_type IN ( 'product', 'product_variation', 'attachment' )" ), 'cleanup: no t077 product / variation / picture left (count check only)' );
$ok( $demo0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_vx_demo'" ), 'demo products untouched' );
foreach ( [ '/', '/ru/' ] as $path ) {
	[ $code ] = $head( home_url( $path ) );
	$ok( 200 === $code, "$path renders" );
}

echo "\n" . ( $total - $fails ) . "/$total checks passed" . ( $fails > 0 ? ", $fails FAILED" : '' ) . "\n";
if ( $fails > 0 ) {
	exit( 1 );
}
