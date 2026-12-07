<?php
/**
 * WP-CLI: `wp vextra protovar status` and `wp vextra protovar feed-stats`. CLI only. Output passes the Redactor and never
 * contains the key, feed URLs or fragments of them.
 *
 * @package Vextra\Core
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- reads OfferDto properties.

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

final class Cli {

	public const STATS_OPTION = 'vextra_pv_last_feed_stats';

	/**
	 * Adapter.
	 *
	 * @var Protovar
	 */
	private Protovar $partner;

	public function __construct( Protovar $partner ) {
		$this->partner = $partner;
	}

	public function register(): void {
		\WP_CLI::add_command( 'vextra protovar status', [ $this, 'status' ], [ 'shortdesc' => 'Protovar connection: constants, /me, /balance, circuit breaker. Never prints secrets.' ] );
		\WP_CLI::add_command( 'vextra protovar feed-stats', [ $this, 'feed_stats' ], [ 'shortdesc' => 'Stream both feeds and print statistics (no products or terms are written). Flags: --top=<N> (default 20), --format=table|json.' ] );
	}

	/**
	 * Status.
	 *
	 * @param array<int,string>   $args  Positional.
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function status( array $args, array $assoc ): void {
		unset( $args, $assoc );
		$rows   = [];
		$rows[] = [
			'item'  => 'Ключ API',
			'value' => $this->partner->is_configured() ? 'підключено ✓' : 'не задано',
		];
		$rows[] = [
			'item'  => 'Фід UA',
			'value' => '' !== Protovar::setting( 'FEED_URL' ) ? 'підключено ✓' : 'не задано',
		];
		$rows[] = [
			'item'  => 'Фід RU',
			'value' => '' !== Protovar::setting( 'FEED_URL_RU' ) ? 'підключено ✓' : 'не задано',
		];

		$client = $this->partner->client();
		$me     = $this->partner->ping();
		if ( is_wp_error( $me ) ) {
			$rows[] = [
				'item'  => 'З\'єднання',
				'value' => $me->get_error_code() . ': ' . $me->get_error_message(),
			];
		} else {
			$rows[] = [
				'item'  => 'Партнер',
				'value' => $me['name'],
			];
			$rows[] = [
				'item'  => 'Статус',
				'value' => $me['status'],
			];
		}

		$bal = $client->balance();
		if ( is_wp_error( $bal ) ) {
			$rows[] = [
				'item'  => 'Баланс',
				'value' => $bal->get_error_code() . ': ' . $bal->get_error_message(),
			];
		} else {
			foreach ( [ 'available', 'pending', 'deposit', 'earned' ] as $k ) {
				if ( isset( $bal[ $k ] ) && is_scalar( $bal[ $k ] ) ) {
					$rows[] = [
						'item'  => 'Баланс: ' . $k,
						'value' => (string) $bal[ $k ],
					];
				}
			}
		}

		$b      = $client->breaker()->state();
		$rows[] = [
			'item'  => 'Circuit breaker',
			'value' => $client->breaker()->is_open() ? 'відкрито до ' . wp_date( 'H:i', $b['open_until'] ) . ', fails ' . $b['fails'] . '/' . Breaker::THRESHOLD : 'закрито, fails ' . $b['fails'] . '/' . Breaker::THRESHOLD,
		];

		\WP_CLI\Utils\format_items( 'table', $this->redact_rows( $rows ), [ 'item', 'value' ] );
	}

	/**
	 * Feed stats.
	 *
	 * @param array<int,string>   $args  Positional.
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function feed_stats( array $args, array $assoc ): void {
		unset( $args );
		$top  = isset( $assoc['top'] ) ? max( 1, min( 100, (int) $assoc['top'] ) ) : 20;
		$fmt  = isset( $assoc['format'] ) && 'json' === $assoc['format'] ? 'json' : 'table';
		$feed = $this->partner->feed();
		if ( ! $feed->is_configured() ) {
			\WP_CLI::error( 'Фіди не задані (VX_PROTOVAR_FEED_URL / VX_PROTOVAR_FEED_URL_RU): не задано.' );
		}

		$mem0     = memory_get_peak_usage( true );
		$t0       = microtime( true );
		$ua       = 0;
		$ua_only  = 0;
		$avail    = 0;
		$no_code  = 0;
		$no_pic   = 0;
		$no_price = 0;
		$pics     = 0;
		$codes    = [];
		$cats     = [];
		foreach ( $feed->offers() as $o ) {
			++$ua;
			$ua_only  += $o->ruMissing ? 1 : 0;
			$avail    += $o->available ? 1 : 0;
			$pics     += count( $o->pictures );
			$no_pic   += array() === $o->pictures ? 1 : 0;
			$no_price += $o->price <= 0 ? 1 : 0;
			if ( '' === $o->vendorCode ) {
				++$no_code;
			} else {
				$codes[ $o->vendorCode ] = ( $codes[ $o->vendorCode ] ?? 0 ) + 1;
			}
			$cats[ $o->categoryId ] = ( $cats[ $o->categoryId ] ?? 0 ) + 1;
		}
		if ( null !== $feed->error() ) {
			\WP_CLI::error( (string) Redactor::clean( $feed->error()->get_error_message() ) );
		}
		$categories = $feed->categories();
		if ( is_wp_error( $categories ) ) {
			\WP_CLI::error( (string) Redactor::clean( $categories->get_error_message() ) );
		}

		$dup_codes  = 0;
		$dup_offers = 0;
		foreach ( $codes as $n ) {
			if ( $n > 1 ) {
				++$dup_codes;
				$dup_offers += $n;
			}
		}
		$merged   = $ua - $ua_only;
		$ru       = $feed->ru_count();
		$with_cat = 0;
		foreach ( array_keys( $categories ) as $id ) {
			$with_cat += isset( $cats[ (string) $id ] ) ? 1 : 0;
		}
		arsort( $cats );
		$topc = [];
		foreach ( array_slice( $cats, 0, $top, true ) as $id => $n ) {
			$topc[] = [
				'id'    => (string) $id,
				'name'  => $categories[ (int) $id ] ?? '',
				'count' => $n,
			];
		}

		$peak = memory_get_peak_usage( true );
		$sum  = [
			'offers_ua'              => $ua,
			'offers_ru'              => $ru,
			'merged'                 => $merged,
			'ua_only'                => $ua_only,
			'ru_only'                => max( 0, $ru - $merged ),
			'available'              => $avail,
			'unavailable'            => $ua - $avail,
			'without_vendor_code'    => $no_code,
			'duplicate_vendor_codes' => $dup_codes,
			'duplicate_offers'       => $dup_offers,
			'without_pictures'       => $no_pic,
			'avg_pictures'           => $ua > 0 ? round( $pics / $ua, 2 ) : 0,
			'without_price'          => $no_price,
			'categories_total'       => count( $categories ),
			'categories_with_offers' => $with_cat,
			'duration_s'             => round( microtime( true ) - $t0, 1 ),
			'peak_memory_delta_mb'   => round( max( 0, $peak - $mem0 ) / 1048576, 1 ),
			'peak_memory_abs_mb'     => round( $peak / 1048576, 1 ),
		];
		update_option( self::STATS_OPTION, $sum + [ 'at' => time() ], false );

		if ( 'json' === $fmt ) {
			\WP_CLI::line( (string) Redactor::clean( (string) wp_json_encode( $sum + [ 'top_categories' => $topc ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) ) );
			return;
		}
		$rows = [];
		foreach ( $sum as $k => $v ) {
			$rows[] = [
				'metric' => $k,
				'value'  => (string) $v,
			];
		}
		\WP_CLI\Utils\format_items( 'table', $this->redact_rows( $rows ), [ 'metric', 'value' ] );
		\WP_CLI\Utils\format_items( 'table', $this->redact_rows( $topc ), [ 'id', 'name', 'count' ] );
	}

	/**
	 * Redact rows.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows.
	 * @return array<int,array<string,mixed>>
	 */
	private function redact_rows( array $rows ): array {
		return (array) Redactor::clean( $rows );
	}
}
