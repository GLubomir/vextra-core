<?php
/**
 * DEV ONLY (TASK-085). Checks of the Protovar duplicate-offers tool on the LOCAL site.
 *
 * Run: `wp eval-file wp-content/plugins/vextra-core/scripts/dev/check-protovar-85.php [static|keep|cleanup]`
 *   - `static`: read-only (pure DupFinder tiers / sets / suggestion tie-breaks / gate warning, code greps). Nothing is written.
 *   - default (full): DB dump `protovar-t085` first, then a fixture feed holding ONLY `t085` offers (local filter
 *     `vextra/protovar/feed_source`, run with `skip_missing` so no real product is touched, partner never contacted: every HTTP request
 *     except the local site is blocked) in mapped category 152: exact set A/B/B3, likely set C/D (package differs, shared picture), clean
 *     colour group E1/E2 (variations, never a candidate), exact pairs G/H (not duplicates) and K/L (rollback / trashed winner).
 *     Covers AC1-AC8, AC10, AC11 in-process + HTTP HEAD/GET against the local site (301 single hop, sitemap with the public-preview
 *     header, search, Store API).
 *   - `keep`: full run, the t085 data stays for the browser checks; `cleanup` removes it later (recorded ids, option `vx_t085_ids`).
 *
 * SAFETY: refuses to run while a sync lock exists (never deletes a lock it did not create). Fixtures carry the prefix `t085` and are
 * deleted by recorded id only (id > 1 + prefix asserted); their redirects by recorded source; attachments only when created during the
 * run (RU media copies, id > the max id before the run). Options touched are restored. Exit code 1 on any FAIL.
 *
 * @package Vextra\Core
 */

// phpcs:disable

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 'wp-cli only' );
}
if ( 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'Dev scripts run only when WP_ENVIRONMENT_TYPE is "local".' );
}

use Vextra\Core\Integrations\Partners\Admin\DuplicatesTab;
use Vextra\Core\Integrations\Partners\Protovar\Counters;
use Vextra\Core\Integrations\Partners\Protovar\DupApplier;
use Vextra\Core\Integrations\Partners\Protovar\DupFinder;
use Vextra\Core\Integrations\Partners\Protovar\DupReview;
use Vextra\Core\Integrations\Partners\Protovar\GroupReview;
use Vextra\Core\Integrations\Partners\Protovar\Grouper;
use Vextra\Core\Integrations\Partners\Protovar\Importer;
use Vextra\Core\Integrations\Partners\Protovar\Merger;
use Vextra\Core\Integrations\Partners\Protovar\NewQueue;
use Vextra\Core\Integrations\Partners\Protovar\OfferDto;
use Vextra\Core\Integrations\Partners\Protovar\OrderPayload;
use Vextra\Core\Integrations\Partners\Protovar\ProductBuilder;
use Vextra\Core\Integrations\Partners\Protovar\Sync;
use Vextra\Core\Integrations\Partners\Protovar\TextQuery;
use Vextra\Core\Integrations\Partners\Protovar\VariableBuilder;
use Vextra\Core\Seo\ProductIndexGate;

global $wpdb;

$mode  = (string) ( $args[0] ?? '' );
$fails = 0;
$total = 0;
$ok    = static function ( bool $cond, string $label ) use ( &$fails, &$total ): void {
	++$total;
	if ( ! $cond ) {
		++$fails;
		echo "FAIL: $label\n";
	}
};

// ================================================================ STATIC.
$row = static function ( int $id, array $c = [] ): array {
	return array_merge(
		[
			'id'         => $id,
			'offer'      => (string) ( 900 + $id ),
			'name'       => 'Пляшка тест',
			'nname'      => DupFinder::norm_name( 'Пляшка тест' ),
			'brand'      => '',
			'params'     => [ 'матеріал' => 'скло' ],
			'pkg'        => [ '_weight' => '0.2' ],
			'price'      => 100.0,
			'stock'      => 'instock',
			'pics'       => 1,
			'sha'        => [ 'a' . $id ],
			'text'       => 100,
			'idx'        => 0,
			'url'        => '',
			'cat'        => 28,
			'gkey'       => md5( 'g' ),
			'thumb'      => 0,
			'ru'         => 0,
			'sig_exact'  => '',
			'sig_likely' => '',
		],
		$c
	);
};
$sig = static function ( array $r ): array {
	$s               = DupFinder::signatures( $r['params'], $r['pkg'] );
	$r['sig_exact']  = $s['exact'];
	$r['sig_likely'] = $s['likely'];
	return $r;
};
$ok( DupFinder::norm_name( '  ПЛЯШКА для олії, 500 мл (Синя)!' ) === DupFinder::norm_name( 'Пляшка для олії 500 мл синя' ), 'AC1 norm_name: case / punctuation folded, colour + size kept' );
$ok( DupFinder::norm_name( 'Пляшка 500 мл синя' ) !== DupFinder::norm_name( 'Пляшка 500 мл червона' ), 'AC1 norm_name keeps colour words' );
$a = $sig( $row( 2 ) );
$b = $sig( $row( 3 ) );
$ok( 'exact' === DupFinder::tier( $a, $b ), 'AC1 exact: same name + brand + params + package' );
$c = $sig( $row( 4, [ 'pkg' => [ '_weight' => '0.3' ] ] ) );
$ok( 'likely' === DupFinder::tier( $a, $c ), 'AC1 likely: package differs only' );
$d = $sig( $row( 5, [ 'params' => [ 'матеріал' => 'метал' ], 'sha' => [ 'a2' ] ] ) );
$ok( 'likely' === DupFinder::tier( $a, $d ), 'AC1 likely: params differ but a shared first picture' );
$e = $sig( $row( 6, [ 'params' => [ 'матеріал' => 'метал' ] ] ) );
$ok( '' === DupFinder::tier( $a, $e ), 'AC1 none: params differ, no shared picture' );
$f = $sig( $row( 7, [ 'brand' => 'x' ] ) );
$ok( '' === DupFinder::tier( $a, $f ), 'AC1 none: brand differs' );
$g = $sig( $row( 8, [ 'params' => [ 'матеріал' => 'скло', 'артикул' => 'ZZ-1' ] ] ) );
$ok( 'exact' === DupFinder::tier( $a, $g ), 'AC1 vendor-code attribute ignored' );
$h = $sig( $row( 9, [ 'params' => [ 'матеріал' => 'скло', 'довжина, см' => '30' ] ] ) );
$ok( 'likely' === DupFinder::tier( $a, $h ), 'AC1 dimension attribute ignored by likely only' );
$built = DupFinder::build( [ 2 => $a, 3 => $b, 4 => $c, 6 => $e ], [] );
$ok( 1 === count( $built['sets'] ) && 'likely' === array_values( $built['sets'] )[0]['tier'] && [ 2, 3, 4 ] === array_keys( array_values( $built['sets'] )[0]['members'] ), 'AC1 one component {2,3,4} (likely edge -> likely set), 6 absent' );
$built = DupFinder::build( [ 2 => $a, 3 => $b ], [ DupFinder::pair( 2, 3 ) => true ] );
$ok( array() === $built['sets'], 'AC1 «не дублікати» pair never listed' );
$key = array_keys( DupFinder::build( [ 2 => $a, 3 => $b ], [] )['sets'] )[0];
$ok( DupFinder::key( [ 3, 2 ] ) === $key && DupReview::valid_key( $key ) && ! DupReview::valid_key( 'x' ), 'Set key = md5 of sorted ids, format check' );
$big = [];
for ( $i = 2; $i <= 13; $i++ ) {
	$big[ $i ] = $sig( $row( $i ) );
}
$bs = array_values( DupFinder::build( $big, [] )['sets'] )[0];
$ok( ! empty( $bs['big'] ) && 12 === count( $bs['members'] ), 'Set > 10 members flagged big (no bulk / apply)' );
// AC2 tie-breaks.
$m = static fn( int $id, array $c ): array => array_merge( [ 'id' => $id, 'stock' => 'instock', 'idx' => 0, 'pics' => 1, 'text' => 100, 'price' => 100.0 ], $c );
$ok( 2 === DupFinder::suggest( [ 1 => $m( 1, [ 'stock' => 'outofstock', 'pics' => 9, 'idx' => 1 ] ), 2 => $m( 2, [] ) ] ), 'AC2 stock beats gate + pictures' );
$ok( 2 === DupFinder::suggest( [ 1 => $m( 1, [ 'pics' => 9 ] ), 2 => $m( 2, [ 'idx' => 1 ] ) ] ), 'AC2 gate (SEO SHOULD 2) beats pictures' );
$ok( 2 === DupFinder::suggest( [ 1 => $m( 1, [ 'text' => 999 ] ), 2 => $m( 2, [ 'pics' => 2 ] ) ] ), 'AC2 pictures beat text' );
$ok( 2 === DupFinder::suggest( [ 1 => $m( 1, [ 'price' => 50.0 ] ), 2 => $m( 2, [ 'text' => 101 ] ) ] ), 'AC2 text beats price' );
$ok( 2 === DupFinder::suggest( [ 1 => $m( 1, [] ), 2 => $m( 2, [ 'price' => 99.0 ] ) ] ), 'AC2 price beats id' );
$ok( 1 === DupFinder::suggest( [ 2 => $m( 2, [] ), 1 => $m( 1, [] ) ] ), 'AC2 all equal -> older (lower) id' );
$ok( DupFinder::gate_warning( [ 1 => [ 'idx' => 0 ], 2 => [ 'idx' => 1 ] ], 1 ) && ! DupFinder::gate_warning( [ 1 => [ 'idx' => 1 ], 2 => [ 'idx' => 0 ] ], 1 ), 'SEO 2: gate warning when the winner is noindex and a loser passes' );
$ok( '7-9' === DupFinder::pair( 9, 7 ) && [ '1-2', '1-3', '2-3' ] === DupReview::pairs_of( [ 1, 2, 3 ] ), 'Pair keys' );
$ok( 'abc-x' === DupApplier::original_slug( 'abc-x-dup-55', 55 ) && 'abc-dup-5' === DupApplier::original_slug( 'abc-dup-5', 55 ), 'Undo slug: only our own -dup-<id> suffix is stripped' );
$root = dirname( __DIR__, 2 ) . '/src/Integrations/Partners/';
foreach ( [ 'Protovar/DupFinder.php', 'Protovar/DupReview.php', 'Protovar/DupApplier.php', 'Admin/DuplicatesTab.php' ] as $file ) {
	$code = (string) file_get_contents( $root . $file );
	$ok( 0 === preg_match( '/wp_delete_post|wp_trash_post|->delete\(\s*true|wp_delete_attachment|\$wpdb->(query|delete|update|insert)\b/', $code ), "No delete / trash / raw write in $file" );
}
$tab = (string) file_get_contents( $root . 'Admin/DuplicatesTab.php' );
foreach ( [ 'vextra_pv_dup_apply', 'vextra_pv_dup_notdup', 'vextra_pv_dup_undo', 'vextra_pv_dup_swap', 'vextra_pv_dup_refresh', 'vextra_pv_dup_bulk' ] as $n ) {
	$ok( substr_count( $tab, "'" . $n . "'" ) >= 2 && str_contains( $tab, "guard( '" . $n . "' )" ), "AC10 distinct nonce + guard for $n" );
}
$ok( str_contains( (string) file_get_contents( $root . 'Protovar/DupApplier.php' ), "'draft'" ) && str_contains( (string) file_get_contents( $root . 'Protovar/ProductBuilder.php' ), 'DupReview::STATE === (string) $p->get_meta( self::META_GROUP_ST' ), 'AC5 publish gate refuses duplicates (ProductBuilder::gate guard)' );
if ( 'static' === $mode ) {
	echo "\n" . ( $total - $fails ) . "/$total checks passed (static)" . ( $fails > 0 ? ", $fails FAILED" : '' ) . "\n";
	exit( $fails > 0 ? 1 : 0 );
}

