<?php
/**
 * DEV ONLY (TASK-082). Checks of the Protovar daily cap / per-run chunk for NEW offers on the LOCAL site.
 *
 * Run: `VXPV_FEED_DIR=<dir with ua.xml + ru.xml> wp eval-file wp-content/plugins/vextra-core/scripts/dev/check-protovar-82.php [static]`
 *   - `static`: read-only (code checks + NewQueue unit checks on crafted offers). Nothing is written.
 *   - default (full): + fixture-feed runs with cap 5 / chunk 2 (filters) and simulated days (filter `vextra/protovar/today`, days in 2099
 *     so real creations of today never mix in): AC1-AC12 + edges, admin handler security, RU card strings, `queue` subprocess (AC8).
 * VXPV_FEED_DIR = cached copy of the real feeds; the imported base offers are read from it (the partner is never contacted). The full
 * mode aborts before any write when the base offers differ from the imported products (hash), so real products are never changed.
 * The same file is also loaded with `--require` by the AC8 subprocess (env VX82_*): it then only adds the fixture filters.
 *
 * SAFETY: DB dump (`protovar-t082`, VX_BACKUP_DIR) before the first fixture run; `pre_http_request` blocks every request except the local
 * site; test offers / products carry the prefix `t082` and are deleted by recorded id only (id > 1 + prefix asserted); options touched
 * (cap, snapshot, stats, feed categories, group review) are restored; leftovers are listed. Exit code 1 on any FAIL.
 *
 * @package Vextra\Core
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.DB.DirectDatabaseQuery, WordPress.WP.AlternativeFunctions

if ( ! function_exists( 'add_filter' ) ) {
	// `--require` mode (AC8 subprocess, before WordPress loads): fixture feed + HTTP block + the test filters, nothing else.
	if ( class_exists( 'WP_CLI' ) && '' !== (string) getenv( 'VX82_FEED_DIR' ) ) {
		$vx82_dir = rtrim( (string) getenv( 'VX82_FEED_DIR' ), '/\\' );
		WP_CLI::add_wp_hook( 'vextra/protovar/feed_source', static fn( $p, $l = 'UA' ) => $vx82_dir . '/' . ( 'RU' === $l ? 'ru.xml' : 'ua.xml' ), 10, 2 );
		WP_CLI::add_wp_hook( 'pre_http_request', static fn( $pre, $req = [], $url = '' ) => ( false !== strpos( (string) $url, '//' . (string) getenv( 'VX82_HOST' ) ) ? $pre : new WP_Error( 'blocked', 'blocked by check-protovar-82' ) ), 1, 3 );
		WP_CLI::add_wp_hook( 'vextra/protovar/today', static fn( $d ) => '' !== (string) getenv( 'VX82_TODAY' ) ? (string) getenv( 'VX82_TODAY' ) : $d );
		WP_CLI::add_wp_hook( 'vextra/protovar/daily_cap', static fn( $c ) => '' !== (string) getenv( 'VX82_CAP' ) ? (int) getenv( 'VX82_CAP' ) : $c );
		WP_CLI::add_wp_hook( 'vextra/protovar/new_per_run', static fn( $c ) => '' !== (string) getenv( 'VX82_CHUNK' ) ? (int) getenv( 'VX82_CHUNK' ) : $c );
	}
	return;
}

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 'wp-cli only' );
}
if ( 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'Dev scripts run only when WP_ENVIRONMENT_TYPE is "local".' );
}

use Vextra\Core\Integrations\Partners\Admin\ProtovarPage;
use Vextra\Core\Integrations\Partners\Protovar\CategoryMap;
use Vextra\Core\Integrations\Partners\Protovar\Cli;
use Vextra\Core\Integrations\Partners\Protovar\Feed;
use Vextra\Core\Integrations\Partners\Protovar\GroupReview;
use Vextra\Core\Integrations\Partners\Protovar\Importer;
use Vextra\Core\Integrations\Partners\Protovar\NewQueue;
use Vextra\Core\Integrations\Partners\Protovar\OfferDto;
use Vextra\Core\Integrations\Partners\Protovar\ProductBuilder;
use Vextra\Core\Integrations\Partners\Protovar\Protovar;
use Vextra\Core\Integrations\Partners\Protovar\Sync;
use Vextra\Core\Integrations\Partners\Protovar\TextState;
use Vextra\Core\Integrations\Partners\Protovar\VariableBuilder;
use Vextra\Core\Support\Schema;

global $wpdb;

$static = isset( $args[0] ) && 'static' === $args[0]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
$fails  = 0;
$total  = 0;
$ok     = static function ( bool $cond, string $label ) use ( &$fails, &$total ): void {
	++$total;
	if ( ! $cond ) {
		++$fails;
		echo "FAIL: $label\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
};
$home  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
$plugin_dir = dirname( __DIR__, 2 );

// ================================================================ Static: code checks (AC7 reachability, AC13 no front-end hook).
$src_of = static fn( string $rel ): string => (string) file_get_contents( $plugin_dir . '/src/' . $rel );
$sync_c = $src_of( 'Integrations/Partners/Protovar/Sync.php' );
$ok( 1 === substr_count( $sync_c, "\$opts['ignore_cap']" ) && false !== strpos( $sync_c, "\$cli && ! empty( \$opts['ignore_cap'] )" ), 'AC7 ignore_cap read once, only under WP-CLI (Sync::pace)' );
$ok( 1 === preg_match( "/function on_sync\(.*?\{(.*?)\n\t\}/s", $sync_c, $m ) && false === strpos( $m[1], 'ignore' ) && false === strpos( $m[1], 'chunk' ), 'AC7 AS sync action passes only the trigger' );
$ok( 1 === preg_match( "/function on_import\(\): void \{(.*?)\n\t\}/s", $sync_c, $m ) && "\n\t\t\$this->start( 'import', [] );" === $m[1], 'AC7 AS import action passes no options' );
foreach ( [ 'Integrations/Partners/Admin/ProtovarPage.php', 'Integrations/Partners/Protovar/Webhook.php', 'Integrations/Partners/Admin/PricingAjax.php' ] as $rel ) {
	$ok( false === stripos( $src_of( $rel ), 'ignore_cap' ) && false === stripos( $src_of( $rel ), 'ignore-cap' ), "AC7 $rel never reads ignore_cap" );
}
$nq = $src_of( 'Integrations/Partners/Protovar/NewQueue.php' );
$ok( 0 === preg_match( '/add_action|add_filter/', $nq ), 'NewQueue registers no hooks' );
$ok( 0 === preg_match( '/wp_delete_post|wp_trash_post|->delete\(/', $nq . $sync_c ), 'no delete / trash in NewQueue / Sync' );
$ok( false !== strpos( $src_of( 'Integrations/Partners/Admin/ProtovarPage.php' ), "add_action( 'admin_post_vextra_pv_save_cap'" ), 'AC9 admin-post action registered (no nopriv)' );
$ok( false === strpos( $src_of( 'Integrations/Partners/Admin/ProtovarPage.php' ), 'admin_post_nopriv_vextra_pv_save_cap' ), 'AC9 no nopriv handler' );

// ================================================================ Static: NewQueue unit checks (AC6 + budget math).
$pics2 = [ 'https://protovar.com.ua/t082/a.webp', 'https://protovar.com.ua/t082/b.webp' ];
$long  = static fn( int $n ): string => str_repeat( 'Тестовий опис товару для перевірки черги. ', (int) ceil( $n / 42 ) );
$prm   = [ [ 'Матеріал', 'Пластик' ], [ 'Колір', 'Чорний' ], [ 'Тип', 'Ліхтар' ], [ 'Країна', 'Китай' ] ];
$offer = static function ( string $id, string $cat, bool $gate, int $len, float $price = 100.0 ) use ( $pics2, $long, $prm ): array {
	return [ $id, 't082 товар ' . $id, 't082 товар ' . $id, $price, true, $cat, $gate ? $pics2 : [ $pics2[0] ], 'T082-' . $id, '', $long( $len ), $gate ? $prm : [], false ];
};
$cats   = [ '20', '10' ];
$rows_u = [
	[ $offer( '5', '10', true, 300 ), 1 ],
	[ $offer( '9', '20', false, 50 ), 1 ],
	[ $offer( '7', '20', true, 200 ), 1 ],
	[ $offer( '3', '20', true, 200 ), 1 ],
	[ $offer( '8', '20', true, 400 ), 1 ],
	[ $offer( '1', '99', true, 900 ), 1 ],
	[ $offer( '11', '20', false, 900 ), 0 ], // Category import OFF / unmapped: never queued.
	[ $offer( '12', '20', true, 900, 0.0 ), 1 ], // No price: never queued (logged as before).
];
$singles = static function ( array $rows ): array {
	$u = [];
	foreach ( array_keys( $rows ) as $i ) {
		$u[] = [
			't' => 's',
			'r' => [ $i ],
			'g' => null,
		];
	}
	return $u;
};
$lim   = static fn( int $cap, int $created, int $chunk, bool $ign = false ): array => [
	'cap'        => $cap,
	'created'    => $created,
	'chunk'      => $chunk,
	'ignore_cap' => $ign,
];
$order = static fn( array $sel ): array => array_map( static fn( $q ) => implode( '+', $q['ids'] ), $sel['queue'] );
$s1    = NewQueue::select( $rows_u, $singles( $rows_u ), [], [], $cats, $lim( 500, 0, 50 ) );
$ok( [ '8', '3', '7', '9', '5', '1' ] === $order( $s1 ), 'AC6 order: category order, gate pass first, longer text first, offer id asc (' . implode( ',', $order( $s1 ) ) . ')' );
$s2  = NewQueue::select( $rows_u, array_reverse( $singles( $rows_u ) ), [], [], $cats, $lim( 500, 0, 50 ) );
$ok( $order( $s1 ) === $order( $s2 ), 'AC6 order deterministic (input order shuffled)' );
$gone = $rows_u;
unset( $gone[4] );
$ok( ! in_array( '8', $order( NewQueue::select( $gone, $singles( $gone ), [], [], $cats, $lim( 500, 0, 50 ) ) ), true ), 'AC6 offer removed from the feed leaves the queue' );
$ok( [ '5', '1' ] === array_slice( $order( NewQueue::select( $rows_u, $singles( $rows_u ), [], [], [ '10' ], $lim( 500, 0, 50 ) ) ), 0, 2 ), 'AC6 category order follows the mapping order input' );
$s_known = NewQueue::select( $rows_u, $singles( $rows_u ), [ '8' => [ 1, 'publish' ] ], [ '3' => [ 2, 3, 'x' ] ], $cats, $lim( 500, 0, 50 ) );
$ok( ! in_array( '8', $order( $s_known ), true ) && ! in_array( '3', $order( $s_known ), true ) && 8 === count( $s_known['units'] ), 'known offers are not new; every unit passes through' );
$take = static fn( array $sel ): array => array_values( array_map( static fn( $q ) => implode( '+', $q['ids'] ), array_filter( $sel['queue'], static fn( $q ) => $q['take'] ) ) );
$ok( [ '8', '3' ] === $take( NewQueue::select( $rows_u, $singles( $rows_u ), [], [], $cats, $lim( 5, 0, 2 ) ) ), 'AC1 cap 5 chunk 2: first run takes 2' );
$ok( [ '8' ] === $take( NewQueue::select( $rows_u, $singles( $rows_u ), [], [], $cats, $lim( 5, 4, 2 ) ) ), 'AC1 created 4 of 5: takes 1' );
$ok( [] === $take( NewQueue::select( $rows_u, $singles( $rows_u ), [], [], $cats, $lim( 5, 5, 2 ) ) ), 'AC1 cap reached: takes 0' );
$ok( [] === $take( NewQueue::select( $rows_u, $singles( $rows_u ), [], [], $cats, $lim( 0, 0, 2 ) ) ), 'Edge cap 0: no creation' );
$ok( [ '8', '3' ] === $take( NewQueue::select( $rows_u, $singles( $rows_u ), [], [], $cats, $lim( 5, 5, 2, true ) ) ), 'AC7 ignore_cap: daily cap skipped, chunk kept' );
$sel_c = NewQueue::select( $rows_u, $singles( $rows_u ), [], [], $cats, $lim( 5, 0, 2 ) );
$ok( 2 === $sel_c['stats']['take_offers'] && 4 === $sel_c['stats']['queued_offers'] && 8 - 4 === count( $sel_c['units'] ), 'trimmed units: deferred new singles dropped, others kept' );
[ $cr, $cu ] = NewQueue::compact( $rows_u, $sel_c['units'] );
$ok( count( $cr ) === count( $cu ) && (string) $cr[ $cu[0]['r'][0] ][0][0] === (string) $rows_u[ $sel_c['units'][0]['r'][0] ][0][0], 'compact: rows renumbered, units point at the same offers' );
// Groups: a new group of 4 (p = 0) and singles behind it.
$g_rows = [];
foreach ( [ '31', '32', '33', '34' ] as $id ) {
	$g_rows[] = [ $offer( $id, '20', true, 800 ), 1 ];
}
$g_rows[]  = [ $offer( '41', '20', false, 10 ), 1 ];
$g_rows[]  = [ $offer( '42', '20', false, 10 ), 1 ];
$g_units   = [
	[
		't'   => 'g',
		'r'   => [ 0, 1, 2, 3 ],
		'key' => str_repeat( 'a', 32 ),
		'p'   => 0,
		'd'   => '',
	],
	[
		't' => 's',
		'r' => [ 4 ],
		'g' => null,
	],
	[
		't' => 's',
		'r' => [ 5 ],
		'g' => null,
	],
];
$sg = NewQueue::select( $g_rows, $g_units, [], [], $cats, $lim( 5, 2, 10 ) );
$ok( [ '41', '42' ] === $take( $sg ) && 2 === count( $sg['units'] ), 'AC4 group of 4 with 3 left today waits whole, singles behind it go' );
$sg = NewQueue::select( $g_rows, $g_units, [], [], $cats, $lim( 3, 0, 2 ) );
$ok( [ '31+32+33+34' ] === $take( $sg ) && 1 === count( $sg['units'] ) && [ 0, 1, 2, 3 ] === $sg['units'][0]['r'], 'AC4 starvation rule: first unit of the day taken whole (4 > cap 3 > chunk 2)' );
// Existing parent with a new member.
$p_units = [
	[
		't'   => 'g',
		'r'   => [ 0, 1, 2 ],
		'key' => str_repeat( 'b', 32 ),
		'p'   => 77,
		'd'   => '',
	],
];
$vidx    = [
	'31' => [ 1, 77, 'b' ],
	'32' => [ 2, 77, 'b' ],
];
$sp      = NewQueue::select( $g_rows, $p_units, [], $vidx, $cats, $lim( 5, 5, 2 ) );
$ok( 1 === count( $sp['units'] ) && [ 0, 1 ] === $sp['units'][0]['r'] && 1 === $sp['stats']['queued_offers'], 'AC5 deferred new variation left out; known members keep syncing' );
$sp = NewQueue::select( $g_rows, $p_units, [], $vidx, $cats, $lim( 5, 0, 2 ) );
$ok( [ 0, 1, 2 ] === $sp['units'][0]['r'] && 1 === $sp['stats']['take_offers'], 'AC5 new variation of an existing parent counted as one new offer' );
// Day + cap parsing.
$f = static fn() => '2099-01-05';
add_filter( 'vextra/protovar/today', $f );
$ok( '2099-01-05' === NewQueue::today(), 'AC2 today filter' );
remove_filter( 'vextra/protovar/today', $f );
$ok( wp_date( 'Y-m-d' ) === NewQueue::today(), 'today = site-local date' );
$ok( [ 7, false ] === NewQueue::parse_cap( '7' ) && [ 5000, true ] === NewQueue::parse_cap( '99999' ) && null === NewQueue::parse_cap( '-3' ) && null === NewQueue::parse_cap( 'abc' ) && null === NewQueue::parse_cap( '' ) && [ 0, false ] === NewQueue::parse_cap( '0' ), 'AC9 cap parsing (7 / 99999 clamp / -3 / abc / empty / 0)' );
$ok( null === NewQueue::days( 0, 500 ) && null === NewQueue::days( 10, 0 ) && 3 === NewQueue::days( 1001, 500 ), 'estimated days: ceil, null for empty / cap 0' );

if ( $static ) {
	echo "\n" . ( $total - $fails ) . "/$total checks passed (static)" . ( $fails > 0 ? ", $fails FAILED" : '' ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( $fails > 0 ? 1 : 0 );
}

// ================================================================ FULL MODE.
$src = rtrim( (string) getenv( 'VXPV_FEED_DIR' ), '/\\' );
if ( '' === $src || ! is_file( $src . '/ua.xml' ) ) {
	WP_CLI::error( 'Full mode needs VXPV_FEED_DIR (cached copy of the feeds).' );
}
$pll   = \Vextra\Core\Plugin::instance()->integration( 'polylang' );
$log_t = Schema::log_table();
$log0  = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$log_t}" ); // phpcs:ignore WordPress.DB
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
add_filter(
	'pre_http_request',
	static function ( $pre, $req, $url ) use ( $home ) {
		$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );
		return $host === $home ? $pre : new WP_Error( 'blocked', 'blocked by check-protovar-82' );
	},
	1,
	3
);
$fixture = '';
add_filter(
	'vextra/protovar/feed_source',
	static function ( $p, $l ) use ( &$fixture, $src ) {
		return ( '' !== $fixture ? $fixture : $src ) . '/' . ( 'RU' === $l ? 'ru.xml' : 'ua.xml' );
	},
	10,
	2
);
if ( Sync::locked() ) {
	WP_CLI::error( 'A Protovar run holds the lock (Action Scheduler / another shell): try later. Nothing written.' );
}

// Base offers (imported) from the cached copy; abort before any write when they differ from the products.
$imp   = new Importer();
$index = $imp->index( true );
$vidx0 = VariableBuilder::index();
$base  = [];
$feed  = new Feed();
foreach ( $feed->offers() as $o ) {
	if ( isset( $index[ $o->id ] ) || isset( $vidx0[ $o->id ] ) ) {
		$base[ $o->id ] = $o;
	}
}
$diff = 0;
foreach ( $base as $o ) {
	if ( isset( $index[ $o->id ] ) ) {
		$p     = wc_get_product( $index[ $o->id ][0] );
		$diff += $p instanceof WC_Product && ProductBuilder::hash( $o ) === (string) $p->get_meta( ProductBuilder::META_HASH, true ) ? 0 : 1;
	}
}
if ( 0 !== $diff || array() === $base ) {
	WP_CLI::error( "Base offers differ from the imported products ($diff) or are empty: refresh VXPV_FEED_DIR first. Nothing written." );
}
$names = [];
foreach ( CategoryMap::all() as $cid => $row ) {
	$names[ (string) $cid ] = $row['name'];
}
$imp_cats = array_map( 'strval', array_keys( CategoryMap::importable() ) );
if ( count( $imp_cats ) < 2 ) {
	WP_CLI::error( 'Needs 2 import-ON mapped categories.' );
}
[ $c_a, $c_b ] = [ $imp_cats[0], $imp_cats[1] ];
$pics          = [];
foreach ( $base as $o ) {
	if ( count( $o->pictures ) >= 2 ) {
		$pics = array_slice( $o->pictures, 0, 2 );
		break;
	}
}
$ok( array() !== $pics, 'base offer with 2 pictures found (reused, no download)' );

// Snapshot + restore of every option the runs touch.
$opts_keep = [ NewQueue::OPTION_CAP, NewQueue::STATS, Sync::STATS, Sync::CATS, GroupReview::OPTION ];
$saved     = [];
foreach ( $opts_keep as $k ) {
	$saved[ $k ] = get_option( $k, null );
}
$gfile   = ( new Feed() )->private_dir();
$gfile   = is_string( $gfile ) ? GroupReview::path( $gfile, true ) : '';
$gsaved  = '' !== $gfile && is_file( $gfile ) ? (string) file_get_contents( $gfile ) : null;
$restore[] = static function () use ( $saved, $gfile, $gsaved ): void {
	foreach ( $saved as $k => $v ) {
		if ( null === $v ) {
			delete_option( $k );
		} else {
			update_option( $k, $v, NewQueue::OPTION_CAP === $k );
		}
	}
	if ( '' !== $gfile && null !== $gsaved ) {
		file_put_contents( $gfile, $gsaved );
	}
	// The run lock is never deleted here: our runs release it themselves; a foreign lock is not ours to remove.
};

// Fixture writer (UA + RU YML).
$tmp = trailingslashit( get_temp_dir() ) . 'vx-t082-' . wp_generate_password( 6, false );
wp_mkdir_p( $tmp );
$write = static function ( string $tag, array $offers, array $cat_names ) use ( $tmp, &$fixture ): void {
	$x   = static fn( string $s ): string => htmlspecialchars( $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	$ua  = '<?xml version="1.0" encoding="UTF-8"?><yml_catalog><shop><categories>';
	$ru  = $ua;
	foreach ( $cat_names as $id => $name ) {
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
	$dir = $tmp . '/' . $tag;
	wp_mkdir_p( $dir );
	file_put_contents( $dir . '/ua.xml', $ua . '</offers></shop></yml_catalog>' );
	file_put_contents( $dir . '/ru.xml', $ru . '</offers></shop></yml_catalog>' );
	$fixture = $dir;
};
$restore[] = static function () use ( $tmp ): void {
	foreach ( (array) glob( $tmp . '/*/*.xml' ) as $f ) {
		wp_delete_file( (string) $f );
	}
	foreach ( (array) glob( $tmp . '/*', GLOB_ONLYDIR ) as $d ) {
		@rmdir( (string) $d ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
	@rmdir( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
};
$with = static function ( OfferDto $o, array $c ): OfferDto {
	$v = array_merge( get_object_vars( $o ), $c );
	return new OfferDto( $v['id'], $v['nameUa'], $v['nameRu'], (float) $v['price'], (bool) $v['available'], $v['categoryId'], $v['pictures'], $v['vendorCode'], $v['vendor'], $v['description'], $v['params'], (bool) $v['ruMissing'] );
};

// t082 offers: 12 singles (6 + 6 in the two import-ON categories), half pass the gate inputs.
$words = [ 'альфа', 'бета', 'гамма', 'дельта', 'епсилон', 'зета', 'ета', 'тета', 'йота', 'каппа', 'лямбда', 'омега' ];
$t082  = [];
foreach ( $words as $i => $w ) {
	$id          = 't082' . sprintf( '%03d', $i + 1 );
	$cat         = $i < 6 ? $c_a : $c_b;
	$gate        = 0 === $i % 2;
	$t082[ $id ] = new OfferDto( $id, 't082 Тестовий ліхтарик ' . $w, 't082 Тестовый фонарик ' . $w, 150.0 + $i, true, $cat, $gate ? $pics : [ $pics[0] ], 'T082-' . ( $i + 1 ), '', $long( $gate ? 160 + 20 * $i : 60 ), $gate ? [ [ 'Матеріал', 'Пластик' ], [ 'Тип', 'Кишеньковий' ], [ 'Живлення', 'Батарейки' ] ] : [] );
}
$cat_names = [
	$c_a => $names[ $c_a ],
	$c_b => $names[ $c_b ],
];
$fx_base = $base;
$days    = [ 'd' => '2099-01-01' ];
$cap     = [ 'v' => 5 ];
$chunk   = [ 'v' => 2 ];
// Closures by reference (arrow functions would freeze the first value).
add_filter(
	'vextra/protovar/today',
	static function () use ( &$days ) {
		return $days['d'];
	}
);
add_filter(
	'vextra/protovar/daily_cap',
	static function () use ( &$cap ) {
		return $cap['v'];
	}
);
add_filter(
	'vextra/protovar/new_per_run',
	static function () use ( &$chunk ) {
		return $chunk['v'];
	}
);

// Sitemap spy: invalidations that come from Sync::finish().
$spy = [
	'finish' => 0,
	'all'    => 0,
];
add_filter(
	'rank_math/sitemap/invalidate_storage',
	static function ( $go ) use ( &$spy ) {
		++$spy['all'];
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 12 ) as $fr ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			if ( 'finish' === ( $fr['function'] ?? '' ) && Sync::class === ( $fr['class'] ?? '' ) ) {
				++$spy['finish'];
				break;
			}
		}
		return $go;
	}
);

