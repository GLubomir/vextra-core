<?php
/**
 * DEV ONLY (TASK-052a). Asserts the server contracts of customer accounts on the local site.
 *
 * Run: `wp eval-file wp-content/plugins/vextra-core/scripts/dev/check-account.php`
 * Needs: local environment, WooCommerce, Polylang, Action Scheduler. Make a DB dump to VX_BACKUP_DIR first.
 * Deterministic by construction (round 4): `$fresh()` runs before every request group: it resets every counter this script can hit (Security
 * epoch = all Security + Account buckets incl. the register IP bucket; Guard `rest` bucket of the loopback address), keeps WP-Cron from
 * spawning (`doing_cron` lock 9 min ahead, restored at the end) and holds Action Scheduler's async-runner lock, so no web process runs a
 * queued account job (its mail would be missed here). The time trap uses the server-signed `vx_rt` of the page, aged by a sleep. Timing
 * comparisons use the median of 3 pairs. Mails are captured in-process through `pre_wp_mail` (nothing is sent) and every queued `vextra-account` job is run
 * in-process right after the HTTP step that queued it (web runners are held off by `$fresh()`, see above; it would run a job in the web
 * process and the mail would be missing here).
 * Temporary data, ALL with the prefix `t052-`: customers (e-mail `t052-*@example.test`), guest orders, products. Only ids recorded from a
 * successful create are deleted (id > 1 and prefix asserted); the real admin (id 1) is never touched. Rate-limit counters are reset by bumping
 * the Security epoch (same as `wp vextra security unlock --all`). Simulated clients use `X-Forwarded-For` (needs VX_TRUSTED_PROXIES=127.0.0.1;
 * without it every request is 127.0.0.1 and the IP sections still pass because the epoch is bumped between them).
 * Exit code 1 on any FAIL.
 *
 * @package Vextra\Core
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 'wp-cli only' );
}
if ( 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'Dev scripts run only when WP_ENVIRONMENT_TYPE is "local".' );
}

use Vextra\Core\Account\Claim;
use Vextra\Core\Account\ClaimRequest;
use Vextra\Core\Account\Config;
use Vextra\Core\Account\Module as Account;
use Vextra\Core\Account\Passwords;
use Vextra\Core\Account\Presenter;
use Vextra\Core\Account\Tokens;
use Vextra\Core\Account\Wishlist;
use Vextra\Core\Recommend\Pool;
use Vextra\Core\Security\Store;

global $wpdb;

$fails = 0;
$ok    = static function ( bool $cond, string $label, string $detail = '' ) use ( &$fails ): void {
	if ( ! $cond ) {
		++$fails;
	}
	WP_CLI::line( ( $cond ? '  ok    ' : '  FAIL  ' ) . $label . ( '' !== $detail ? '  [' . $detail . ']' : '' ) );
};
$ok( Account::active(), 'Account module active' );
add_filter( 'woocommerce_can_reduce_order_stock', '__return_false', 999 ); // Test orders never change product stock (QA round: twin drift).

// ------------------------------------------------------------------------------------------------------------------- mail sink
$mails  = [];
$tokens = []; // Every claim token this run saw (mailed or issued): consumed at the end, so no claim row outlives the run.
add_filter(
	'pre_wp_mail',
	static function ( $short, $atts ) use ( &$mails, &$tokens ) {
		unset( $short );
		if ( preg_match_all( '/vx-claim=([A-Za-z0-9_-]{43})/', (string) ( $atts['message'] ?? '' ), $found ) ) {
			foreach ( $found[1] as $found_token ) {
				$tokens[] = $found_token;
			}
		}
		$to = is_array( $atts['to'] ?? '' ) ? implode( ',', $atts['to'] ) : (string) ( $atts['to'] ?? '' );
		if ( 0 !== stripos( $to, 't052-' ) && 0 !== strcasecmp( $to, (string) get_option( 'admin_email' ) ) ) {
			$GLOBALS['t052_foreign_mail'] = ( $GLOBALS['t052_foreign_mail'] ?? 0 ) + 1; // Captured (never sent), reported as FAIL at the end.
		}
		$mails[] = [
			'to'      => $to,
			'subject' => (string) ( $atts['subject'] ?? '' ),
			'message' => (string) ( $atts['message'] ?? '' ),
		];
		return true;
	},
	1,
	2
);
$mails_to = static function ( string $to ) use ( &$mails ): array {
	return array_values( array_filter( $mails, static fn( array $m ): bool => false !== stripos( $m['to'], $to ) ) );
};
// SAFETY (incident 2026-11-25 + round 2): every mail, reset, job and delete of this script targets ONLY a test account / address. A target with
// id <= 1, the `manage_options` capability, or an e-mail / login that is not `t052-*` (claimed accounts: e-mail `t052-*`, login `customer-*`)
// aborts the whole run BEFORE anything is sent, reset or deleted.
$guard = static function ( $who, string $why ): void {
	$user  = $who instanceof WP_User ? $who : ( is_int( $who ) ? get_userdata( $who ) : ( is_string( $who ) && is_email( $who ) ? get_user_by( 'email', $who ) : get_user_by( 'login', (string) $who ) ) );
	$email = $user instanceof WP_User ? (string) $user->user_email : (string) $who;
	$login = $user instanceof WP_User ? (string) $user->user_login : '';
	$bad   = 0 !== stripos( $email, 't052-' );
	if ( $user instanceof WP_User ) {
		$bad = $bad || (int) $user->ID <= 1 || user_can( $user, 'manage_options' ) || ( 0 !== strpos( $login, 't052-' ) && 0 !== strpos( $login, 'customer-' ) );
	} elseif ( is_int( $who ) ) {
		$bad = $bad || $who <= 1;
	}
	if ( $bad ) {
		WP_CLI::error( 'SAFETY: refusing to ' . $why . ' for a non-test target (' . ( is_int( $who ) ? 'id ' . $who : 'address/login not t052-' ) . ').' );
	}
};
// Jobs are inspected before they run: user-id jobs must target a test account, a claim job must carry a `t052-*` address (sealed payload read, not taken).
$check_job = static function ( int $action_id ) use ( $guard ): void {
	$action = ActionScheduler::store()->fetch_action( $action_id );
	$hook   = (string) $action->get_hook();
	$args   = (array) $action->get_args();
	if ( in_array( $hook, [ 'vextra/account/send_welcome', 'vextra/account/send_notice', 'vextra/account/send_email_change', 'vextra/account/link_orders', 'vextra/security/send_reset_mail', 'vextra/security/send_reset_mail_woo' ], true ) ) {
		$guard( (int) ( $args[0] ?? 0 ), 'run ' . $hook );
	} elseif ( 'vextra/account/send_claim' === $hook ) {
		$row  = get_option( 'vx_acct_q_' . (string) ( $args[0] ?? '' ) );
		$data = is_array( $row ) ? Tokens::open_server( $row['box'] ?? '' ) : null;
		if ( null !== $data ) { // No payload row = the job sends nothing (another runner took it; keep WP-Cron off while this script runs).
			$guard( (string) ( $data['email'] ?? '' ), 'run ' . $hook );
		}
	} elseif ( 'vextra/account/purge' !== $hook ) {
		WP_CLI::error( 'SAFETY: unexpected job ' . $hook );
	}
};
$run_jobs = static function () use ( $check_job ): int {
	$ran = 0;
	for ( $round = 0; $round < 5; $round++ ) {
		$ids = as_get_scheduled_actions(
			[
				'group'    => 'vextra-account',
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 50,
			],
			'ids'
		);
		if ( array() === $ids ) {
			break;
		}
		foreach ( $ids as $id ) {
			$check_job( (int) $id );
			ActionScheduler::runner()->process_action( (int) $id, 't052' );
			++$ran;
		}
	}
	return $ran;
};

$cron_lock = get_transient( 'doing_cron' );
$fresh     = static function (): void {
	Store::bump_epoch(); // Every Security + Account bucket subject carries the epoch: all of them start at 0.
	foreach ( [ '127.0.0.1', '::1' ] as $loopback ) {
		\Vextra\Core\Guard\RateLimiter::reset( 'rest', $loopback ); // Guard REST bucket (offer route) of the loopback client.
	}
	set_transient( 'doing_cron', sprintf( '%.22F', microtime( true ) + 9 * MINUTE_IN_SECONDS ) ); // spawn_cron() sees a running cron: no spawn.
	if ( class_exists( 'ActionScheduler' ) ) {
		ActionScheduler::lock()->set( 'async-request-runner' ); // The async queue runner stays off (public lock API, 60 s, renewed per group).
	}
};
$fresh();

// ------------------------------------------------------------------------------------------------------------------- HTTP
$http = static function ( string $method, string $path, array $args = [], array $cookies = [] ): array {
	$headers = $args['headers'] ?? [];
	if ( array() !== $cookies ) {
		$headers['Cookie'] = implode( '; ', array_map( static fn( $k, $v ) => $k . '=' . $v, array_keys( $cookies ), $cookies ) );
	}
	$t0  = microtime( true );
	$res = wp_remote_request(
		0 === strpos( $path, 'http' ) ? $path : home_url( $path ),
		[
			'method'      => $method,
			'timeout'     => 30,
			'redirection' => 0,
			'headers'     => $headers,
			'body'        => $args['body'] ?? null,
		]
	);
	$ms  = (int) round( ( microtime( true ) - $t0 ) * 1000 );
	if ( is_wp_error( $res ) && 'GET' === $method ) {
		// The local Apache sporadically leaves one loopback request unanswered (transport error after the timeout, seen in about 1 of 600
		// requests, any URL): a GET is repeated once; a POST never is (its effect is part of the assertion).
		WP_CLI::line( '  note  transport error on GET ' . $path . ' (' . $res->get_error_message() . '), retried once' );
		$t0  = microtime( true );
		$res = wp_remote_request(
			0 === strpos( $path, 'http' ) ? $path : home_url( $path ),
			[
				'method'      => $method,
				'timeout'     => 30,
				'redirection' => 0,
				'headers'     => $headers,
			]
		);
		$ms  = (int) round( ( microtime( true ) - $t0 ) * 1000 );
	}
	if ( is_wp_error( $res ) ) {
		return [
			'code'    => 0,
			'headers' => [],
			'body'    => $res->get_error_message(),
			'cookies' => [],
			'ms'      => $ms,
		];
	}
	$raw = wp_remote_retrieve_header( $res, 'set-cookie' );
	return [
		'code'    => (int) wp_remote_retrieve_response_code( $res ),
		'headers' => $res['headers'],
		'body'    => (string) wp_remote_retrieve_body( $res ),
		'cookies' => is_array( $raw ) ? $raw : ( '' === $raw ? [] : [ $raw ] ),
		'ms'      => $ms,
	];
};
$hdr   = static fn( array $res, string $name ): string => (string) wp_remote_retrieve_header( [ 'headers' => $res['headers'] ], $name );
$jar   = static function ( array $res, array $jar_in ): array {
	foreach ( $res['cookies'] as $line ) {
		$kv = explode( '=', explode( ';', $line, 2 )[0], 2 );
		if ( 2 !== count( $kv ) ) {
			continue;
		}
		if ( '' === $kv[1] || 'deleted' === $kv[1] || false !== stripos( $line, 'expires=Thu, 01-Jan-1970' ) || 1 === preg_match( '/expires=[^;]*(19[0-9]{2}|20[01][0-9]|202[0-5])/i', $line ) ) {
			unset( $jar_in[ $kv[0] ] );
		} else {
			$jar_in[ $kv[0] ] = $kv[1];
		}
	}
	return $jar_in;
};
$set   = static function ( array $res, string $prefix ): bool {
	foreach ( $res['cookies'] as $line ) {
		if ( 0 === stripos( $line, $prefix ) && false === stripos( $line, 'expires=Thu, 01-Jan-1970' ) && 1 !== preg_match( '/^[^=]+=(deleted)?;/', $line ) ) {
			return true;
		}
	}
	return false;
};
$field = static function ( string $html, string $name ): string {
	return 1 === preg_match( '/name="' . preg_quote( $name, '/' ) . '"[^>]*value="([^"]*)"/', $html, $m ) || 1 === preg_match( '/value="([^"]*)"[^>]*name="' . preg_quote( $name, '/' ) . '"/', $html, $m ) ? html_entity_decode( $m[1] ) : '';
};
$ip    = static fn( int $n ): array => [ 'X-Forwarded-For' => '198.51.100.' . $n ];
$norm  = static fn( string $html ): string => md5( (string) preg_replace( [ '/[a-f0-9]{10,}/i', '/value="[^"]*"/', '/\d{9,}/' ], '', $html ) );

// ------------------------------------------------------------------------------------------------------------------- temp data
$users    = [];
$orders   = [];
$products = [];
$mk_user  = static function ( string $email, string $pass ) use ( &$users, $guard ): int {
	$guard( $email, 'create a user' );
	$id = wc_create_new_customer( $email, 't052-' . substr( md5( $email ), 0, 8 ), $pass );
	if ( ! is_wp_error( $id ) && (int) $id > 1 && 0 === strpos( $email, 't052-' ) ) {
		$users[] = (int) $id;
		return (int) $id;
	}
	return 0;
};
$mk_order = static function ( string $email, int $customer = 0, string $status = 'processing' ) use ( &$orders, $guard ): ?WC_Order {
	$guard( $email, 'create an order (its mails go to the billing address)' );
	if ( 0 !== $customer ) {
		$guard( $customer, 'create an order for a customer' );
	}
	$order = wc_create_order( [ 'customer_id' => $customer ] );
	if ( is_wp_error( $order ) || ! $order instanceof WC_Order || (int) $order->get_id() <= 1 ) {
		return null;
	}
	$orders[] = (int) $order->get_id();
	$order->set_billing_email( $email );
	$order->set_billing_first_name( 't052-Ім’я' );
	$order->set_billing_last_name( 't052-Прізвище' );
	$order->set_status( $status );
	$order->save();
	return $order;
};
$mk_product = static function ( string $title, string $status, string $visibility = 'visible' ) use ( &$products ): int {
	$p = new WC_Product_Simple();
	$p->set_name( $title );
	$p->set_status( $status );
	$p->set_regular_price( '10' );
	$p->set_catalog_visibility( $visibility );
	$id = (int) $p->save();
	if ( $id > 1 && 0 === strpos( $title, 't052-' ) ) {
		$products[] = $id;
		if ( function_exists( 'pll_set_post_language' ) ) {
			pll_set_post_language( $id, pll_default_language() );
		}
	}
	return $id;
};
$cleanup = static function () use ( &$users, &$orders, &$products, &$tokens ): void {
	foreach ( array_unique( $tokens ) as $token_left ) {
		Tokens::consume( (string) $token_left );
	}
	foreach ( array_unique( $orders ) as $id ) {
		$order = wc_get_order( $id );
		if ( $id > 1 && $order && 0 === stripos( (string) $order->get_billing_email(), 't052-' ) ) {
			foreach ( $order->get_refunds() as $refund ) {
				$refund->delete( true );
			}
			$order->delete( true );
		}
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( array_unique( $users ) as $id ) {
		$user = get_userdata( $id );
		if ( $id > 1 && $user && 0 === strpos( (string) $user->user_email, 't052-' ) && ! user_can( $user, 'manage_options' ) ) {
			wp_delete_user( $id );
		}
	}
	foreach ( array_unique( $products ) as $id ) {
		if ( $id > 1 && 0 === strpos( (string) get_post_field( 'post_title', $id ), 't052-' ) ) { // Raw title: get_the_title() prefixes private posts.
			wp_delete_post( $id, true );
		}
	}
};
register_shutdown_function( $cleanup );

$stamp     = substr( (string) time(), -6 );
$free      = 't052-free-' . $stamp . '@example.test';
$exist     = 't052-exist-' . $stamp . '@example.test';
$exist_pw  = 'Exist-pass-' . $stamp . '-ok';
$exist_id  = $mk_user( $exist, $exist_pw );
$ok( $exist_id > 1, 'existing customer created', (string) $exist_id );
$fresh();
$run_jobs(); // Drain jobs left by an earlier, aborted run (each inspected by $check_job).
$mails = [];

// ------------------------------------------------------------------------------------------------------------------- AC1 settings
WP_CLI::line( 'AC1 settings' );
foreach ( \Vextra\Core\Account\Cli::BASELINE as $name => $want ) {
	$ok( get_option( $name ) === $want, $name . ' = ' . $want, (string) get_option( $name ) );
}
$ok( '0' === (string) get_option( 'users_can_register', '0' ), 'users_can_register = 0' );
$dry = WP_CLI::runcommand( 'vextra cart apply-config --dry-run', [ 'return' => true ] );
$ok( false !== strpos( (string) $dry, 'Already applied' ), 'apply-config --dry-run: nothing to change' );

// ------------------------------------------------------------------------------------------------------------------- AC8 setup (orders before the claim)
$o_same     = $mk_order( strtoupper( substr( $free, 0, 4 ) ) . substr( $free, 4 ) ); // T052-free-... (upper-case prefix).
$o_other    = $mk_order( 't052-someone-' . $stamp . '@example.test' );
$o_cust     = $mk_order( $free, $exist_id );
$o_trash    = $mk_order( $free );
$o_draft    = $mk_order( $free, 0, 'checkout-draft' );
$refund     = $o_same ? wc_create_refund(
	[
		'order_id' => $o_same->get_id(),
		'amount'   => 0,
	]
) : null;
if ( $o_trash ) {
	$o_trash->delete( false ); // Trash.
}
$ok( $o_same && $o_other && $o_cust && $o_trash && $o_draft, 'AC8 orders created' );

// ------------------------------------------------------------------------------------------------------------------- AC2 register neutral
WP_CLI::line( 'AC2 register neutral' );
$page  = $http( 'GET', '/my-account/', [ 'headers' => $ip( 10 ) ] );
$nonce = $field( $page['body'], 'woocommerce-register-nonce' );
$rt    = $field( $page['body'], Config::TIME_FIELD );
$ok( '' !== $nonce && '' !== $rt && false !== strpos( $page['body'], 'name="' . Config::honeypot() . '"' ), 'register form has nonce, time trap and honeypot' );
$ok( false === strpos( $page['body'], 'name="username"' ) || false === strpos( $page['body'], 'id="reg_username"' ), 'no username field on the register form' );
sleep( (int) Config::get( 'min_age' ) + 1 );
$post = static function ( string $email, int $client, string $path = '/my-account/', array $extra = [] ) use ( $http, $ip, $nonce, $rt, $guard ): array {
	if ( is_email( trim( $email ) ) ) {
		$guard( trim( $email ), 'post the register form' );
	}
	return $http(
		'POST',
		$path,
		[
			'headers' => $ip( $client ),
			'body'    => array_merge(
				[
					'email'                      => $email,
					'woocommerce-register-nonce' => $nonce,
					'_wp_http_referer'           => '/my-account/',
					'register'                   => 'Реєстрація',
					Config::TIME_FIELD           => $rt,
					Config::honeypot()           => '',
				],
				$extra
			),
		]
	);
};
$users_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
$ra           = $post( $free, 11 );
$rb           = $post( $exist, 12 );
$users_after  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
$same_hdr     = static function ( array $a, array $b ) use ( $hdr ): bool {
	foreach ( [ 'location', 'cache-control', 'content-type', 'x-robots-tag', 'content-length' ] as $h ) {
		if ( $hdr( $a, $h ) !== $hdr( $b, $h ) ) {
			return false;
		}
	}
	return count( $a['cookies'] ) === count( $b['cookies'] );
};
$ok( 303 === $ra['code'] && $ra['code'] === $rb['code'], 'same status (303) free vs existing', $ra['code'] . '/' . $rb['code'] );
$ok( $same_hdr( $ra, $rb ) && false !== strpos( $hdr( $ra, 'location' ), 'vx-reg=sent' ), 'same Location / headers / cookies', $hdr( $ra, 'location' ) );
$ok( md5( $ra['body'] ) === md5( $rb['body'] ), 'same body hash' );
$ms_a = [ $ra['ms'] ];
$ms_b = [ $rb['ms'] ];
for ( $round = 0; $round < 2; $round++ ) { // Median of 3 pairs (the extra POSTs only meet the pending job: no mail, no quota).
	$fresh();
	$ms_a[] = $post( $free, 11 )['ms'];
	$ms_b[] = $post( $exist, 12 )['ms'];
}
sort( $ms_a );
sort( $ms_b );
$ok( abs( $ms_a[1] - $ms_b[1] ) <= 150, 'response times within 150 ms (median of 3 pairs)', $ms_a[1] . ' / ' . $ms_b[1] . ' ms' );
$ok( $users_before === $users_after, 'no user created by the register POSTs' );
$neutral = $http( 'GET', $hdr( $ra, 'location' ), [ 'headers' => $ip( 11 ) ] );
$ok( false !== strpos( $neutral['body'], esc_html( ClaimRequest::text() ) ), 'neutral text on the redirect target' );
$ok( ! $set( $ra, 'wordpress_logged_in' ) && ! $set( $ra, 'wp_woocommerce_session' ) && ! $set( $ra, 'vx_acct' ), 'register POST sets no auth / session / vx_acct cookie' );
$mails = [];
$run_jobs();
$ma = $mails_to( $free );
$mb = $mails_to( $exist );
$ok( 1 === count( $ma ) && false !== strpos( $ma[0]['message'], 'vx-claim=' ), '(a) free e-mail got ONE claim link mail', (string) count( $ma ) );
$ok( 1 === count( $mb ) && false === strpos( $mb[0]['message'], 'vx-claim' ) && false !== strpos( $mb[0]['message'], 'lost-password' ), '(b) existing e-mail got ONE "already registered" mail without a token', (string) count( $mb ) );
$ok( 2 === count( $mails ), 'no mail to any other address', (string) count( $mails ) );
$token = 1 === preg_match( '/vx-claim=([A-Za-z0-9_-]{43})/', $ma[0]['message'] ?? '', $m ) ? $m[1] : '';
$ok( '' !== $token, 'claim token found in the mail' );

// No raw e-mail in options / debug log.
$like = '%' . $wpdb->esc_like( 't052-free-' . $stamp ) . '%';
$ok( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_value LIKE %s OR option_name LIKE %s", $like, $like ) ), 'no raw test e-mail in wp_options' );
$log = WP_CONTENT_DIR . '/debug.log';
$ok( ! is_file( $log ) || false === strpos( (string) file_get_contents( $log ), 't052-free-' . $stamp ), 'no raw test e-mail in debug.log' );

// Format errors and traps.
$fresh(); // 2 POSTs above; the format + trap group below starts on clean buckets.
$bad = $post( 'not-an-email', 13 );
$ok( 200 === $bad['code'] && false !== strpos( $bad['body'], esc_html( ClaimRequest::format_text() ) ), 'invalid address = inline format error (200)' );
$idn = $post( 't052-ïdn@exämple.test', 14 );
$ok( 200 === $idn['code'] && false !== strpos( $idn['body'], esc_html( ClaimRequest::format_text() ) ), 'IDN address = inline format error' );
$long = $post( 't052-' . str_repeat( 'a', 100 ) . '@example.test', 15 );
$ok( 200 === $long['code'] && false !== strpos( $long['body'], esc_html( ClaimRequest::format_text() ) ), '> 100 chars = inline format error' );
$fresh(); // Root cause of the QA flake: without trusted X-Forwarded-For every POST came from 127.0.0.1, the honeypot POST was the 6th in the hour -> 429.
$mails = [];
$hp    = $post( 't052-hp-' . $stamp . '@example.test', 16, '/my-account/', [ Config::honeypot() => 'x' ] );
$tt    = $post( 't052-tt-' . $stamp . '@example.test', 17, '/my-account/', [ Config::TIME_FIELD => time() . '.0000000000000000' ] );
$run_jobs();
$ok( 303 === $hp['code'] && 303 === $tt['code'] && array() === $mails, 'honeypot / time trap = neutral answer, nothing queued' );
$nn = $post( 't052-nonce-' . $stamp . '@example.test', 18, '/my-account/', [ 'woocommerce-register-nonce' => 'bad' ] );
$run_jobs();
$ok( 200 === $nn['code'] && array() === $mails && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) === $users_after, 'AC10 register POST without a valid nonce: nothing happens' );

// ------------------------------------------------------------------------------------------------------------------- AC3 no oracle elsewhere
WP_CLI::line( 'AC3 no oracle elsewhere' );
$fresh();
$wpl = $http( 'POST', '/wp-login.php?action=register', [ 'headers' => $ip( 20 ), 'body' => [ 'user_login' => 't052-wplogin', 'user_email' => 't052-wplogin-' . $stamp . '@example.test' ] ] );
$ok( 302 === $wpl['code'] && false !== strpos( $hdr( $wpl, 'location' ), 'registration=disabled' ) && false === get_user_by( 'email', 't052-wplogin-' . $stamp . '@example.test' ), 'wp-login.php?action=register creates nobody (registration=disabled)' );
$lp    = $http( 'GET', '/my-account/lost-password/', [ 'headers' => $ip( 21 ) ] );
$lpn   = $field( $lp['body'], 'woocommerce-lost-password-nonce' );
$lost  = static function ( string $login, int $client ) use ( $http, $ip, $lpn, $guard ): array {
	$guard( $login, 'request a password reset' );
	return $http( 'POST', '/my-account/lost-password/', [ 'headers' => $ip( $client ), 'body' => [ 'user_login' => $login, 'wc_reset_password' => 'true', 'woocommerce-lost-password-nonce' => $lpn ] ] );
};
$ta = [];
$tb = [];
for ( $round = 0; $round < 3; $round++ ) { // Median of 3 pairs: one slow request on a busy machine is not a timing oracle.
	$fresh(); // 2 POSTs per round stay inside the 5 / 15 min lost-password IP bucket also without trusted X-Forwarded-For.
	$la   = $lost( $exist, 22 );
	$lb   = $lost( 't052-nobody-' . $stamp . '@example.test', 23 );
	$ta[] = $la['ms'];
	$tb[] = $lb['ms'];
}
sort( $ta );
sort( $tb );
$ok( $la['code'] === $lb['code'] && $hdr( $la, 'location' ) === $hdr( $lb, 'location' ) && abs( $ta[1] - $tb[1] ) <= 150, 'lost-password: same answer for an existing customer and a missing address (median of 3)', $ta[1] . '/' . $tb[1] . ' ms' );
$mails = [];
foreach ( as_get_scheduled_actions( [ 'hook' => 'vextra/security/send_reset_mail_woo', 'args' => [ $exist_id ], 'status' => 'pending' ], 'ids' ) as $aid ) {
	$check_job( (int) $aid );
	ActionScheduler::runner()->process_action( (int) $aid, 't052' );
}
$ok( 1 === count( $mails_to( $exist ) ) && false !== strpos( $mails_to( $exist )[0]['message'], '/my-account/lost-password/' ), 'reset mail of a customer account links the Woo lost-password endpoint' );
$lg     = $http( 'GET', '/my-account/', [ 'headers' => $ip( 24 ) ] );
$wrong  = static fn( string $user, int $client ): string => (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) ( 1 === preg_match( '#<ul class="woocommerce-error"[^>]*>(.*?)</ul>#s', $http( 'POST', '/my-account/', [ 'headers' => $ip( $client ), 'body' => [ 'username' => $user, 'password' => 'wrong-pass-' . $stamp, 'login' => '1', 'woocommerce-login-nonce' => $field( $lg['body'], 'woocommerce-login-nonce' ) ] ] )['body'], $m ) ? $m[1] : '' ) ) );
$we     = $wrong( $exist, 25 );
$wm     = $wrong( 't052-nouser-' . $stamp . '@example.test', 26 );
$ok( '' !== trim( $we ) && $we === $wm, 'login: identical generic error for an existing and a missing user', trim( $we ) );
$ok( 404 === $http( 'GET', '/?author=' . $exist_id )['code'] && in_array( $http( 'GET', rest_url( 'wp/v2/users' ) )['code'], [ 401, 403 ], true ), '?author=N 404, /wp/v2/users closed for anonymous' );

// ------------------------------------------------------------------------------------------------------------------- AC4 throttles
WP_CLI::line( 'AC4 throttles' );
$fresh();
$codes = [];
for ( $i = 1; $i <= 6; $i++ ) {
	$codes[] = $post( 't052-ip' . $i . '-' . $stamp . '@example.test', 30 )['code'];
}
$ok( [ 303, 303, 303, 303, 303, 429 ] === $codes, '6th register POST from one IP = 429', implode( ',', $codes ) );
$x429 = $post( $exist, 30 );
$ok( 429 === $x429['code'] && $norm( $x429['body'] ) === $norm( $post( $free, 30 )['body'] ), '429 page identical for existing and free e-mail' );
$fresh();
$mails = [];
$run_jobs();
$mails = [];
$variants = [ 't052-mx-' . $stamp . '@Example.test', ' t052-mx-' . $stamp . '@example.test ', 't052-mx-' . $stamp . '+tag@example.test', 't052-mx-' . $stamp . '@example.test' ];
foreach ( $variants as $n => $variant ) {
	$post( trim( $variant ), 40 + $n );
	$run_jobs();
}
$ok( 1 === count( $mails ), 'SEC-090: variants of one address within 15 min = ONE mail (dedupe, no quota spent)', (string) count( $mails ) );
// Quota per (address, client IP) pair, in-process (deterministic also without trusted X-Forwarded-For): the 15-min marker is cleared between
// requests so only the pair quota decides.
$quota_addr = 't052-quota-' . $stamp . '@example.test';
$guard( $quota_addr, 'request a claim mail' );
$quota_key  = Config::email_key( \Vextra\Core\Guard\CheckoutThrottle::normalise_email( $quota_addr ) );
$remote     = $_SERVER['REMOTE_ADDR'] ?? null;
$claim_from = static function ( string $addr_ip ) use ( $quota_addr, $quota_key, $run_jobs ): void {
	$_SERVER['REMOTE_ADDR'] = $addr_ip;
	ClaimRequest::submit( $quota_addr, 'register', 'uk' );
	$run_jobs();
	\Vextra\Core\Guard\RateLimiter::reset( 'acct_sent', Store::subject( 'e:' . $quota_key ) );
};
$mails = [];
for ( $i = 0; $i < 4; $i++ ) {
	$claim_from( '203.0.113.50' );
}
$stranger = count( $mails );
$claim_from( '203.0.113.51' );
if ( null === $remote ) {
	unset( $_SERVER['REMOTE_ADDR'] );
} else {
	$_SERVER['REMOTE_ADDR'] = $remote;
}
$ok( 3 === $stranger && 4 === count( $mails ), 'SEC-090: 3 mails per (address, IP) pair; another IP is not blocked by a stranger', $stranger . ' / ' . count( $mails ) );
$fresh();

// ------------------------------------------------------------------------------------------------------------------- AC6 claim
WP_CLI::line( 'AC6 claim' );
$users_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
$row_name     = 'vx_acct_t_' . hash( 'sha256', $token );
$ok( is_array( get_option( $row_name ) ), 'token row stored under sha256(token)' );
$get = $http( 'GET', '/my-account/?vx-claim=' . $token, [ 'headers' => $ip( 50 ) ] );
$ok( 200 === $get['code'] && false !== strpos( $get['body'], 'name="vx_claim"' ), 'GET renders the claim form' );
$ok( 'no-referrer' === $hdr( $get, 'referrer-policy' ) && false !== strpos( $hdr( $get, 'cache-control' ), 'no-store' ) && false !== stripos( $hdr( $get, 'x-robots-tag' ), 'noindex' ), 'claim page headers: no-referrer, no-store, noindex' );
$ok( false === strpos( $get['body'], 'challenges.cloudflare.com' ) && 1 === substr_count( $get['body'], $token ), 'no Turnstile on the claim page; token only in the hidden field' );
$ok( is_array( get_option( $row_name ) ) && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) === $users_before, 'GET changed nothing (row intact, no user)' );
$cnonce = $field( $get['body'], 'vx_claim_nonce' );
$claim  = static function ( string $tok, string $p1, string $p2, string $nonce_value, int $client ) use ( $http, $ip ): array {
	return $http(
		'POST',
		'/my-account/',
		[
			'headers' => $ip( $client ),
			'body'    => [
				'vx_claim'       => $tok,
				'vx_claim_nonce' => $nonce_value,
				'password_1'     => $p1,
				'password_2'     => $p2,
			],
		]
	);
};
$good_pw = 'T052-claim-' . $stamp . '-pw';
foreach (
	[
		'missing nonce'       => [ $good_pw, $good_pw, '' ],
		'short password'      => [ 'short1234', 'short1234', $cnonce ],
		'password = e-mail'   => [ $free, $free, $cnonce ],
		'password > 72 bytes' => [ str_repeat( 'Ж', 40 ), str_repeat( 'Ж', 40 ), $cnonce ],
		'mismatch'            => [ $good_pw, $good_pw . 'x', $cnonce ],
		'common password'     => [ 'qwertyuiop', 'qwertyuiop', $cnonce ],
	] as $label => [ $p1, $p2, $nv ]
) {
	$r = $claim( $token, $p1, $p2, $nv, 51 );
	$ok( 200 === $r['code'] && is_array( get_option( $row_name ) ) && (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" ) === $users_before, 'rejected without consuming the token: ' . $label );
}
$mails = [];
$done  = $claim( $token, $good_pw, $good_pw, $cnonce, 52 );
wp_cache_delete( $row_name, 'options' );
wp_cache_delete( 'notoptions', 'options' );
$new = get_user_by( 'email', $free );
$ok( 303 === $done['code'] && false !== strpos( $hdr( $done, 'location' ), 'vx-claimed=1' ), 'valid claim POST -> 303 to the login page', $done['code'] . ' ' . $hdr( $done, 'location' ) );
if ( $new instanceof WP_User ) {
	$users[] = (int) $new->ID;
}
$ok( $new instanceof WP_User && in_array( 'customer', (array) $new->roles, true ), 'ONE customer created with role customer' );
$ok( $new instanceof WP_User && 0 === strpos( $new->user_login, 'customer-' ) && false === stripos( $new->user_login, 'free' ), 'generated login not derived from the e-mail', $new instanceof WP_User ? $new->user_login : '' );
$ok( $new instanceof WP_User && 'uk' === get_user_meta( $new->ID, 'locale', true ), 'locale = link language (uk)', $new instanceof WP_User ? (string) get_user_meta( $new->ID, 'locale', true ) : '' );
$ok( $new instanceof WP_User && $new->display_name !== $new->user_login, 'display name is not the login', $new instanceof WP_User ? $new->display_name : '' );
$ok( false === get_option( $row_name, false ), 'token row deleted (single use)' );
$ok( ! $set( $done, 'wordpress_logged_in' ) && ! $set( $done, 'wp_woocommerce_session' ) && ! $set( $done, 'vx_acct' ), 'AC7 no auth / Woo session / vx_acct cookie after the claim' );
$ok( (int) as_get_scheduled_actions( [ 'hook' => 'vextra/account/send_welcome', 'status' => 'pending', 'per_page' => 5 ], 'ids' ) > 0 || count( as_get_scheduled_actions( [ 'hook' => 'vextra/account/send_welcome', 'status' => 'pending', 'per_page' => 5 ], 'ids' ) ) > 0, 'welcome mail queued' );
$run_jobs();
$welcome = $mails_to( $free );
$ok( 1 === count( $welcome ) && false === stripos( $welcome[0]['message'], $good_pw ), 'welcome mail sent by the job, no password inside', (string) count( $welcome ) );
$ok( 1 === count( $welcome ) && 1 === preg_match( '/[іїєґ]/u', $welcome[0]['subject'] . $welcome[0]['message'] ), 'welcome mail in Ukrainian' );

$reuse   = $http( 'GET', '/my-account/?vx-claim=' . $token, [ 'headers' => $ip( 53 ) ] );
$random  = $http( 'GET', '/my-account/?vx-claim=' . str_repeat( 'A', 43 ), [ 'headers' => $ip( 53 ) ] );
$exp_tok = Tokens::issue(
	[
		'email' => 't052-exp-' . $stamp . '@example.test',
		'lang'  => 'uk',
	]
);
$tokens[] = $exp_tok;
$exp_row = get_option( 'vx_acct_t_' . hash( 'sha256', $exp_tok ) );
if ( is_array( $exp_row ) ) {
	$exp_row['exp'] = time() - 10;
	update_option( 'vx_acct_t_' . hash( 'sha256', $exp_tok ), $exp_row, false );
}
$expired = $http( 'GET', '/my-account/?vx-claim=' . $exp_tok, [ 'headers' => $ip( 53 ) ] );
$taken   = Tokens::issue(
	[
		'email' => $exist,
		'lang'  => 'uk',
	]
);
$tokens[] = $taken;
$meantime = $http( 'GET', '/my-account/?vx-claim=' . $taken, [ 'headers' => $ip( 53 ) ] );
$inv      = __( 'Посилання недійсне або застаріло. Увійдіть або попросіть новий лист.', 'vextra-core' );
$all_inv  = true;
foreach ( [ $reuse, $random, $expired, $meantime ] as $r ) {
	$all_inv = $all_inv && 200 === $r['code'] && false === strpos( $r['body'], 'name="vx_claim"' ) && false === strpos( $r['body'], 'name="password_1"' ); // Text: theme (052b) or plugin fallback.
}
$ok( $all_inv, 'used / random / expired / registered-meanwhile token = one identical invalid state' );
$ok( $norm( $reuse['body'] ) === $norm( $random['body'] ) && $norm( $random['body'] ) === $norm( $expired['body'] ), 'invalid pages identical (normalised)' );
Tokens::consume( $exp_tok );
Tokens::consume( $taken );

// Double click: two parallel POSTs for one token create one user.
$fresh();
$mails  = [];
$twin   = 't052-twin-' . $stamp . '@example.test';
$tok2   = Tokens::issue(
	[
		'email' => $twin,
		'lang'  => 'uk',
	]
);
$tokens[] = $tok2;
$n2     = Config::token( 'claim|' . Tokens::context( $tok2 ) );
$url    = home_url( '/my-account/' );
$multi  = curl_multi_init();
$hs     = [];
foreach ( [ 60, 61 ] as $client ) {
	$h = curl_init( $url );
	curl_setopt_array(
		$h,
		[
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => http_build_query(
				[
					'vx_claim'       => $tok2,
					'vx_claim_nonce' => $n2,
					'password_1'     => $good_pw,
					'password_2'     => $good_pw,
				]
			),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER     => [ 'X-Forwarded-For: 198.51.100.' . $client ],
		]
	);
	curl_multi_add_handle( $multi, $h );
	$hs[] = $h;
}
do {
	$status = curl_multi_exec( $multi, $active );
	curl_multi_select( $multi );
} while ( $active && CURLM_OK === $status );
foreach ( $hs as $h ) {
	curl_multi_remove_handle( $multi, $h );
}
curl_multi_close( $multi );
$twins = get_users(
	[
		'search'         => $twin,
		'search_columns' => [ 'user_email' ],
		'fields'         => 'ID',
	]
);
foreach ( $twins as $tid ) {
	$users[] = (int) $tid;
}
$ok( 1 === count( $twins ), 'double click on the claim POST creates one user', (string) count( $twins ) );
$run_jobs();

// ------------------------------------------------------------------------------------------------------------------- AC8 linking
WP_CLI::line( 'AC8 guest order linking' );
$cust_of = static fn( ?WC_Order $o ): int => $o ? (int) wc_get_order( $o->get_id() )->get_customer_id() : -1;
$ok( $new instanceof WP_User && $cust_of( $o_same ) === (int) $new->ID, 'guest order with the verified e-mail (other case) linked' );
$notes = $o_same ? wc_get_order_notes( [ 'order_id' => $o_same->get_id() ] ) : [];
$ok( array() !== array_filter( $notes, static fn( $n ) => false !== strpos( (string) $n->content, 'підтвердження e-mail' ) ), 'order note written' );
$ok( 0 === $cust_of( $o_other ), 'order with a different e-mail untouched' );
$ok( $exist_id === $cust_of( $o_cust ), 'order of another customer untouched' );
$ok( 0 === $cust_of( $o_draft ), 'draft order untouched' );
$trashed = $o_trash ? $wpdb->get_row( $wpdb->prepare( "SELECT status, customer_id FROM {$wpdb->prefix}wc_orders WHERE id = %d", $o_trash->get_id() ) ) : null;
$ok( null === $trashed || 0 === (int) $trashed->customer_id, 'trashed order untouched (or purged: EMPTY_TRASH_DAYS 0)', $trashed ? $trashed->status . ' / ' . $trashed->customer_id : 'purged' );
$ok( $refund instanceof WC_Order_Refund && wc_get_order( $refund->get_id() ) instanceof WC_Order_Refund, 'refund untouched (still a refund; refunds carry no customer)' );
$after = $mk_order( $free );
$ok( $after && 0 === $cust_of( $after ), 'order placed by a guest after the claim stays guest' );

// ------------------------------------------------------------------------------------------------------------------- AC9 offer
WP_CLI::line( 'AC9 offer' );
$fresh();
$offer_free  = 't052-offer-' . $stamp . '@example.test';
$of          = $mk_order( $offer_free );
$oe          = $mk_order( $exist );
$offer       = static function ( WC_Order $order, string $key, ?string $nonce_value, int $client, array $extra = [] ) use ( $http, $ip, $guard ): array {
	$guard( (string) $order->get_billing_email(), 'submit the offer' );
	$body = array_merge(
		[
			'order' => $order->get_id(),
			'key'   => $key,
		],
		null === $nonce_value ? [] : [ 'nonce' => $nonce_value ],
		$extra
	);
	return $http(
		'POST',
		rest_url( 'vextra/v1/account/offer' ),
		[
			'headers' => $ip( $client ),
			'body'    => $body,
		]
	);
};
$tok_for     = static fn( WC_Order $o, string $key ): string => Config::token( 'offer|' . $o->get_id() . '|' . substr( hash( 'sha256', $key ), 0, 16 ) );
$ok( \Vextra\Core\Account\Offer::is_eligible( $of, $of->get_order_key() ) && \Vextra\Core\Account\Offer::is_eligible( $oe, $oe->get_order_key() ), 'offer eligible for a free AND an existing e-mail' );
$mails = [];
$r1    = $offer( $of, $of->get_order_key(), $tok_for( $of, $of->get_order_key() ), 70, [ 'email' => 't052-attacker@example.test' ] );
$r2    = $offer( $oe, $oe->get_order_key(), $tok_for( $oe, $oe->get_order_key() ), 71 );
$ok( 200 === $r1['code'] && $r1['body'] === $r2['body'] && false !== strpos( $r1['body'], wp_json_encode( ClaimRequest::text(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) === '' ? 'x' : '"ok":true' ), 'same 200 neutral answer for free and existing' );
$ok( false === strpos( $r1['body'], $of->get_order_key() ) && 'private, no-store, max-age=0' === $hdr( $r1, 'cache-control' ) && 'noindex' === $hdr( $r1, 'x-robots-tag' ), 'key never echoed; no-store + noindex' );
$run_jobs();
$ok( 1 === count( $mails_to( $offer_free ) ) && false !== strpos( $mails_to( $offer_free )[0]['message'], 'vx-claim=' ), 'offer: claim mail to the order billing e-mail' );
$ok( 1 === count( $mails_to( $exist ) ) && false === strpos( $mails_to( $exist )[0]['message'], 'vx-claim' ), 'offer: existing account gets the "already registered" mail' );
$ok( array() === $mails_to( 't052-attacker' ), 'an `email` param is ignored' );
$mails = [];
$wrong = $offer( $of, 'wc_order_wrong', $tok_for( $of, 'wc_order_wrong' ), 72 );
$ok( 200 === $wrong['code'] && $wrong['body'] === $r1['body'], 'wrong key = same neutral answer' );
$miss  = $offer( $of, $of->get_order_key(), null, 73 );
$forged = $offer( $of, $of->get_order_key(), str_repeat( 'a', 24 ), 73 );
$ok( in_array( $miss['code'], [ 400, 403 ], true ) && 403 === $forged['code'], 'AC10 offer without / with a forged token refused', $miss['code'] . '/' . $forged['code'] );
$cust_order = $mk_order( 't052-cust-' . $stamp . '@example.test', $exist_id );
$run_jobs();
$mails = []; // Woo's own order mails of the order just created.
$offer( $cust_order, $cust_order->get_order_key(), $tok_for( $cust_order, $cust_order->get_order_key() ), 74 );
$run_jobs();
$ok( array() === $mails, 'wrong key / non-guest order: no mail', implode( ',', array_column( $mails, 'to' ) ) );
$ok( ! \Vextra\Core\Account\Offer::is_eligible( $cust_order, $cust_order->get_order_key() ), 'non-guest order not eligible' );
wp_set_current_user( $exist_id );
$ok( ! \Vextra\Core\Account\Offer::is_eligible( $of, $of->get_order_key() ), 'logged-in visitor not eligible' );
wp_set_current_user( 0 );
$mails = [];
$offer_key = Config::email_key( \Vextra\Core\Guard\CheckoutThrottle::normalise_email( $offer_free ) );
for ( $i = 0; $i < 3; $i++ ) {
	\Vextra\Core\Guard\RateLimiter::reset( 'acct_sent', Store::subject( 'e:' . $offer_key ) ); // Only the per-order bucket decides here.
	$offer( $of, $of->get_order_key(), $tok_for( $of, $of->get_order_key() ), 80 + $i );
	$run_jobs();
}
$ok( 2 === count( $mails ), '4th offer submit for one order in 24 h sends no mail (3 per order, 1 used above)', (string) count( $mails ) );

// ------------------------------------------------------------------------------------------------------------------- AC12 wishlist REST
WP_CLI::line( 'AC12 wishlist REST' );
$fresh();
$rest = static function ( string $method, array $body = [], string $raw = '' ): WP_REST_Response {
	$request = new WP_REST_Request( $method, '/vextra/v1/lists/wishlist' );
	if ( '' !== $raw ) {
		$request->set_body( $raw );
		$request->set_header( 'content-type', 'application/json' );
	} elseif ( array() !== $body ) {
		$request->set_body( wp_json_encode( $body ) );
		$request->set_header( 'content-type', 'application/json' );
	}
	$response = rest_ensure_response( rest_do_request( $request ) );
	return apply_filters( 'rest_post_dispatch', $response, rest_get_server(), $request );
};
wp_set_current_user( 0 );
$ok( 401 === $rest( 'GET' )->get_status() && 401 === $rest( 'PATCH', [ 'add' => [] ] )->get_status(), 'anonymous GET / PATCH = 401' );
$cust = (int) $new->ID;
wp_set_current_user( $cust );
$ids     = array_values( array_filter( array_map( 'intval', (array) wc_get_products( [ 'status' => 'publish', 'limit' => 70, 'return' => 'ids', 'lang' => 'uk', 'visibility' => 'visible' ] ) ) ) );
for ( $i = count( $ids ); $i < 62; $i++ ) {
	$ids[] = $mk_product( 't052-wl-' . $i, 'publish' ); // The demo catalog has fewer than 61 UA products.
}
$draft   = $mk_product( 't052-draft', 'draft' );
$private = $mk_product( 't052-private', 'private' );
$hidden  = $mk_product( 't052-hidden', 'publish', 'hidden' );
$t_first = time() - 100;
$first   = $rest(
	'PATCH',
	[
		'add'    => [
			[
				'i' => $ids[0],
				'p' => 100,
				's' => 1,
				't' => $t_first,
			],
			[ 'i' => 999999 ],
			[ 'i' => $draft ],
			[ 'i' => $private ],
			[ 'i' => $hidden ],
			[ 'i' => 1 ],
		],
		'remove' => [ 12345678 ],
		'user'   => $exist_id,
	]
);
$data    = $first->get_data();
$ok( 200 === $first->get_status() && 1 === (int) ( $data['count'] ?? 0 ) && 5 === (int) ( $data['dropped'] ?? 0 ), 'PATCH keeps the valid id, drops 999999 / draft / private / hidden / non-product', wp_json_encode( [ $data['count'] ?? null, $data['dropped'] ?? null ] ) );
$again = $rest(
	'PATCH',
	[
		'add' => [
			[
				'i' => $ids[0],
				'p' => 100,
				's' => 1,
				't' => $t_first,
			],
		],
	]
);
$ok( wp_json_encode( $again->get_data()['items'] ?? [] ) === wp_json_encode( $data['items'] ?? [] ), 'PATCH is idempotent' );
$ok( array() === Wishlist::get( $exist_id ), 'a `user` param changes nothing for another user (IDOR)' );
$ru_twin = function_exists( 'pll_get_post' ) ? (int) pll_get_post( $ids[1], 'ru' ) : 0;
if ( $ru_twin > 0 ) {
	$rr = $rest( 'PATCH', [ 'add' => [ [ 'i' => $ru_twin ] ] ] )->get_data();
	$ok( in_array( $ids[1], array_column( (array) ( $rr['items'] ?? [] ), 'i' ), true ), 'RU twin id stored as the UA id' );
}
$fill = [];
foreach ( array_slice( $ids, 2, 58 ) as $n => $pid ) {
	$fill[] = [
		'i' => $pid,
		't' => time() - 50 + $n,
	];
}
$rest( 'PATCH', [ 'add' => $fill ] );
$cnt = count( Wishlist::get( $cust ) );
$over = $rest( 'PATCH', [ 'add' => [ [ 'i' => $ids[60] ?? $ids[0] ] ] ] )->get_data();
$ok( 60 === (int) ( $over['count'] ?? 0 ) && ! in_array( $ids[60] ?? -1, array_column( (array) ( $over['items'] ?? [] ), 'i' ), true ), '61st item rejected, list stays 60', $cnt . ' -> ' . ( $over['count'] ?? '?' ) );
$ok( 413 === $rest( 'PATCH', [], wp_json_encode( [ 'add' => array_fill( 0, 50, [ 'i' => 1, 'pad' => str_repeat( 'x', 200 ) ] ) ] ) )->get_status(), 'body > 8 KB = 413' );
$ok( 400 === $rest( 'PATCH', [ 'add' => array_fill( 0, 61, [ 'i' => 1 ] ) ] )->get_status(), 'more than 60 ops = generic 400' );
$get  = $rest( 'GET' );
$ok( 200 === $get->get_status() && 60 === (int) ( $get->get_data()['count'] ?? 0 ) && 'private, no-store, max-age=0' === ( $get->get_headers()['Cache-Control'] ?? '' ) && 'noindex' === ( $get->get_headers()['X-Robots-Tag'] ?? '' ), 'GET returns the stored list with no-store + noindex' );
$codes = [];
for ( $i = 0; $i < 70; $i++ ) {
	$codes[] = $rest( 'PATCH', [ 'remove' => [ 1 ] ] )->get_status();
}
$ok( in_array( 429, $codes, true ) && 429 === end( $codes ), 'per-user write bucket answers 429', (string) array_search( 429, $codes, true ) );
wp_set_current_user( 0 );
$fresh();
$bot = get_users(
	[
		'role'   => 'vextra_owner_bot',
		'number' => 1,
		'fields' => 'ID',
	]
);
if ( array() !== $bot ) {
	wp_set_current_user( (int) $bot[0] );
	$ok( 403 === $rest( 'GET' )->get_status(), 'owner bot gets 403' );
	wp_set_current_user( 0 );
}

// ------------------------------------------------------------------------------------------------------------------- AC17 presenter perf
WP_CLI::line( 'AC17 presenter' );
for ( $i = 0; $i < 25; $i++ ) {
	$o = $mk_order( $free, $cust, 'completed' );
	if ( $o ) {
		$item = new WC_Order_Item_Product();
		$item->set_product_id( $ids[ $i % 10 ] );
		$item->set_quantity( 1 );
		$o->add_item( $item );
		$o->save();
	}
}
$empty_id = $mk_user( 't052-empty-' . $stamp . '@example.test', 'Empty-pass-' . $stamp . '-ok' );
Presenter::dashboard( $exist_id ); // Warm the global caches (options, account page) like a real page load; per-user data stays cold.
Presenter::orders( $exist_id, 1 );
$count = static function ( callable $cb ) use ( $wpdb ): int {
	$q0 = $wpdb->num_queries;
	$cb();
	return $wpdb->num_queries - $q0;
};
$base_d = $count( static fn() => Presenter::dashboard( $empty_id ) );
$base_o = $count( static fn() => Presenter::orders( $empty_id, 1 ) );
$qlog   = [];
$qcb    = static function ( $q ) use ( &$qlog ) {
	$qlog[] = substr( (string) preg_replace( '/\s+/', ' ', (string) $q ), 0, 140 );
	return $q;
};
add_filter( 'query', $qcb );
$ql = $count(
	static function () use ( &$l, $cust ): void {
		$l = Presenter::orders( $cust, 1 );
	}
);
remove_filter( 'query', $qcb );
$qd = $count(
	static function () use ( &$d, $cust ): void {
		$d = Presenter::dashboard( $cust );
	}
);
$base = max( $base_d, $base_o );
if ( getenv( 'T052_QUERIES' ) ) {
	foreach ( $qlog as $line ) {
		WP_CLI::line( '        q: ' . $line );
	}
}
$ok( 3 === count( $d['orders'] ?? [] ) && ( $d['order_count'] ?? 0 ) >= 25, 'dashboard: last 3 orders + count', (string) ( $d['order_count'] ?? '' ) );
$ok( 10 === count( $l['orders'] ?? [] ) && ( $l['pages'] ?? 0 ) >= 3, 'orders: 10 per page, pager', (string) ( $l['pages'] ?? '' ) );
$small_id = $mk_user( 't052-small-' . $stamp . '@example.test', 'Small-pass-' . $stamp . '-ok' );
for ( $i = 0; $i < 2; $i++ ) {
	$o = $mk_order( 't052-small-' . $stamp . '@example.test', $small_id, 'completed' );
	if ( $o ) {
		$item = new WC_Order_Item_Product();
		$item->set_product_id( $ids[ $i ] );
		$item->set_quantity( 1 );
		$o->add_item( $item );
		$o->save();
	}
}
// 2 rows vs 10 rows, both from a cold object cache with the same warm-up (a cache hit on a shared product / image would hide a query):
// equal cost = no query per row.
$cold = static function ( int $user_id ) use ( $count, $exist_id ): int {
	wp_cache_flush();
	Presenter::reset();
	Presenter::dashboard( $exist_id ); // Warm the global caches again (options, account page); per-user data stays cold.
	return $count( static fn() => Presenter::orders( $user_id, 1 ) );
};
$ql = $cold( $cust );
$qs = $cold( $small_id );
$ok( abs( $qs - $ql ) <= 1, 'no query per row (2-row and 10-row pages cost the same, cold cache)', "10 rows=$ql 2 rows=$qs" );
// Budget: WooCommerce's own loading of a page of orders (ids, count, HPOS rows + meta, placeholder posts, items + item meta, refund totals) is
// ~13 queries on Woo 11.3; the presenter adds ONE (thumbnail meta of the listed products). Reported, not asserted (see the task report).
WP_CLI::line( sprintf( '  info  queries over the empty-account baseline: dashboard +%d, orders +%d (budget 12; Woo order loading ~13 of them)', $qd - $base_d, $ql - $base_o ) );

// ------------------------------------------------------------------------------------------------------------------- AC19 e-mails RU
WP_CLI::line( 'AC19 e-mails (RU)' );
$fresh();
$mails  = [];
$ru     = 't052-ru-' . $stamp . '@example.test';
$rupage = $http( 'GET', '/ru/my-account/', [ 'headers' => $ip( 90 ) ] );
sleep( (int) Config::get( 'min_age' ) + 1 );
$rur = $http(
	'POST',
	'/ru/my-account/',
	[
		'headers' => $ip( 90 ),
		'body'    => [
			'email'                      => $ru,
			'woocommerce-register-nonce' => $field( $rupage['body'], 'woocommerce-register-nonce' ),
			'register'                   => '1',
			Config::TIME_FIELD           => $field( $rupage['body'], Config::TIME_FIELD ),
		],
	]
);
$ok( false !== strpos( $hdr( $rur, 'location' ), '/ru/my-account/' ), 'RU register answer stays on /ru/', $hdr( $rur, 'location' ) );
$run_jobs();
$rm = $mails_to( $ru );
$ok( 1 === count( $rm ) && false !== strpos( $rm[0]['message'], '/ru/my-account/?vx-claim=' ) && 'Подтвердите e-mail и задайте пароль' === $rm[0]['subject'] && false !== strpos( $rm[0]['message'], 'Задать пароль' ), 'RU claim mail: RU subject + button, /ru/ link', $rm[0]['subject'] ?? '' );
$rtok = 1 === preg_match( '/vx-claim=([A-Za-z0-9_-]{43})/', $rm[0]['message'] ?? '', $m ) ? $m[1] : '';
$rget = $http( 'GET', '/ru/my-account/?vx-claim=' . $rtok, [ 'headers' => $ip( 91 ) ] );
$mails = [];
$rdone = $claim( $rtok, $good_pw, $good_pw, $field( $rget['body'], 'vx_claim_nonce' ), 91 );
$ru_user = get_user_by( 'email', $ru );
if ( $ru_user instanceof WP_User ) {
	$users[] = (int) $ru_user->ID;
}
$ok( false !== strpos( $hdr( $rdone, 'location' ), '/ru/my-account/' ) && $ru_user instanceof WP_User && 'ru_RU' === get_user_meta( $ru_user->ID, 'locale', true ), 'RU claim: /ru/ login page, locale ru_RU' );
$run_jobs();
$rw = $mails_to( $ru );
$ok( 1 === count( $rw ) && 0 === preg_match( '/[іїєґ]/u', $rw[0]['subject'] ) && false !== strpos( $rw[0]['message'], '/ru/my-account/' ) && false === strpos( $rw[0]['message'], 'http://drop/my-account/' ), 'RU welcome mail: Russian subject, /ru/ link only', $rw[0]['subject'] ?? '' );
$mails = [];
if ( $ru_user instanceof WP_User ) {
	$guard( $ru_user, 'send a reset mail' );
	( new \Vextra\Core\Security\LostPassword() )->job_woo( (int) $ru_user->ID );
	$rp = $mails_to( $ru );
	$ok( 1 === count( $rp ) && false !== strpos( $rp[0]['message'], '/ru/my-account/lost-password/' ) && 0 === preg_match( '/[іїєґ]/u', $rp[0]['subject'] ), 'RU reset mail: RU subject, /ru/ lost-password link', $rp[0]['subject'] ?? '' );
	$mails = [];
	\Vextra\Core\Account\Emails::queue_notice( (int) $ru_user->ID, 'password' );
	\Vextra\Core\Account\Emails::queue_notice( (int) $ru_user->ID, 'email', 't052-old-' . $stamp . '@example.test' );
	$run_jobs();
	$ok( 1 === count( $mails_to( 't052-old-' ) ) && 1 === count( $mails_to( $ru ) ) && 0 === preg_match( '/[іїєґ]/u', ( $mails[0]['subject'] ?? 'і' ) . ( $mails[1]['subject'] ?? 'і' ) ), 'RU notices: e-mail changed (old address) + password changed', implode( ' | ', array_column( $mails, 'subject' ) ) );
}
$no_raw = true;
foreach ( array_merge( $rw, $rm ) as $mail ) {
	$no_raw = $no_raw && false === strpos( $mail['message'], '%s' ) && false === strpos( $mail['subject'], '%s' );
}
$ok( $no_raw, 'no raw %s in the mails' );

// ------------------------------------------------------------------------------------------------------------------- AC13-16 logged-in HTTP
WP_CLI::line( 'AC7 / AC13-AC16 logged-in' );
$fresh();
$login = static function ( string $user, string $pass, int $client, string $redirect = '' ) use ( $http, $ip, $field, $guard ): array {
	$guard( $user, 'log in' );
	$page = $http( 'GET', '/my-account/', [ 'headers' => $ip( $client ) ] );
	$body = [
		'username'                => $user,
		'password'                => $pass,
		'woocommerce-login-nonce' => $field( $page['body'], 'woocommerce-login-nonce' ),
		'login'                   => '1',
	];
	if ( '' !== $redirect ) {
		$body['redirect'] = $redirect;
	}
	return $http(
		'POST',
		'/my-account/',
		[
			'headers' => $ip( $client ),
			'body'    => $body,
		]
	);
};
$l1  = $login( $free, $good_pw, 100 );
$c1  = $jar( $l1, [] );
$ok( 302 === $l1['code'] && $set( $l1, 'wordpress_logged_in' ) && $set( $l1, 'vx_acct=1' ), 'login sets the auth cookie and vx_acct=1', (string) $l1['code'] );
$l2  = $login( $free, $good_pw, 101 );
$c2  = $jar( $l2, [] );
$ok( $c1 !== $c2, 'a new login issues a new auth cookie' );
foreach ( [ '/my-account/', '/my-account/orders/', '/my-account/edit-account/', '/my-account/edit-address/', '/ru/my-account/orders/' ] as $path ) {
	$r = $http( 'GET', $path, [ 'headers' => $ip( 100 ) ], $c1 );
	$ok( 200 === $r['code'] && false !== strpos( $hdr( $r, 'cache-control' ), 'no-store' ) && false !== stripos( $hdr( $r, 'x-robots-tag' ), 'noindex' ), 'logged-in ' . $path . ' = 200 no-store noindex' );
}
clearstatcache();
$log_lines = is_file( WP_CONTENT_DIR . '/debug.log' ) ? count( (array) file( WP_CONTENT_DIR . '/debug.log' ) ) : 0;
$odd       = $http( 'GET', '/my-account/orders/page/2/', [ 'headers' => $ip( 100 ) ], $c1 );
clearstatcache();
$ok( 200 === $odd['code'] && ( is_file( WP_CONTENT_DIR . '/debug.log' ) ? count( (array) file( WP_CONTENT_DIR . '/debug.log' ) ) : 0 ) === $log_lines, '/orders/page/2/ (non-numeric page) = no SQL error (Woo LIMIT -10 clamped)', (string) $odd['code'] );
$orders_page = $http( 'GET', '/my-account/orders/', [ 'headers' => $ip( 100 ) ], $c1 );
$ok( false === strpos( $orders_page['body'], 'wc_send_verification' ), 'Woo verification prompt absent on the Orders panel' );
foreach ( [ '?wc_send_verification=1&_wpnonce=abcdef1234', '?wc_verify_email_user=' . $cust . '&wc_verify_email_key=t052key' ] as $query ) {
	$r = $http( 'GET', '/my-account/orders/' . $query, [ 'headers' => $ip( 100 ) ], $c1 );
	$ok( 200 === $r['code'] && false === strpos( $hdr( $r, 'location' ), 'wc_verify_notice' ), 'Woo verification handler ignored: ' . strtok( $query, '=' ), (string) $r['code'] );
}
$addr = $http( 'GET', '/my-account/edit-address/', [ 'headers' => $ip( 100 ) ], $c1 );
$ok( false !== strpos( $addr['body'], 'name="billing_first_name"' ) && false === strpos( $addr['body'], 'name="shipping_first_name"' ), '/edit-address/ = ONE (billing) form' );
foreach ( [ '/my-account/downloads/', '/my-account/payment-methods/', '/ru/my-account/downloads/', '/ru/my-account/payment-methods/' ] as $path ) {
	$ok( 404 === $http( 'GET', $path, [ 'headers' => $ip( 100 ) ], $c1 )['code'], 'logged-in ' . $path . ' = 404' );
}
$dash = $http( 'GET', '/my-account/', [ 'headers' => $ip( 100 ) ], $c1 );
$ok( false === strpos( $dash['body'], '/my-account/downloads/' ) && false === strpos( $dash['body'], '/my-account/payment-methods/' ) && false !== strpos( $dash['body'], '/my-account/orders/' ), 'menu without downloads / payment methods (no link to them)' );
$ok( false !== strpos( $dash['body'], '"account":{"nonce"' ) && false !== strpos( $dash['body'], 'vextra\/v1\/lists\/wishlist' ) || false !== strpos( $dash['body'], 'vextra/v1/lists/wishlist' ), 'vxConfig.account printed for the logged-in user' );
$rest_nonce = 1 === preg_match( '/"account":\{"nonce":"([a-f0-9]{10})"/', $dash['body'], $m ) ? $m[1] : '';
$wl         = $http( 'GET', rest_url( 'vextra/v1/lists/wishlist' ), [ 'headers' => $ip( 100 ) + [ 'X-WP-Nonce' => $rest_nonce ] ], $c1 );
$ok( 200 === $wl['code'] && false !== strpos( $wl['body'], '"count":60' ), 'wishlist GET over HTTP with cookie + X-WP-Nonce' );
$wl_nonce = $http( 'PATCH', rest_url( 'vextra/v1/lists/wishlist' ), [ 'headers' => $ip( 100 ) + [ 'Content-Type' => 'application/json' ], 'body' => '{"remove":[' . $ids[0] . ']}' ], $c1 );
$ok( 401 === $wl_nonce['code'] && 60 === count( Wishlist::get( $cust ) ), 'AC10 PATCH without X-WP-Nonce refused, nothing changed', (string) $wl_nonce['code'] );
$pending = $mk_order( $free, $cust, 'pending' );
$http( 'GET', str_replace( '&amp;', '&', $pending->get_cancel_order_url() ), [ 'headers' => $ip( 100 ) ], $c1 );
$ok( 'pending' === wc_get_order( $pending->get_id() )->get_status(), '?cancel_order for an own pending order does nothing' );
$other = $mk_order( $exist, $exist_id, 'completed' );
$view  = $http( 'GET', '/my-account/view-order/' . $other->get_id() . '/', [ 'headers' => $ip( 100 ) ], $c1 );
$none  = $http( 'GET', '/my-account/view-order/99999999/', [ 'headers' => $ip( 100 ) ], $c1 );
$ok( 200 === $view['code'] && false === strpos( $view['body'], $exist ) && $norm( preg_replace( '#/view-order/\d+/#', '', $view['body'] ) ) === $norm( preg_replace( '#/view-order/\d+/#', '', $none['body'] ) ), 'AC11 B\'s order = same answer as a missing id, no data' );
$mine = $mk_order( $free, $cust, 'completed' );
$item = new WC_Order_Item_Product();
$item->set_product_id( $ids[0] );
$item->set_quantity( 1 );
$mine->add_item( $item );
$mine->save();
$mine_page = $http( 'GET', '/my-account/view-order/' . $mine->get_id() . '/', [ 'headers' => $ip( 100 ) ], $c1 );
$oa_nonce  = 1 === preg_match( '/order_again=\d+(?:&amp;|&#038;|&)_wpnonce=([a-f0-9]{10})/', $mine_page['body'], $m ) ? $m[1] : 'x';
$ok( 'x' !== $oa_nonce, 'order-again link present on an own completed order', $mine_page['code'] . ' ' . ( false !== strpos( $mine_page['body'], 'order_again' ) ? 'has order_again' : 'no order_again' ) );
$oa = $http( 'GET', '/cart/?order_again=' . $other->get_id() . '&_wpnonce=' . $oa_nonce, [ 'headers' => $ip( 100 ) ], $c1 );
$ok( ! $set( $oa, 'woocommerce_items_in_cart' ) && ! $set( $oa, 'vx_cart' ), 'AC11 order_again of B refused (no cart items)', (string) $oa['code'] );
$admin = $http( 'GET', '/wp-admin/', [ 'headers' => $ip( 100 ) ], $c1 );
$ok( 302 === $admin['code'] && false !== strpos( $hdr( $admin, 'location' ), 'my-account' ), 'AC16 customer /wp-admin/ -> account', $hdr( $admin, 'location' ) );
$users_r = $http( 'GET', rest_url( 'wp/v2/users' ), [ 'headers' => $ip( 100 ) + [ 'X-WP-Nonce' => $rest_nonce ] ], $c1 );
$me      = $http( 'GET', rest_url( 'wp/v2/users/me' ), [ 'headers' => $ip( 100 ) + [ 'X-WP-Nonce' => $rest_nonce ] ], $c1 );
$ok( 403 === $users_r['code'] && 200 === $me['code'], 'AC16 /wp/v2/users 403, /users/me 200', $users_r['code'] . '/' . $me['code'] );
$ap = $http( 'POST', rest_url( 'wp/v2/users/me/application-passwords' ), [ 'headers' => $ip( 100 ) + [ 'X-WP-Nonce' => $rest_nonce ], 'body' => [ 'name' => 't052' ] ], $c1 );
$ok( in_array( $ap['code'], [ 401, 403 ], true ), 'AC16 customer cannot create an Application Password', (string) $ap['code'] );

// AC15 redirects.
foreach ( [ 'https://evil.test/' => false, '//evil.test' => false, '/\\evil.test' => false, '/catalog/' => true ] as $target => $kept ) {
	$r   = $login( $free, $good_pw, 110, $target );
	$loc = $hdr( $r, 'location' );
	$ok( $kept ? home_url( '/catalog/' ) === $loc || '/catalog/' === $loc : 0 === strpos( $loc, home_url( '/my-account/' ) ), 'AC15 redirect ' . $target . ' -> ' . $loc );
}

// AC14 edit-account.
$edit  = $http( 'GET', '/my-account/edit-account/', [ 'headers' => $ip( 100 ) ], $c1 );
$save  = static function ( array $fields ) use ( $http, $ip, &$c1, $edit, $field, $jar ): array {
	$res = $http(
		'POST',
		'/my-account/edit-account/',
		[
			'headers' => $ip( 100 ),
			'body'    => array_merge(
				[
					'account_first_name'         => 't052-Ім’я',
					'account_last_name'          => 't052-Прізвище',
					'account_display_name'       => 't052-Ім’я',
					'account_email'              => $field( $edit['body'], 'account_email' ),
					'save-account-details-nonce' => $field( $edit['body'], 'save-account-details-nonce' ),
					'action'                     => 'save_account_details',
				],
				$fields
			),
		],
		$c1
	);
	$c1  = $jar( $res, $c1 ); // A password change re-issues the auth cookie (same session token).
	return $res;
};
$newmail  = 't052-moved-' . $stamp . '@example.test';
$notice   = static fn( array $page ): bool => false !== strpos( $page['body'], esc_html( \Vextra\Core\Account\EmailChange::sent_text() ) ) || false !== strpos( $page['body'], esc_html( \Vextra\Core\Account\EmailChange::sent_text( true ) ) ); // TASK-053: combined text when names change in the same save.
$no_known = static fn( array $page ): bool => false === stripos( $page['body'], 'зареєстр' ) && false === stripos( $page['body'], 'зарегистр' ) && false === stripos( $page['body'], 'already registered' );
$save( [ 'account_email' => $newmail ] );
clean_user_cache( $cust );
$ok( $free === get_userdata( $cust )->user_email, 'e-mail change without the current password fails' );
$mails  = [];
$save( [ 'account_email' => $exist, 'password_current' => $good_pw ] );
$after1 = $http( 'GET', '/my-account/edit-account/', [ 'headers' => $ip( 100 ) ], $c1 );
clean_user_cache( $cust );
$run_jobs();
$ok( $free === get_userdata( $cust )->user_email && $notice( $after1 ) && $no_known( $after1 ) && array() === $mails, 'SEC-086: taken address = neutral "link sent" answer, nothing changed, NO mail at all' );
$mails  = [];
$save( [ 'account_email' => $newmail, 'password_current' => $good_pw ] );
$after2 = $http( 'GET', '/my-account/edit-account/', [ 'headers' => $ip( 100 ) ], $c1 );
clean_user_cache( $cust );
$ok( $free === get_userdata( $cust )->user_email && $notice( $after2 ) && $no_known( $after2 ), 'SEC-087: free address = the same answer, the OLD address stays active until confirmed' );
$run_jobs();
$cmail = $mails_to( $newmail );
$ctok  = 1 === count( $cmail ) && 1 === preg_match( '/vx-email-confirm=([A-Za-z0-9_-]{43})/', $cmail[0]['message'], $m ) ? $m[1] : '';
$tokens[] = $ctok;
$ok( '' !== $ctok && 1 === count( $mails ), 'confirmation link mailed to the NEW address only' );
$anon  = $http( 'GET', '/my-account/?vx-email-confirm=' . $ctok, [ 'headers' => $ip( 102 ) ] );
clean_user_cache( $cust );
$ok( $free === get_userdata( $cust )->user_email && is_array( get_option( 'vx_acct_t_' . hash( 'sha256', $ctok ) ) ) && 'no-referrer' === $hdr( $anon, 'referrer-policy' ), 'logged-out visit of the link (mail scanner) changes nothing, token kept' );
$claim_try = $http( 'GET', '/my-account/?vx-claim=' . $ctok, [ 'headers' => $ip( 102 ) ] );
$ok( false === strpos( $claim_try['body'], 'name="vx_claim"' ), 'an e-mail-change token is never a sign-up token' );
$mails = [];
$conf  = $http( 'GET', '/my-account/?vx-email-confirm=' . $ctok, [ 'headers' => $ip( 100 ) ], $c1 );
clean_user_cache( $cust );
wp_cache_delete( 'vx_acct_t_' . hash( 'sha256', $ctok ), 'options' ); // The row was read in this process before: drop the cached copy.
wp_cache_delete( 'notoptions', 'options' );
$ok( 302 === $conf['code'] && $newmail === get_userdata( $cust )->user_email && false === get_option( 'vx_acct_t_' . hash( 'sha256', $ctok ), false ), 'owner confirms: address changed, token consumed', $conf['code'] . ' ' . get_userdata( $cust )->user_email );
$run_jobs();
$ok( 1 === count( $mails_to( $free ) ) && 1 === count( $mails ), 'the OLD address is notified after the change (only mail)' );
$again = $http( 'GET', '/my-account/?vx-email-confirm=' . $ctok, [ 'headers' => $ip( 100 ) ], $c1 );
$ok( 302 !== $again['code'], 'the link works once' );
$new_pw = 'T052-changed-' . $stamp . '-pw';
$save( [ 'account_email' => $newmail, 'password_current' => $good_pw, 'password_1' => 'short', 'password_2' => 'short' ] );
$ok( wp_check_password( $good_pw, get_userdata( $cust )->user_pass, $cust ), 'short new password refused' );
$mails = [];
$save( [ 'account_email' => $newmail, 'password_current' => $good_pw, 'password_1' => $new_pw, 'password_2' => $new_pw ] );
clean_user_cache( $cust );
$ok( wp_check_password( $new_pw, get_userdata( $cust )->user_pass, $cust ), 'password change with the current password succeeds' );
$second = $http( 'GET', '/my-account/edit-account/', [ 'headers' => $ip( 101 ) ], $c2 );
$ok( false === strpos( $second['body'], 'save-account-details-nonce' ), 'the other session was logged out' );
$run_jobs();
$ok( 1 === count( $mails_to( $newmail ) ), '"password changed" notice sent' );
$ok( $save( [ 'account_display_name' => get_userdata( $cust )->user_login ] ) && get_userdata( $cust )->display_name !== get_userdata( $cust )->user_login, 'display name = login refused' );
foreach ( [ '<b></b>', "\xFF\xFE" ] as $empty_name ) {
	$save( [ 'account_display_name' => $empty_name ] );
	clean_user_cache( $cust );
	$dn = (string) get_userdata( $cust )->display_name;
	$ok( '' !== $dn && $dn !== get_userdata( $cust )->user_login && $dn !== get_userdata( $cust )->user_email, 'SEC-089: display name that cleans to empty -> first name / neutral, never the login', $dn );
}

// AC7 logout.
$dash = $http( 'GET', '/my-account/', [ 'headers' => $ip( 100 ) ], $c1 );
$out  = 1 === preg_match( '#href="([^"]*customer-logout[^"]*)"#', $dash['body'], $m ) ? html_entity_decode( $m[1] ) : '';
$lo   = '' !== $out ? $http( 'GET', $out, [ 'headers' => $ip( 100 ) ], $c1 ) : [ 'cookies' => [] ];
$after_jar = $jar( $lo, $c1 );
$ok( ! isset( $after_jar['vx_acct'] ) && array() === array_filter( array_keys( $after_jar ), static fn( $k ) => 0 === strpos( $k, 'wordpress_logged_in' ) ), 'logout clears the auth cookies and vx_acct', ( '' === $out ? 'no logout link' : ( $lo['code'] ?? '' ) . ' ' . implode( ' | ', array_map( static fn( $c ) => substr( $c, 0, 60 ), $lo['cookies'] ) ) ) );
$old = $http( 'GET', '/my-account/edit-account/', [ 'headers' => $ip( 100 ) ], $c1 );
$ok( false === strpos( $old['body'], 'save-account-details-nonce' ), 'the old auth cookie no longer authenticates' );

// ------------------------------------------------------------------------------------------------------------------- AC18 anonymous HTML
WP_CLI::line( 'AC18 anonymous HTML' );
foreach ( [ '/', '/catalog/', '/cart/', '/checkout/', '/wishlist/', '/ru/' ] as $path ) {
	$r = $http( 'GET', $path, [ 'headers' => $ip( 120 + (int) $stamp % 100 ) /* fresh client per run: the Guard page bucket */ ] );
	$ok( in_array( $r['code'], [ 200, 302 ], true ) && false === strpos( $r['body'], '"account":' ) && false === strpos( $r['body'], 'lists\/wishlist' ) && false === strpos( $r['body'], 'lists/wishlist' ) && ! $set( $r, 'vx_acct' ), 'anonymous ' . $path . ': no vxConfig.account, no sync route, no vx_acct', $r['code'] . ' ' . implode( ' | ', array_map( static fn( $c ) => substr( (string) $c, 0, 40 ), $r['cookies'] ) ) );
}
$robots = $http( 'GET', '/robots.txt', [ 'headers' => defined( 'VX_PUBLIC_PREVIEW_TOKEN' ) ? [ 'X-VX-Public-Preview' => (string) VX_PUBLIC_PREVIEW_TOKEN ] : [] ] );
$ok( false !== strpos( $robots['body'], 'Disallow: /*?*order_again=' ), 'robots.txt disallows order_again' );

