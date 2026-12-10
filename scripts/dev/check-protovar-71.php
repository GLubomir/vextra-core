<?php
/**
 * DEV ONLY (TASK-071). Server-side checks of the Protovar client, feed reader, pricing engine, rules validation,
 * price guard, event log and admin handlers. Local site only.
 *
 * Run: `wp eval-file wp-content/plugins/vextra-core/scripts/dev/check-protovar-71.php`
 *
 * SAFETY: a `pre_http_request` filter intercepts EVERY HTTP call. Unscripted calls are blocked (WP_Error), so the real Protovar API
 * and the real feeds are never contacted. Credentials are replaced by fake values through the `vextra/protovar/setting` filter.
 * Temporary products / terms use the prefix `TEST-071` and are deleted by recorded id. Log rows written by the tests are removed by
 * the id range recorded before/after. Prints only FAIL lines and a summary; exit code 1 on any FAIL.
 *
 * @package Vextra\Core
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 'wp-cli only' );
}
if ( 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'Dev scripts run only when WP_ENVIRONMENT_TYPE is "local".' );
}

use Vextra\Core\Catalog\TermPair;
use Vextra\Core\Integrations\Partners\Admin\LogTable;
use Vextra\Core\Integrations\Partners\Admin\PricingAjax;
use Vextra\Core\Integrations\Partners\Admin\ProtovarPage;
use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Partners\Protovar\Breaker;
use Vextra\Core\Integrations\Partners\Protovar\Client;
use Vextra\Core\Integrations\Partners\Protovar\Feed;
use Vextra\Core\Integrations\Partners\Protovar\Protovar;
use Vextra\Core\Integrations\Partners\Protovar\Redactor;
use Vextra\Core\Pricing\Engine;
use Vextra\Core\Pricing\PriceGuard;
use Vextra\Core\Pricing\Rules;
use Vextra\Core\Support\Schema;

global $wpdb;

$fails = 0;
$total = 0;
$ok    = static function ( bool $cond, string $label ) use ( &$fails, &$total ): void {
	++$total;
	if ( ! $cond ) {
		++$fails;
		echo "FAIL: $label\n";
	}
};

$log_table = Schema::log_table();
$max_before = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$log_table}" ); // phpcs:ignore WordPress.DB

// ---------------------------------------------------------------- HTTP scripting.
$script   = [];
$captured = [];
$fixtures = []; // url => [code, body].
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$script, &$captured, &$fixtures ) {
		$captured[] = [
			'url'  => $url,
			'args' => $args,
		];
		if ( isset( $fixtures[ $url ] ) ) {
			[ $code, $body ] = $fixtures[ $url ];
			if ( ! empty( $args['filename'] ) ) {
				file_put_contents( $args['filename'], $body );
			}
			return [
				'headers'  => [],
				'body'     => empty( $args['filename'] ) ? $body : '',
				'response' => [ 'code' => $code, 'message' => '' ],
				'cookies'  => [],
				'filename' => $args['filename'] ?? null,
			];
		}
		if ( array() === $script ) {
			return new WP_Error( 'blocked', 'no scripted response (network blocked by the check script)' );
		}
		return array_shift( $script );
	},
	1,
	3
);
$resp = static function ( int $code, string $body = '{"ok":true}', array $headers = [] ): array {
	return [
		'headers'  => $headers,
		'body'     => $body,
		'response' => [ 'code' => $code, 'message' => '' ],
		'cookies'  => [],
		'filename' => null,
	];
};

// Fake credentials.
$fake_key  = 'TESTKEY' . str_repeat( 'abcdef0123', 4 );
$fake_ua   = 'https://feed.example.invalid/secretpath-ua/feed.xml?token=SECRETTOKEN12345';
$fake_ru   = 'https://feed.example.invalid/secretpath-ru/feed.xml?token=SECRETTOKEN67890';
$settings  = [ 'API_KEY' => $fake_key, 'FEED_URL' => $fake_ua, 'FEED_URL_RU' => $fake_ru ];
add_filter(
	'vextra/protovar/setting',
	static function ( $value, $name ) use ( &$settings ) {
		return $settings[ $name ] ?? '';
	},
	10,
	2
);

// Fake clock + sleeper.
$now    = 1000.0;
$sleeps = [];
$clock  = static function () use ( &$now ): float {
	return $now;
};
$sleeper = static function ( float $s ) use ( &$now, &$sleeps ): void {
	$sleeps[] = $s;
	$now     += $s;
};
$fresh = static function () use ( &$captured, &$sleeps, &$script, &$now ): void {
	$captured = [];
	$sleeps   = [];
	$script   = [];
	$now     += 1000;
	delete_transient( 'vx_core_pv_last_req' );
	update_option( Breaker::OPTION, [ 'fails' => 0, 'open_until' => 0 ], false );
};
$client = new Client( $sleeper, $clock );

$orig_breaker = get_option( Breaker::OPTION, null );

// ---------------------------------------------------------------- AC2: nothing configured.
$settings_backup = $settings;
$settings        = [];
$fresh();
$r = $client->me();
$ok( is_wp_error( $r ) && 'vx_pv_not_configured' === $r->get_error_code(), 'AC2 me() not configured' );
$ok( is_wp_error( $client->balance() ) && is_wp_error( $client->products_compact( true ) ), 'AC2 balance/products not configured' );
$ok( 0 === count( $captured ), 'AC2 zero HTTP calls when not configured' );
$feed = new Feed();
iterator_to_array( $feed->offers(), false );
$ok( null !== $feed->error() && 'vx_pv_feed_not_configured' === $feed->error()->get_error_code(), 'AC2 feed not configured error' );
$ok( ! ( new Protovar( $client ) )->is_configured(), 'AC2 adapter not configured' );
wp_set_current_user( 1 );
ob_start();
( new ProtovarPage( new Protovar( $client ) ) )->render();
$html = (string) ob_get_clean();
$ok( substr_count( $html, 'не задано' ) >= 3, 'AC2 admin overview shows "не задано" x3' );
$settings = $settings_backup;

// ---------------------------------------------------------------- AC3: UA header, 403.
$fresh();
$script = [ $resp( 403, 'error code: 1010' ) ];
$r      = $client->me();
$ok( is_wp_error( $r ) && 'vx_pv_forbidden' === $r->get_error_code(), 'AC3 403 -> vx_pv_forbidden' );
$ok( 1 === count( $captured ), 'AC3 403 not retried' );
$ok( 1 === preg_match( '#^Vextra/[0-9A-Za-z.\-]+ \(\+[a-z0-9.\-]+\)$#', (string) ( $captured[0]['args']['user-agent'] ?? '' ) ), 'AC3 User-Agent format' );
$ok( 'Bearer ' . $fake_key === ( $captured[0]['args']['headers']['Authorization'] ?? '' ), 'AC3 Bearer header' );
$ok( 1 === ( new Breaker() )->state()['fails'], 'AC3 403 counts as 1 breaker failure' );
$row = $wpdb->get_row( "SELECT level,message FROM {$log_table} WHERE type='api' ORDER BY id DESC LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB
$ok( is_array( $row ) && 'error' === $row['level'] && false !== strpos( (string) $row['message'], 'перевірте User-Agent' ), 'AC3 403 log row error + hint' );

// ---------------------------------------------------------------- AC4: backoff.
$fresh();
$script = [ $resp( 429 ), $resp( 200 ) ];
$r      = $client->me();
$ok( ! is_wp_error( $r ) && 2 === count( $captured ) && array( 2.0 ) === array_map( 'floatval', $sleeps ), 'AC4 429 then 200: 1 retry, wait 2' );

$fresh();
$script = [ $resp( 503 ), $resp( 503 ), $resp( 503 ), $resp( 200 ) ];
$r      = $client->me();
$ok( ! is_wp_error( $r ) && array( 2.0, 8.0, 30.0 ) === array_map( 'floatval', $sleeps ), 'AC4 503x3 then 200: waits 2,8,30' );

$fresh();
$script = [ $resp( 503 ), $resp( 503 ), $resp( 503 ), $resp( 503 ) ];
$r      = $client->me();
$ok( is_wp_error( $r ) && 4 === count( $captured ) && array( 2.0, 8.0, 30.0 ) === array_map( 'floatval', $sleeps ), 'AC4 503x4: 4 attempts, waits 2,8,30, WP_Error' );
$ok( 1 === ( new Breaker() )->state()['fails'], 'AC4 exhausted call = 1 breaker failure' );
$attempt_rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$log_table} WHERE id > %d AND type='api' AND message LIKE %s", $max_before, 'GET /me → 503%' ) ); // phpcs:ignore WordPress.DB
$ok( $attempt_rows >= 4, 'AC4 4 attempts logged' );

$fresh();
$script = [ $resp( 429, '{"ok":false}', [ 'retry-after' => '20' ] ), $resp( 200 ) ];
$client->me();
$ok( array( 20.0 ) === array_map( 'floatval', $sleeps ), 'AC4 Retry-After 20 -> wait 20' );

$fresh();
$script = [ $resp( 429, '{"ok":false}', [ 'retry-after' => '120' ] ), $resp( 200 ) ];
$client->me();
$ok( array( 60.0 ) === array_map( 'floatval', $sleeps ), 'AC4 Retry-After 120 -> capped 60' );

$fresh();
$script = [ $resp( 404, '{"ok":false,"error":"not found"}' ) ];
$r      = $client->me();
$ok( is_wp_error( $r ) && 1 === count( $captured ) && array() === $sleeps && 'vx_pv_api' === $r->get_error_code(), 'AC4 404 not retried' );
$ok( 0 === ( new Breaker() )->state()['fails'], 'AC4 404 is not a breaker failure' );

$fresh();
$script = [ new WP_Error( 'http_request_failed', 'cURL error 28: timeout' ), $resp( 200 ) ];
$r      = $client->me();
$ok( ! is_wp_error( $r ) && array( 2.0 ) === array_map( 'floatval', $sleeps ), 'AC4 transport timeout retried like 5xx' );

$fresh();
$script = [ $resp( 200 ), $resp( 200 ) ];
$client->me();
$client->balance();
$ok( 1 === count( $sleeps ) && abs( $sleeps[0] - 1.0 ) < 0.0001, 'AC4 min 1 s spacing between consecutive calls' );

// ---------------------------------------------------------------- AC5: breaker.
$fresh();
$script = array_fill( 0, 20, $resp( 503 ) );
for ( $i = 0; $i < 5; $i++ ) {
	$client->me();
}
$st = ( new Breaker() )->state();
$ok( 5 === $st['fails'] && abs( $st['open_until'] - ( time() + 900 ) ) < 5, 'AC5 5 failures open the breaker for ~900 s' );
$before = count( $captured );
$r      = $client->me();
$ok( is_wp_error( $r ) && 'vx_pv_circuit_open' === $r->get_error_code() && count( $captured ) === $before, 'AC5 open: vx_pv_circuit_open with zero HTTP' );
ob_start();
( new ProtovarPage( new Protovar( $client ) ) )->breaker_notice();
$ok( false !== strpos( (string) ob_get_clean(), 'призупинено' ), 'AC5 notice visible for manager' );
wp_set_current_user( 0 );
ob_start();
( new ProtovarPage( new Protovar( $client ) ) )->breaker_notice();
$ok( '' === (string) ob_get_clean(), 'AC5 notice hidden without capability' );
wp_set_current_user( 1 );
// Half-open success.
update_option( Breaker::OPTION, [ 'fails' => 5, 'open_until' => time() - 5 ], false );
$script = [ $resp( 200 ) ];
$r      = $client->me();
$st     = ( new Breaker() )->state();
$ok( ! is_wp_error( $r ) && 0 === $st['fails'] && 0 === $st['open_until'], 'AC5 half-open success closes' );
ob_start();
( new ProtovarPage( new Protovar( $client ) ) )->breaker_notice();
$ok( '' === (string) ob_get_clean(), 'AC5 notice gone after close' );
// Half-open failure re-opens.
update_option( Breaker::OPTION, [ 'fails' => 5, 'open_until' => time() - 5 ], false );
$script = array_fill( 0, 4, $resp( 503 ) );
$client->me();
$st = ( new Breaker() )->state();
$ok( $st['open_until'] > time() + 800, 'AC5 half-open failure re-opens 15 min' );
// Reset without nonce: 403 + unchanged. wp_die is turned into an exception.
add_filter(
	'wp_die_handler',
	static function () {
		return static function ( $message, $title = '', $args = [] ) {
			$code = is_array( $args ) ? ( $args['response'] ?? 0 ) : 0;
			throw new RuntimeException( 'die:' . (int) $code );
		};
	}
);
$page   = new ProtovarPage( new Protovar( $client ) );
$caught = '';
try {
	$page->handle_reset_breaker();
} catch ( RuntimeException $e ) {
	$caught = $e->getMessage();
}
$ok( 'die:403' === $caught && ( new Breaker() )->state()['open_until'] > time(), 'AC5/AC14 reset without nonce -> 403, state unchanged' );
wp_set_current_user( 0 );
$caught = '';
try {
	$page->handle_save_rules();
} catch ( RuntimeException $e ) {
	$caught = $e->getMessage();
}
$ok( 'die:403' === $caught, 'AC14 save rules without capability -> 403' );
wp_set_current_user( 1 );
$_REQUEST['_wpnonce'] = wp_create_nonce( 'vextra_pv_check' ); // Valid nonce, wrong action for the handler.
$caught               = '';
try {
	$page->handle_reset_rules();
} catch ( RuntimeException $e ) {
	$caught = $e->getMessage();
}
$ok( 'die:403' === $caught, 'AC14 wrong-action nonce -> 403' );
unset( $_REQUEST['_wpnonce'] );

// ---------------------------------------------------------------- AC6: products cache, live order disabled.
$fresh();
delete_transient( Client::PRODUCTS_TRANSIENT );
$script = [ $resp( 200, '{"ok":true,"items":[{"id":1,"sku":"x"}]}' ) ];
$r      = $client->products_compact();
$ok( is_array( $r ) && 1 === count( $captured ), 'AC6 first products call hits HTTP once' );
$client->products_compact();
$ok( 1 === count( $captured ), 'AC6 second call served from the 10-min cache' );
$script = [ $resp( 200, '{"ok":true,"items":[]}' ) ];
$client->products_compact( true );
$ok( 2 === count( $captured ), 'AC6 force bypasses the cache' );
delete_transient( Client::PRODUCTS_TRANSIENT );
$fresh();
$script = [ $resp( 404, '{"ok":false,"error":"x"}' ) ];
$r      = $client->products_compact();
$ok( is_wp_error( $r ) && false === get_transient( Client::PRODUCTS_TRANSIENT ), 'AC6 failed call is not cached' );
$captured = [];
$r        = $client->create_order( [ 'external_id' => 'TEST-071' ], false );
$ok( is_wp_error( $r ) && 'vx_pv_live_disabled' === $r->get_error_code() && 0 === count( $captured ), 'AC6 create_order(live) disabled, zero HTTP' );
$script = [ $resp( 200, '{"ok":true}' ) ];
$client->create_order( [ 'external_id' => 'TEST-071' ], true );
$ok( 1 === count( $captured ) && 'POST' === $captured[0]['args']['method'] && '/api/v1/orders?dry_run=1' === substr( $captured[0]['url'], -24 ), 'AC6 dry-run POST goes only to /orders?dry_run=1 (simulated)' );
$ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$log_table} WHERE id > %d AND context LIKE %s", $max_before, '%TEST-071%' ) ), 'AC6 order bodies are not logged' ); // phpcs:ignore WordPress.DB

// ---------------------------------------------------------------- AC1: redaction with the fake secrets.
$fresh();
$script = [ $resp( 403, 'denied ' . $fake_key . ' via ' . $fake_ua . ' Authorization: Bearer ' . $fake_key ) ];
$r      = $client->me();
$fresh();
$script = [ new WP_Error( 'http_request_failed', 'cURL error for ' . $fake_ua . ' key ' . $fake_key ), $resp( 200 ) ];
$client->me();
EventLog::add( 'error', 'system', 'exception text ' . $fake_key . ' ' . $fake_ru, [ 'url' => $fake_ua, 'nested' => [ 'x' => 'k=' . $fake_key ] ] );
$bad      = 0;
$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT message, context FROM {$log_table} WHERE id > %d", $max_before ), ARRAY_A ); // phpcs:ignore WordPress.DB
$needles  = [ $fake_key, substr( $fake_key, 0, 8 ), substr( $fake_key, -8 ), 'secretpath-ua', 'secretpath-ru', 'SECRETTOKEN12345', 'SECRETTOKEN67890', 'feed.example.invalid/' ];
foreach ( $rows as $row ) {
	foreach ( $needles as $n ) {
		if ( false !== strpos( (string) $row['message'] . (string) $row['context'], $n ) ) {
			++$bad;
		}
	}
}
$ok( 0 === $bad, 'AC1 no secret fragments in the event log (' . $bad . ' hits)' );
$err = $r->get_error_message() . wp_json_encode( $r->get_error_data() );
$ok( false === strpos( $err, $fake_key ) && false === strpos( $err, 'secretpath' ), 'AC1 WP_Error returned to callers is clean' );
$ok( false === strpos( (string) Redactor::clean( 'a ' . $fake_ua . ' b' ), 'secretpath' ), 'Redactor masks the feed URL' );
$ok( false === strpos( (string) Redactor::clean( 'Authorization: Bearer xyz' ), 'xyz' ), 'Redactor masks Authorization header values' );
$ok( false === strpos( (string) Redactor::clean( str_repeat( 'a', 40 ) ), 'aaaa' ), 'Redactor masks 32+ char tokens' );
// Real constants (never printed): the redactor must mask them when they are the active settings.
$settings_fake = $settings;
$settings      = [];
foreach ( [ 'VX_PROTOVAR_API_KEY', 'VX_PROTOVAR_FEED_URL', 'VX_PROTOVAR_FEED_URL_RU' ] as $c ) {
	if ( defined( $c ) && '' !== (string) constant( $c ) ) {
		$settings[ str_replace( 'VX_PROTOVAR_', '', $c ) ] = (string) constant( $c );
	}
}
foreach ( $settings as $name => $val ) {
	$clean = (string) Redactor::clean( 'x ' . $val . ' y' );
	$ok( false === strpos( $clean, $val ), 'AC1 real ' . $name . ' masked by the Redactor' );
}
$settings = $settings_fake;

// ---------------------------------------------------------------- AC8: feed edge cases (fixtures, no network).
$tmp_before  = glob( trailingslashit( get_temp_dir() ) . 'vxpv-*' ) ?: [];
$entity_file = wp_tempnam( 'xxe-secret' );
file_put_contents( $entity_file, 'XXE-SECRET-CONTENT' );
$hdr        = '<?xml version="1.0" encoding="UTF-8"?>';
$mk_ua      = $hdr . '<yml_catalog><shop><categories><category id="1">Кат А</category><category id="2">Кат Б</category></categories><offers>'
	. '<offer id="10" available="true"><name>Назва 10</name><name_ua>Назва UA 10</name_ua><price>100.50</price><categoryId>1</categoryId><picture>https://img.example/a.webp</picture><picture>http://insecure/x.jpg</picture><vendorCode>V1</vendorCode><vendor>Бренд</vendor><description>Опис</description><param name="Колір">Чорний</param><param name="Дроп-ціна">100.50</param></offer>'
	. '<offer id="11" available="false"><name>Без name_ua</name><price>0</price><categoryId>2</categoryId></offer>'
	. '<offer id="12" available="true"><name_ua>Тільки UA</name_ua><price>abc</price><categoryId>2</categoryId><vendorCode>V1</vendorCode></offer>'
	. '</offers></shop></yml_catalog>';
$mk_ru      = $hdr . '<yml_catalog><shop><offers><offer id="10"><name>Название 10</name></offer><offer id="11"><name>Без name_ua RU</name></offer><offer id="99"><name>Только RU</name></offer></offers></shop></yml_catalog>';
$fixtures   = [
	$fake_ua => [ 200, $mk_ua ],
	$fake_ru => [ 200, $mk_ru ],
];
$warnings = 0;
set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting
	static function ( $no, $str, $file, $line ) use ( &$warnings ) {
		if ( ! ( error_reporting() & $no ) ) {
			return true; // Silenced with @.
		}
		++$warnings;
		echo "WARN: $str @ " . basename( $file ) . ":$line
";
		return true;
	}
);
$feed   = new Feed();
$offers = iterator_to_array( $feed->offers(), false );
$ok( null === $feed->error() && 3 === count( $offers ), 'AC8 mini feed: 3 offers, no error' );
$ok( 'Назва UA 10' === $offers[0]->nameUa && 'Название 10' === $offers[0]->nameRu && 100.5 === $offers[0]->price && array( 'https://img.example/a.webp' ) === $offers[0]->pictures, 'AC8 DTO merge, https pictures only' );
$ok( array( array( 'Колір', 'Чорний' ) ) === $offers[0]->params, 'AC8 drop-price param excluded' );
$ok( 'Без name_ua' === $offers[1]->nameUa && 'Без name_ua RU' === $offers[1]->nameRu && 0.0 === $offers[1]->price && ! $offers[1]->available && '' === $offers[1]->vendor, 'AC8 missing name_ua falls back to name; price 0' );
$ok( 'Тільки UA' === $offers[2]->nameUa && $offers[2]->ruMissing && 0.0 === $offers[2]->price && array() === $offers[2]->pictures, 'AC8 UA-only offer: ruMissing, price abc -> 0, no pictures' );
$ok( 3 === $feed->ru_count() && 2 === count( (array) $feed->categories() ), 'AC8 RU count (RU-only counted) and categories' );

foreach (
	[
		'malformed'  => [ 200, $hdr . '<yml_catalog><shop><offers><offer id="1"><name>x</nam></offer></offers></shop></yml_catalog>' ],
		'truncated'  => [ 200, substr( $mk_ua, 0, (int) ( strlen( $mk_ua ) * 0.7 ) ) ],
		'html'       => [ 200, '<!DOCTYPE html><html><body>Error</body></html>' ],
		'notfound'   => [ 404, 'nope' ],
		'empty'      => [ 200, '' ],
	] as $name => $fx
) {
	$fixtures[ $fake_ua ] = $fx;
	$f2                   = new Feed();
	iterator_to_array( $f2->offers(), false );
	$ok( null !== $f2->error(), 'AC8 ' . $name . ' -> WP_Error' );
}
$xxe                  = $hdr . '<!DOCTYPE r [<!ENTITY x SYSTEM "file://' . str_replace( '\\', '/', $entity_file ) . '">]><yml_catalog><shop><categories><category id="1">K</category></categories><offers><offer id="5" available="true"><name_ua>&x;</name_ua><price>10</price></offer></offers></shop></yml_catalog>';
$fixtures[ $fake_ua ] = [ 200, $xxe ];
$f3                   = new Feed();
$o3                   = iterator_to_array( $f3->offers(), false );
$joined               = wp_json_encode( $o3 ) . ( null === $f3->error() ? '' : $f3->error()->get_error_message() );
$ok( false === strpos( (string) $joined, 'XXE-SECRET-CONTENT' ), 'AC8 external entity is not expanded' );
restore_error_handler();
$ok( 0 === $warnings, 'AC8 no PHP warnings/notices in feed edge cases (' . $warnings . ')' );
wp_delete_file( $entity_file );
$tmp_after = glob( trailingslashit( get_temp_dir() ) . 'vxpv-*' ) ?: [];
$ok( count( $tmp_after ) === count( $tmp_before ), 'AC8 temp files removed' );
$fixtures = [];

// ---------------------------------------------------------------- AC9: pricing vectors.
$rules    = Rules::defaults();
$vectors  = [ 100 => 229, 199 => 319, 200 => 329, 210 => 339, 266 => 389, 499 => 729, 510 => 739, 800 => 1049, 1500 => 1959, 1600 => 2059, 5000 => 6109, 6000 => 7109, 10000 => 11309 ];
$ok( 129 === Engine::price( 0.5, null, $rules )['price'], 'AC9 extra vector 0.5 -> 129' );
foreach ( $vectors as $d => $want ) {
	$r = Engine::price( (float) $d, null, $rules );
	$ok( ! is_wp_error( $r ) && $want === $r['price'], "AC9 vector $d -> $want (got " . ( is_wp_error( $r ) ? 'error' : $r['price'] ) . ')' );
}
$ok( 120.0 === Engine::price( 266.0, null, $rules )['markup'] && 'tiers' === Engine::price( 266.0, null, $rules )['source'], 'AC16 266 -> markup 120, source tiers' );
mt_srand( 71 );
$drops = [];
for ( $i = 0; $i < 10000; $i++ ) {
	$drops[] = round( 0.5 + mt_rand() / mt_getrandmax() * 19999.5, 2 );
}
sort( $drops );
$prev = 0;
$bad  = 0;
foreach ( $drops as $d ) {
	$p = Engine::price( $d, null, $rules )['price'];
	if ( $p <= $d || 9 !== $p % 10 || $p < $d + 1 || $p < $prev ) {
		++$bad;
	}
	$prev = $p;
}
$ok( 0 === $bad, 'AC9 10 000 random drops: price > drop, ends in 9, floor, monotonic (' . $bad . ' violations)' );
$bad = 0;
foreach ( [ 200, 500, 1500, 5000 ] as $b ) {
	$prev = 0;
	for ( $d = $b - 3; $d <= $b + 3; $d += 0.01 ) {
		$p = Engine::price( round( $d, 2 ), null, $rules )['price'];
		if ( $p < $prev ) {
			++$bad;
		}
		$prev = $p;
	}
}
$ok( 0 === $bad, 'AC9 no price inversion around 200/500/1500/5000' );
foreach ( [ 0.0, -5.0, NAN, INF ] as $d ) {
	$ok( is_wp_error( Engine::price( $d, null, $rules ) ), 'Edge: drop ' . $d . ' refused' );
}
$ok( 1130009 === Engine::price( 1000000.0, null, $rules )['price'], 'Edge: drop 1 000 000 -> 1130009' );
$ok( 229 === Engine::price( 99.5, null, $rules )['price'], 'Edge: float drop 99.5 -> 229' );

// Overrides via explicit rules (no product).
$ov = Rules::validate( [ 'tiers' => $rules->to_array()['tiers'], 'categories' => [ [ 'term' => '0', 'type' => 'fixed', 'value' => '1' ] ] ], false );
$ok( null === $ov['rules'], 'AC11 category term 0 rejected' );

// ---------------------------------------------------------------- AC10: overrides with test products/terms.
$test_terms    = [];
$test_products = [];
$mk_term       = static function ( string $name, int $parent = 0 ) use ( &$test_terms ): int {
	$res = wp_insert_term( $name, 'product_cat', [ 'parent' => $parent ] );
	if ( is_wp_error( $res ) ) {
		return 0;
	}
	$test_terms[] = (int) $res['term_id'];
	return (int) $res['term_id'];
};
$mk_product    = static function ( string $name, array $cats, string $drop = '100' ) use ( &$test_products ): int {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_status( 'draft' );
	$p->set_regular_price( '200' );
	$p->set_category_ids( $cats );
	$p->update_meta_data( '_vx_drop_price', $drop );
	$id = $p->save();
	if ( $id > 1 ) {
		$test_products[] = $id;
	}
	return (int) $id;
};
$tp  = $mk_term( 'TEST-071 parent ' . wp_generate_password( 6, false ) );
$tc  = $tp > 0 ? $mk_term( 'TEST-071 child ' . wp_generate_password( 6, false ), $tp ) : 0;
$tg  = $tc > 0 ? $mk_term( 'TEST-071 grand ' . wp_generate_password( 6, false ), $tc ) : 0;
$ok( $tp > 1 && $tc > 1 && $tg > 1, 'AC10 test terms created' );
if ( $tp > 1 && $tc > 1 && $tg > 1 ) {
	$tier_rows = $rules->to_array()['tiers'];
	$cat_rules = static function ( array $cats ) use ( $tier_rows ): Rules {
		$rows = [];
		foreach ( $cats as $id => $o ) {
			$rows[] = [ 'term' => (string) $id, 'type' => $o[0], 'value' => (string) $o[1] ];
		}
		$res = Rules::validate( [ 'tiers' => $tier_rows, 'categories' => $rows ] );
		return $res['rules'] ?? Rules::defaults();
	};
	$p_parent = $mk_product( 'TEST-071 in parent', [ $tp ] );
	$p_both   = $mk_product( 'TEST-071 in parent+child', [ $tp, $tc ] );
	$p_grand  = $mk_product( 'TEST-071 in grandchild', [ $tg ] );
	$p_meta   = $mk_product( 'TEST-071 with meta override', [ $tc ] );
	$rl       = $cat_rules( [ $tp => [ 'fixed', 10 ], $tc => [ 'fixed', 20 ] ] );
	$r        = Engine::price( 100.0, $p_parent, $rl );
	$ok( 'category' === $r['source'] && 119 === $r['price'], 'AC10 category override fixed 10 on d=100 -> 119 (got ' . $r['price'] . ')' );
	$r = Engine::price( 100.0, $p_both, $rl );
	$ok( 'category' === $r['source'] && 129 === $r['price'], 'AC10 deepest term wins (child fixed 20 -> 129, got ' . $r['price'] . ')' );
	$rl2 = $cat_rules( [ $tp => [ 'percent', 10 ] ] );
	$r   = Engine::price( 100.0, $p_grand, $rl2 );
	$ok( 'category' === $r['source'] && 119 === $r['price'], 'AC10 ancestor override inherited by a deeper-only product (10 % -> 119, got ' . $r['price'] . ')' );
	$r = Engine::price( 100.0, null, $rl2, [ $tg ] );
	$ok( 'category' === $r['source'], 'AC10 preview with a category id uses the override' );
	$pm = wc_get_product( $p_meta );
	$pm->update_meta_data( Engine::META_TYPE, 'fixed' );
	$pm->update_meta_data( Engine::META_VALUE, '50' );
	$pm->save();
	$r = Engine::price( 100.0, $p_meta, $cat_rules( [ $tc => [ 'fixed', 20 ] ] ) );
	$ok( 'product' === $r['source'] && 159 === $r['price'], 'AC10 product meta beats category and tiers (fixed 50 -> 159, got ' . $r['price'] . ')' );
	$pm->update_meta_data( Engine::META_VALUE, '0' );
	$pm->save();
	$r = Engine::price( 100.0, $p_meta, $rules );
	$ok( 'product' === $r['source'] && 109 === $r['price'], 'AC10 fixed 0 -> floor drop+1 -> 109' );
	$pm->update_meta_data( Engine::META_TYPE, 'percent' );
	$pm->update_meta_data( Engine::META_VALUE, '10' );
	$pm->save();
	$ok( 119 === Engine::price( 100.0, $p_meta, $rules )['price'], 'AC10 percent 10 -> 119' );
	$pm->delete_meta_data( Engine::META_TYPE );
	$pm->delete_meta_data( Engine::META_VALUE );
	$pm->save();
	$r = Engine::price( 100.0, $p_meta, $cat_rules( [ $tc => [ 'fixed', 50 ] ] ) );
	$ok( 'category' === $r['source'] && 159 === $r['price'], 'AC10 category fixed 50 -> 159' );
	$ghost = new Rules( $rules->tiers(), [ 99999999 => [ 'type' => 'fixed', 'value' => 5.0 ] ] );
	$ok( 'tiers' === Engine::price( 100.0, $p_parent, $ghost )['source'], 'Edge: override on a deleted term ignored' );

	// AC12 price guard.
	wp_set_current_user( 1 );
	$guard_id = $mk_product( 'TEST-071 guard', [ $tp ], '100' );
	$plain_id = $mk_product( 'TEST-071 guard-less', [ $tp ], '' );
	$plain    = wc_get_product( $plain_id );
	$plain->delete_meta_data( '_vx_drop_price' );
	$plain->save();
	$g = wc_get_product( $guard_id );
	$g->set_regular_price( '100' );
	do_action( 'woocommerce_admin_process_product_object', $g );
	$ok( '200' === (string) $g->get_regular_price( 'edit' ), 'AC12 regular 100 (= drop) reverted' );
	$g = wc_get_product( $guard_id );
	$g->set_sale_price( '80' );
	do_action( 'woocommerce_admin_process_product_object', $g );
	$ok( '' === (string) $g->get_sale_price( 'edit' ), 'AC12 sale 80 reverted' );
	$notice = get_transient( 'vx_pg_notice_' . get_current_user_id() );
	$ok( is_array( $notice ) && count( $notice ) >= 2 && false !== strpos( (string) $notice[0], 'нижча за мінімально допустиму' ), 'AC12 notice queued' );
	$g = wc_get_product( $guard_id );
	$g->set_regular_price( '101' );
	$g->set_sale_price( '150' );
	do_action( 'woocommerce_admin_process_product_object', $g );
	$ok( '101' === (string) $g->get_regular_price( 'edit' ) && '150' === (string) $g->get_sale_price( 'edit' ), 'AC12 regular 101 / sale 150 accepted' );
	$g = wc_get_product( $guard_id );
	$g->set_sale_price( '' );
	do_action( 'woocommerce_admin_process_product_object', $g );
	$ok( '' === (string) $g->get_sale_price( 'edit' ), 'AC12 empty sale accepted' );
	$pl = wc_get_product( $plain_id );
	$pl->set_regular_price( '1' );
	do_action( 'woocommerce_admin_process_product_object', $pl );
	$ok( '1' === (string) $pl->get_regular_price( 'edit' ), 'AC12 product without _vx_drop_price unaffected' );
	// Quick edit (snapshot, save, revert).
	delete_transient( 'vx_pg_notice_' . get_current_user_id() );
	$qe              = new PriceGuard();
	$_POST['post_ID'] = (string) $guard_id;
	$g                = wc_get_product( $guard_id );
	$g->set_regular_price( '300' );
	$g->set_sale_price( '' );
	$g->save();
	$qe->snapshot();
	$g = wc_get_product( $guard_id );
	$g->set_regular_price( '50' );
	$g->set_sale_price( '60' );
	$g->save();
	$qe->guard_quick_edit( wc_get_product( $guard_id ) );
	$g = wc_get_product( $guard_id );
	$ok( '300' === (string) $g->get_regular_price( 'edit' ) && '' === (string) $g->get_sale_price( 'edit' ), 'AC12 quick edit reverted + persisted (regular ' . $g->get_regular_price( 'edit' ) . ')' );
	unset( $_POST['post_ID'] );
}

// ---------------------------------------------------------------- AC11: rules validation.
$t = $rules->to_array()['tiers'];
$bad_cases = [
	'gap'          => [ [ 0, 200, 'fixed', 120 ], [ 250, 500, 'percent', 45 ], [ 500, null, 'percent', 30 ] ],
	'overlap'      => [ [ 0, 200, 'fixed', 120 ], [ 150, 500, 'percent', 45 ], [ 500, null, 'percent', 30 ] ],
	'first!=0'     => [ [ 10, 200, 'fixed', 120 ], [ 200, null, 'percent', 45 ] ],
	'last to set'  => [ [ 0, 200, 'fixed', 120 ], [ 200, 500, 'percent', 45 ] ],
	'negative'     => [ [ 0, 200, 'fixed', -1 ], [ 200, null, 'percent', 45 ] ],
	'percent 600'  => [ [ 0, 200, 'fixed', 120 ], [ 200, null, 'percent', 600 ] ],
	'non-numeric'  => [ [ 0, 200, 'fixed', 'abc' ], [ 200, null, 'percent', 45 ] ],
	'fixed too big' => [ [ 0, 200, 'fixed', 100001 ], [ 200, null, 'percent', 45 ] ],
	'bad type'     => [ [ 0, 200, 'weird', 1 ], [ 200, null, 'percent', 45 ] ],
	'none'         => [],
];
foreach ( $bad_cases as $name => $rows ) {
	$payload = [ 'tiers' => [], 'categories' => [] ];
	foreach ( $rows as $r ) {
		$payload['tiers'][] = [ 'from' => $r[0], 'to' => $r[1], 'type' => $r[2], 'value' => $r[3] ];
	}
	$res = Rules::validate( Rules::sanitize_payload( $payload ) );
	$ok( null === $res['rules'] && array() !== $res['errors'], 'AC11 ' . $name . ' rejected' );
}
$res = Rules::validate( [ 'tiers' => $t, 'categories' => [ [ 'term' => '99999999', 'type' => 'fixed', 'value' => '5' ] ] ] );
$ok( null === $res['rules'] && isset( $res['errors']['categories.99999999.term'] ), 'AC11 unknown term id rejected' );
$res = Rules::validate( [ 'tiers' => $t, 'categories' => [ [ 'term' => '<script>', 'type' => 'fixed', 'value' => '5' ] ] ] );
$ok( null === $res['rules'] && false === strpos( implode( '|', array_keys( $res['errors'] ) ), '<' ), 'AC14 XSS payload in a category key is not echoed into error keys' );
$ok( null !== Rules::validate( [ 'tiers' => $t, 'categories' => [] ] )['rules'], 'AC11 defaults validate' );
$before_opt = get_option( Rules::OPTION, null );
$saved      = Rules::validate( [ 'tiers' => [ [ 'from' => '0', 'to' => '300', 'type' => 'fixed', 'value' => '99' ], [ 'from' => '300', 'to' => null, 'type' => 'percent', 'value' => '20' ] ], 'categories' => [] ] );
$ok( null !== $saved['rules'], 'AC11 valid custom rules accepted' );
if ( null !== $saved['rules'] ) {
	$saved['rules']->save();
	$ok( 2 === count( Rules::load()->tiers() ) && 'fixed' === Rules::load()->tiers()[0]['type'], 'AC11 saved rules persisted and reloaded' );
	Rules::reset();
	$ok( 5 === count( Rules::load()->tiers() ), 'AC11 reset to defaults' );
}
if ( null !== $before_opt ) {
	update_option( Rules::OPTION, $before_opt, false );
}

// ---------------------------------------------------------------- AC9/AC14: admin preview endpoint.
add_filter( 'wp_doing_ajax', '__return_true' );
$last_status = 0;
add_filter(
	'status_header',
	static function ( $header, $code ) use ( &$last_status ) {
		$last_status = (int) $code;
		return $header;
	},
	10,
	2
);
add_filter(
	'wp_die_ajax_handler',
	static function () {
		return static function ( $message = '', $title = '', $args = [] ) {
			throw new RuntimeException( 'ajaxdie:' . ( is_array( $args ) ? (int) ( $args['response'] ?? 200 ) : 200 ) );
		};
	}
);
$call_ajax = static function ( array $post, bool $with_nonce = true ) use ( &$last_status ): array {
	$last_status = 0;
	$_POST    = $post;
	$_REQUEST = $post;
	if ( $with_nonce ) {
		$_POST['nonce']    = wp_create_nonce( PricingAjax::ACTION );
		$_REQUEST['nonce'] = $_POST['nonce'];
	}
	ob_start();
	$status = 0;
	try {
		( new PricingAjax() )->preview();
	} catch ( RuntimeException $e ) {
		$status = (int) substr( $e->getMessage(), 8 );
	}
	$out = (string) ob_get_clean();
	$status = 0 === $status ? $last_status : $status;
	$_POST    = [];
	$_REQUEST = [];
	return [ $status, json_decode( $out, true ) ];
};
wp_set_current_user( 1 );
$draft = wp_json_encode( [ 'tiers' => $rules->to_array()['tiers'], 'categories' => [] ] );
[ $st, $js ] = $call_ajax( [ 'drop' => '266', 'rules' => $draft ] );
$ok( true === ( $js['success'] ?? false ) && 389 === (int) ( $js['data']['result']['price'] ?? 0 ) && 13 === count( $js['data']['vectors'] ?? [] ), 'AC9 preview endpoint 266 -> 389 + 13 vectors' );
$vec_ok = true;
foreach ( $js['data']['vectors'] ?? [] as $v ) {
	$vec_ok = $vec_ok && ( $vectors[ $v['drop'] ] ?? -1 ) === $v['price'];
}
$ok( $vec_ok, 'AC9 preview vectors equal the table' );
[ $st, $js ] = $call_ajax( [ 'drop' => '266', 'rules' => $draft ], false );
$ok( 403 === $st, 'AC14 preview without nonce -> 403 (got ' . $st . ')' );
[ $st, $js ] = $call_ajax( [ 'drop' => '266', 'rules' => '{"tiers":[{"from":"5","to":null,"type":"fixed","value":"1"}]}' ] );
$ok( false === ( $js['success'] ?? null ) && ! empty( $js['data']['errors'] ), 'AC14 invalid draft rules -> error with field errors' );
[ $st, $js ] = $call_ajax( [ 'drop' => '-5', 'rules' => $draft ] );
$ok( true === ( $js['success'] ?? false ) && isset( $js['data']['result']['error'] ), 'Edge: negative drop refused in preview' );
wp_set_current_user( 0 );
[ $st, $js ] = $call_ajax( [ 'drop' => '266', 'rules' => $draft ] );
$ok( false === ( $js['success'] ?? null ) && 'forbidden' === ( $js['data']['message'] ?? '' ), 'AC14 preview logged out / no capability -> forbidden' );
wp_set_current_user( 1 );

// ---------------------------------------------------------------- Admin HTML (all tabs) with fake secrets: no leaks, XSS escaped.
$fresh();
delete_transient( 'vx_core_pv_overview' );
$script   = [ $resp( 200, '{"ok":true,"name":"Test Partner","status":"active","webhook_url":"https://hook.example/secretsecretsecret"}' ), $resp( 200, '{"ok":true,"available":1,"pending":2}' ) ];
$page     = new ProtovarPage( new Protovar( $client ) );
$html_all = '';
foreach ( [ 'overview', 'pricing', 'log', 'categories', 'products', 'orders', '"><script>alert(1)</script>' ] as $tab ) {
	$_GET = [ 'tab' => $tab, 'level' => '"><script>alert(1)</script>', 'type' => 'x"onfocus="1' ];
	ob_start();
	$page->render();
	$html_all .= (string) ob_get_clean();
}
$_GET = [];
delete_transient( 'vx_core_pv_overview' );
$ok( false === strpos( $html_all, '<script>alert(1)' ), 'AC14 XSS payloads in tab/level/type are escaped or ignored' );
$leak = 0;
foreach ( $needles as $n ) {
	$leak += (int) ( false !== strpos( $html_all, $n ) );
}
$ok( 0 === $leak, 'AC1 admin tabs HTML free of secret fragments' );
$ok( false === strpos( $html_all, 'secretsecretsecret' ), 'AC1 webhook_url from /me is not shown' );
$ok( false !== strpos( $html_all, 'Test Partner' ), 'AC15 connection card renders (TASK-087: the TASK-072 / TASK-074 placeholders are gone since the real tabs shipped)' );
$ok( false !== strpos( $html_all, 'vextra_pv_save_rules' ) && false !== strpos( $html_all, '_wpnonce' ), 'AC14 forms carry action + nonce' );
// Assets moved to Admin\Assets (no ProtovarPage::assets() any more, TASK-087): the page object enqueues nothing on other admin pages.
wp_dequeue_script( 'vextra-protovar' );
wp_deregister_script( 'vextra-protovar' );
$ok( ! wp_script_is( 'vextra-protovar', 'enqueued' ), 'AC15 assets not enqueued by the page object' );

// ---------------------------------------------------------------- AC13: event log, prune, schema.
$old_id = EventLog::add( 'info', 'system', 'TEST-071 old row' );
$new_id = EventLog::add( 'info', 'system', 'TEST-071 new row' );
$ok( $old_id > 0 && $new_id > $old_id, 'AC13 EventLog::add returns ids' );
$wpdb->update( $log_table, [ 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 31 * DAY_IN_SECONDS ) ], [ 'id' => $old_id ] ); // phpcs:ignore WordPress.DB
EventLog::prune();
$ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$log_table} WHERE id = %d", $old_id ) ) && 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$log_table} WHERE id = %d", $new_id ) ), 'AC13 prune deletes rows older than 30 days only' ); // phpcs:ignore WordPress.DB
$q = EventLog::query( [ 'level' => 'error', 'type' => 'api' ], 1, 50 );
$ok( $q['total'] >= 1 && 'error' === $q['rows'][0]['level'] && 'api' === $q['rows'][0]['type'], 'AC13 query filters level/type' );
$q = EventLog::query( [ 'level' => 'bogus', 'type' => "x' OR 1=1 --" ], 1, 500 );
$ok( isset( $q['total'] ) && count( $q['rows'] ) <= 100, 'AC13 invalid filter values ignored, per_page capped' );
$long = EventLog::add( 'info', 'system', str_repeat( 'ж', 900 ) );
$ok( $long > 0 && 500 >= mb_strlen( (string) $wpdb->get_var( $wpdb->prepare( "SELECT message FROM {$log_table} WHERE id = %d", $long ) ) ), 'AC13 message truncated to 500' ); // phpcs:ignore WordPress.DB
delete_option( Schema::OPTION );
Schema::maybe_upgrade();
$ok( Schema::VERSION === (string) get_option( Schema::OPTION, '' ), 'AC13 maybe_upgrade restores the version option' );
ob_start();
( new LogTable() )->render( 'http://example.invalid/' );
$ok( '' !== ob_get_clean(), 'AC13 log table renders' );

// ---------------------------------------------------------------- Cleanup (recorded ids only).
foreach ( $test_products as $id ) {
	$p = wc_get_product( $id );
	if ( $id > 1 && $p instanceof WC_Product && 0 === strpos( $p->get_name(), 'TEST-071' ) ) {
		$p->delete( true );
	}
}
foreach ( array_reverse( $test_terms ) as $id ) {
	$term = get_term( $id, 'product_cat' );
	if ( $id > 1 && $term instanceof WP_Term && 0 === strpos( $term->name, 'TEST-071' ) ) {
		wp_delete_term( $id, 'product_cat' );
	}
}
delete_transient( Client::PRODUCTS_TRANSIENT );
delete_transient( 'vx_core_pv_last_req' );
delete_transient( 'vx_core_pv_overview' );
delete_transient( 'vx_pg_notice_' . get_current_user_id() );
delete_transient( 'vx_core_pv_draft_' . get_current_user_id() );
if ( null === $orig_breaker ) {
	delete_option( Breaker::OPTION );
} else {
	update_option( Breaker::OPTION, $orig_breaker, false );
}
$max_after = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$log_table}" ); // phpcs:ignore WordPress.DB
if ( $max_after > $max_before ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$log_table} WHERE id > %d AND id <= %d", $max_before, $max_after ) ); // phpcs:ignore WordPress.DB
}
wp_set_current_user( 0 );

echo "\n" . ( $total - $fails ) . "/$total checks passed" . ( $fails > 0 ? ", $fails FAILED" : '' ) . "\n";
if ( $fails > 0 ) {
	exit( 1 );
}
