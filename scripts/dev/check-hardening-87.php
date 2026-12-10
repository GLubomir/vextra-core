<?php
/**
 * DEV ONLY (TASK-087). PoC / regression checks of the security LOW fixes S1-S7 and the cleanup items C3, C5, C6 on the LOCAL site.
 *
 * Run: `wp eval-file wp-content/plugins/vextra-core/scripts/dev/check-hardening-87.php [static|cleanup]`
 *   - `static`: read-only parts only (S1 helpers, S3/S4 rate limiter on throw-away option names, S5 headers over HTTP, S6 helpers).
 *   - default (full): + S2 / S6 / S7 fixtures and the import-based C3 / C5 / C6 runs against a LOCAL fixture feed (filter
 *     `vextra/protovar/feed_source`; the partner / real feed is never contacted: every HTTP request except the local site is blocked).
 *   - `cleanup`: removes leftovers of an aborted run (recorded ids, option `vx_t087_ids`).
 *
 * SAFETY: refuses to run while a sync lock exists (a lock is never deleted by this script). Fixtures carry the prefix `t087`; posts / users
 * are deleted by RECORDED id only (id > 1 + prefix asserted); redirect rows by recorded source; throw-away options by their exact generated
 * names; options touched are restored. A DB dump (`protovar-t087`) is taken before the first write. Exit code 1 on any FAIL.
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

use Vextra\Core\Guard\RateLimiter;
use Vextra\Core\Integrations\Partners\Admin\ProductTextBox;
use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Partners\Protovar\DupApplier;
use Vextra\Core\Integrations\Partners\Protovar\DupReview;
use Vextra\Core\Integrations\Partners\Protovar\Feed;
use Vextra\Core\Integrations\Partners\Protovar\GroupReview;
use Vextra\Core\Integrations\Partners\Protovar\Grouper;
use Vextra\Core\Integrations\Partners\Protovar\Images;
use Vextra\Core\Integrations\Partners\Protovar\Importer;
use Vextra\Core\Integrations\Partners\Protovar\Merger;
use Vextra\Core\Integrations\Partners\Protovar\NewQueue;
use Vextra\Core\Integrations\Partners\Protovar\OfferDto;
use Vextra\Core\Integrations\Partners\Protovar\ProductBuilder;
use Vextra\Core\Integrations\Partners\Protovar\Reslug;
use Vextra\Core\Integrations\Partners\Protovar\Sync;
use Vextra\Core\Integrations\Partners\Protovar\VariableBuilder;
use Vextra\Core\Integrations\WooCommerce\RestMetaGuard;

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
$pll = \Vextra\Core\Plugin::instance()->integration( 'polylang' );
$rm  = \Vextra\Core\Plugin::instance()->integration( 'rankmath' );

// ---------------------------------------------------------------- Bookkeeping (recorded ids only).
$att0    = (int) $wpdb->get_var( "SELECT COALESCE(MAX(ID),0) FROM {$wpdb->posts}" ); // Attachments above this id were created by this run (RU media copies).
$track   = static function ( string $kind, array $ids ): void {
	$all          = (array) get_option( 'vx_t087_ids', [] );
	$all[ $kind ] = array_values( array_unique( array_merge( (array) ( $all[ $kind ] ?? [] ), $ids ) ) );
	update_option( 'vx_t087_ids', $all, false );
};
$rl_names = static function (): array {
	$out = [];
	for ( $i = 0; $i < 5000; $i++ ) {
		$out[] = 'vx_guard_rl_t087e' . str_pad( (string) $i, 5, '0', STR_PAD_LEFT );
	}
	for ( $i = 0; $i < 50; $i++ ) {
		$out[] = 'vx_guard_rl_t087l' . $i;
	}
	return $out;
};
$cleanup = static function () use ( $rm, $rl_names, $wpdb, $att0 ): array {
	$all  = (array) get_option( 'vx_t087_ids', [] );
	$done = [ 0, 0, 0 ];
	foreach ( (array) ( $all['sources'] ?? [] ) as $src ) {
		if ( ! str_contains( (string) $src, 't087' ) || null === $rm ) {
			continue;
		}
		foreach ( $rm->find_redirects_from( (string) $src ) as $r ) {
			$rm->delete_redirect( (int) $r['id'] );
			++$done[0];
		}
	}
	$posts = array_map( 'intval', (array) ( $all['posts'] ?? [] ) );
	usort( $posts, static fn( int $a, int $b ): int => ( 'product_variation' === get_post_type( $b ) ) <=> ( 'product_variation' === get_post_type( $a ) ) );
	foreach ( $posts as $pid ) {
		$p = get_post( $pid );
		if ( $pid <= 1 || ! $p instanceof WP_Post ) {
			continue;
		}
		$own = 0 === stripos( $p->post_title, 't087' ) || ( 'attachment' === $p->post_type && $pid > $att0 ) || ( 'product_variation' === $p->post_type && ( 0 === stripos( (string) get_the_title( $p->post_parent ), 't087' ) || ! get_post( $p->post_parent ) ) );
		if ( ! $own ) {
			echo "cleanup skipped #$pid (prefix assertion)\n";
			continue;
		}
		'attachment' === $p->post_type ? wp_delete_attachment( $pid, true ) : wp_delete_post( $pid, true );
		++$done[1];
	}
	foreach ( (array) ( $all['users'] ?? [] ) as $uid ) {
		$u = get_userdata( (int) $uid );
		if ( (int) $uid > 1 && $u instanceof WP_User && 0 === strpos( (string) $u->user_login, 't087-' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( (int) $uid );
			++$done[2];
		}
	}
	foreach ( array_chunk( $rl_names(), 500 ) as $chunk ) {
		$in = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name IN ($in)", $chunk ) );
	}
	delete_option( 'vx_t087_ids' );
	return $done;
};
if ( 'cleanup' === $mode ) {
	[ $o1, $o2, $o3 ] = $cleanup();
	WP_CLI::success( "Removed: redirects $o1, posts $o2, users $o3." );
	return;
}
if ( Sync::locked() || false !== get_option( Sync::LOCK, false ) ) {
	WP_CLI::error( 'A sync lock exists: refusing to run (the lock is never deleted by this script).' );
}
if ( array() !== (array) get_option( 'vx_t087_ids', [] ) ) {
	WP_CLI::error( 'Leftover t087 data: run `cleanup` first.' );
}
$static = 'static' === $mode;
$dump   = Sync::dump( 'protovar-t087' );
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
		return new WP_Error( 'blocked', 'blocked by check-hardening-87' );
	},
	1,
	3
);
foreach ( [ DupReview::OPTION, DupReview::DECISIONS, DupReview::ALERTS, GroupReview::DECISIONS, GroupReview::OPTION, Sync::CATS, Sync::STATS, NewQueue::STATS, 'vextra_pv_groups_file' ] as $opt ) {
	$orig      = get_option( $opt, null );
	$restore[] = static function () use ( $opt, $orig ): void {
		null === $orig ? delete_option( $opt ) : update_option( $opt, $orig, false );
	};
}
$head = static function ( string $url ): array {
	$r = wp_remote_head( $url, [ 'redirection' => 0, 'timeout' => 30 ] );
	return is_wp_error( $r ) ? [ 0, '', null ] : [ (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_header( $r, 'location' ), $r ];
};
$qcount = static function ( callable $fn, string $pattern = '' ) use ( $wpdb ): array {
	$n = 0;
	$f = static function ( $q ) use ( &$n, $pattern ) {
		if ( '' === $pattern || 1 === preg_match( $pattern, (string) $q ) ) {
			++$n;
		}
		return $q;
	};
	add_filter( 'query', $f, 1 );
	$res = $fn();
	remove_filter( 'query', $f, 1 );
	return [ $n, $res ];
};

// ================================================================ S3 / S4: RateLimiter (option store; skipped with an object cache).
if ( wp_using_ext_object_cache() ) {
	echo "NOTE: persistent object cache active: S3/S4 SQL paths skipped\n";
} else {
	$names = $rl_names();
	$track( 'rl', [ 'generated' ] );
	foreach ( array_chunk( $names, 500, true ) as $chunk ) {
		$vals = [];
		foreach ( $chunk as $i => $name ) {
			$vals[] = $wpdb->prepare( "(%s, %s, 'off')", $name, str_contains( $name, 't087e' ) ? '1:' . ( time() - 100 ) : '3:' . ( time() + 3600 ) );
		}
		$wpdb->query( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES " . implode( ',', $vals ) );
	}
	[ $qn, $gone ] = $qcount( static fn(): int => RateLimiter::purge_expired() );
	[ $dn ]        = [ 0 ];
	$still_dead = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'vx_guard_rl_t087e%'" );
	$live       = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'vx_guard_rl_t087l%'" );
	$ok( $gone >= 5000 && 0 === $still_dead, 'AC3 S3: 5 000 expired rows removed in one run (removed ' . $gone . ', left ' . $still_dead . ')' );
	$ok( 50 === $live, 'AC3 S3: 50 live rows untouched' );
	$ok( $qn <= 12, 'AC3 S3: purge ran in bounded batch statements, not row by row (' . $qn . ' queries for >= 5 000 rows)' );
	[ $dn ] = $qcount( static fn() => RateLimiter::purge_expired(), '/^\s*DELETE/i' );
	$ok( 0 === $dn, 'AC3 S3: nothing expired left: a second run issues no DELETE' );

	RateLimiter::reset( 't087', 'a' );
	$allowed = 0;
	$per_hit = 0;
	for ( $i = 0; $i < 50; $i++ ) {
		[ $q, $r ] = $qcount( static fn(): array => RateLimiter::hit( 't087', 'a', 20, 60 ) );
		$allowed  += $r['allowed'] ? 1 : 0;
		$per_hit   = max( $per_hit, $q );
	}
	$pk = RateLimiter::peek( 't087', 'a', 20 );
	$ok( 20 === $allowed && 50 === $pk['count'], 'AC4 S4: 50 rapid hits on one bucket, limit 20: exactly 20 allowed, counter = 50 (allowed ' . $allowed . ', count ' . $pk['count'] . ')' );
	$ok( $per_hit <= 2, 'AC4 S4: <= 2 queries per hit (' . $per_hit . ')' );
	RateLimiter::reset( 't087', 'a' );
	RateLimiter::hit( 't087r', 'b', 5, 1 );
	RateLimiter::hit( 't087r', 'b', 5, 1 );
	sleep( 2 );
	$r = RateLimiter::hit( 't087r', 'b', 5, 1 );
	$ok( 4 === $r['remaining'], 'AC4 S4: window rollover restarts the counter at 1 (remaining ' . $r['remaining'] . ')' );
	RateLimiter::reset( 't087r', 'b' );
	// Legacy serialized row (pre TASK-087) opens a fresh window instead of breaking.
	$legacy = 'vx_guard_rl_' . md5( 't087leg:' . md5( 'x' ) );
	$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", $legacy, serialize( [ 7, time() + 100 ] ) ) );
	$r = RateLimiter::hit( 't087leg', 'x', 20, 60 );
	$ok( true === $r['allowed'] && 19 === $r['remaining'], 'AC4 S4: legacy serialized row -> fresh window' );
	RateLimiter::reset( 't087leg', 'x' );
}

// ================================================================ S5: frame headers over HTTP.
foreach ( [ '/', '/ru/', '/wp-login.php', '/wp-json/', '/wp-admin/' ] as $path ) {
	[ $code, , $res ] = $head( home_url( $path ) );
	$xfo = $res ? wp_remote_retrieve_header( $res, 'x-frame-options' ) : null;
	$csp = $res ? wp_remote_retrieve_header( $res, 'content-security-policy' ) : null;
	$ok( $code > 0 && is_string( $xfo ) && 'SAMEORIGIN' === $xfo, "AC5 S5 $path: X-Frame-Options SAMEORIGIN exactly once ($code " . wp_json_encode( $xfo ) . ')' );
	$ok( is_string( $csp ) && 1 === preg_match( "/^frame-ancestors 'self';?$/", $csp ), "AC5 S5 $path: Content-Security-Policy frame-ancestors 'self' exactly once (" . wp_json_encode( $csp ) . ')' );
}

// ================================================================ S1: group offers file.
$gdir = ( new Feed() )->private_dir();
$ok( is_string( $gdir ), 'S1 private dir available' );
$legacy_file = is_string( $gdir ) ? $gdir . '/vxpv-groups.json' : '';
$o_a         = new OfferDto( '908700000901', 't087 Тест групи', 't087 Тест группы', 100.0, true, '152', [ 'https://drop.protovar.com.ua/img/a.jpg', 'https://evil.example/x.jpg', 'http://drop.protovar.com.ua/img/b.jpg' ], 'T087-G1', 'Бренд', "Опис\x00 з керуючим символом", [ [ 'Матеріал', "Скло\x07" ] ], false );
$gkey        = Grouper::key( $o_a );
if ( is_string( $gdir ) ) {
	$gfile_prev = '';
	$prev_suffix = get_option( 'vextra_pv_groups_file', null );
	if ( null !== $prev_suffix ) {
		$pf         = GroupReview::path( $gdir );
		$gfile_prev = '' !== $pf && is_file( $pf ) ? (string) file_get_contents( $pf ) : '';
	}
	$restore[] = static function () use ( $gdir, $prev_suffix, $gfile_prev, $legacy_file ): void {
		$f = GroupReview::path( $gdir );
		if ( '' !== $f && is_file( $f ) ) {
			wp_delete_file( $f );
		}
		if ( null === $prev_suffix ) {
			delete_option( 'vextra_pv_groups_file' );
		} else {
			update_option( 'vextra_pv_groups_file', $prev_suffix, false );
			$f2 = GroupReview::path( $gdir );
			if ( '' !== $gfile_prev && '' !== $f2 ) {
				file_put_contents( $f2, $gfile_prev ); // Back to the pre-run content.
			}
		}
		if ( is_file( $legacy_file ) ) {
			wp_delete_file( $legacy_file );
		}
	};
	file_put_contents( $legacy_file, '{"x":1}' ); // Old fixed-name file placed by an attacker / the previous version.
	GroupReview::store( [ $gkey => [ 'ids' => [ $o_a->id ] ] ], [], [ $gkey => [ $o_a ] ] );
	$gfile = GroupReview::path( $gdir );
	$ok( '' !== $gfile && 1 === preg_match( '#/vxpv-groups-[a-z0-9]{16,}\.json$#', $gfile ) && is_file( $gfile ), 'AC1 S1: file name carries a random per-site suffix' );
	$ok( ! is_file( $legacy_file ), 'AC1 S1: the legacy fixed-name file is removed and never read' );
	$ok( 'Windows' === PHP_OS_FAMILY || 0600 === ( fileperms( $gfile ) & 0777 ), 'AC1 S1: mode 0600 (POSIX; Windows reports synthetic modes)' );
	$ok( false === GroupReview::trusted( $gfile, 0100644, null ) && false === GroupReview::trusted( $gfile, 0100660, null ) && false === GroupReview::trusted( $gfile . '.missing' ), 'AC1 S1: trusted() refuses 0644 / 0660 / a missing file' );
	$ok( true === GroupReview::trusted( $gfile, 0100600, function_exists( 'posix_geteuid' ) ? posix_geteuid() : 0 ), 'AC1 S1: trusted() accepts 0600 owned by the current user' );
	$ok( ! function_exists( 'posix_geteuid' ) || false === GroupReview::trusted( $gfile, 0100600, posix_geteuid() + 1 ), 'AC1 S1: trusted() refuses a foreign owner (POSIX only)' );
	file_put_contents( $legacy_file, '{"' . $gkey . '":[]}' );
	$sfx1 = (string) get_option( 'vextra_pv_groups_file', '' );
	GroupReview::store( [ $gkey => [ 'ids' => [ $o_a->id ] ] ], [], [ $gkey => [ $o_a ] ] );
	$ok( $sfx1 === (string) get_option( 'vextra_pv_groups_file', '' ), 'AC1 S1: suffix generated once' );
	// Poison the file the way an attacker with write access would.
	$data = json_decode( (string) file_get_contents( $gfile ), true );
	$data[ $gkey ][0][6] = [ 'https://evil.example/x.jpg', 'http://drop.protovar.com.ua/img/b.jpg', 'https://drop.protovar.com.ua/img/ok.jpg' ];
	file_put_contents( $gfile, wp_json_encode( $data ) );
	update_option( GroupReview::OPTION, [ 'at' => time(), 'stats' => [], 'groups' => [ $gkey => [ 'ids' => [ $o_a->id ] ] ] ], false );
	$back = GroupReview::offers_for( $gkey );
	$ok( is_array( $back ) && 1 === count( $back ), 'AC1 S1: offers_for reads the trusted file' );
	if ( is_array( $back ) && isset( $back[0] ) ) {
		$ok( [ 'https://drop.protovar.com.ua/img/ok.jpg' ] === $back[0]->pictures, 'AC1 S1: foreign-host and http pictures rejected on read (' . wp_json_encode( $back[0]->pictures ) . ')' );
		$ok( false === strpos( $back[0]->description, "\x00" ) && false === strpos( $back[0]->params[0][1] ?? '', "\x07" ), 'AC1 S1: control characters stripped on read' );
	}
	$cl = GroupReview::clean_offer( new OfferDto( ' 12 3<script> ', 'n', 'n', -5.0, true, '1', [], '', '', '', [], false ) );
	$ok( '123script' === $cl->id && 0.0 === $cl->price, 'AC1 S1: offer id charset + negative price re-sanitised' );
}

// ================================================================ S6 helpers (no fixtures).
$guard = new RestMetaGuard();
$guard->register(); // The Security module registers request guards only outside WP-CLI: register for the in-process REST calls below (the HTTP check proves the real wiring).
$ok( RestMetaGuard::protected_key( '_vx_text_reviewer' ) && RestMetaGuard::protected_key( '_vx_partner_id' ) && ! RestMetaGuard::protected_key( 't087_custom' ) && ! RestMetaGuard::protected_key( 'vx_x' ), 'S6 protected_key(): `_vx_` prefix only' );
$rq = new WP_REST_Request( 'POST', '/wc/v3/products/1/variations/generate' );
$rq->set_param( 'meta_data', [ [ 'key' => '_vx_idx', 'value' => '1' ], [ 'key' => 't087_custom', 'value' => 'ok' ] ] );
$guard->strip_request( null, null, $rq );
$ok( [ [ 'key' => 't087_custom', 'value' => 'ok' ] ] === $rq->get_param( 'meta_data' ), 'AC6 S6: request layer strips `_vx_*` entries on a Woo product route (variations/generate)' );
$rq2 = new WP_REST_Request( 'POST', '/wp/v2/posts' );
$rq2->set_param( 'meta_data', [ [ 'key' => '_vx_idx', 'value' => '1' ] ] );
$guard->strip_request( null, null, $rq2 );
$ok( 1 === count( (array) $rq2->get_param( 'meta_data' ) ), 'S6 other routes untouched' );
foreach ( [ 'woocommerce_rest_pre_insert_product_object', 'woocommerce_rest_pre_insert_product_variation_object' ] as $h ) {
	$ok( has_filter( $h, [ $guard, 'revert_object' ] ) || (bool) has_filter( $h ), "S6 hook registered: $h" );
}

if ( $static ) {
	echo "\n" . ( $total - $fails ) . "/$total checks passed (static)" . ( $fails > 0 ? ", $fails FAILED" : '' ) . "\n";
	$cleanup();
	exit( $fails > 0 ? 1 : 0 );
}

// ================================================================ FULL MODE fixtures.
$admin = (int) ( get_users( [ 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ] )[0] ?? 0 );
$user0 = get_current_user_id();
$mkuser = static function ( string $role ) use ( $track ): int {
	$id = wp_insert_user( [ 'user_login' => 't087-' . $role . '-' . wp_generate_password( 5, false, false ), 'user_pass' => wp_generate_password( 20 ), 'user_email' => 't087-' . wp_generate_password( 6, false, false ) . '@example.invalid', 'role' => $role ] );
	if ( is_wp_error( $id ) || (int) $id <= 1 ) {
		return 0;
	}
	$track( 'users', [ (int) $id ] );
	return (int) $id;
};
$mgr = $mkuser( 'shop_manager' );
$ok( $mgr > 1, 'fixture: shop_manager user' );
$simple = static function ( string $name ) use ( $track ): int {
	$p = new WC_Product_Simple();
	$p->set_name( 't087 ' . $name );
	$p->set_status( 'publish' );
	$p->set_regular_price( '10' );
	$p->update_meta_data( ProductBuilder::META_PARTNER, ProductBuilder::PARTNER ); // The box saves only partner products.
	$id = (int) $p->save();
	if ( $id > 1 ) {
		$track( 'posts', [ $id ] );
	}
	return $id;
};
$fresh_meta = static function ( int $id, string $k ): string {
	wp_cache_delete( $id, 'post_meta' );
	return (string) get_post_meta( $id, $k, true );
};
$prot = [ '_vx_text_reviewer' => '7', '_vx_desc_source' => 'manual', '_vx_lock_text' => '1', '_vx_idx' => '1' ];

// ---------------------------------------------------------------- S6: Woo REST PoC (SEC-151).
$pa = $simple( 'rest A' );
$pb = $simple( 'rest B' );
$ok( $pa > 1 && $pb > 1, 'fixture: two t087 simple products' );
$prod = wc_get_product( $pa );
foreach ( $prot as $k => $v ) {
	$prod->update_meta_data( $k, $v );
}
$prod->save();
$send = static function ( string $method, string $route, array $body ): WP_REST_Response {
	$req = new WP_REST_Request( $method, $route );
	$req->set_header( 'content-type', 'application/json' );
	$req->set_body( (string) wp_json_encode( $body ) );
	$req->set_body_params( $body );
	return rest_do_request( $req );
};
wp_set_current_user( $mgr );
$poc = [
	[ 'key' => '_vx_text_reviewer', 'value' => '999' ],
	[ 'key' => '_vx_desc_source', 'value' => 'reviewed' ],
	[ 'key' => '_vx_lock_text', 'value' => '' ],
	[ 'key' => '_vx_idx', 'value' => '0' ],
	[ 'key' => '_vx_partner_id', 'value' => 'evil' ],
	[ 'key' => 't087_custom', 'value' => 'kept' ],
];
$log0 = (int) $wpdb->get_var( 'SELECT COALESCE(MAX(id),0) FROM ' . \Vextra\Core\Support\Schema::log_table() );
( new ReflectionProperty( RestMetaGuard::class, 'logged' ) )->setValue( null, false ); // One warning per request: reset the per-process flag (CLI = one process).
$res  = $send( 'PUT', '/wc/v3/products/' . $pa, [ 'meta_data' => $poc, 'regular_price' => '11' ] );
$ok( 200 === $res->get_status(), 'AC6 S6: PUT with `_vx_*` meta_data answers 200 (silent drop), got ' . $res->get_status() );
$same = true;
foreach ( $prot as $k => $v ) {
	$same = $same && $fresh_meta( $pa, $k ) === $v;
}
$ok( $same, 'AC6 S6: PUT leaves `_vx_text_reviewer` / `_vx_desc_source` / `_vx_lock_text` / `_vx_idx` unchanged' );
$ok( '' === $fresh_meta( $pa, '_vx_partner_id' ), 'AC6 S6: PUT does not create `_vx_partner_id`' );
$ok( 'kept' === $fresh_meta( $pa, 't087_custom' ) && '11' === (string) wc_get_product( $pa )->get_regular_price(), 'AC6 S6: non-`_vx_` meta and other fields of the same request are saved' );
$logged = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . \Vextra\Core\Support\Schema::log_table() . ' WHERE id > %d AND message LIKE %s', $log0, '%SEC-151%' ) );
$ok( 1 === $logged, 'AC6 S6: exactly one Журнал warning for the request (' . $logged . ')' );
// Rename trick: a meta id of a protected row sent with a different key.
$mid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_vx_idx'", $pa ) );
$res = $send( 'PUT', '/wc/v3/products/' . $pa, [ 'meta_data' => [ [ 'id' => $mid, 'key' => 't087_renamed', 'value' => '0' ] ] ] );
$ok( '1' === $fresh_meta( $pa, '_vx_idx' ), 'AC6 S6: renaming a protected meta row by id does not move / change it (' . $fresh_meta( $pa, '_vx_idx' ) . ')' );
// Delete trick: Woo deletes a meta when the value is null.
$res = $send( 'PUT', '/wc/v3/products/' . $pa, [ 'meta_data' => [ [ 'key' => '_vx_text_reviewer', 'value' => null ] ] ] );
$ok( '7' === $fresh_meta( $pa, '_vx_text_reviewer' ), 'AC6 S6: null value cannot delete a protected meta' );
// Round 2 (SEC-154 / SEC-155): batch routes, other letter case, meta id of a protected row.
$res = $send( 'POST', '/wc/v3/products/batch', [ 'update' => [ [ 'id' => $pa, 'meta_data' => [ [ 'key' => '_vx_idx', 'value' => '0' ], [ 'key' => '_vx_text_reviewer', 'value' => '999' ], [ 'key' => 't087_batch', 'value' => 'b' ] ] ] ] ] );
$ok( 'b' === $fresh_meta( $pa, 't087_batch' ) && '1' === $fresh_meta( $pa, '_vx_idx' ) && '7' === $fresh_meta( $pa, '_vx_text_reviewer' ), 'AC6 SEC-154: products/batch update cannot change `_vx_*` meta (custom meta saved)' );
$res = $send( 'POST', '/wc/v3/products/batch', [ 'create' => [ [ 'name' => 't087 batch created', 'type' => 'simple', 'status' => 'draft', 'meta_data' => $poc ] ] ] );
$bid = (int) ( $res->get_data()['create'][0]['id'] ?? 0 );
if ( $bid > 1 ) {
	$track( 'posts', [ $bid ] );
}
$ok( $bid > 1 && '' === $fresh_meta( $bid, '_vx_text_reviewer' ) && '' === $fresh_meta( $bid, '_vx_idx' ) && 'kept' === $fresh_meta( $bid, 't087_custom' ), 'AC6 SEC-154: products/batch create adds no `_vx_*` meta' );
$res = $send( 'PUT', '/wc/v3/products/' . $pa, [ 'meta_data' => [ [ 'key' => '_VX_IDX', 'value' => '0' ], [ 'key' => '_Vx_Text_Reviewer', 'value' => '1' ] ] ] );
$ok( '1' === $fresh_meta( $pa, '_vx_idx' ) && '7' === $fresh_meta( $pa, '_vx_text_reviewer' ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND BINARY meta_key IN ('_VX_IDX','_Vx_Text_Reviewer')", $pa ) ), 'AC6 SEC-155: other-case `_VX_*` keys neither change nor create protected meta' );
$mid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_vx_idx'", $pa ) );
foreach ( [ [ 'id' => $mid, 'key' => 't087_renamed2', 'value' => 'x' ], [ 'id' => $mid, 'key' => '_vx_idx', 'value' => '0' ], [ 'id' => $mid, 'value' => null ] ] as $evil ) {
	$send( 'PUT', '/wc/v3/products/' . $pa, [ 'meta_data' => [ $evil ] ] );
}
$ok( '1' === $fresh_meta( $pa, '_vx_idx' ) && '' === $fresh_meta( $pa, 't087_renamed2' ) && 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_vx_idx' AND meta_id = %d", $pa, $mid ) ), 'AC6 SEC-155: meta-id rename / change / delete leaves the protected row intact (same id, key, value)' );
// Create.
$res = $send( 'POST', '/wc/v3/products', [ 'name' => 't087 rest created', 'type' => 'simple', 'regular_price' => '5', 'status' => 'draft', 'meta_data' => $poc ] );
$new = (int) ( $res->get_data()['id'] ?? 0 );
if ( $new > 1 ) {
	$track( 'posts', [ $new ] );
}
$ok( $new > 1 && 0 === stripos( (string) get_the_title( $new ), 't087' ), 'AC6 S6: POST created a t087 product' );
$ok( '' === $fresh_meta( $new, '_vx_text_reviewer' ) && '' === $fresh_meta( $new, '_vx_idx' ) && '' === $fresh_meta( $new, '_vx_partner_id' ) && 'kept' === $fresh_meta( $new, 't087_custom' ), 'AC6 S6: POST creates no `_vx_*` meta, custom meta saved' );
// Variations.
$vp = new WC_Product_Variable();
$vp->set_name( 't087 rest variable' );
$vp->set_status( 'publish' );
$att = new WC_Product_Attribute();
$att->set_name( 't087size' );
$att->set_options( [ 'S', 'M' ] );
$att->set_visible( true );
$att->set_variation( true );
$vp->set_attributes( [ $att ] );
$vpid = (int) $vp->save();
$track( 'posts', [ $vpid ] );
$v1 = new WC_Product_Variation();
$v1->set_parent_id( $vpid );
$v1->set_attributes( [ 't087size' => 'S' ] );
$v1->set_regular_price( '12' );
$v1->update_meta_data( '_vx_text_reviewer', '5' );
$v1id = (int) $v1->save();
$track( 'posts', [ $v1id ] );
$res = $send( 'PUT', '/wc/v3/products/' . $vpid . '/variations/' . $v1id, [ 'meta_data' => $poc ] );
$ok( 200 === $res->get_status() && '5' === $fresh_meta( $v1id, '_vx_text_reviewer' ) && '' === $fresh_meta( $v1id, '_vx_partner_id' ) && 'kept' === $fresh_meta( $v1id, 't087_custom' ), 'AC6 S6: variation PUT: `_vx_*` unchanged / not created, custom meta saved (' . $res->get_status() . ')' );
$res = $send( 'POST', '/wc/v3/products/' . $vpid . '/variations', [ 'regular_price' => '13', 'attributes' => [ [ 'name' => 't087size', 'option' => 'M' ] ], 'meta_data' => $poc ] );
$v2id = (int) ( $res->get_data()['id'] ?? 0 );
if ( $v2id > 1 ) {
	$track( 'posts', [ $v2id ] );
}
$ok( $v2id > 1 && '' === $fresh_meta( $v2id, '_vx_text_reviewer' ) && '' === $fresh_meta( $v2id, '_vx_idx' ) && 'kept' === $fresh_meta( $v2id, 't087_custom' ), 'AC6 S6: variation POST creates no `_vx_*` meta' );
$send( 'POST', '/wc/v3/products/' . $vpid . '/variations/batch', [ 'update' => [ [ 'id' => $v1id, 'meta_data' => [ [ 'key' => '_vx_text_reviewer', 'value' => '999' ], [ 'key' => '_VX_IDX', 'value' => '1' ], [ 'key' => 't087_vb', 'value' => 'v' ] ] ] ] ] );
$ok( '5' === $fresh_meta( $v1id, '_vx_text_reviewer' ) && '' === $fresh_meta( $v1id, '_vx_idx' ) && 'v' === $fresh_meta( $v1id, 't087_vb' ), 'AC6 SEC-154: variations/batch update cannot touch `_vx_*` meta' );
// Real wiring: the same PoC over HTTP with cookie + REST nonce auth (the web request registers the guard through the Security module).
$tokens = WP_Session_Tokens::get_instance( $mgr );
$exp    = time() + 600;
$stok   = $tokens->create( $exp );
$auth   = wp_generate_auth_cookie( $mgr, $exp, 'auth', $stok );
$logged = wp_generate_auth_cookie( $mgr, $exp, 'logged_in', $stok );
$_COOKIE[ LOGGED_IN_COOKIE ] = $logged;
wp_set_current_user( $mgr );
$rest_nonce = wp_create_nonce( 'wp_rest' );
wp_set_current_user( 0 );
$_COOKIE = [];
$hres = wp_remote_request(
	rest_url( 'wc/v3/products/' . $pa ),
	[
		'method'  => 'PUT',
		'timeout' => 60,
		'cookies' => [ new WP_Http_Cookie( [ 'name' => AUTH_COOKIE, 'value' => $auth ] ), new WP_Http_Cookie( [ 'name' => LOGGED_IN_COOKIE, 'value' => $logged ] ) ],
		'headers' => [ 'X-WP-Nonce' => $rest_nonce, 'Content-Type' => 'application/json' ],
		'body'    => (string) wp_json_encode( [ 'meta_data' => $poc, 'regular_price' => '12' ] ),
	]
);
$tokens->destroy( $stok );
$hcode = is_wp_error( $hres ) ? 0 : (int) wp_remote_retrieve_response_code( $hres );
$same2 = true;
foreach ( [ '_vx_desc_source' => 'manual', '_vx_lock_text' => '1', '_vx_idx' => '1', '_vx_text_reviewer' => '7' ] as $k => $v ) {
	$same2 = $same2 && $fresh_meta( $pa, $k ) === $v;
}
$ok( 200 === $hcode && ( clean_post_cache( $pa ) || true ) && '12' === (string) wc_get_product( $pa )->get_regular_price(), 'AC6 S6 HTTP: shop_manager PUT over the real stack answers 200 and saves the other fields (' . $hcode . ')' );
$ok( $same2 && '' === $fresh_meta( $pa, '_vx_partner_id' ), 'AC6 S6 HTTP: `_vx_*` meta unchanged after the real PUT (module registration works)' );
wp_set_current_user( $admin > 0 ? $admin : $user0 );
// Our own writers still work.
$p = wc_get_product( $pa );
$p->update_meta_data( '_vx_text_reviewer', '12' );
$p->save();
$ok( '12' === $fresh_meta( $pa, '_vx_text_reviewer' ), 'AC6 S6: own CRUD writes of `_vx_*` meta still work (CLI / import / sync path)' );
$ok( 0 === (int) $http_out, 'no external HTTP so far' );

// ---------------------------------------------------------------- S7: box nonce bound to the post id.
$box = new ProductTextBox( $pll );
$sn  = static fn( int $id ): string => md5( (string) wp_json_encode( [ get_post_meta( $id, '_vx_desc_source', true ), get_post_meta( $id, '_vx_lock_text', true ), get_post_meta( $id, '_vx_text_tier', true ), get_post_meta( $id, '_vx_text_reviewer', true ) ] ) );
$save = static function ( int $id, string $nonce, array $post ) use ( $box ): void {
	$_POST = array_merge( [ 'vx_text_box_nonce' => $nonce ], $post );
	$box->save( $id, get_post( $id ) );
	$_POST = [];
	wp_cache_delete( $id, 'post_meta' );
};
wp_set_current_user( $admin );
$n_a = wp_create_nonce( 'vx_text_box:' . $pa );
$n_b = wp_create_nonce( 'vx_text_box:' . $pb );
$ok( $n_a !== $n_b, 'AC7 S7: nonce differs per product id' );
$b0 = $sn( $pb );
$save( $pb, $n_a, [ 'vx_text_state' => 'manual', 'vx_text_tier' => '' ] );
$ok( $b0 === $sn( $pb ), 'AC7 S7: a nonce minted for product A is refused on product B (no state change)' );
$save( $pb, $n_b, [ 'vx_text_state' => 'manual', 'vx_text_tier' => '' ] );
$ok( $b0 !== $sn( $pb ), 'AC7 S7 control: the own nonce on B does change the state' );
$save( $pb, wp_create_nonce( 'vx_text_box' ), [ 'vx_text_state' => 'feed', 'vx_text_tier' => '' ] );
$ok( 'manual' === $fresh_meta( $pb, '_vx_desc_source' ), 'AC7 S7: the old action-only nonce no longer works' );

// ---------------------------------------------------------------- S2: Reslug rollback (SEC-140).
if ( null === $rm || ! $rm->redirections_available() ) {
	$ok( false, 'S2 needs Rank Math Redirections' );
} else {
	$par = new WC_Product_Variable();
	$par->set_name( 't087 reslug parent' );
	$par->set_slug( 't087-reslug-a' );
	$par->set_status( 'publish' );
	$rid = (int) $par->save();
	$track( 'posts', [ $rid ] );
	$pll->set_post_language( $rid, $pll->default_language() );
	$old_url   = (string) get_permalink( $rid );
	$old_path  = Merger::path( $old_url );
	$fresh_url = home_url( '/product/t087-reslug-b/' );
	$src1      = 't087-merged-1';
	$src2      = 't087-merged-2';
	$track( 'sources', [ $src1, $src2, $old_path, 'product/t087-reslug-b' ] );
	$mg = new Merger();
	$ok( $mg->redirect( home_url( '/' . $src1 . '/' ), $old_url ) && $mg->redirect( home_url( '/' . $src2 . '/' ), $old_url ), 'S2 fixture: two merged-product redirects point at the parent' );
	$to_old = static function () use ( $rm, $src1, $src2, $old_url ): bool {
		foreach ( [ $src1, $src2 ] as $s ) {
			$rows = $rm->find_redirects_from( $s );
			if ( 1 !== count( $rows ) || untrailingslashit( (string) $rows[0]['url_to'] ) !== untrailingslashit( $old_url ) ) {
				return false;
			}
		}
		return true;
	};
	$ok( $to_old(), 'S2 fixture state: both rows -> old URL' );
	// Learn the number of adapter availability checks of one redirect() call (the last one is the final write).
	$calls   = 0;
	$fail_at = 0;
	$flt     = static function ( $avail, $id ) use ( &$calls, &$fail_at ) {
		if ( 'rankmath' === $id ) {
			++$calls;
			if ( $fail_at > 0 && $calls === $fail_at ) {
				return false;
			}
		}
		return $avail;
	};
	add_filter( 'vextra/core/integration_available', $flt, 10, 2 );
	$calls = 0;
	$probe = $mg->redirect( $old_url, $fresh_url );
	$T     = $calls;
	$ok( true === $probe && ! $to_old() && $T > 3, 'S2 probe: redirect() re-points the merged rows and counts ' . $T . ' availability checks' );
	foreach ( $rm->find_redirects_from( $old_path ) as $r ) {
		$rm->delete_redirect( (int) $r['id'] );
	}
	foreach ( [ $src1, $src2 ] as $s ) {
		foreach ( $rm->find_redirects_from( $s ) as $r ) {
			$rm->update_redirect_destination( (int) $r['id'], $old_url );
		}
	}
	$ok( $to_old() && array() === $rm->find_redirects_from( $old_path ), 'S2 probe rolled back by the check' );
	$ref = new ReflectionMethod( Reslug::class, 'apply' );
	$ref->setAccessible( true );
	$rs      = new Reslug();
	$fail_at = $T;
	$calls   = 0;
	$res     = $ref->invoke( $rs, $rid, 't087-reslug-a', 't087-reslug-b', true );
	$fail_at = 0;
	clean_post_cache( $rid );
	$ok( false === $res, 'AC2 S2: apply() reports failure when the final redirect write fails' );
	$ok( 't087-reslug-a' === get_post_field( 'post_name', $rid ), 'AC2 S2: slug rolled back' );
	$ok( $to_old(), 'AC2 S2: every redirect row that was re-pointed is back on the OLD URL' );
	$ok( array() === $rm->find_redirects_from( $old_path ), 'AC2 S2: no half-written redirect from the old path' );
	[ $c1, $l1 ] = $head( home_url( '/' . $src1 . '/' ) );
	$ok( 301 === $c1 && untrailingslashit( $l1 ) === untrailingslashit( $old_url ), "AC2 S2: merged-product URL still 301 -> parent (got $c1 " . Merger::path( $l1 ) . ')' );
	// Control: without the forced failure the same call succeeds and the rows follow the new slug.
	$res = $ref->invoke( $rs, $rid, 't087-reslug-a', 't087-reslug-b', true );
	clean_post_cache( $rid );
	$new_url = (string) get_permalink( $rid );
	$moved   = true;
	foreach ( [ $src1, $src2 ] as $s ) {
		$rows  = $rm->find_redirects_from( $s );
		$moved = $moved && 1 === count( $rows ) && untrailingslashit( (string) $rows[0]['url_to'] ) === untrailingslashit( $new_url );
	}
	$ok( true === $res && 't087-reslug-b' === get_post_field( 'post_name', $rid ) && $moved, 'AC2 S2 control: unforced apply() succeeds and re-points the rows once (single hop)' );
	remove_filter( 'vextra/core/integration_available', $flt, 10 );
}

// ================================================================ Import-based checks (LOCAL fixture feed).
$tmp = trailingslashit( get_temp_dir() ) . 'vx-t087-' . wp_generate_password( 6, false );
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
$pics = array_values( array_unique( array_map( 'strval', (array) $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_vx_src_url' ORDER BY post_id LIMIT 60" ) ) ) );
$ok( count( $pics ) >= 14, 'fixture pictures available (' . count( $pics ) . ')' );
$catname = (string) ( \Vextra\Core\Integrations\Partners\Protovar\CategoryMap::all()['152']['name'] ?? 'Келихи та фужери' );
$write   = static function ( string $dir, array $offers ) use ( $catname ): void {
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
		$head_ = '<offer id="' . $x( $of->id ) . '" available="' . ( $of->available ? 'true' : 'false' ) . '">';
		$ua   .= $head_ . '<name>' . $x( $of->nameUa ) . '</name><name_ua>' . $x( $of->nameUa ) . '</name_ua>' . $body . '</offer>';
		$ru   .= $head_ . '<name>' . $x( $of->nameRu ) . '</name>' . $body . '</offer>';
	}
	wp_mkdir_p( $dir );
	file_put_contents( $dir . '/ua.xml', $ua . '</offers></shop></yml_catalog>' );
	file_put_contents( $dir . '/ru.xml', $ru . '</offers></shop></yml_catalog>' );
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
$desc   = 'Тестовий опис товару t087 для перевірки захисту й оновлення фото: достатньо довгий текст, щоб товар не був позначений як короткий опис, без контактів і без посилань на постачальника. Виріб зручний у побуті.';
$oid    = static fn( int $k ): string => (string) ( 908700000000 + $k );
$params = [ [ 'Матеріал', 'Скло' ], [ 'Об\'єм', '500 мл' ], [ 'Країна-виробник товару', 'Китай' ] ];
$tok    = 'Q' . strtoupper( wp_generate_password( 3, false, false ) );
$mk     = static fn( int $k, string $ua, string $ru, float $price, array $p, array $pic ) => new OfferDto( $oid( $k ), $ua . ' ' . $tok, $ru . ' ' . $tok, $price, true, '152', $pic, 'T087-' . $k, '', $desc, $p, false );
$pc     = static fn( int ...$i ): array => array_map( static fn( int $j ): string => $pics[ $j % count( $pics ) ], $i );
$colour = static fn( string $c ): array => [ [ 'Матеріал', 'Скло' ], [ 'Колір', $c ] ];
$build  = static function ( array $x ) use ( $mk, $pc, $params, $colour ): array {
	return [
		'W'  => $mk( 1, 't087 Пляшка тестова Дубль', 't087 Бутылка тестовая Дубль', 150, $params, $pc( 0, 1 ) ),
		'P'  => $mk( 2, 't087 Пляшка тестова Дубль', 't087 Бутылка тестовая Дубль', 140, $params, $pc( 2 ) ),
		'X1' => $mk( 3, 't087 Келих тестовий Ранок червоний', 't087 Бокал тестовый Утро красный', 90, $colour( 'Червоний' ), $pc( ...$x[0] ) ),
		'X2' => $mk( 4, 't087 Келих тестовий Ранок чорний', 't087 Бокал тестовый Утро черный', 90, $colour( 'Чорний' ), $pc( ...$x[1] ) ),
	];
};
$record = static function ( array $O ) use ( $pll, $att0, $track, $wpdb ): void {
	$imp  = new Importer();
	$ids  = [];
	$offs = array_map( static fn( $o ) => $o->id, $O );
	foreach ( $imp->index( true ) as $oid_ => $r ) {
		if ( in_array( (string) $oid_, $offs, true ) ) {
			$ids[] = (int) $r[0];
		}
	}
	foreach ( $offs as $o ) {
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ( %s, %s ) AND meta_value = %s", ProductBuilder::META_MERGED_ID, ProductBuilder::META_ID, 'protovar:' . $o ) ) as $pid ) {
			$ids[] = (int) $pid;
		}
	}
	foreach ( array_unique( $ids ) as $pid ) {
		$p = wc_get_product( $pid );
		if ( $p instanceof WC_Product_Variation ) {
			$ids[] = (int) $p->get_parent_id();
		}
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
		}
	}
	foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type = 'attachment'", $att0 ) ) as $aid ) {
		$all[] = (int) $aid;
	}
	$track( 'posts', $all );
};
$vparent = static function ( array $O ): int {
	return (int) ( VariableBuilder::parents()[ Grouper::key( $O['X1'] ) ] ?? 0 );
};
$imgsha = static fn( int $img ): string => $img > 0 ? (string) get_post_meta( $img, Images::SHA_META, true ) : '';
$state  = static function ( int $parent ) use ( $pll ): array {
	clean_post_cache( $parent );
	$p   = wc_get_product( $parent );
	$out = [ 'parent' => (int) $p->get_image_id( 'edit' ), 'gallery' => implode( ',', array_map( 'intval', $p->get_gallery_image_ids( 'edit' ) ) ), 'var' => [], 'ru_parent' => 0, 'ru_var' => [] ];
	foreach ( $p->get_children() as $cid ) {
		$v                                         = wc_get_product( $cid );
		$out['var'][ (string) $v->get_meta( ProductBuilder::META_ID, true ) ] = (int) $v->get_image_id( 'edit' );
	}
	$ru = (int) $pll->translate_post( $parent, 'ru' );
	if ( $ru > 0 ) {
		$rp               = wc_get_product( $ru );
		$out['ru_parent'] = (int) $rp->get_image_id( 'edit' );
		foreach ( $rp->get_children() as $cid ) {
			$v                                          = wc_get_product( $cid );
			$out['ru_var'][ (string) $v->get_meta( ProductBuilder::META_ID, true ) ] = (int) $v->get_image_id( 'edit' );
		}
	}
	return $out;
};
$att_count = static fn(): int => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'" );

// ---------------------------------------------------------------- Run 1: import.
$O  = $build( [ [ 4 ], [ 5 ] ] );
$r1 = $run( $O );
$record( $O );
$ok( is_array( $r1 ) && 'ok' === ( $r1['status'] ?? '' ), 'run 1 ok (' . ( is_array( $r1 ) ? wp_json_encode( array_intersect_key( $r1, array_flip( [ 'created', 'grouped', 'error' ] ) ) ) : $r1->get_error_message() ) . ')' );
$X = $vparent( $O );
$ok( $X > 1 && wc_get_product( $X ) instanceof WC_Product_Variable, 'C6 fixture: X1/X2 -> variable parent' );
$s1 = $X > 1 ? $state( $X ) : [];
$ok( $X > 1 && $s1['parent'] > 0 && 2 === count( $s1['var'] ), 'C6 fixture: parent picture + 2 variation pictures set (' . wp_json_encode( $s1 ) . ')' );
$ok( $X > 1 && $s1['ru_parent'] > 0 && 2 === count( $s1['ru_var'] ) && ! in_array( 0, $s1['ru_var'], true ), 'C6 fixture: RU twin parent + variations carry pictures' );
$id_of = static fn( OfferDto $o ): int => (int) ( ( new Importer() )->index( true )[ $o->id ][0] ?? 0 );
$W     = $id_of( $O['W'] );
$P     = $id_of( $O['P'] );
$ok( $W > 1 && $P > 1 && 'publish' === get_post_status( $W ) && 'publish' === get_post_status( $P ), 'C5 fixture: duplicate pair W / P published' );

// ---------------------------------------------------------------- C3: queue report is read-only.
$logt = \Vextra\Core\Support\Schema::log_table();
$opts = static fn(): string => md5( (string) wp_json_encode( $wpdb->get_results( "SELECT option_name, MD5(option_value) h FROM {$wpdb->options} WHERE option_name LIKE 'vextra\\_pv%' OR option_name LIKE 'vx\\_pv%' ORDER BY option_name" ) ) );
$rows0 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$logt}" );
$o0    = $opts();
$qr1   = $sync->queue_report();
$qr2   = $sync->queue_report();
$rows1 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$logt}" );
$ok( is_array( $qr1 ) && is_array( $qr2 ), 'AC10 C3: queue_report() answers from the fixture feed' );
$ok( $rows0 === $rows1, 'AC10 C3: two queue reports add zero Журнал rows (' . ( $rows1 - $rows0 ) . ')' );
$ok( $o0 === $opts(), 'AC10 C3: no vextra_pv* option written by the report' );
$sync->collect( [] );
$ok( (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$logt}" ) > $rows1, 'AC10 C3: a normal collect() still logs «Feed read»' );

// ---------------------------------------------------------------- C6: feed picture changes reach the variable product.
$sha = static fn( int ...$i ): array => array_map( static fn( int $j ): string => sha1( $GLOBALS['t087_pics'][ $j % count( $GLOBALS['t087_pics'] ) ] ), $i );
$GLOBALS['t087_pics'] = $pics;
$expect_sha = static function ( array $s, array $set ) use ( $imgsha ): bool {
	return in_array( $imgsha( (int) $s['parent'] ), $set, true );
};
$O2 = $build( [ [ 6 ], [ 7 ] ] );
$r2 = $run( $O2 );
$record( $O2 );
$s2 = $state( $X );
$new_set = $sha( 6, 7 );
$ok( is_array( $r2 ) && 'ok' === ( $r2['status'] ?? '' ), 'run 2 ok' );
$var_ok = true;
foreach ( $s2['var'] as $oid_key => $img ) {
	$want    = 'protovar:' . $oid( 3 ) === $oid_key ? $sha( 6 )[0] : $sha( 7 )[0];
	$var_ok  = $var_ok && $imgsha( (int) $img ) === $want;
}
$ok( $s2['parent'] !== $s1['parent'] && in_array( $imgsha( $s2['parent'] ), $new_set, true ), 'AC13 C6: parent featured image follows the new feed picture' );
$ok( $var_ok && 2 === count( $s2['var'] ), 'AC13 C6: each variation image = first feed picture of its winner (' . wp_json_encode( $s2['var'] ) . ')' );
$ru_ok = $s2['ru_parent'] > 0 && $s2['ru_parent'] === (int) $pll->media_in_language( $s2['parent'], 'ru' );
foreach ( $s2['var'] as $k => $img ) {
	$ru_ok = $ru_ok && ( $s2['ru_var'][ $k ] ?? 0 ) === (int) $pll->media_in_language( (int) $img, 'ru' );
}
$ok( $ru_ok, 'AC13 C6: RU twin parent + variations show the RU copies of the new images' );
$a2 = $att_count();
$r3 = $run( $O2 );
$record( $O2 );
$s3 = $state( $X );
$ok( $s3 === $s2 && $att_count() === $a2, 'AC13 C6: second sync without a feed change writes nothing (images identical, media count ' . $a2 . ' -> ' . $att_count() . ')' );
// Lock: parent text + pictures untouched.
$px = wc_get_product( $X );
$px->update_meta_data( ProductBuilder::META_LOCK, '1' );
$px->save();
$O4 = $build( [ [ 8 ], [ 9 ] ] );
$run( $O4 );
$record( $O4 );
$s4 = $state( $X );
$ok( $s4['parent'] === $s3['parent'] && $s4['gallery'] === $s3['gallery'] && $s4['var'] === $s3['var'], 'AC13 C6: with `_vx_lock_content` parent and variation pictures stay untouched' );
$px = wc_get_product( $X );
$px->delete_meta_data( ProductBuilder::META_LOCK );
$px->save();
// Owner replacement of one variation image wins.
$foreign = (int) $wpdb->get_var( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.ID <= {$att0} AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '" . Images::SHA_META . "') ORDER BY p.ID LIMIT 1" );
$k1      = 'protovar:' . $oid( 3 );
$k2      = 'protovar:' . $oid( 4 );
$v1_id   = 0;
foreach ( wc_get_product( $X )->get_children() as $cid ) {
	if ( (string) wc_get_product( $cid )->get_meta( ProductBuilder::META_ID, true ) === $k1 ) {
		$v1_id = (int) $cid;
	}
}
if ( $foreign > 0 && $v1_id > 0 ) {
	$vv = wc_get_product( $v1_id );
	$vv->set_image_id( $foreign );
	$vv->save();
	$O5 = $build( [ [ 10 ], [ 11 ] ] );
	$run( $O5 );
	$record( $O5 );
	$s5 = $state( $X );
	$ok( (int) $s5['var'][ $k1 ] === $foreign, 'AC13 C6: a variation image replaced by the owner (no feed source meta) is kept' );
	$ok( $imgsha( (int) $s5['var'][ $k2 ] ) === $sha( 11 )[0], 'AC13 C6: the other variation (feed image) still follows the feed' );
	$ok( in_array( $imgsha( $s5['parent'] ), $sha( 10, 11 ), true ), 'AC13 C6: parent picture refreshed again once the lock is gone' );
} else {
	$ok( false, 'C6 owner-replacement fixture (foreign attachment ' . $foreign . ', variation ' . $v1_id . ')' );
}

// ---------------------------------------------------------------- C5: swap from a TRASHED winner writes the 301.
$pll_ru = static fn( int $id ): int => (int) $pll->translate_post( $id, 'ru' );
$Wr     = $pll_ru( $W );
$Pr     = $pll_ru( $P );
DupReview::refresh();
$set = null;
foreach ( DupReview::stored()['sets'] as $s ) {
	if ( isset( $s['members'][ $W ] ) ) {
		$set = $s;
	}
}
$app = new DupApplier();
$ok( null !== $set && isset( $set['members'][ $P ] ), 'C5 fixture: W / P form a duplicate set' );
if ( null !== $set ) {
	$res = $app->apply_set( (string) $set['key'], $W, 't087' );
	$ok( ! is_wp_error( $res ) && 'draft' === get_post_status( $P ), 'C5 fixture: set applied (W winner, P loser)' );
	$U_W  = (string) get_permalink( $W );
	$U_Wr = (string) get_permalink( $Wr );
	$track( 'sources', [ Merger::path( $U_W ), Merger::path( $U_Wr ) ] );
	$base_rows = count( $rm->find_redirects_matching( 't087' ) );
	wp_trash_post( $W );
	wp_trash_post( $Wr );
	$sw = $app->swap( $W, $P, 't087' );
	$ok( is_array( $sw ) && ! empty( $sw['dead'] ) && 'publish' === get_post_status( $P ), 'AC12 C5: swap from the trashed winner works (' . ( is_wp_error( $sw ) ? $sw->get_error_message() : 'ok' ) . ')' );
	$U_P  = (string) get_permalink( $P );
	$U_Pr = (string) get_permalink( $Pr );
	[ $c, $l ]  = $head( $U_W );
	[ $cr, $lr ] = $head( $U_Wr );
	$ok( 301 === $c && untrailingslashit( $l ) === untrailingslashit( $U_P ), "AC12 C5: old winner URL (UA) 301 -> new winner, single hop (got $c " . Merger::path( $l ) . ')' );
	$ok( 301 === $cr && untrailingslashit( $lr ) === untrailingslashit( $U_Pr ) && str_starts_with( Merger::path( $lr ), 'ru/' ), "AC12 C5: old winner URL (RU) 301 -> RU new winner, never to UA (got $cr " . Merger::path( $lr ) . ')' );
	$ok( 200 === $head( $U_P )[0], 'AC12 C5: the new winner answers 200 (no chain)' );
	$rows_swapped = count( $rm->find_redirects_matching( 't087' ) );
	$ok( 1 === count( $rm->find_redirects_from( Merger::path( $U_W ) ) ) && 1 === count( $rm->find_redirects_from( Merger::path( $U_Wr ) ) ), 'AC12 C5: exactly one redirect row per language from the old winner' );
	wp_untrash_post( $W );
	wp_untrash_post( $Wr );
	clean_post_cache( $W );
	$ok( array() === $rm->find_redirects_from( Merger::path( $U_W ) ) && array() === $rm->find_redirects_from( Merger::path( $U_Wr ) ), 'AC12 C5: untrash removes the old-winner redirects (UA + RU)' );
	$ok( count( $rm->find_redirects_matching( 't087' ) ) === $rows_swapped - 2, 'AC12 C5: redirect row count back by 2 (' . $rows_swapped . ' -> ' . count( $rm->find_redirects_matching( 't087' ) ) . ', start ' . $base_rows . ')' );
	$ok( '' === (string) get_post_meta( $W, DupApplier::META_T_FROM, true ), 'C5: marker meta removed on untrash' );
}
$ok( 0 === $http_out, 'no partner / external HTTP request (' . $http_out . ')' );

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
wp_set_current_user( $user0 );
$cleanup();
$gone_files = 0;
foreach ( (array) $wpdb->get_col( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '" . Images::SHA_META . "' AND post_id <= {$att0} ORDER BY post_id LIMIT 60" ) as $aid ) {
	$f = get_attached_file( (int) $aid );
	$gone_files += ( $f && ! is_file( $f ) ) ? 1 : 0;
}
$ok( 0 === $gone_files, 'AC17: library images that existed before the run still have their files (' . $gone_files . ' missing)' );
$ok( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE 't087%' AND post_type IN ( 'product', 'product_variation' )" ), 'AC17: no t087 product left' );
$ok( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'vx_guard_rl_t087%'" ), 'AC17: no throw-away rate-limit option left' );
$ok( null === $rm || array() === array_filter( $rm->find_redirects_matching( 't087' ), static fn( array $r ): bool => str_contains( (string) wp_json_encode( $r['sources'] ), 't087' ) ), 'AC17: no t087 redirect row left' );
$ok( array() === ( glob( ( is_string( $gdir ) ? $gdir : sys_get_temp_dir() ) . '/vxpv-groups.json' ) ?: [] ), 'AC17: no legacy group file left' );
foreach ( [ '/', '/ru/' ] as $path ) {
	$ok( 200 === $head( home_url( $path ) )[0], "$path renders" );
}
echo "\n" . ( $total - $fails ) . "/$total checks passed" . ( $fails > 0 ? ", $fails FAILED" : '' ) . "\n";
if ( $fails > 0 ) {
	exit( 1 );
}