// Recorded ids (UA + RU + variations) of t082 offers.
$ids = [];
$rec = static function () use ( &$ids, $pll ): void {
	foreach ( ( new Importer() )->index( true ) as $oid => $r ) {
		if ( str_starts_with( (string) $oid, 't082' ) ) {
			$ids[ 'p' . (int) $r[0] ] = (int) $r[0];
			$ru                       = (int) $pll->translate_post( (int) $r[0], 'ru' );
			if ( $ru > 1 && $ru !== (int) $r[0] ) {
				$ids[ 'p' . $ru ] = $ru;
			}
		}
	}
	foreach ( VariableBuilder::index() as $oid => $r ) {
		if ( str_starts_with( (string) $oid, 't082' ) ) {
			foreach ( [ (int) $r[1], (int) $pll->translate_post( (int) $r[1], 'ru' ) ] as $pid ) {
				if ( $pid > 1 ) {
					$ids[ 'p' . $pid ] = $pid;
				}
			}
		}
	}
};
$cleanup = static function () use ( &$ids, $rec ): array {
	$rec();
	$left = [];
	foreach ( $ids as $k => $id ) {
		$p = wc_get_product( $id );
		if ( ! $p instanceof WC_Product ) {
			unset( $ids[ $k ] );
			continue;
		}
		if ( $id <= 1 || ( 0 !== stripos( $p->get_name(), 't082' ) && 0 !== stripos( (string) $p->get_sku(), 'PV-t082' ) ) ) {
			$left[] = $id;
			continue;
		}
		$p->delete( true ); // Variable parents take their variations.
		unset( $ids[ $k ] );
	}
	return $left;
};
$restore[] = static function () use ( $cleanup ): void {
	$cleanup();
};
$stamps  = static fn( string $day ): int => NewQueue::created_today( $day );
$t_stamp = static fn( string $day ): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", ProductBuilder::META_CREATED_DAY, $day ) );
$sync    = new Sync();
$cli     = new Cli( new Protovar() );
$need_fx = static function () use ( &$fixture ): void {
	if ( '' === $fixture || ! is_file( $fixture . '/ua.xml' ) ) {
		WP_CLI::error( 'No fixture feed set: refusing to run against the cached / real feed.' );
	}
};
$run     = static function ( array $opts = [] ) use ( $sync, $rec, $need_fx ) {
	$need_fx();
	$r = $sync->start( 'sync', [ 'inline' => true ] + $opts );
	$rec();
	return is_wp_error( $r ) ? $r : (array) $r;
};
$logs = static function ( string $like ) use ( $wpdb, $log_t, &$log0 ): array {
	return (array) $wpdb->get_col( $wpdb->prepare( "SELECT message FROM {$log_t} WHERE id > %d AND message LIKE %s ORDER BY id ASC", $log0, $like ) ); // phpcs:ignore WordPress.DB
};
$t_ids = static function () use ( $imp ): array {
	$out = [];
	foreach ( $imp->index( true ) as $oid => $r ) {
		if ( str_starts_with( (string) $oid, 't082' ) ) {
			$out[ (string) $oid ] = (int) $r[0];
		}
	}
	ksort( $out );
	return $out;
};