// ================================================================ FULL MODE.
$track   = static function ( string $kind, array $ids ): void {
	$all          = (array) get_option( 'vx_t085_ids', [] );
	$all[ $kind ] = array_values( array_unique( array_merge( (array) ( $all[ $kind ] ?? [] ), $ids ) ) );
	update_option( 'vx_t085_ids', $all, false );
};
$cleanup = static function (): array {
	$all  = (array) get_option( 'vx_t085_ids', [] );
	$done = [ 0, 0, 0, 0 ];
	foreach ( (array) ( $all['orders'] ?? [] ) as $oid ) {
		$ord = wc_get_order( (int) $oid );
		if ( (int) $oid > 1 && $ord instanceof WC_Order && 0 === strpos( (string) $ord->get_billing_first_name(), 't085-' ) ) {
			$ord->delete( true );
			++$done[0];
		}
	}
	$rm = \Vextra\Core\Plugin::instance()->integration( 'rankmath' );
	foreach ( (array) ( $all['sources'] ?? [] ) as $src ) {
		if ( ! str_contains( (string) $src, 't085' ) ) {
			continue; // Only our own fixture paths.
		}
		foreach ( $rm->find_redirects_from( (string) $src ) as $r ) {
			$rm->delete_redirect( (int) $r['id'] );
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
		$own = 0 === stripos( $p->post_title, 't085' ) || ( 'product_variation' === $p->post_type && ( 0 === stripos( (string) get_the_title( $p->post_parent ), 't085' ) || ! get_post( $p->post_parent ) ) );
		if ( ! $own ) {
			echo "cleanup skipped #$pid (prefix assertion)\n";
			continue;
		}
		if ( 'attachment' === $p->post_type ) {
			wp_delete_attachment( $pid, true );
		} else {
			wp_delete_post( $pid, true );
		}
		++$done[2];
	}
	foreach ( (array) ( $all['users'] ?? [] ) as $uid ) {
		$u = get_userdata( (int) $uid );
		if ( (int) $uid > 1 && $u instanceof WP_User && 0 === strpos( (string) $u->user_login, 't085-' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( (int) $uid );
			++$done[3];
		}
	}
	delete_option( 'vx_t085_ids' );
	return $done;
};
if ( 'cleanup' === $mode ) {
	[ $o1, $o2, $o3, $o4 ] = $cleanup();
	WP_CLI::success( "Removed: orders $o1, redirects $o2, posts $o3, users $o4." );
	return;
}
if ( Sync::locked() || false !== get_option( Sync::LOCK, false ) ) {
	WP_CLI::error( 'A sync lock exists: refusing to run (the lock is never deleted by this script).' );
}
if ( array() !== (array) get_option( 'vx_t085_ids', [] ) ) {
	WP_CLI::error( 'Leftover t085 data: run `cleanup` first.' );
}
$pre_rows = array_map( static fn( array $r ): int => (int) $r['id'], \Vextra\Core\Plugin::instance()->integration( 'rankmath' )->find_redirects_matching( 't085' ) ); // Rows not created by this run (left by others): never touched by the check.
$dump     = Sync::dump( 'protovar-t085' );
if ( is_wp_error( $dump ) ) {
	WP_CLI::error( 'DB dump failed: ' . $dump->get_error_message() );
}
WP_CLI::log( 'DB dump: ' . wp_basename( (string) $dump ) );

$restore = [];
register_shutdown_function(
	static function () use ( &$restore ): void {
		foreach ( array_reverse( $restore ) as $fn ) {
			try {
				$fn();
			} catch ( \Throwable $e ) {
				echo 'restore error: ' . $e->getMessage() . "\n";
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
		return new WP_Error( 'blocked', 'blocked by check-protovar-85' );
	},
	1,
	3
);
foreach ( [ DupReview::OPTION, DupReview::DECISIONS, DupReview::ALERTS, GroupReview::DECISIONS, GroupReview::OPTION, Sync::CATS, Sync::STATS, NewQueue::STATS ] as $opt ) {
	$orig      = get_option( $opt, null );
	$restore[] = static function () use ( $opt, $orig ): void {
		null === $orig ? delete_option( $opt ) : update_option( $opt, $orig, false );
	};
}
$log_t = \Vextra\Core\Support\Schema::log_table();
$log0  = (int) $wpdb->get_var( 'SELECT COALESCE(MAX(id),0) FROM ' . $log_t );
$att0  = (int) $wpdb->get_var( "SELECT COALESCE(MAX(ID),0) FROM {$wpdb->posts}" );
$demo0 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_vx_demo'" );
$imp0  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_vx_partner_id'" );
$hash0 = md5( (string) wp_json_encode( $wpdb->get_results( "SELECT p.ID, p.post_status, p.post_name, p.post_modified FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_vx_partner_id' ORDER BY p.ID" ) ) );

// Fixture feed: only t085 offers, pictures = URLs of already imported files (dedupe by sha1, no download).
$pics = array_values( array_unique( array_map( 'strval', (array) $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_vx_src_url' ORDER BY post_id LIMIT 40" ) ) ) );
$ok( count( $pics ) >= 12, 'fixture pictures available (' . count( $pics ) . ')' );
$catname = (string) ( \Vextra\Core\Integrations\Partners\Protovar\CategoryMap::all()['152']['name'] ?? 'Келихи та фужери' );
$tmp     = trailingslashit( get_temp_dir() ) . 'vx-t085-' . wp_generate_password( 6, false );
wp_mkdir_p( $tmp );
$fixture = '';
add_filter(
	'vextra/protovar/feed_source',
	static function ( $path, $label ) use ( &$fixture ) {
		return $fixture . '/' . ( 'RU' === $label ? 'ru.xml' : 'ua.xml' );
	},
	10,
	2
);
$write = static function ( string $dir, array $offers ) use ( $catname ): void {
	$x  = static fn( string $s ): string => htmlspecialchars( $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	$ua = '<?xml version="1.0" encoding="UTF-8"?><yml_catalog><shop><categories><category id="152">' . $x( $catname ) . '</category></categories><offers>';
	$ru = $ua;
	foreach ( $offers as $of ) {
		$body = '<price>' . $of->price . '</price><categoryId>152</categoryId>';
		foreach ( $of->pictures as $pic ) {
			$body .= '<picture>' . $x( $pic ) . '</picture>';
		}
		$body .= '<vendorCode>' . $x( $of->vendorCode ) . '</vendorCode><description>' . $x( $of->description ) . '</description>';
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
	$r = $sync->start( 'sync', [ 'inline' => true, 'skip_missing' => true ] );
	if ( is_wp_error( $r ) && 'vx_pv_attributes_created' === $r->get_error_code() ) {
		$r = $sync->start( 'sync', [ 'inline' => true, 'skip_missing' => true ] );
	}
	return is_wp_error( $r ) ? $r : (array) $r;
};
$desc   = 'Тестовий опис товару t085 для перевірки інструмента дублікатів: достатньо довгий текст, щоб товар не був позначений як короткий опис, без контактів і без посилань на постачальника. Пляшка зручна в побуті.';
$oid    = static fn( int $k ): string => (string) ( 908500000000 + $k );
$pc     = static fn( int ...$i ): array => array_map( static fn( int $j ): string => $pics[ $j % count( $pics ) ], $i );
$params = [ [ 'Матеріал', 'Скло' ], [ 'Об\'єм', '500 мл' ], [ 'Країна-виробник товару', 'Китай' ] ];
$tok    = 'Q' . strtoupper( wp_generate_password( 3, false, false ) ); // Per-run token: the search id list is cached 120 s per query string.
$mk     = static fn( int $k, string $ua, string $ru, float $price, bool $av, array $p, array $pic ) => new OfferDto( $oid( $k ), $ua . ' ' . $tok, $ru . ' ' . $tok, $price, $av, '152', $pic, 'T085-' . $k, '', $desc, $p, false );
$O      = [
	'A'  => $mk( 1, 't085 Пляшка тестова Дубль', 't085 Бутылка тестовая Дубль', 150, true, $params, $pc( 0, 1 ) ),
	'B'  => $mk( 2, 't085 Пляшка тестова Дубль', 't085 Бутылка тестовая Дубль', 140, true, $params, $pc( 2 ) ),
	'B3' => $mk( 3, 't085 Пляшка тестова Дубль', 't085 Бутылка тестовая Дубль', 145, true, $params, $pc( 3 ) ),
	'C'  => $mk( 4, 't085 Графин тестовий Ймовірний', 't085 Графин тестовый Вероятный', 220, true, array_merge( $params, [ [ 'Вага в упаковці, кг', '0,4' ] ] ), $pc( 4, 5 ) ),
	'D'  => $mk( 5, 't085 Графин тестовий Ймовірний', 't085 Графин тестовый Вероятный', 230, true, array_merge( $params, [ [ 'Вага в упаковці, кг', '0,6' ] ] ), $pc( 4, 6 ) ),
	'E1' => $mk( 6, 't085 Келих тестовий Ранок червоний', 't085 Бокал тестовый Утро красный', 90, true, [ [ 'Матеріал', 'Скло' ], [ 'Колір', 'Червоний' ] ], $pc( 7 ) ),
	'E2' => $mk( 7, 't085 Келих тестовий Ранок чорний', 't085 Бокал тестовый Утро черный', 90, true, [ [ 'Матеріал', 'Скло' ], [ 'Колір', 'Чорний' ] ], $pc( 8 ) ),
	'G'  => $mk( 8, 't085 Глечик тестовий Різні', 't085 Кувшин тестовый Разные', 300, true, $params, $pc( 9 ) ),
	'H'  => $mk( 9, 't085 Глечик тестовий Різні', 't085 Кувшин тестовый Разные', 310, true, $params, $pc( 10 ) ),
	'K'  => $mk( 10, 't085 Чайник тестовий Відкат', 't085 Чайник тестовый Откат', 400, true, $params, $pc( 11, 0 ) ),
	'L'  => $mk( 11, 't085 Чайник тестовий Відкат', 't085 Чайник тестовый Откат', 410, true, $params, $pc( 1 ) ),
];
$O['E1'] = $with( $O['E1'], [ 'nameUa' => 't085 Келих тестовий Ранок червоний', 'nameRu' => 't085 Бокал тестовый Утро красный' ] ); // Colour word last.
$O['E2'] = $with( $O['E2'], [ 'nameUa' => 't085 Келих тестовий Ранок чорний', 'nameRu' => 't085 Бокал тестовый Утро черный' ] );
$pll    = \Vextra\Core\Plugin::instance()->integration( 'polylang' );
$rm     = \Vextra\Core\Plugin::instance()->integration( 'rankmath' );
$imp    = new Importer();
$record = static function () use ( $O, $pll, $att0, $track, $imp ): void {
	global $wpdb;
	$ids  = [];
	$offs = array_map( static fn( $o ) => $o->id, $O );
	foreach ( $imp->index( true ) as $oid => $r ) {
		if ( in_array( (string) $oid, $offs, true ) ) {
			$ids[] = (int) $r[0];
		}
	}
	foreach ( $offs as $oid ) {
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ( %s, %s ) AND meta_value = %s", ProductBuilder::META_MERGED_ID, ProductBuilder::META_ID, 'protovar:' . $oid ) ) as $pid ) {
			$ids[] = (int) $pid;
		}
	}
	$k = VariableBuilder::parents()[ Grouper::key( $O['E1'] ) ] ?? 0;
	if ( $k > 0 ) {
		$ids[] = (int) $k;
	}
	$all = [];
	foreach ( array_unique( $ids ) as $pid ) {
		foreach ( array_unique( array_filter( [ $pid, (int) $pll->translate_post( $pid, 'ru' ) ] ) ) as $x ) {
			$all[] = $x;
			$p     = wc_get_product( $x );
			if ( $p instanceof WC_Product_Variable ) {
				foreach ( $p->get_children() as $ch ) {
					$all[] = (int) $ch;
				}
			}
			if ( $p instanceof WC_Product ) {
				foreach ( array_merge( [ (int) $p->get_image_id() ], array_map( 'intval', $p->get_gallery_image_ids() ) ) as $aid ) {
					if ( $aid > $att0 ) {
						$all[] = $aid;
					}
				}
			}
		}
	}
	$track( 'posts', $all );
	$src = [];
	foreach ( $all as $x ) {
		if ( 'product' === get_post_type( $x ) ) {
			$src[] = Merger::path( (string) get_permalink( $x ) );
		}
	}
	$track( 'sources', array_values( array_filter( $src, static fn( string $s ): bool => str_contains( $s, '/' ) ) ) );
};
$head = static function ( string $url ): array {
	$r = wp_remote_head( $url, [ 'redirection' => 0, 'timeout' => 30 ] );
	return is_wp_error( $r ) ? [ 0, '' ] : [ (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_header( $r, 'location' ) ];
};
$get = static function ( string $url, bool $preview = false ): array {
	$h = $preview && defined( 'VX_PUBLIC_PREVIEW_TOKEN' ) ? [ 'X-VX-Public-Preview' => (string) VX_PUBLIC_PREVIEW_TOKEN ] : [];
	$r = wp_remote_get( $url, [ 'redirection' => 0, 'timeout' => 30, 'headers' => $h ] );
	return is_wp_error( $r ) ? [ 0, '', '' ] : [ (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_body( $r ), (string) wp_remote_retrieve_header( $r, 'location' ) ];
};
$sitemap = static function () use ( $get ): string {
	[ , $idx ] = $get( home_url( '/sitemap_index.xml' ), true );
	preg_match_all( '#<loc>([^<]*product-sitemap\d*\.xml)</loc>#', $idx, $mm );
	$out = '';
	foreach ( array_unique( $mm[1] ) as $u ) {
		$out .= $get( html_entity_decode( $u ), true )[1];
	}
	return $out;
};
$single_hop = static function ( string $from, string $to, string $label ) use ( $head, $ok ): void {
	[ $code, $loc ] = $head( $from );
	$ok( 301 === $code && untrailingslashit( $loc ) === untrailingslashit( $to ), "$label: 301 -> " . Merger::path( $to ) . " (got $code " . Merger::path( $loc ) . ')' );
	[ $c2 ] = $head( $to );
	$ok( 200 === $c2, "$label: target answers 200 (single hop, got $c2)" );
};
$id_of = static fn( string $k ): int => (int) ( $imp->index( true )[ $O[ $k ]->id ][0] ?? 0 );
$app   = new DupApplier();

// ---------------------------------------------------------------- Run 1: import fixtures.
$r1 = $run( $O );
$record();
$ok( is_array( $r1 ) && 'ok' === ( $r1['status'] ?? '' ), 'run 1 ok (' . wp_json_encode( is_array( $r1 ) ? array_intersect_key( $r1, array_flip( [ 'created', 'created_draft', 'grouped', 'error' ] ) ) : $r1->get_error_message() ) . ')' );
$P = [];
foreach ( [ 'A', 'B', 'B3', 'C', 'D', 'G', 'H', 'K', 'L' ] as $k ) {
	$P[ $k ]      = $id_of( $k );
	$P[ $k . 'r' ] = $P[ $k ] > 0 ? (int) $pll->translate_post( $P[ $k ], 'ru' ) : 0;
	$ok( $P[ $k ] > 1 && 'publish' === get_post_status( $P[ $k ] ) && $P[ $k . 'r' ] > 1 && 'publish' === get_post_status( $P[ $k . 'r' ] ) && 'doubtful' === get_post_meta( $P[ $k ], ProductBuilder::META_GROUP_ST, true ), "fixture $k: UA + RU published, doubtful simple (" . $P[ $k ] . ' ' . get_post_status( $P[ $k ] ) . ' ' . get_post_meta( $P[ $k ], ProductBuilder::META_DRAFT, true ) . ')' );
}
$E = (int) ( VariableBuilder::parents()[ Grouper::key( $O['E1'] ) ] ?? 0 );
$ok( $E > 1 && wc_get_product( $E ) instanceof WC_Product_Variable, 'fixture E1/E2: clean group -> variable parent' );
$U = [];
foreach ( $P as $k => $pid ) {
	$U[ $k ] = (string) get_permalink( $pid );
}
$order_b = null;
$ordr    = wc_create_order();
if ( ! is_wp_error( $ordr ) ) {
	$track( 'orders', [ $ordr->get_id() ] );
	$ordr->add_product( wc_get_product( $P['B'] ), 1 );
	$ordr->set_billing_first_name( 't085-Тест' );
	$ordr->set_billing_last_name( 'Покупець' );
	$ordr->set_payment_method( 'cod' );
	$ordr->calculate_totals( false );
	$ordr->save();
	$order_b = $ordr;
}

// ---------------------------------------------------------------- AC1 detect.
$cli  = WP_CLI::runcommand( 'vextra protovar dups list --refresh --format=json --limit=500', [ 'return' => true, 'launch' => false, 'exit_error' => false ] );
$json = json_decode( (string) $cli, true );
$sets = DupReview::stored()['sets'];
$find = static function ( int $id ) use ( &$sets ): ?array {
	foreach ( $sets as $s ) {
		if ( isset( $s['members'][ $id ] ) ) {
			return $s;
		}
	}
	return null;
};
$sa = $find( $P['A'] );
$sc = $find( $P['C'] );
$ok( is_array( $json ) && isset( $json['sets'] ) && count( $json['sets'] ) >= 3, 'AC1 CLI `dups list --refresh --format=json` = valid JSON with the sets' );
$ok( null !== $sa && 'exact' === $sa['tier'] && [ $P['A'], $P['B'], $P['B3'] ] === array_map( 'intval', array_keys( $sa['members'] ) ), 'AC1 exact set {A, B, B3}' );
$ok( null !== $sc && 'likely' === $sc['tier'] && 2 === count( $sc['members'] ) && in_array( 'вага упаковки', (array) $sc['diff'], true ), 'AC1 likely set {C, D} with the package difference shown (' . wp_json_encode( $sc['diff'] ?? null, JSON_UNESCAPED_UNICODE ) . ')' );
$ok( null === $find( $E ) && null === $find( (int) wc_get_product( $E )->get_children()[0] ), 'AC1 clean-group product E absent' );
$mA = $sa['members'][ $P['A'] ] ?? [];
$ok( (string) $O['A']->id === (string) ( $mA['offer'] ?? '' ) && (float) $mA['price'] > 0 && 'instock' === $mA['stock'] && 2 === (int) $mA['pics'] && (int) $mA['text'] > 150 && '' !== (string) $mA['url'], 'AC1 evidence: offer id, price, stock, pictures, text length, URL' );
$ok( $P['A'] === (int) ( $sa['suggested'] ?? 0 ), 'AC2 suggestion = A (more pictures / gate)' );
$ok( (int) ( $sc['members'][ $P['C'] ]['shared'] ?? 0 ) >= 1, 'AC1 shared-picture evidence on the likely set' );
DupReview::set_notdup( [ DupFinder::pair( $P['G'], $P['H'] ) ], true );
DupReview::refresh();
$sets = DupReview::stored()['sets'];
$ok( null === $find( $P['G'] ), 'AC1 «не дублікати» G/H not listed after refresh' );

// ---------------------------------------------------------------- Admin security (AC10).
$call = static function ( callable $fn ): array {
	$code = 0;
	$loc  = '';
	$h    = static function () use ( &$code ) {
		return static function ( $msg, $title = '', $args = [] ) use ( &$code ) {
			$code = (int) ( is_array( $args ) ? ( $args['response'] ?? 500 ) : 500 );
			throw new \RuntimeException( 'died' );
		};
	};
	$r = static function ( $l ) use ( &$loc ) {
		$loc = (string) $l;
		throw new \RuntimeException( 'redirect' );
	};
	add_filter( 'wp_die_handler', $h, 99 );
	add_filter( 'wp_redirect', $r, 1 );
	try {
		$fn();
	} catch ( \Throwable $e ) {
		unset( $e );
	}
	remove_filter( 'wp_die_handler', $h, 99 );
	remove_filter( 'wp_redirect', $r, 1 );
	return [ $code, $loc ];
};
$post = static function ( array $p ): void {
	$_POST    = $p;
	$_REQUEST = $p;
};
$tabh  = new DuplicatesTab();
$user0 = get_current_user_id();
$admin = (int) ( get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] )[0] ?? 0 );
$sub   = wp_insert_user( [ 'user_login' => 't085-sub-' . wp_generate_password( 4, false, false ), 'user_pass' => wp_generate_password( 20 ), 'user_email' => 't085-' . wp_generate_password( 6, false, false ) . '@example.invalid', 'role' => 'subscriber' ] );
if ( ! is_wp_error( $sub ) && (int) $sub > 1 ) {
	$track( 'users', [ (int) $sub ] );
}
$keyA  = (string) $sa['key'];
$state = static fn(): string => md5( (string) wp_json_encode( [ get_post_status( $P['B'] ), get_post_field( 'post_name', $P['B'] ), get_post_meta( $P['B'] ), isset( DupReview::stored()['sets'][ $keyA ] ) ] ) );
$s0    = $state();
wp_set_current_user( 0 );
$post( [ 'key' => $keyA, 'winner' => (string) $P['A'], '_wpnonce' => wp_create_nonce( 'vextra_pv_dup_apply' ) ] );
$ok( 403 === $call( [ $tabh, 'handle_apply' ] )[0], 'AC10 anonymous -> 403' );
if ( ! is_wp_error( $sub ) ) {
	wp_set_current_user( (int) $sub );
	$post( [ 'key' => $keyA, 'winner' => (string) $P['A'], '_wpnonce' => wp_create_nonce( 'vextra_pv_dup_apply' ) ] );
	$ok( 403 === $call( [ $tabh, 'handle_apply' ] )[0], 'AC10 subscriber (no manage_woocommerce) -> 403' );
}
wp_set_current_user( $admin );
$post( [ 'key' => $keyA, 'winner' => (string) $P['A'], '_wpnonce' => 'bad' ] );
$ok( 403 === $call( [ $tabh, 'handle_apply' ] )[0], 'AC10 bad nonce -> 403' );
$post( [ 'key' => $keyA, 'winner' => (string) $P['A'], '_wpnonce' => wp_create_nonce( 'vextra_pv_dup_notdup' ) ] );
$ok( 403 === $call( [ $tabh, 'handle_apply' ] )[0], 'AC10 nonce of another action -> 403' );
$post( [ 'key' => md5( 'forged' ), 'winner' => (string) $P['A'], '_wpnonce' => wp_create_nonce( 'vextra_pv_dup_apply' ) ] );
$ok( 403 === $call( [ $tabh, 'handle_apply' ] )[0], 'AC10 forged set key -> 403' );
$post( [ 'key' => $keyA, 'winner' => (string) $P['C'], '_wpnonce' => wp_create_nonce( 'vextra_pv_dup_apply' ) ] );
$ok( 403 === $call( [ $tabh, 'handle_apply' ] )[0], 'AC10 winner not in the set -> 403' );
$post( [ 'key' => $keyA, 'winner' => (string) $P['Ar'], '_wpnonce' => wp_create_nonce( 'vextra_pv_dup_apply' ) ] );
$ok( 403 === $call( [ $tabh, 'handle_apply' ] )[0], 'AC10 RU id posted as winner -> 403' );
$post( [ 'key' => $keyA, 'winner' => [ 'x' ], '_wpnonce' => wp_create_nonce( 'vextra_pv_dup_apply' ) ] );
$ok( 403 === $call( [ $tabh, 'handle_apply' ] )[0], 'AC10 malformed winner (array) -> 403' );
$post( [ 'expect' => '999', '_wpnonce' => wp_create_nonce( 'vextra_pv_dup_bulk' ) ] );
$ok( str_contains( $call( [ $tabh, 'handle_bulk' ] )[1], 'dup_stale' ), 'AC10 bulk with a stale / forged count -> refused (dup_stale)' );
foreach ( [ $P['Br'], $P['A'], $E, 1 ] as $bad ) {
	$post( [ 'loser' => (string) $bad, '_wpnonce' => wp_create_nonce( 'vextra_pv_dup_undo' ) ] );
	$ok( 403 === $call( [ $tabh, 'handle_undo' ] )[0], "AC10 undo of a non-loser / RU / foreign id #$bad -> 403" );
}
$post( [ 'pair' => '5-6', '_wpnonce' => wp_create_nonce( 'vextra_pv_dup_notdup_undo' ) ] );
$ok( 403 === $call( [ $tabh, 'handle_notdup_undo' ] )[0], 'AC10 unknown not-duplicates pair -> 403' );
$ok( $s0 === $state(), 'AC10 nothing written by the refused requests' );

// ---------------------------------------------------------------- AC3 apply A over B, B3 (+ AC4 earlier redirect re-pointed).
$old_b = 't085-old-path-b';
$track( 'sources', [ $old_b ] );
$rm->add_redirect( $old_b, $U['B'], 301 );
$sm0   = $sitemap();
$ct0   = NewQueue::created_today();
$res   = $app->apply_set( $keyA, $P['A'], 't085' );
$ok( is_array( $res ) && 2 === count( $res['losers'] ) && 4 === (int) $res['redirects'], 'AC3 apply: 2 losers, 4 redirects (UA + RU) (' . ( is_wp_error( $res ) ? $res->get_error_message() : wp_json_encode( $res['redirects'] ) ) . ')' );
foreach ( [ 'B', 'B3' ] as $k ) {
	foreach ( [ $k, $k . 'r' ] as $kk ) {
		$pid = $P[ $kk ];
		$win = str_ends_with( $kk, 'r' ) ? $P['Ar'] : $P['A'];
		$ok( 'draft' === get_post_status( $pid ) && str_ends_with( (string) get_post_field( 'post_name', $pid ), '-dup-' . $pid ) && DupReview::STATE === get_post_meta( $pid, ProductBuilder::META_GROUP_ST, true ) && $win === (int) get_post_meta( $pid, DupReview::META_OF, true ) && (string) $O['A']->id === (string) get_post_meta( $pid, DupReview::META_OF_PARTNER, true ) && 't085' === get_post_meta( $pid, DupReview::META_BY, true ) && Merger::path( $U[ $kk ] ) === get_post_meta( $pid, DupReview::META_FROM, true ), "AC3 $kk: draft, slug -dup-, meta (dup_of same language, partner, by, from)" );
	}
	$ok( 'protovar:' . $O[ $k ]->id === get_post_meta( $P[ $k ], ProductBuilder::META_ID, true ) && '' !== (string) wc_get_product( $P[ $k ] )->get_sku(), "AC3 $k keeps _vx_partner_id + SKU" );
	$single_hop( $U[ $k ], $U['A'], "AC3 UA old path of $k" );
	$single_hop( $U[ $k . 'r' ], $U['Ar'], "AC3 RU old path of $k" );
	$ok( 1 === count( $rm->find_redirects_from( Merger::path( $U[ $k ] ) ) ), "AC3 exactly one redirect row from $k" );
}
$re = $rm->find_redirects_from( $old_b );
$ok( 1 === count( $re ) && untrailingslashit( $re[0]['url_to'] ) === untrailingslashit( $U['A'] ), 'AC4 a redirect that pointed at the loser now points directly at the winner' );
$ok( ! ( new Merger() )->redirect( $U['A'], $U['A'] ), 'AC4 Merger::redirect skips a source equal to the destination' );
$sm1 = $sitemap();
$ok( '' !== $sm1 && ! str_contains( $sm1, untrailingslashit( $U['B'] ) . '/' ) && ! str_contains( $sm1, untrailingslashit( $U['Br'] ) . '/' ) && str_contains( $sm0, untrailingslashit( $U['A'] ) ) === str_contains( $sm1, untrailingslashit( $U['A'] ) ), 'AC3 loser UA + RU absent from product sitemaps (public preview), winner presence unchanged' );
foreach ( [ [ home_url( '/' ), 't085 Пляшка тестова Дубль ' . $tok, $U['A'], $U['B'] ], [ (string) $pll->home_url( 'ru' ), 't085 Бутылка тестовая Дубль ' . $tok, $U['Ar'], $U['Br'] ] ] as [ $base, $q, $win, $lose ] ) {
	[ $code, $body, $loc ] = $get( add_query_arg( [ 's' => rawurlencode( $q ), 'post_type' => 'product' ], $base ) );
	$hit = str_contains( $body, untrailingslashit( $win ) ) || untrailingslashit( $loc ) === untrailingslashit( $win );
	$ok( in_array( $code, [ 200, 302 ], true ) && $hit && ! str_contains( $body, untrailingslashit( $lose ) . '/' ) && ! str_contains( $body, '-dup-' ), "AC3 Woo search ($q): winner found, loser absent ($code hit=" . (int) $hit . ' lose=' . (int) str_contains( $body, untrailingslashit( $lose ) . '/' ) . ' dup=' . (int) str_contains( $body, '-dup-' ) . ' loc=' . $loc . ')' );
}
[ $code, $body ] = $get( get_term_link( 28, 'product_cat' ) );
$ok( 200 === $code && ! str_contains( $body, '-dup-' ) && ! str_contains( $body, untrailingslashit( $U['B'] ) . '/' ), 'AC3 category listing: no loser' );
[ $code, $body ] = $get( home_url( '/wp-json/wc/store/v1/products?search=t085&per_page=100' ) );
$store_ids       = array_map( static fn( $p ) => (int) ( $p['id'] ?? 0 ), (array) json_decode( $body, true ) );
$ok( in_array( $code, [ 401, 403 ], true ) || ( 200 === $code && in_array( $P['A'], $store_ids, true ) && ! in_array( $P['B'], $store_ids, true ) && ! in_array( $P['B3'], $store_ids, true ) ), 'AC3 Store API product list (anonymous): blocked by Guard\StoreApi, or winner yes / losers no (' . $code . ' ' . wp_json_encode( $store_ids ) . ' A=' . $P['A'] . ')' );
wp_set_current_user( 0 );
$ok( ! wc_get_product( $P['B'] )->is_purchasable() && ! wc_get_product( $P['B'] )->is_visible(), 'AC8 loser draft: not purchasable, not visible (Recommend / lists / cart add refused)' );
$ln = $order_b ? OrderPayload::lines( wc_get_order( $order_b->get_id() ) ) : [];
$ok( 1 === count( $ln ) && (int) $O['B']->id === (int) $ln[0]['partner_id'] && 'dry_run' === \Vextra\Core\Integrations\Partners\Protovar\Mode::get(), 'AC8 order created before apply keeps forwarding by the loser offer id (dry_run payload)' );
$ok( $ct0 - 2 === NewQueue::created_today(), 'AC5 NewQueue day count excludes the 2 losers' );
$c = Counters::get();
$ok( (int) $c['duplicates'] >= 2, 'AC5 Counters: duplicates counted separately (' . (int) $c['duplicates'] . ')' );
$tq = new TextQuery( $pll );
$ok( array() === $tq->protovar_ids( [ $P['B'], $P['Br'], $P['B3'] ] ) && array( $P['A'] ) === $tq->protovar_ids( [ $P['A'] ] ), 'AC5 text worklist / bulk ignore losers' );
$ok( '0' === (string) get_post_meta( $P['B'], ProductIndexGate::META, true ) && '0' === (string) get_post_meta( $P['Br'], ProductIndexGate::META, true ), 'AC5 _vx_idx = 0 on losers (UA + RU)' );
$ok( isset( DupReview::loser_offers()[ $O['B']->id ] ) && ! isset( DupReview::stored()['sets'][ $keyA ] ), 'Applied set removed from the open list; loser offers placed' );
$again = $app->apply( $P['A'], [ $P['B'] ], 't085' );
$ok( is_wp_error( $again ) && is_wp_error( $app->apply_set( $keyA, $P['A'], 't085' ) ), 'AC11 re-running apply on an applied set changes nothing (refused)' );

// ---------------------------------------------------------------- AC5 + AC6: sync 3 times (price change, availability flip).
add_filter( 'vextra/protovar/dup_failover_hours', static fn() => 0 );
$slug_b  = (string) get_post_field( 'post_name', $P['B'] );
$red_b   = wp_json_encode( $rm->find_redirects_from( Merger::path( $U['B'] ) ) );
$alerts0 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$log_t} WHERE id > %d AND message LIKE %s", $log0, '%Дублікати: переможця #' . $P['A'] . '%' ) );
$feeds   = [
	2 => [ 'A' => [ 'available' => false ], 'B' => [ 'price' => 155, 'available' => false ], 'B3' => [ 'available' => false ] ],
	3 => [ 'A' => [ 'available' => false ], 'B' => [ 'price' => 155, 'available' => true ], 'B3' => [ 'available' => false ] ],
	4 => [ 'A' => [ 'available' => false ], 'B' => [ 'price' => 155, 'available' => true ], 'B3' => [ 'available' => false ] ],
];
foreach ( $feeds as $nrun => $chg ) {
	$f = $O;
	foreach ( $chg as $k => $cc ) {
		$f[ $k ] = $with( $O[ $k ], $cc );
	}
	$r = $run( $f );
	$b = wc_get_product( $P['B'] );
	$ok( is_array( $r ) && 'ok' === ( $r['status'] ?? '' ), "AC5 sync run $nrun ok" );
	$ok( $b instanceof WC_Product_Simple && 'draft' === $b->get_status() && 'draft' === get_post_status( $P['Br'] ) && $slug_b === $b->get_slug() && abs( 155 - (float) $b->get_meta( ProductBuilder::META_DROP ) ) < 0.01 && ( $chg['B']['available'] ? 'instock' : 'outofstock' ) === $b->get_stock_status(), "AC5 run $nrun: loser stays draft (UA + RU), slug kept, drop price + stock updated" );
	$ok( $red_b === wp_json_encode( $rm->find_redirects_from( Merger::path( $U['B'] ) ) ) && '' === (string) $b->get_meta( ProductBuilder::META_IDS ) && DupReview::STATE === $b->get_meta( ProductBuilder::META_GROUP_ST ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_name REGEXP %s", '^' . preg_quote( DupApplier::original_slug( $slug_b, $P['B'] ), '/' ) . '-[0-9]+$' ) ), "AC5 run $nrun: redirects unchanged, no variation, state kept, no -2 slug" );
	$al = DupReview::check_alerts();
	$nl = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$log_t} WHERE id > %d AND message LIKE %s", $log0, '%Дублікати: переможця #' . $P['A'] . '%' ) );
	if ( 2 === $nrun ) {
		$ok( ! isset( $al[ $P['A'] ] ) && $alerts0 === $nl, 'AC6 winner out of stock alone (loser also out of stock) -> no alert' );
	} else {
		$ok( isset( $al[ $P['A'] ] ) && 'stock' === $al[ $P['A'] ]['kind'] && $alerts0 + 1 === $nl, "AC6 run $nrun: winner out of stock + loser in stock -> ONE Журнал warning (got " . ( $nl - $alerts0 ) . ')' );
	}
}
$ok( 'publish' === get_post_status( $P['A'] ) && 'outofstock' === wc_get_product( $P['A'] )->get_stock_status() && 'draft' === get_post_status( $P['B'] ), 'AC6 no automatic status / redirect change (winner still published)' );
wp_set_current_user( $admin );
$_GET = [ 'tab' => 'products' ];
ob_start();
( new \Vextra\Core\Integrations\Partners\Admin\ProtovarPage( new \Vextra\Core\Integrations\Partners\Protovar\Protovar() ) )->render();
$html = (string) ob_get_clean();
$_GET = [];
$ok( str_contains( $html, 'потребує уваги' ) && str_contains( $html, 'view=attention' ), 'AC6 admin notice «потребує уваги» on Protovar screens' );

// ---------------------------------------------------------------- AC7 swap (3-member set) + undo.
$sw = $app->swap( $P['A'], $P['B'], 't085' );
$ok( is_array( $sw ) && 'publish' === get_post_status( $P['B'] ) && 'publish' === get_post_status( $P['Br'] ) && 'draft' === get_post_status( $P['A'] ) && 'draft' === get_post_status( $P['Ar'] ), 'AC7 swap A -> B: B (UA + RU) published, A (UA + RU) draft (' . ( is_wp_error( $sw ) ? $sw->get_error_message() : '' ) . ')' );
$U['B']  = (string) get_permalink( $P['B'] );
$U['Br'] = (string) get_permalink( $P['Br'] );
$ok( (int) get_post_meta( $P['B3'], DupReview::META_OF, true ) === $P['B'] && (int) get_post_meta( $P['B3r'], DupReview::META_OF, true ) === $P['Br'], 'AC7 other loser B3 re-pointed (meta, UA + RU)' );
foreach ( [ [ 'A', 'B' ], [ 'B3', 'B' ], [ 'Ar', 'Br' ], [ 'B3r', 'Br' ] ] as [ $l, $w ] ) {
	$single_hop( home_url( '/' . get_post_meta( $P[ $l ], DupReview::META_FROM, true ) . '/' ), $U[ $w ], "AC7 swap: $l" );
}
$re = $rm->find_redirects_from( $old_b );
$ok( 1 === count( $re ) && untrailingslashit( $re[0]['url_to'] ) === untrailingslashit( $U['B'] ), 'AC7 swap: earlier redirect re-pointed to the new winner (no chain)' );
$ok( array() === $rm->find_redirects_from( Merger::path( $U['B'] ) ) && ! isset( DupReview::alerts()[ $P['A'] ] ), 'AC7 no redirect from the new winner; AC6 swap clears the alert' );
$log1 = (int) $wpdb->get_var( 'SELECT COALESCE(MAX(id),0) FROM ' . $log_t );
$un   = $app->undo( $P['B3'], 't085' );
$U['B3']  = (string) get_permalink( $P['B3'] );
$U['B3r'] = (string) get_permalink( $P['B3r'] );
$ok( is_array( $un ) && 'publish' === get_post_status( $P['B3'] ) && 'publish' === get_post_status( $P['B3r'] ) && ! str_contains( $U['B3'], '-dup-' ) && '' === (string) get_post_meta( $P['B3'], DupReview::META_OF, true ) && 'doubtful' === get_post_meta( $P['B3'], ProductBuilder::META_GROUP_ST, true ), 'AC7 undo B3: UA + RU published, slug restored, dup meta cleared, state restored' );
$ok( 2 === (int) ( $un['removed'] ?? 0 ) && array() === $rm->find_redirects_from( Merger::path( $U['B3'] ) ) && array() === $rm->find_redirects_from( Merger::path( $U['B3r'] ) ), 'AC7 undo removed only the 2 rows from B3 (UA + RU)' );
$ok( 200 === $head( $U['B3'] )[0] && 200 === $head( $U['B3r'] )[0], 'AC7 old paths answer 200 again' );
$ok( 0 < (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$log_t} WHERE id > %d AND message LIKE %s", $log1, '%Дубль #' . $P['B3'] . ' повернуто (t085)%' ) ), 'AC7 Журнал line with the login' );
$sm2 = $sitemap();
$ok( ( '1' === (string) get_post_meta( $P['B3'], ProductIndexGate::META, true ) ) === str_contains( $sm2, untrailingslashit( $U['B3'] ) ), 'AC7 sitemap follows the gate again after undo' );
$re2 = $app->apply( $P['B'], [ $P['B3'] ], 't085' );
$ok( is_array( $re2 ) && 'draft' === get_post_status( $P['B3'] ), 'AC7 applying again works' );

// ---------------------------------------------------------------- AC4 winner reslug, merged into a parent, trashed.
$bp = wc_get_product( $P['B'] );
$bp->set_slug( 't085-plyashka-novyi-slug-' . strtolower( $tok ) );
$bp->save();
$U['B'] = (string) get_permalink( $P['B'] );
$track( 'sources', [ Merger::path( $U['B'] ) ] );
foreach ( [ 'A', 'B3' ] as $l ) {
	$single_hop( home_url( '/' . get_post_meta( $P[ $l ], DupReview::META_FROM, true ) . '/' ), $U['B'], "AC4 winner slug edited: $l" );
}
$cd = $find( $P['C'] );
$rc = $app->apply_set( (string) $cd['key'], $P['C'], 't085' );
$ok( is_array( $rc ), 'AC4 likely set C/D applied per set (' . ( is_wp_error( $rc ) ? $rc->get_error_message() : '' ) . ')' );
$mkp = static function ( string $name, string $lang ) use ( $pll, $track ): int {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_status( 'publish' );
	$p->set_regular_price( '500' );
	$id = (int) $p->save();
	if ( $id > 1 ) {
		$pll->set_post_language( $id, $lang );
		$track( 'posts', [ $id ] );
	}
	return $id;
};
$par    = $mkp( 't085 Батьківський тест', 'uk' );
$par_ru = $mkp( 't085 Родительский тест', 'ru' );
$pll->save_post_translations( [ 'uk' => $par, 'ru' => $par_ru ] );
$track( 'sources', [ Merger::path( (string) get_permalink( $par ) ), Merger::path( (string) get_permalink( $par_ru ) ) ] );
$mg = ( new Merger() )->merge( [ $P['C'] ], static fn() => [ $par, $par_ru ] );
$ok( is_array( $mg ), 'AC4 winner C merged into a parent (TASK-077 path)' );
$single_hop( home_url( '/' . get_post_meta( $P['D'], DupReview::META_FROM, true ) . '/' ), (string) get_permalink( $par ), 'AC4 merged winner: loser D (UA)' );
$single_hop( home_url( '/' . get_post_meta( $P['Dr'], DupReview::META_FROM, true ) . '/' ), (string) get_permalink( $par_ru ), 'AC4 merged winner: loser D (RU)' );
$al = DupReview::check_alerts();
$ok( ! isset( $al[ $P['C'] ] ), 'AC4 winner merged into a live parent: no alert' );
$pp = wc_get_product( $par );
$pp->set_slug( 't085-batkivskyi-novyi-' . strtolower( $tok ) );
$pp->save();
$track( 'sources', [ Merger::path( (string) get_permalink( $par ) ) ] );
$single_hop( home_url( '/' . get_post_meta( $P['D'], DupReview::META_FROM, true ) . '/' ), (string) get_permalink( $par ), 'AC4 parent slug edited: loser D still single hop' );

// ---------------------------------------------------------------- AC11 rollback (RU redirect fails) + handler apply + trashed winner.
$kk = $find( $P['K'] );
$m2 = new Merger();
$st = new DupApplier( null, null, static fn( string $old, string $dest ): bool => str_starts_with( Merger::path( $old ), 'ru/' ) ? false : $m2->redirect( $old, $dest ) );
$lslug = (string) get_post_field( 'post_name', $P['L'] );
$rb    = $st->apply_set( (string) $kk['key'], $P['K'], 't085' );
$ok( is_wp_error( $rb ) && 'publish' === get_post_status( $P['L'] ) && 'publish' === get_post_status( $P['Lr'] ) && $lslug === get_post_field( 'post_name', $P['L'] ) && 'doubtful' === get_post_meta( $P['L'], ProductBuilder::META_GROUP_ST, true ) && '' === (string) get_post_meta( $P['L'], DupReview::META_OF, true ) && array() === $rm->find_redirects_from( Merger::path( $U['L'] ) ), 'AC11 forced RU redirect failure: status, slug, meta and the UA redirect rolled back' );
$ok( 200 === $head( $U['L'] )[0], 'AC11 rolled-back loser answers 200' );
wp_set_current_user( $admin );
$post( [ 'key' => (string) $kk['key'], 'winner' => (string) $P['K'], '_wpnonce' => wp_create_nonce( 'vextra_pv_dup_apply' ) ] );
[ , $loc ] = $call( [ $tabh, 'handle_apply' ] );
$ok( str_contains( $loc, 'dup_applied' ) && 'draft' === get_post_status( $P['L'] ), 'AC9 admin «Це дублікати» handler applies the set (' . $loc . ')' );
add_filter( 'pre_option_blog_public', static fn() => '1' );
$post( [ 'loser' => (string) $P['L'], '_wpnonce' => wp_create_nonce( 'vextra_pv_dup_undo' ) ] );
[ , $loc ] = $call( [ $tabh, 'handle_undo' ] );
$ok( str_contains( $loc, 'dup_confirm' ) && 'draft' === get_post_status( $P['L'] ), 'SEO 5b: public site -> undo needs the typed confirmation' );
remove_all_filters( 'pre_option_blog_public' );
wp_set_current_user( $user0 );
$post( [] );
wp_trash_post( $P['K'] );
$al = DupReview::check_alerts();
$ok( isset( $al[ $P['K'] ] ) && 'trashed' === $al[ $P['K'] ]['kind'], 'AC4 trashed winner -> alert «потребує уваги» (loser 301 would hit a 404)' );
wp_untrash_post( $P['K'] );
$kp = wc_get_product( $P['K'] );
$kp->set_status( 'publish' );
$kp->save();
$al = DupReview::check_alerts();
$ok( ! isset( $al[ $P['K'] ] ), 'AC6 resolved alert pruned' );

// SEO 3 / QA S2: trashed winner -> the owner re-picks a live loser (swap works, single hop, other losers re-pointed).
$dead_url = (string) ( $rm->find_redirects_from( (string) get_post_meta( $P['B3'], DupReview::META_FROM, true ) )[0]['url_to'] ?? '' );
wp_trash_post( $P['B'] );
$al = DupReview::check_alerts();
$ok( isset( $al[ $P['B'] ] ) && 'trashed' === $al[ $P['B'] ]['kind'], 'AC4 trashed winner B -> alert' );
$dry = $app->swap( $P['B'], $P['B3'], 't085', true );
$ok( is_array( $dry ) && ! empty( $dry['dead'] ) && 'draft' === get_post_status( $P['B3'] ), 'QA S2 swap dry run with a trashed winner = allowed, nothing written' );
$rp = $app->swap( $P['B'], $P['B3'], 't085' );
$U['B3']  = (string) get_permalink( $P['B3'] );
$U['B3r'] = (string) get_permalink( $P['B3r'] );
$ok( is_array( $rp ) && 'publish' === get_post_status( $P['B3'] ) && 'publish' === get_post_status( $P['B3r'] ) && 'trash' === get_post_status( $P['B'] ), 'QA S2 swap with a trashed winner: B3 (UA + RU) published, B stays in the trash (' . ( is_wp_error( $rp ) ? $rp->get_error_message() : '' ) . ')' );
$ok( $P['B3'] === (int) get_post_meta( $P['A'], DupReview::META_OF, true ) && $P['B3r'] === (int) get_post_meta( $P['Ar'], DupReview::META_OF, true ), 'QA S2 other loser A re-pointed to B3 (meta UA + RU)' );
$single_hop( home_url( '/' . get_post_meta( $P['A'], DupReview::META_FROM, true ) . '/' ), $U['B3'], 'QA S2 trashed-winner swap: loser A (UA)' );
$single_hop( home_url( '/' . get_post_meta( $P['Ar'], DupReview::META_FROM, true ) . '/' ), $U['B3r'], 'QA S2 trashed-winner swap: loser A (RU)' );
$ok( '' !== $dead_url && array() === $rm->find_redirects_to( $dead_url ) && array() === $rm->find_redirects_from( Merger::path( $U['B3'] ) ) && ! isset( DupReview::check_alerts()[ $P['B'] ] ), 'QA S2 no row left pointing at the dead winner URL, none from B3, alert cleared' );

// Redirections OFF -> refusal (adapter absent).
$off = new DupApplier( null, null, null, false );
$ok( is_wp_error( $off->plan( $P['G'], [ $P['H'] ] ) ) && 'publish' === get_post_status( $P['H'] ), 'AC10 Rank Math Redirections OFF -> refused, nothing changes' );
$ok( 0 === $http_out, 'no partner / external HTTP request (' . $http_out . ')' );
$ok( $hash0 === md5( (string) wp_json_encode( $wpdb->get_results( "SELECT p.ID, p.post_status, p.post_name, p.post_modified FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_vx_partner_id' AND p.post_title NOT LIKE 't085%' ORDER BY p.ID" ) ) ), 'real Protovar products untouched (no status / slug / modified change)' );

// ---------------------------------------------------------------- Cleanup.
$fixture = '';
foreach ( glob( $tmp . '/f*/*.xml' ) ?: [] as $f ) {
	wp_delete_file( $f );
}
foreach ( glob( $tmp . '/f*' ) ?: [] as $d ) {
	@rmdir( $d );
}
@rmdir( $tmp );
foreach ( array_reverse( $restore ) as $fn ) {
	$fn();
}
$restore = [];
if ( 'keep' === $mode ) {
	WP_CLI::log( 'KEPT t085 data. Winner B: ' . $U['B'] . ' | applied K/L, B/A/B3, C/D. Remove later: wp eval-file ' . basename( __FILE__ ) . ' cleanup' );
	DupReview::refresh();
	echo "\n" . ( $total - $fails ) . "/$total checks passed" . ( $fails > 0 ? ", $fails FAILED" : '' ) . "\n";
	return;
}
$cleanup();
$ok( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE 't085%' AND post_type IN ( 'product', 'product_variation' )" ), 'AC13 cleanup: no t085 product left (count check only)' );
$ok( array() === array_filter( $rm->find_redirects_matching( 't085' ), static fn( array $r ): bool => ! in_array( (int) $r['id'], $pre_rows, true ) && str_contains( (string) wp_json_encode( $r['sources'] ), 't085' ) ), 'AC13 cleanup: no t085 redirect row of this run left (pre-existing foreign rows: ' . count( $pre_rows ) . ')' );
$ok( $demo0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = '_vx_demo'" ), 'demo products untouched' );
foreach ( [ '/', '/ru/' ] as $path ) {
	[ $code ] = $head( home_url( $path ) );
	$ok( 200 === $code, "AC13 $path renders" );
}
echo "\n" . ( $total - $fails ) . "/$total checks passed" . ( $fails > 0 ? ", $fails FAILED" : '' ) . "\n";
if ( $fails > 0 ) {
	exit( 1 );
}
