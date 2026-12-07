<?php
/**
 * WP-CLI: `wp vextra protovar status|feed-stats|map|import|sync|reprice` (TASK-071/072), `orders forward <id>|poll|mode` (TASK-074). CLI only. Output passes the Redactor and
 * never contains the key, feed URLs or fragments of them.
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
		\WP_CLI::add_command( 'vextra protovar map', [ $this, 'map' ], [ 'shortdesc' => 'Category mapping. `map 152:28 188:29` or `--set=152:28,188:29` (import ON; `--no-import` = mapping only, `152:0` removes); no args = list.' ] );
		\WP_CLI::add_command( 'vextra protovar import', [ $this, 'import' ], [ 'shortdesc' => 'Import mapped categories (UA + RU twins), DB dump first. Flags: --dry-run, --limit=<N>, --category=<partner id>.' ] );
		\WP_CLI::add_command( 'vextra protovar sync', [ $this, 'sync' ], [ 'shortdesc' => 'Run the feed sync now, inline (no dump). --enqueue = queue it in Action Scheduler instead.' ] );
		\WP_CLI::add_command( 'vextra protovar orders', [ $this, 'orders' ], [ 'shortdesc' => 'Order forwarding (TASK-074): `orders forward <order id>` runs the forward job inline (dry_run unless the live gate is open), `orders poll` runs one status poll, `orders mode` prints the effective mode.' ] );
		\WP_CLI::add_command( 'vextra protovar reprice', [ $this, 'reprice' ], [ 'shortdesc' => 'Re-price every imported product with the saved rules (DB dump first). --enqueue = Action Scheduler.' ] );
	}

	/**
	 * Map.
	 *
	 * @param array<int,string>   $args  Positional `partner:term` pairs.
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function map( array $args, array $assoc ): void {
		$pairs = $args;
		if ( isset( $assoc['set'] ) && is_string( $assoc['set'] ) ) {
			$pairs = array_merge( $pairs, explode( ',', $assoc['set'] ) );
		}
		if ( array() === $pairs ) {
			$rows = [];
			foreach ( CategoryMap::all() as $id => $row ) {
				$t      = get_term( $row['term'], 'product_cat' );
				$rows[] = [
					'partner'   => $id,
					'name'      => $row['name'],
					'term'      => $row['term'],
					'term_name' => $t instanceof \WP_Term ? $t->name : '?',
					'import'    => $row['import'] ? 'yes' : 'no',
				];
			}
			\WP_CLI\Utils\format_items( 'table', $this->redact_rows( $rows ), [ 'partner', 'name', 'term', 'term_name', 'import' ] );
			return;
		}
		$import = ! isset( $assoc['import'] ) || ! in_array( (string) $assoc['import'], [ '0', 'false', 'no' ], true );
		$rows   = [];
		foreach ( $pairs as $pair ) {
			if ( 1 !== preg_match( '/^\s*(\d{1,12})\s*:\s*(\d{1,12})\s*$/', (string) $pair, $m ) ) {
				\WP_CLI::error( 'Формат: <partner id>:<term id>.' );
			}
			$rows[ $m[1] ] = [
				'term'   => (int) $m[2],
				'import' => $import && (int) $m[2] > 0,
			];
		}
		$opt   = get_option( Sync::CATS, [] );
		$names = [];
		foreach ( is_array( $opt ) && isset( $opt['cats'] ) ? (array) $opt['cats'] : [] as $id => $row ) {
			$names[ (int) $id ] = (string) ( $row[0] ?? '' );
		}
		if ( array() === $names ) {
			$cats = $this->partner->feed()->categories();
			if ( is_array( $cats ) ) {
				Sync::store_categories( $cats, [] );
				$names = $cats;
			}
		}
		foreach ( array_keys( $rows ) as $id ) {
			if ( (int) $rows[ $id ]['term'] > 0 && ! isset( $names[ (int) $id ] ) ) {
				\WP_CLI::error( 'Категорії партнера #' . $id . ' немає у фіді.' );
			}
		}
		$errors = CategoryMap::merge( $rows, $names );
		if ( array() !== $errors ) {
			foreach ( $errors as $id => $e ) {
				\WP_CLI::warning( '#' . $id . ': ' . $e );
			}
			\WP_CLI::error( 'Мапінг не збережено.' );
		}
		$pll = \Vextra\Core\Plugin::instance()->integration( 'polylang' );
		if ( $pll instanceof \Vextra\Core\Integrations\Polylang\Polylang ) {
			$created = ( new ProductBuilder( $pll, new Images( $pll ) ) )->ensure_attributes();
			if ( array() !== $created ) {
				\WP_CLI::log( 'Створено атрибути: ' . implode( ', ', $created ) );
			}
		}
		Sync::ensure_scheduled();
		foreach ( $rows as $id => $row ) {
			\WP_CLI::log( sprintf( '#%s «%s» -> %d (%s)', $id, (string) Redactor::clean( (string) ( $names[ (int) $id ] ?? '' ) ), $row['term'], $row['import'] ? 'імпорт' : 'без імпорту' ) );
		}
		\WP_CLI::success( 'Мапінг збережено.' );
	}

	/**
	 * Import.
	 *
	 * @param array<int,string>   $args  Positional.
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function import( array $args, array $assoc ): void {
		unset( $args );
		$opts = [
			'inline' => true,
			'dry'    => ! empty( $assoc['dry-run'] ),
			'limit'  => isset( $assoc['limit'] ) ? max( 0, (int) $assoc['limit'] ) : 0,
			'tick'   => static function ( array $s ): void {
				\WP_CLI::log( sprintf( '... %d/%d', (int) ( $s['created'] ?? 0 ) + (int) ( $s['created_draft'] ?? 0 ) + (int) ( $s['updated'] ?? 0 ) + (int) ( $s['unchanged'] ?? 0 ) + (int) ( $s['skipped_price'] ?? 0 ) + (int) ( $s['error'] ?? 0 ), (int) ( $s['total'] ?? 0 ) ) );
			},
		];
		if ( isset( $assoc['category'] ) ) {
			$opts['category'] = (string) absint( $assoc['category'] );
		}
		$this->run( 'import', $opts );
	}

	/**
	 * Sync.
	 *
	 * @param array<int,string>   $args  Positional.
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function sync( array $args, array $assoc ): void {
		unset( $args );
		if ( ! empty( $assoc['enqueue'] ) ) {
			\WP_CLI::log( Sync::enqueue_now() );
			return;
		}
		$this->run( 'sync', [ 'inline' => true ] );
	}

	/**
	 * Reprice.
	 *
	 * @param array<int,string>   $args  Positional.
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function reprice( array $args, array $assoc ): void {
		unset( $args );
		if ( ! empty( $assoc['enqueue'] ) ) {
			\WP_CLI::log( Reprice::enqueue() );
			return;
		}
		$stats = ( new Reprice() )->run_inline();
		if ( ! isset( $stats['finished'] ) ) {
			\WP_CLI::error( 'Перерахунок не виконано (див. Журнал).' );
		}
		\WP_CLI::success( sprintf( 'Перевірено %d, змінено %d, помилок %d.', (int) $stats['checked'], (int) $stats['changed'], (int) $stats['errors'] ) );
	}

	/**
	 * Run import / sync inline and print the summary.
	 *
	 * @param string              $mode import|sync.
	 * @param array<string,mixed> $opts Options.
	 */
	private function run( string $mode, array $opts ): void {
		$res = ( new Sync() )->start( $mode, $opts );
		if ( is_wp_error( $res ) ) {
			\WP_CLI::error( (string) Redactor::clean( $res->get_error_message() ) );
		}
		if ( ! empty( $opts['dry'] ) ) {
			$rows = [];
			foreach ( (array) $res['categories'] as $cat => $c ) {
				$rows[] = [
					'category'        => (string) $cat,
					'would_create'    => $c['would_create'],
					'would_draft'     => $c['would_draft'],
					'would_update'    => $c['would_update'],
					'unchanged'       => $c['unchanged'],
					'skipped_price'   => $c['skipped_price'],
					'skipped_trashed' => $c['skipped_trashed'],
				];
			}
			\WP_CLI::log( 'Offers in feed: ' . (int) $res['feed'] );
			\WP_CLI\Utils\format_items( 'table', $rows, [ 'category', 'would_create', 'would_draft', 'would_update', 'unchanged', 'skipped_price', 'skipped_trashed' ] );
			foreach ( (array) $res['drafts'] as $line ) {
				\WP_CLI::log( 'draft: ' . (string) Redactor::clean( (string) $line ) );
			}
			\WP_CLI::success( 'Dry run: nothing written.' );
			return;
		}
		$rows = [];
		foreach ( (array) $res as $k => $v ) {
			if ( is_scalar( $v ) ) {
				$rows[] = [
					'metric' => (string) $k,
					'value'  => 'started' === $k || 'finished' === $k ? wp_date( 'Y-m-d H:i:s', (int) $v ) : (string) $v,
				];
			}
		}
		\WP_CLI\Utils\format_items( 'table', $this->redact_rows( $rows ), [ 'metric', 'value' ] );
		if ( 'ok' !== ( $res['status'] ?? '' ) ) {
			\WP_CLI::error( 'Run finished with an error (see Журнал).' );
		}
		\WP_CLI::success( 'Done.' );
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

		foreach ( Counters::get() as $k => $v ) {
			$rows[] = [
				'item'  => 'Товари: ' . $k,
				'value' => (string) $v,
			];
		}
		$stats = get_option( Sync::STATS, [] );
		if ( is_array( $stats ) && isset( $stats['last']['finished'] ) ) {
			$rows[] = [
				'item'  => 'Останній запуск',
				'value' => $stats['last']['mode'] . ' ' . wp_date( 'Y-m-d H:i', (int) $stats['last']['finished'] ) . ' ' . $stats['last']['status'],
			];
		}
		$next   = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( Sync::HOOK, [], Sync::GROUP ) : false;
		$rows[] = [
			'item'  => 'Наступна синхронізація',
			'value' => is_int( $next ) ? wp_date( 'Y-m-d H:i', $next ) : ( true === $next ? 'виконується' : '—' ),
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
		Sync::store_categories( $categories, $cats );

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

	/**
	 * `wp vextra protovar orders forward <id>|poll|mode`.
	 *
	 * @param array<int,string>    $args  Positional.
	 * @param array<string,string> $assoc Flags.
	 */
	public function orders( array $args, array $assoc ): void {
		unset( $assoc );
		$sub = $args[0] ?? 'mode';
		switch ( $sub ) {
			case 'forward':
				$id = absint( $args[1] ?? 0 );
				if ( $id <= 0 ) {
					\WP_CLI::error( 'Вкажіть id замовлення.' );
				}
				\WP_CLI::line( 'Режим: ' . Mode::get() );
				$res = ( new OrderForwarder( $this->partner->client() ) )->handle( $id, 1 );
				\WP_CLI::success( 'Результат: ' . $res );
				return;
			case 'poll':
				$stats = ( new OrderPoll( $this->partner->client() ) )->run();
				\WP_CLI::line( (string) wp_json_encode( $stats ) );
				return;
			case 'mode':
				\WP_CLI::line( 'stored=' . Mode::stored() . ' effective=' . Mode::get() . ' constant=' . ( Mode::constant_on() ? 'on' : 'off' ) . ' confirmed=' . ( Mode::confirmed() ? 'yes' : 'no' ) );
				return;
			default:
				\WP_CLI::error( 'Підкоманди: forward <id> | poll | mode.' );
		}
	}
}