// ---- DB dump before the first fixture run.
$dump = Sync::dump( 'protovar-t082' );
$ok( ! is_wp_error( $dump ), 'DB dump taken before the fixture runs (' . ( is_wp_error( $dump ) ? $dump->get_error_message() : wp_basename( (string) $dump ) ) . ')' );
if ( is_wp_error( $dump ) ) {
	WP_CLI::error( 'No DB dump: stop.' );
}

// ---- Base run = 0 changes (proves the fixture base equals the products).
$write( 'f0', $fx_base, $cat_names );
$r = $run();
$ok( is_array( $r ) && 'ok' === ( $r['status'] ?? '' ) && 0 === (int) $r['created'] && 0 === (int) $r['updated'] && 0 === (int) $r['queued'], 'base fixture run: 0 creates / updates, empty queue (' . ( is_wp_error( $r ) ? $r->get_error_message() : (string) wp_json_encode( $r, JSON_UNESCAPED_UNICODE ) ) . ')' );

// ---- AC8 (before AC1): queue report is read-only and names the first two of this run.
$f1 = $fx_base + $t082;
$write( 'f1', $f1, $cat_names );
$snap_db = static function () use ( $wpdb ): string {
	return md5(
		(string) wp_json_encode(
			[
				$wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ( %s, %s, %s, %s, %s, %s ) ORDER BY option_name", NewQueue::STATS, NewQueue::OPTION_CAP, Sync::STATS, Sync::CATS, Sync::LOCK, GroupReview::OPTION ) ),
				$wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ),
				$wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta}" ),
				$wpdb->get_var( "SELECT MAX(meta_id) FROM {$wpdb->postmeta}" ),
			]
		)
	);
};
$dumps0 = defined( 'VX_BACKUP_DIR' ) ? count( (array) glob( rtrim( (string) VX_BACKUP_DIR, '/\\' ) . '/*' ) ) : 0;
$h0     = $snap_db();
$q      = $sync->queue_report();
if ( is_wp_error( $q ) ) {
	echo 'queue_report: ' . $q->get_error_message() . "
"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}
$ok( is_array( $q ) && 12 === (int) $q['stats']['total_offers'] && 2 === (int) $q['stats']['take_offers'] && 10 === (int) $q['stats']['queued_offers'] && 5 === (int) $q['stats']['remaining'], 'AC8 queue_report: 12 queued, this run 2, after 10, remaining 5' );
$first2 = is_array( $q ) ? array_values( array_map( static fn( $x ) => (string) $x['ids'][0], array_filter( (array) $q['queue'], static fn( $x ) => $x['take'] ) ) ) : [];
$ok( 6 === (int) ( $q['stats']['all_category'][ $c_a ] ?? 0 ) && 6 === (int) ( $q['stats']['all_category'][ $c_b ] ?? 0 ), 'AC8 queued per category 6 + 6' );
$ok( ! empty( $q['queue'][0]['gate'] ) && (string) $q['queue'][0]['cat'] === $c_a, 'AC6 first queued unit: first category, gate pass' );
// Subprocess = the real `wp vextra protovar queue --format=json` (fixture through --require).
putenv( 'VX82_FEED_DIR=' . $fixture );
putenv( 'VX82_TODAY=' . $days['d'] );
putenv( 'VX82_CAP=5' );
putenv( 'VX82_CHUNK=2' );
putenv( 'VX82_HOST=' . $home );
$sub  = WP_CLI::runcommand(
	'vextra protovar queue --format=json --list=5 --path=' . str_replace( '\\', '/', ABSPATH ) . ' --require=' . str_replace( '\\', '/', __FILE__ ),
	[
		'launch'     => true,
		'return'     => 'all',
		'exit_error' => false,
	]
);
$json = json_decode( (string) $sub->stdout, true );
$ok( 0 === (int) $sub->return_code && is_array( $json ) && 5 === (int) $json['daily_cap'] && 12 === (int) $json['queued_offers'] && 2 === (int) $json['this_run'] && 3 === (int) $json['estimated_days'] && 5 === count( (array) $json['units'] ) && 2 === count( (array) $json['by_category'] ), 'AC8 `wp vextra protovar queue --format=json`: valid JSON, cap/queued/this run/days/units/categories (' . substr( trim( (string) $sub->stderr ), 0, 200 ) . ')' );
$ok( $h0 === $snap_db(), 'AC8 queue (in-process + subprocess) wrote nothing (options / posts / postmeta unchanged)' );
$ok( $dumps0 === ( defined( 'VX_BACKUP_DIR' ) ? count( (array) glob( rtrim( (string) VX_BACKUP_DIR, '/\\' ) . '/*' ) ) : 0 ), 'AC8 no dump file written by queue' );

// ---- AC1 / AC10 / AC11 / AC12: three runs 2, 2, 1, then 0 (cap 5, chunk 2) through the CLI command.
$made = [];
$fin  = [];
$cnt  = [];
$lc   = 0;
for ( $i = 1; $i <= 4; $i++ ) {
	$before         = count( $t_ids() );
	$spy['finish']  = 0;
	$need_fx();
	$cli->sync( [], [] );
	$rec();
	$made[ $i ] = count( $t_ids() ) - $before;
	if ( 1 === $i ) {
		$after1 = array_keys( $t_ids() );
	}
	$fin[ $i ]  = $spy['finish'];
	$cnt[ $i ]  = $stamps( $days['d'] );
}
$ok( [ 1 => 2, 2 => 2, 3 => 1, 4 => 0 ] === $made, 'AC1 four runs create 2, 2, 1, 0 (' . implode( ',', $made ) . ')' );
$ok( 5 === $t_stamp( $days['d'] ) && 5 === $cnt[4], 'AC1 SQL count of _vx_pv_created_day = 5' );
$tid = $t_ids();
sort( $first2 );
$ok( $first2 === $after1, 'AC6 run 1 created exactly the two units the queue report named (' . implode( ',', $first2 ) . ')' );
$ru_ok = 0;
foreach ( $tid as $id ) {
	$ru     = (int) $pll->translate_post( $id, 'ru' );
	$ru_ok += $ru > 1 && $ru !== $id && 'publish' === get_post_status( $ru ) ? 1 : 0;
}
$ok( 5 === $ru_ok, 'AC1 every new UA product has its RU twin' );
$pub = 0;
foreach ( $tid as $id ) {
	$pub += 'publish' === get_post_status( $id ) ? 1 : 0;
}
$ok( 5 === $pub, 'AC12 new products published as before (valid name / price / pictures / category)' );
$ru_stamp = 0;
foreach ( $tid as $id ) {
	$ru_stamp += '' !== (string) get_post_meta( (int) $pll->translate_post( $id, 'ru' ), ProductBuilder::META_CREATED_DAY, true ) ? 1 : 0;
}
$ok( 0 === $ru_stamp, 'AC1 RU twins carry no day stamp (one unit = UA + RU)' );
$ok( [ 1 => 1, 2 => 1, 3 => 1, 4 => 0 ] === $fin, 'AC11 one sitemap invalidation from Sync::finish per run that created, 0 otherwise (' . implode( ',', $fin ) . ')' );
$sum = $logs( '%нових сьогодні%' );
$ok( 4 <= count( $sum ) && false !== strpos( (string) $sum[ count( $sum ) - 1 ], 'нових сьогодні 5/5, у черзі 7' ), 'AC10 run summary has «нових сьогодні X/cap, у черзі Y» (' . mb_substr( (string) end( $sum ), -40 ) . ')' );
$cap_lines = $logs( 'Ліміт створення нових товарів: відкладено%' );
$ok( 4 === count( $cap_lines ) && false !== strpos( (string) end( $cap_lines ), 'відкладено 7 ' ), 'AC10 one «Ліміт…» info line per capped run (base run: none) (' . count( $cap_lines ) . ')' );
$snapq = NewQueue::snapshot();
$ok( null !== $snapq && 7 === $snapq['queued_offers'], 'AC9 queue snapshot stored by the real run (7 queued)' );

// ---- AC3: cap reached, existing offers still updated, missing still marked.
$ids_now = array_keys( $tid );
[ $o_a, $o_b, $o_c, $o_d ] = array_slice( $ids_now, 0, 4 );
$pc = wc_get_product( $tid[ $o_c ] );
$pc->update_meta_data( TextState::META_LOCK_TEXT, '1' );
$pc->save_meta_data();
$desc_c          = (string) wc_get_product( $tid[ $o_c ] )->get_description( 'edit' );
$f2              = $f1;
$f2[ $o_a ]      = $with( $f1[ $o_a ], [ 'price' => 299.0, 'available' => false ] );
$f2[ $o_b ]      = $with( $f1[ $o_b ], [ 'description' => 'Новий опис t082 B. ' . $f1[ $o_b ]->description ] );
$f2[ $o_c ]      = $with( $f1[ $o_c ], [ 'description' => 'Новий опис t082 C. ' . $f1[ $o_c ]->description, 'price' => 333.0 ] );
unset( $f2[ $o_d ] );
$write( 'f2', $f2, $cat_names );
$need_fx();
$dry_cap = $sync->start( 'sync', [ 'dry' => true ] );
$dry_ign = $sync->start(
	'sync',
	[
		'dry'        => true,
		'ignore_cap' => true,
		'chunk'      => 500,
	]
);
$sum_k   = static function ( $d, string $k ): int {
	$n = 0;
	foreach ( (array) ( $d['categories'] ?? [] ) as $c ) {
		$n += (int) ( $c[ $k ] ?? 0 );
	}
	return $n;
};
$ok( is_array( $dry_cap ) && is_array( $dry_ign ) && $sum_k( $dry_cap, 'would_update' ) === $sum_k( $dry_ign, 'would_update' ) && 3 === $sum_k( $dry_cap, 'would_update' ) && 0 === $sum_k( $dry_cap, 'would_create' ) && 7 === $sum_k( $dry_ign, 'would_create' ), 'AC3 dry run: updates identical with and without the cap (3), creates 0 vs 7' );
$r = $run();
$pa = wc_get_product( $tid[ $o_a ] );
$pb = wc_get_product( $tid[ $o_b ] );
$pc = wc_get_product( $tid[ $o_c ] );
$pd = wc_get_product( $tid[ $o_d ] );
$ok( is_array( $r ) && 0 === (int) $r['created'] && 1 === (int) $r['missing'] && (int) $r['updated'] >= 2, 'AC3 run with cap reached: 0 created, updates applied, 1 missing (updated ' . (int) ( $r['updated'] ?? -1 ) . ')' );
$ok( '299.00' === (string) $pa->get_meta( ProductBuilder::META_DROP ) && 'outofstock' === $pa->get_stock_status(), 'AC3 drop price + stock updated' );
$ok( false !== strpos( $pb->get_description(), 'Новий опис t082 B' ), 'AC3 unlocked description updated' );
$ok( $desc_c === (string) $pc->get_description( 'edit' ) && '333.00' === (string) $pc->get_meta( ProductBuilder::META_DROP ), 'AC3 locked text kept, its price still updated' );
$ok( '' !== (string) $pd->get_meta( ProductBuilder::META_MISSING ) && 'outofstock' === $pd->get_stock_status(), 'AC3 offer gone from the feed marked missing' );

// ---- AC2: next day -> creation again; earlier stamps not counted.
$days['d'] = '2099-01-02';
$before    = count( $t_ids() );
$r         = $run();
$ok( 2 === count( $t_ids() ) - $before && 2 === $stamps( '2099-01-02' ) && 5 === $t_stamp( '2099-01-01' ), 'AC2 next day: 2 new (chunk), day-1 stamps not counted' );

// ---- AC4: new group of 4, 3 left today -> waits whole; singles behind it go.
$grp    = [];
$colors = [
	[ 'червоний', 'красный', 'Червоний' ],
	[ 'синій', 'синий', 'Синій' ],
	[ 'зелений', 'зеленый', 'Зелений' ],
	[ 'чорний', 'черный', 'Чорний' ],
	[ 'білий', 'белый', 'Білий' ],
];
foreach ( $colors as $i => [ $ua, $ru, $param ] ) {
	$id         = 't0829' . ( $i + 1 );
	$grp[ $id ] = new OfferDto( $id, 't082 Термокухоль Зета ' . $ua, 't082 Термокружка Зета ' . $ru, 400.0 + $i, true, $c_a, $pics, 'T082-G' . ( $i + 1 ), '', $long( 900 ), [ [ 'Колір', $param ], [ 'Матеріал', 'Сталь' ], [ 'Тип', 'Термокухоль' ], [ 'Об\'єм', '500 мл' ] ] );
}
$g4 = array_slice( $grp, 0, 4, true );
$f4 = $f2 + $g4;
$write( 'f4', $f4, $cat_names );
$chunk['v'] = 10;
$q4         = $sync->queue_report();
$ok( is_array( $q4 ) && 'g' === ( $q4['queue'][0]['kind'] ?? '' ) && 4 === (int) $q4['queue'][0]['cost'], 'AC4 the group is one queue unit costing 4 (first in order)' );
$before = count( $t_ids() );
$r      = $run();
$gkey   = '';
foreach ( VariableBuilder::index() as $oid => $row ) {
	if ( str_starts_with( (string) $oid, 't0829' ) ) {
		$gkey = (string) $row[2];
	}
}
$ok( '' === $gkey && 3 === count( $t_ids() ) - $before && 5 === $stamps( '2099-01-02' ), 'AC4 group waits whole (nothing of it), 3 singles behind it created' );

// ---- AC4 starvation: new day, cap 3 < 4: group created whole in one run.
$days['d'] = '2099-01-03';
$cap['v']  = 3;
$spy['finish'] = 0;
$r         = $run();
$vix       = VariableBuilder::index();
$gv        = array_filter( $vix, static fn( $row, $oid ) => str_starts_with( (string) $oid, 't0829' ), ARRAY_FILTER_USE_BOTH );
$parent    = (int) ( reset( $gv )[1] ?? 0 );
$ru_parent = $parent > 1 ? (int) $pll->translate_post( $parent, 'ru' ) : 0;
$ok( 4 === count( $gv ) && 1 === count( array_unique( array_column( $gv, 1 ) ) ) && 1 === (int) ( $r['grouped'] ?? 0 ) && 4 === (int) ( $r['variations'] ?? 0 ), 'AC4 starvation rule: group created whole (parent + 4 variations) with cap 3 (variations ' . count( $gv ) . ')' );
$rp = $ru_parent > 1 ? wc_get_product( $ru_parent ) : null;
$ok( $rp instanceof WC_Product_Variable && 4 === count( $rp->get_children() ), 'AC4 RU twin parent + 4 RU variations' );
$ok( 4 === $stamps( '2099-01-03' ) && 0 === count( $t_ids() ) - $before - 3, 'AC4 4 stamps (variations), no single created after the group (cap)' );
$ok( 1 === $spy['finish'], 'AC11 group run: one sitemap invalidation' );
$ok( 'publish' === get_post_status( $parent ), 'AC12 group parent published as before' );

// ---- AC5: new offer joining the existing parent while the cap is reached: deferred, existing variations keep updating, nothing missing.
$f5                = $f4 + [ 't08295' => $grp['t08295'] ];
$f5['t08291']      = $with( $f4['t08291'], [ 'price' => 444.0 ] );
$write( 'f5', $f5, $cat_names );
$red_vid = (int) ( $vix['t08291'][0] ?? 0 );
$r       = $run();
$vix5    = VariableBuilder::index();
$ok( ! isset( $vix5['t08295'] ) && 4 === count( wc_get_product( $parent )->get_children() ), 'AC5 new variation deferred (cap reached)' );
$ok( '444.00' === (string) wc_get_product( $red_vid )->get_meta( ProductBuilder::META_DROP ) && 0 === (int) ( $r['missing'] ?? -1 ), 'AC5 existing variation updated, nothing marked missing' );
$miss = 0;
foreach ( wc_get_product( $parent )->get_children() as $cid ) {
	$miss += '' !== (string) get_post_meta( $cid, ProductBuilder::META_MISSING, true ) ? 1 : 0;
}
$ok( 0 === $miss && 3 === (int) ( $r['queued'] ?? -1 ), 'AC5 no variation flagged missing; queue = 2 singles + 1 variation' );
$days['d'] = '2099-01-04';
$cap['v']  = 5;
$chunk['v'] = 2;
$r         = $run();
$vix6      = VariableBuilder::index();
$ok( isset( $vix6['t08295'] ) && 5 === count( wc_get_product( $parent )->get_children() ) && 2 === $stamps( '2099-01-04' ), 'AC5 next day: the new variation is created and counted (2 = variation + 1 single)' );

// ---- AC7: --ignore-cap creates every queued offer (chunk 50), warning printed + Журнал warning.
$cap['v'] = 2; // Reached today (2 of 2).
$before   = count( $t_ids() );
$need_fx();
$cli->sync(
	[],
	[
		'ignore-cap' => true,
		'chunk'      => '50',
	]
);
$rec();
$ok( 1 === count( $t_ids() ) - $before && 0 === (int) ( NewQueue::snapshot()['queued_offers'] ?? -1 ), 'AC7 --ignore-cap: remaining queued offer created despite the reached cap, queue empty' );
$ok( 1 === count( $logs( '%--ignore-cap, користувач wp-cli%' ) ), 'AC7 Журнал warning for --ignore-cap' );

// ---- Edge cap 0: no creation, updates continue; card says paused. Edge: removed offer leaves the queue.
$cap['v']   = 0;
$z          = new OfferDto( 't082099', 't082 Тестовий ліхтарик сигма', 't082 Тестовый фонарик сигма', 120.0, true, $c_b, $pics, 'T082-99', '', $long( 200 ), [] );
$f6         = $f5 + [ 't082099' => $z ];
$f6['t08291'] = $with( $f5['t08291'], [ 'price' => 455.0 ] );
$write( 'f6', $f6, $cat_names );
$r = $run();
$ok( ! isset( $t_ids()['t082099'] ) && 1 === (int) ( $r['queued'] ?? -1 ) && '455.00' === (string) wc_get_product( $red_vid )->get_meta( ProductBuilder::META_DROP ), 'Edge cap 0: nothing created, queue 1, updates continue' );
$f7 = $f6;
unset( $f7['t082099'] );
$write( 'f7', $f7, $cat_names );
$q7 = $sync->queue_report();
$ok( is_array( $q7 ) && 0 === (int) $q7['stats']['total_offers'], 'AC6 offer removed from the feed disappears from the next queue' );
// Edge renumbering: category renamed in the feed -> its new offers leave the queue; the next real run stores no stale count.
$write( 'f6r', $f6, [ $c_a => $names[ $c_a ], $c_b => $names[ $c_b ] . ' t082 renamed' ] );
$q8 = $sync->queue_report();
$ok( is_array( $q8 ) && 0 === (int) $q8['stats']['total_offers'], 'Edge renumbered category: its offers drop out of the queue' );
$r = $run();
$ok( 0 === (int) ( NewQueue::snapshot()['queued_offers'] ?? -1 ), 'Edge renumbered category: next real run stores queued 0 (no stale count)' );
$write( 'f6', $f6, $cat_names );

// ---- AC9: admin card + cap handler security.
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
$call = static function () use ( $page ): string {
	try {
		$page->handle_save_cap();
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	}
	return 'none';
};
$sub_u = wp_insert_user(
	[
		'user_login' => 't082-sub-' . wp_generate_password( 5, false, false ),
		'user_pass'  => wp_generate_password(),
		'role'       => 'editor',
	]
);
$restore[] = static function () use ( $sub_u ): void {
	$u = is_wp_error( $sub_u ) ? null : get_userdata( (int) $sub_u );
	if ( $u && (int) $sub_u > 1 && str_starts_with( $u->user_login, 't082-' ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( (int) $sub_u );
	}
};
delete_option( NewQueue::OPTION_CAP );
$post_cap = static function ( string $v, string $nonce_action = 'vextra_pv_save_cap' ) use ( $call ): string {
	$_POST['cap']         = $v;
	$_REQUEST['_wpnonce'] = wp_create_nonce( $nonce_action );
	$res                  = $call();
	unset( $_POST['cap'], $_REQUEST['_wpnonce'] );
	return $res;
};
if ( ! is_wp_error( $sub_u ) ) {
	wp_set_current_user( (int) $sub_u );
	$ok( 'die:403' === $post_cap( '7' ) && null === get_option( NewQueue::OPTION_CAP, null ), 'AC9 non-manager (editor) -> 403, nothing stored' );
}
wp_set_current_user( 1 );
$_POST['cap'] = '7';
unset( $_REQUEST['_wpnonce'] );
$ok( 'die:403' === $call() && null === get_option( NewQueue::OPTION_CAP, null ), 'AC9 missing nonce -> 403' );
unset( $_POST['cap'] );
$ok( 'die:403' === $post_cap( '7', 'vextra_pv_check' ), 'AC9 foreign nonce -> 403' );
$ok( false !== strpos( $post_cap( '7' ), 'vx_notice=cap_saved' ) && 7 === NewQueue::stored_cap(), 'AC9 valid 7 -> saved (notice cap_saved)' );
foreach ( [ '-3', 'abc', '', '1e3', '5 00' ] as $bad ) {
	$ok( false !== strpos( $post_cap( $bad ), 'vx_notice=cap_invalid' ) && 7 === NewQueue::stored_cap(), "AC9 «{$bad}» refused (cap_invalid), 7 kept" );
}
$ok( false !== strpos( $post_cap( '99999' ), 'vx_notice=cap_clamped' ) && 5000 === NewQueue::stored_cap() && 5000 === (int) get_option( NewQueue::OPTION_CAP ), 'AC9 99999 -> clamped 5000 (cap_clamped)' );
$_POST['cap']         = [ '7' ];
$_REQUEST['_wpnonce'] = wp_create_nonce( 'vextra_pv_save_cap' );
$ok( false !== strpos( $call(), 'cap_invalid' ), 'AC9 array input refused' );
unset( $_POST['cap'], $_REQUEST['_wpnonce'] );
$render = static function ( string $notice = '' ) use ( $page ): string {
	$_GET['tab'] = 'products';
	if ( '' !== $notice ) {
		$_GET['vx_notice'] = $notice;
	}
	ob_start();
	$page->render();
	unset( $_GET['tab'], $_GET['vx_notice'] );
	return (string) ob_get_clean();
};
$cap['v'] = 5;
$html     = $render( 'cap_saved' );
$made_d   = NewQueue::created_today();
$ok( false !== strpos( $html, 'Публікація нових товарів' ) && false !== strpos( $html, '<dd>' . $made_d . ' / 5</dd>' ), 'AC9 card: «Створено сьогодні» = SQL count / cap (' . $made_d . ' / 5)' );
$ok( false !== strpos( $html, 'name="cap"' ) && false !== strpos( $html, 'vextra_pv_save_cap' ) && false !== strpos( $html, 'Ліміт за запуск' ) && false !== strpos( $html, 'Орієнтовно днів' ), 'AC9 card: form + chunk + days rows' );
$ok( false !== strpos( $html, 'Ліміт нових товарів на добу збережено.' ), 'AC9 save notice rendered' );
$ok( 1 === preg_match( '~Орієнтовно днів</dt><dd>—</dd>~u', $html ), 'Edge empty queue: days «—» (no division by zero)' );
$cap['v'] = 0;
$ok( false !== strpos( $render(), 'Створення нових товарів призупинено' ), 'Edge cap 0: card says paused' );
$cap['v'] = 5;
switch_to_locale( 'ru_RU' );
$html_ru = $render( 'cap_invalid' );
restore_previous_locale();
foreach ( [ 'Публікація нових товарів', 'Створено сьогодні', 'Орієнтовно днів', 'Ліміт за запуск', 'Ліміт на добу', 'Зберегти', 'Ліміт не збережено' ] as $ua_s ) {
	$ok( false === strpos( $html_ru, $ua_s ), "AC14 RU admin: no UA leftover «{$ua_s}» in the new card" );
}
$ok( false !== strpos( $html_ru, 'Публикация новых товаров' ), 'AC14 RU admin: card title in RU' );
wp_set_current_user( 0 );

// ================================================================ Cleanup (recorded ids only) + restore.
$left = $cleanup();
$ok( array() === $left, 'cleanup: prefix asserted on every recorded id (skipped: ' . implode( ',', $left ) . ')' );
$ok( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE 't082%' AND post_type IN ( 'product', 'product_variation' )" ), 'cleanup: no t082 product / variation left' );
$ok( 0 === $t_stamp( '2099-01-01' ) + $t_stamp( '2099-01-02' ) + $t_stamp( '2099-01-03' ) + $t_stamp( '2099-01-04' ), 'cleanup: no 2099 stamps left' );
foreach ( array_reverse( $restore ) as $fn ) {
	$fn();
}
$restore = [];
$wpdb->query( $wpdb->prepare( "DELETE FROM {$log_t} WHERE id > %d", $log0 ) ); // phpcs:ignore WordPress.DB
$ok( $saved[ NewQueue::STATS ] === get_option( NewQueue::STATS, null ) && $saved[ Sync::CATS ] === get_option( Sync::CATS, null ), 'options restored' );
$home_ok = static function ( string $url ): bool {
	$r = wp_remote_get(
		$url,
		[
			'timeout'     => 30,
			'redirection' => 0,
		]
	);
	return ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r );
};
$ok( $home_ok( home_url( '/' ) ) && $home_ok( home_url( '/ru/' ) ), '/ and /ru/ render (200)' );

echo "\n" . ( $total - $fails ) . "/$total checks passed" . ( $fails > 0 ? ", $fails FAILED" : '' ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
if ( $fails > 0 ) {
	exit( 1 );
}