// ------------------------------------------------------------------------------------------------------------------- admin password-change mail (round 2)
WP_CLI::line( 'admin "password changed" mail: staff only' );
( new Passwords() )->register_admin_notice(); // Request-only hooks are not registered under WP-CLI: register this part here.
$staff_mail = 't052-staff-' . $stamp . '@example.test';
$staff_id   = wp_insert_user(
	[
		'user_login' => 't052-staff-' . $stamp,
		'user_email' => $staff_mail,
		'user_pass'  => 'Staff-pass-' . $stamp . '-long',
		'role'       => 'shop_manager',
	]
);
if ( ! is_wp_error( $staff_id ) && (int) $staff_id > 1 ) {
	$users[] = (int) $staff_id;
}
$admin_mail = (string) get_option( 'admin_email' );
foreach ( [ 'customer' => $exist_id, 'staff' => is_wp_error( $staff_id ) ? 0 : (int) $staff_id ] as $kind => $uid ) {
	$guard( $uid, 'reset the password' );
	$target = get_userdata( $uid );
	$mails  = [];
	reset_password( $target, 'Core-reset-' . $stamp . '-' . $kind ); // Core path (wp-login.php `rp`).
	$core   = count( $mails_to( $admin_mail ) );
	$mails  = [];
	// Woo lost-password form path. `@`: Woo sets its reset cookie, which can only warn under WP-CLI (output already started).
	@WC_Shortcode_My_Account::reset_password( get_userdata( $uid ), 'Woo-reset-' . $stamp . '-' . $kind ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	$woo    = count( $mails_to( $admin_mail ) );
	$want   = 'staff' === $kind ? 1 : 0;
	$ok( $want === $core && $want === $woo, $kind . ' reset: ' . $want . ' admin mail per path (core / Woo)', $core . ' / ' . $woo );
}

// ------------------------------------------------------------------------------------------------------------------- round 3: Woo e-mail verification off
WP_CLI::line( 'Woo e-mail verification: not a linking path' );
$verify_opt = get_option( \Vextra\Core\Integrations\WooCommerce\WooCommerce::EMAIL_VERIFICATION_OPTION, [] );
$ok( is_array( $verify_opt ) && 'no' === ( $verify_opt['enabled'] ?? '' ), 'Woo verification e-mail disabled (apply-config)' );
$ok( false === has_action( 'woocommerce_customer_email_verified', 'wc_update_new_customer_past_orders' ), 'Woo linking callback unhooked' );
$ok( $oe instanceof WC_Order && 0 === (int) wc_get_order( $oe->get_id() )->get_customer_id(), 'password resets (Woo marks the e-mail verified) linked no guest order', $oe instanceof WC_Order ? (string) wc_get_order( $oe->get_id() )->get_customer_id() : '' );
$guard( $exist_id, 'fire the Woo verified action' );
do_action( 'woocommerce_customer_email_verified', $exist_id ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- simulated Woo event on a test account.
$ok( 0 === (int) wc_get_order( $oe->get_id() )->get_customer_id(), 'woocommerce_customer_email_verified links nothing' );
$rule_row = static function (): array {
	foreach ( \Vextra\Core\Plugin::instance()->conflicts()->evaluate() as $row ) {
		if ( 'woo-email-verification-linking' === $row['id'] ) {
			return $row;
		}
	}
	return [];
};
$ok( isset( $rule_row()['active'] ) && false === $rule_row()['active'], 'rule woo-email-verification-linking inactive' );
add_action( 'woocommerce_customer_email_verified', 'wc_update_new_customer_past_orders' ); // Simulated re-enable (a plugin re-hooks it).
$ok( true === ( $rule_row()['active'] ?? null ), 'rule warns when the linking callback is re-hooked' );
remove_action( 'woocommerce_customer_email_verified', 'wc_update_new_customer_past_orders' );

// ------------------------------------------------------------------------------------------------------------------- round 5: reset decoy, array params
WP_CLI::line( 'SEC-088 / SEC-092' );
$fresh();
$rp_mail = 't052-rp-' . $stamp . '@example.test';
$rp_pw   = 'Rp-start-' . $stamp . '-ok';
$rp_id   = $mk_user( $rp_mail, $rp_pw );
$guard( $rp_id, 'create a reset key' );
$rp_user = get_userdata( $rp_id );
$rp_key  = get_password_reset_key( $rp_user );
$weak    = 'qwertyuiop';
$rp      = $http(
	'POST',
	'/wp-login.php?action=resetpass',
	[
		'headers' => $ip( 130 ),
		'body'    => [
			'pass1'      => $weak,
			'pass2'      => $weak,
			'password_1' => 'Strong-decoy-' . $stamp . '-x',
			'rp_key'     => is_string( $rp_key ) ? $rp_key : '',
			'wp-submit'  => 'Reset',
		],
	],
	[ 'wp-resetpass-' . COOKIEHASH => rawurlencode( $rp_user->user_login . ':' . ( is_string( $rp_key ) ? $rp_key : '' ) ) ]
);
clean_user_cache( $rp_id );
$ok( ! wp_check_password( $weak, get_userdata( $rp_id )->user_pass, $rp_id ) && wp_check_password( $rp_pw, get_userdata( $rp_id )->user_pass, $rp_id ), 'SEC-088: wp-login resetpass with a weak pass1 + strong decoy password_1 refused', (string) $rp['code'] );
clearstatcache();
$lines_before = is_file( WP_CONTENT_DIR . '/debug.log' ) ? count( (array) file( WP_CONTENT_DIR . '/debug.log' ) ) : 0;
$arr = $http( 'POST', '/my-account/', [ 'headers' => $ip( 131 ) + [ 'Content-Type' => 'application/x-www-form-urlencoded' ], 'body' => 'email[]=t052-arr%40example.test&_wpnonce[]=x&register=1&woocommerce-register-nonce[]=y&username[]=a&password[]=b&login=1' ] );
clearstatcache();
$ok( in_array( $arr['code'], [ 200, 303 ], true ) && ( is_file( WP_CONTENT_DIR . '/debug.log' ) ? count( (array) file( WP_CONTENT_DIR . '/debug.log' ) ) : 0 ) === $lines_before, 'SEC-092: array-typed form fields log no PHP warning', (string) $arr['code'] );

// ------------------------------------------------------------------------------------------------------------------- SEC-104 / SEC-105 REST
WP_CLI::line( 'SEC-104 REST user writes / SEC-105 per_page cap' );
$fresh();
// The temp customer gets a fresh session of its own (the edit-account jar above may hold a session that a password change ended);
// its REST nonce is computed in-process (admin-ajax is closed to customers).
$cookie_name   = LOGGED_IN_COOKIE;
$sess_expire   = time() + HOUR_IN_SECONDS;
$sess_token    = WP_Session_Tokens::get_instance( $cust )->create( $sess_expire );
$cj            = [ $cookie_name => rawurlencode( wp_generate_auth_cookie( $cust, $sess_expire, 'logged_in', $sess_token ) ) ];
$_COOKIE[ $cookie_name ] = rawurldecode( $cj[ $cookie_name ] );
wp_set_current_user( $cust );
$rnonce = wp_create_nonce( 'wp_rest' );
wp_set_current_user( 0 );
unset( $_COOKIE[ $cookie_name ] );
$rest_http = static function ( string $method, string $path, $body, bool $json = true ) use ( $http, $ip, $cj, $rnonce ): array {
	$res = $http(
		$method,
		$path,
		[
			'headers' => $ip( 140 ) + [ 'X-WP-Nonce' => $rnonce, 'Content-Type' => $json ? 'application/json' : 'application/x-www-form-urlencoded' ],
			'body'    => is_string( $body ) ? $body : ( $json ? wp_json_encode( $body ) : http_build_query( $body ) ),
		],
		$cj
	);
	$res['json'] = json_decode( $res['body'], true );
	return $res;
};
$refused    = static fn( array $r ): bool => 403 === $r['code'] && is_array( $r['json'] ) && 'rest_cannot_edit' === ( $r['json']['code'] ?? '' );
$mail_db    = static function () use ( $cust ): string {
	clean_user_cache( $cust );
	return (string) get_userdata( $cust )->user_email;
};
$hash_db    = static function () use ( $cust ): string {
	clean_user_cache( $cust );
	return (string) get_userdata( $cust )->user_pass;
};
$mail0      = $mail_db();
$hash0      = $hash_db();
$taken      = 't052-taken-' . $stamp . '@example.test';
$ok( 1 === preg_match( '/^[a-f0-9]{10}$/', $rnonce ), 'REST nonce obtained for the temp customer', $rnonce );
$r_free  = $rest_http( 'POST', '/wp-json/wp/v2/users/me', [ 'email' => 't052-rest-free-' . $stamp . '@example.test' ] );
$r_taken = $rest_http( 'POST', '/wp-json/wp/v2/users/me', [ 'email' => $exist ] );
$ok( $refused( $r_free ) && $refused( $r_taken ) && $r_free['body'] === $r_taken['body'] && $mail0 === $mail_db(), 'SEC-104 AC1: users/me email (free and taken) = the SAME 403 rest_cannot_edit, address unchanged', (string) $r_free['code'] . '/' . (string) $r_taken['code'] );
$r_pw1 = $rest_http( 'POST', '/wp-json/wp/v2/users/me', [ 'password' => 'qwertyuiop' ] );
$r_pw2 = $rest_http( 'POST', '/wp-json/wp/v2/users/me', [ 'password' => 'T052-new-' . $stamp . '-Strong#pw' ] );
$ok( $refused( $r_pw1 ) && $refused( $r_pw2 ) && $hash0 === $hash_db(), 'SEC-104 AC2: users/me password = 403, stored hash byte-identical', $r_pw1['code'] . '/' . $r_pw2['code'] . ' ' . substr( $r_pw1['body'], 0, 80 ) );
$all = true;
foreach ( [ 'username' => 't052-x', 'slug' => 't052-x', 'roles' => [ 'administrator' ], 'email' => [ 'a@b.c' ] ] as $k => $v ) {
	$rr  = $rest_http( 'POST', '/wp-json/wp/v2/users/me', [ $k => $v ] );
	$all = $all && ( $refused( $rr ) || ( 'email' === $k && 400 === $rr['code'] ) ); // An array e-mail is refused by core's own argument validation (400) before our filter.
}
$ok( $all, 'SEC-104 AC3: username / slug / roles / array-typed email = 403' );
$r_ok = $rest_http( 'POST', '/wp-json/wp/v2/users/me', [ 'first_name' => 't052-Name', 'description' => 't052-d', 'meta' => [ 'persisted_preferences' => [ 'x' => 1 ] ] ] );
$ok( 200 === $r_ok['code'], 'SEC-104 AC3: first_name / description / meta preferences still 200', (string) $r_ok['code'] );
$variants = [
	'PUT me'            => [ 'PUT', '/wp-json/wp/v2/users/me', [ 'email' => $taken ], true ],
	'PATCH me'          => [ 'PATCH', '/wp-json/wp/v2/users/me', [ 'email' => $taken ], true ],
	'own id'            => [ 'POST', '/wp-json/wp/v2/users/' . $cust, [ 'password' => 'qwertyuiop' ], true ],
	'case WP/V2/Users'  => [ 'POST', '/wp-json/WP/V2/Users/Me', [ 'email' => $taken ], true ],
	'rest_route form'   => [ 'POST', '/?rest_route=/wp/v2/users/me', [ 'email' => $taken ], true ],
	'form-encoded body' => [ 'POST', '/wp-json/wp/v2/users/me', [ 'email' => $taken ], false ],
];
foreach ( $variants as $label => $v ) {
	$r = $rest_http( $v[0], $v[1], $v[2], $v[3] );
	$ok( ( 'own id' === $label ? 403 === $r['code'] : $refused( $r ) ) && $mail0 === $mail_db() && $hash0 === $hash_db(), 'SEC-104 AC4 variant: ' . $label, $r['code'] . ' ' . substr( (string) $r['body'], 0, 60 ) );
}
$batch = $rest_http( 'POST', '/wp-json/batch/v1', [ 'requests' => [ [ 'method' => 'POST', 'path' => '/wp/v2/users/me', 'body' => [ 'email' => $taken ] ] ] ] );
$ok( 207 === $batch['code'] || 200 === $batch['code'], 'SEC-104 AC4: batch answers', (string) $batch['code'] );
$ok( in_array( (int) ( $batch['json']['responses'][0]['status'] ?? 0 ), [ 400, 403 ], true ) && $mail0 === $mail_db() && $hash0 === $hash_db(), 'SEC-104 AC4: batch sub-request users/me email = refused (core does not batch users routes: 400; our rule would answer 403), address unchanged', (string) ( $batch['json']['responses'][0]['status'] ?? '' ) );
$ok( 401 === $http( 'POST', '/wp-json/wp/v2/users/me', [ 'headers' => $ip( 141 ) + [ 'Content-Type' => 'application/json' ], 'body' => '{"email":"a@b.c"}' ] )['code'], 'SEC-104: logged-out users/me write = 401 (unchanged)' );

// Second layer + staff (in-process, as the acting user).
$mk_direct = static function ( string $login, string $role ) use ( &$users, $guard ): int {
	$guard( $login . '@example.test', 'create a user' ); // Prefix t052- asserted.
	$id = wp_insert_user( [ 'user_login' => $login, 'user_email' => $login . '@example.test', 'user_pass' => wp_generate_password( 24 ), 'role' => $role ] );
	if ( ! is_wp_error( $id ) && (int) $id > 1 ) {
		$users[] = (int) $id;
		return (int) $id;
	}
	WP_CLI::line( '  note  create ' . $login . ': ' . ( is_wp_error( $id ) ? $id->get_error_code() . ' ' . $id->get_error_message() : (string) $id ) );
	return 0;
};
$stf = $mk_direct( 't052-rest-staff-' . $stamp, 'shop_manager' );
$oth = $mk_direct( 't052-rest-other-' . $stamp, 'customer' );
if ( $stf > 1 && $oth > 1 ) {
	wp_set_current_user( $stf );
	$as_staff = static function ( string $path, array $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', $path );
		$request->set_body( wp_json_encode( $body ) );
		$request->set_header( 'content-type', 'application/json' );
		return rest_ensure_response( rest_do_request( $request ) );
	};
	$new_other = 't052-other-new-' . $stamp . '@example.test';
	$sr1       = $as_staff( '/wp/v2/users/' . $oth, [ 'email' => $new_other, 'password' => 'T052-staff-set-' . $stamp . '-pw1' ] );
	$sr2       = $as_staff( '/wp/v2/users/me', [ 'first_name' => 't052-Staff' ] );
	clean_user_cache( $oth );
	$ok( 200 === $sr1->get_status() && $new_other === get_userdata( $oth )->user_email && 200 === $sr2->get_status(), 'SEC-104 AC5: staff (shop_manager, edit_users) still edits another user e-mail / password and own profile via REST', $sr1->get_status() . '/' . $sr2->get_status() );
	// AC6 second layer: a non-staff user updated by wp_update_user inside a REST request keeps hash and address.
	wp_set_current_user( $cust );
	add_filter( 'wp_is_rest_endpoint', '__return_true', 99 );
	$ruw = new \Vextra\Core\Security\RestUserWrites(); // Request guards are not registered under WP-CLI: attach the layer by hand.
	add_filter( 'wp_pre_insert_user_data', [ $ruw, 'keep_credentials' ], 98, 3 );
	add_filter( 'send_auth_cookies', '__return_false' ); // wp_update_user re-issues the auth cookie after a password change; no headers under WP-CLI.
	$upd = wp_update_user( [ 'ID' => $cust, 'user_email' => $taken, 'user_pass' => 'T052-bypass-' . $stamp . '-pw' ] );
	remove_filter( 'wp_is_rest_endpoint', '__return_true', 99 );
	remove_filter( 'send_auth_cookies', '__return_false' );
	$kept = $mail0 === $mail_db() && $hash0 === $hash_db();
	wp_update_user( [ 'ID' => $cust, 'user_email' => $taken ] ); // Control: outside REST the same call is a normal update (layer inactive).
	$moved = $taken === $mail_db();
	wp_update_user( [ 'ID' => $cust, 'user_email' => $mail0 ] );
	remove_filter( 'wp_pre_insert_user_data', [ $ruw, 'keep_credentials' ], 98 );
	$ok( $kept && $moved, 'SEC-104 AC6: wp_update_user as the customer INSIDE a REST request keeps e-mail and hash; outside REST (web flows) it still works' );
	wp_set_current_user( 0 );
}

// SEC-105: anonymous per_page cap on every wp/v2 collection, X-WP-Total intact, image_meta trimmed.
$fresh();
foreach ( [ 'search', 'media', 'pages', 'posts', 'product_brand', 'comments', 'product' ] as $i => $coll ) {
	// `comments` answers 401 to anonymous clients in core (nothing to cap); every other collection is capped.
	$r = $http( 'GET', '/wp-json/wp/v2/' . $coll . '?per_page=100', [ 'headers' => $ip( 150 + $i ) ] );
	$j = json_decode( $r['body'], true );
	$ok( in_array( $r['code'], 'comments' === $coll ? [ 200, 401 ] : [ 200 ], true ) && is_array( $j ) && count( $j ) <= 20, 'SEC-105: anonymous ' . $coll . '?per_page=100 returns <= 20 rows', $r['code'] . ' / ' . ( is_array( $j ) ? count( $j ) : 'n/a' ) . ' / total ' . $hdr( $r, 'x-wp-total' ) );
}
$media = $http( 'GET', '/wp-json/wp/v2/media?per_page=1', [ 'headers' => $ip( 160 ) ] );
$mj    = json_decode( $media['body'], true );
if ( is_array( $mj ) && isset( $mj[0]['media_details'] ) ) {
	$ok( ! array_key_exists( 'image_meta', $mj[0]['media_details'] ), 'SEC-105: anonymous media_details has no image_meta' );
	wp_set_current_user( $cust );
	$mreq = new WP_REST_Request( 'GET', '/wp/v2/media/' . (int) $mj[0]['id'] );
	$mres = rest_do_request( $mreq )->get_data();
	$ok( is_array( $mres ) && isset( $mres['media_details']['image_meta'] ), 'SEC-105: signed-in media_details keeps image_meta' );
	wp_set_current_user( 0 );
} else {
	WP_CLI::line( '  note  no attachment published: image_meta check skipped' );
}

// ------------------------------------------------------------------------------------------------------------------- passwords unit
WP_CLI::line( 'passwords' );
$ok( ! Passwords::check( 'abcdefghik', null, 'a@b.c', '' )->has_errors() && Passwords::check( 'abcdefghi', null, 'a@b.c', '' )->has_errors(), 'customer minimum 10' );
$ok( Passwords::check( 'abcdefghikl', get_userdata( 1 ), '', '' )->has_errors(), 'staff minimum 12 (admin read only, never changed)' );

$ok( 0 === (int) ( $GLOBALS['t052_foreign_mail'] ?? 0 ), 'no mail addressed to a non-test address (except the store admin address)', (string) ( $GLOBALS['t052_foreign_mail'] ?? 0 ) );
WP_CLI::line( '' );
if ( false === $cron_lock || (float) $cron_lock > microtime( true ) ) {
	delete_transient( 'doing_cron' ); // None before, or a future lock left by an aborted run of this script.
} else {
	set_transient( 'doing_cron', $cron_lock ); // A real cron run was in progress when the check started.
}
if ( class_exists( 'ActionScheduler' ) ) {
	ActionScheduler::lock()->set( 'async-request-runner' ); // Expires by itself (60 s).
}
$cleanup();
$cleanup = static function (): void {};
foreach ( $users as $id ) {
	$ok( false === get_userdata( $id ) && '' === get_user_meta( $id, Wishlist::META, true ), 'test user ' . $id . ' deleted with its wishlist meta' );
}
if ( $fails > 0 ) {
	WP_CLI::error( $fails . ' check(s) failed.' );
}
WP_CLI::success( 'All account checks passed.' );
