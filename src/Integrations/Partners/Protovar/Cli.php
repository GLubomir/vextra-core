<?php
/**
 * WP-CLI: `wp vextra protovar status|feed-stats|map|import|sync|reprice` (TASK-071/072), `orders forward <id>|poll|mode` (TASK-074),
 * `groups [--refresh] [--dry-run] [--all]`, `group-merge [--dry-run] [--existing]`, `group-retarget <parent id>` (TASK-077), `reslug [--dry-run]` (TASK-079), `text-state [--dry-run]` (TASK-081), `queue [--list=<N>] [--format=table|json]` + `--ignore-cap` /
 * `--chunk=<n>` on `import` / `sync` (TASK-082), `dups list|notdup|apply|undo|swap` (TASK-085). CLI only. Output passes the Redactor and
 * never contains the key, feed URLs or fragments of them.
 *
 * @package Vextra\Core
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- reads OfferDto properties.

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Integrations\RankMath\RankMath;
use Vextra\Core\Plugin;
use Vextra\Core\Seo\ProductIndexGate;

final class Cli {

	public const STATS_OPTION = 'vextra_pv_last_feed_stats';

	private const KINDS = [
		's' => 'simple',
		'g' => 'group',
		'v' => 'variation',
	];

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
		\WP_CLI::add_command( 'vextra protovar map', [ $this, 'map' ], [ 'shortdesc' => 'Category mapping. `map 152:28 188:29` or `--set=152:28,188:29` (import ON; `--no-import` = mapping only, `152:0` removes); `--move=<old>:<new>` moves a mapping after the partner renumbered a category; `--confirm=<id>` keeps it on the same id (re-stamps the name); no args = list with status.' ] );
		\WP_CLI::add_command( 'vextra protovar import', [ $this, 'import' ], [ 'shortdesc' => 'Import mapped categories (UA + RU twins), DB dump first. New offers are paced: at most min(chunk, daily cap - created today) per run (TASK-082). Flags: --dry-run, --limit=<N>, --category=<partner id>, --ignore-cap (skip the daily cap for this run; the chunk stays), --chunk=<n> (1..500, new offers in this run).' ] );
		\WP_CLI::add_command( 'vextra protovar sync', [ $this, 'sync' ], [ 'shortdesc' => 'Run the feed sync now, inline (no dump). New offers are paced like `import` (TASK-082); updates are never limited. Flags: --enqueue (queue it in Action Scheduler instead), --dry-run, --ignore-cap (skip the daily cap for this run; the chunk stays), --chunk=<n> (1..500).' ] );
		\WP_CLI::add_command( 'vextra protovar orders', [ $this, 'orders' ], [ 'shortdesc' => 'Order forwarding (TASK-074): `orders forward <order id>` runs the forward job inline (dry_run unless the live gate is open), `orders poll` runs one status poll, `orders mode` prints the effective mode.' ] );
		\WP_CLI::add_command( 'vextra protovar reprice', [ $this, 'reprice' ], [ 'shortdesc' => 'Re-price every imported product with the saved rules (DB dump first). --enqueue = Action Scheduler.' ] );
		\WP_CLI::add_command( 'vextra protovar groups', [ $this, 'groups' ], [ 'shortdesc' => 'Offer groups (TASK-077): stored «Можливі групи» list; --refresh = recompute from the feed (stored unless --dry-run); --all = whole feed (report only); --list=<N> rows to print (default 30).' ] );
		\WP_CLI::add_command( 'vextra protovar group-merge', [ $this, 'group_merge' ], [ 'shortdesc' => 'Merge clean groups of already imported products into variable parents (301 via Rank Math). --dry-run prints groups / merges / redirects; real run takes a protovar-group DB dump first. --existing = only imported offers.' ] );
		\WP_CLI::add_command( 'vextra protovar group-retarget', [ $this, 'group_retarget' ], [ 'shortdesc' => 'Re-point the 301s of merged products to the current URL of a parent (after its slug was edited). Arg: parent id.' ] );
		\WP_CLI::add_command( 'vextra protovar reslug', [ $this, 'reslug' ], [ 'shortdesc' => 'One-off (TASK-079): give published Protovar products (UA + RU, simple + variable parents) the SlugBuilder slug + one 301 old -> new URL (Rank Math). Slugs edited by hand are skipped + listed. --dry-run prints the table and writes nothing; a real run takes a protovar-slug DB dump first and refuses when Rank Math Redirections is off.' ] );
		\WP_CLI::add_command( 'vextra protovar queue', [ $this, 'queue' ], [ 'shortdesc' => 'Read-only report of the new-offer queue (TASK-082): daily cap, created today, remaining, this-run take, queued offers / units per category, estimated days, first N units in queue order. Reads the feed once; writes nothing (no lock, no dump, no options). Flags: --list=<N> (default 20), --format=table|json.' ] );
		\WP_CLI::add_command( 'vextra protovar dups', [ $this, 'dups' ], [ 'shortdesc' => 'Duplicate offers (TASK-085): `dups list [--refresh] [--scope=groups|all] [--tier=exact|likely] [--limit=N] [--format=table|json]` (DB only, never the feed; scope all = report only), `dups notdup <idA> <idB> [--remove]` (UA product ids), `dups apply [--set=<key>] [--winner=<id>] [--tier=exact] [--limit=N] [--dry-run] [--yes]` (without --yes = dry run; real run = protovar-dups DB dump first, refused when Rank Math Redirections is off), `dups undo <loser id> [--dry-run]`, `dups swap <winner id> <new winner id> [--dry-run]`.' ] );
		\WP_CLI::add_command( 'vextra protovar text-state', [ $this, 'text_state' ], [ 'shortdesc' => 'One-off / re-run (TASK-081): text state of every Protovar product (UA + RU, simple + variable): empty `_vx_desc_source` = feed, empty `_vx_text_feed_hash` = fingerprint of the current text (assumption: legacy texts are unedited feed texts), `_vx_thin` from the saved text, `_vx_idx` (PDP index gate); sitemap invalidated once. Re-run after changing the gate thresholds. --dry-run writes nothing; a real run takes a protovar-text DB dump first. Idempotent.' ] );
	}

	/**
	 * Map.
	 *
	 * @param array<int,string>   $args  Positional `partner:term` pairs.
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function map( array $args, array $assoc ): void {
		$user = 'CLI';
		if ( isset( $assoc['move'] ) ) {
			if ( 1 !== preg_match( '/^\s*(\d{1,12})\s*:\s*(\d{1,12})\s*$/', (string) $assoc['move'], $m ) ) {
				\WP_CLI::error( 'Формат: --move=<old partner id>:<new partner id>.' );
			}
			$err = CategoryMapper::move( (int) $m[1], (int) $m[2], $user );
			if ( null !== $err ) {
				\WP_CLI::error( $err );
			}
			\WP_CLI::success( sprintf( 'Мапінг перенесено #%d -> #%d.', (int) $m[1], (int) $m[2] ) );
			return;
		}
		if ( isset( $assoc['confirm'] ) ) {
			$err = CategoryMapper::confirm( absint( $assoc['confirm'] ), $user );
			if ( null !== $err ) {
				\WP_CLI::error( $err );
			}
			\WP_CLI::success( 'Мапінг підтверджено.' );
			return;
		}
		$pairs = $args;
		if ( isset( $assoc['set'] ) && is_string( $assoc['set'] ) ) {
			$pairs = array_merge( $pairs, explode( ',', $assoc['set'] ) );
		}
		if ( array() === $pairs ) {
			\WP_CLI\Utils\format_items( 'table', $this->redact_rows( CategoryMapper::report() ), [ 'partner', 'name', 'term', 'term_name', 'import', 'status', 'now_name', 'move_to' ] );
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
		if ( array() === CategoryMapper::names() ) {
			$feed = $this->partner->feed();
			$cats = $feed->categories();
			if ( is_array( $cats ) ) {
				Sync::store_categories( $cats, [], $feed->category_parents() );
			}
		}
		$names = CategoryMapper::names();
		foreach ( $rows as $id => $row ) {
			if ( (int) $row['term'] > 0 && ! isset( $names[ (int) $id ] ) ) {
				\WP_CLI::error( 'Категорії партнера #' . $id . ' немає у фіді.' );
			}
		}
		$res = CategoryMapper::apply( $rows );
		if ( array() !== $res['errors'] ) {
			foreach ( $res['errors'] as $id => $e ) {
				\WP_CLI::warning( '#' . $id . ': ' . $e );
			}
			\WP_CLI::error( 'Мапінг не збережено.' );
		}
		if ( array() !== $res['created_attributes'] ) {
			\WP_CLI::log( 'Створено атрибути: ' . implode( ', ', $res['created_attributes'] ) );
		}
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
		$this->run( 'import', $opts + $this->pace_flags( $assoc ) );
	}

	/**
	 * TASK-082 flags shared by `import` / `sync`: --ignore-cap (warning printed, Журнал warning by Sync), --chunk=<n>.
	 *
	 * @param array<string,mixed> $assoc Flags.
	 * @return array<string,mixed>
	 */
	private function pace_flags( array $assoc ): array {
		$out = [];
		if ( ! empty( $assoc['ignore-cap'] ) ) {
			$out['ignore_cap'] = true;
			if ( empty( $assoc['dry-run'] ) ) {
				\WP_CLI::warning( 'Daily cap of new products ignored for this run (--ignore-cap); the per-run chunk still applies. Logged in Журнал.' );
			}
		}
		if ( isset( $assoc['chunk'] ) ) {
			$n = (int) $assoc['chunk'];
			if ( $n < 1 || $n > NewQueue::MAX_CHUNK ) {
				\WP_CLI::error( '--chunk must be 1..' . NewQueue::MAX_CHUNK . '.' );
			}
			$out['chunk'] = $n;
		}
		return $out;
	}

	/**
	 * `wp vextra protovar queue [--list=<N>] [--format=table|json]` (read-only).
	 *
	 * @param array<int,string>   $args  Positional.
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function queue( array $args, array $assoc ): void {
		unset( $args );
		$list = isset( $assoc['list'] ) ? max( 0, min( 500, (int) $assoc['list'] ) ) : 20;
		$fmt  = isset( $assoc['format'] ) && 'json' === $assoc['format'] ? 'json' : 'table';
		$res  = ( new Sync() )->queue_report();
		if ( is_wp_error( $res ) ) {
			\WP_CLI::error( (string) Redactor::clean( $res->get_error_message() ) );
		}
		$s     = (array) $res['stats'];
		$names = CategoryMapper::names();
		$cats  = [];
		foreach ( (array) $s['all_category'] as $cat => $n ) {
			$cats[] = [
				'category' => (string) $cat,
				'name'     => (string) ( $names[ (int) $cat ] ?? '' ),
				'queued'   => (int) $n,
				'after'    => (int) ( $s['by_category'][ $cat ] ?? 0 ),
			];
		}
		$units = [];
		foreach ( array_slice( (array) $res['queue'], 0, $list ) as $i => $q ) {
			$ids     = (array) $q['ids'];
			$units[] = [
				'n'        => $i + 1,
				'category' => (string) $q['cat'],
				'kind'     => self::KINDS[ (string) $q['kind'] ] ?? (string) $q['kind'],
				'offers'   => implode( ',', array_slice( $ids, 0, 6 ) ) . ( count( $ids ) > 6 ? ',…' : '' ),
				'cost'     => (int) $q['cost'],
				'gate'     => ! empty( $q['gate'] ) ? 'yes' : 'no',
				'text_len' => (int) $q['len'],
				'this_run' => ! empty( $q['take'] ) ? 'yes' : 'no',
			];
		}
		$days = NewQueue::days( (int) $s['total_offers'], (int) $s['cap'] );
		$sum  = [
			'feed_offers'      => (int) $res['feed'],
			'daily_cap'        => (int) $s['cap'],
			'created_today'    => (int) $s['created_today'],
			'remaining_today'  => (int) $s['remaining'],
			'chunk'            => (int) $s['chunk'],
			'this_run'         => (int) $s['take_offers'],
			'queued_offers'    => (int) $s['total_offers'],
			'queued_units'     => (int) $s['total_units'],
			'queued_after_run' => (int) $s['queued_offers'],
			'estimated_days'   => null === $days ? '-' : $days,
		];
		if ( 'json' === $fmt ) {
			$sum['by_category'] = $cats;
			$sum['units']       = $units;
			\WP_CLI::line( (string) Redactor::clean( (string) wp_json_encode( $sum, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) ) );
			return;
		}
		$rows = [];
		foreach ( $sum as $k => $v ) {
			$rows[] = [
				'metric' => $k,
				'value'  => (string) $v,
			];
		}
		\WP_CLI\Utils\format_items( 'table', $rows, [ 'metric', 'value' ] );
		if ( array() !== $cats ) {
			\WP_CLI\Utils\format_items( 'table', $this->redact_rows( $cats ), [ 'category', 'name', 'queued', 'after' ] );
		}
		if ( array() !== $units ) {
			\WP_CLI\Utils\format_items( 'table', $units, [ 'n', 'category', 'kind', 'offers', 'cost', 'gate', 'text_len', 'this_run' ] );
		}
		\WP_CLI::success( 'Read-only: nothing written.' );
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
		$this->run(
			'sync',
			[
				'inline' => true,
				'dry'    => ! empty( $assoc['dry-run'] ),
			] + $this->pace_flags( $assoc )
		);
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
			$g = (array) ( $res['groups'] ?? [] );
			\WP_CLI::log( sprintf( 'Groups (TASK-077): found %d, clean %d (offers %d) -> variable products, doubtful %d, ignored %d, existing parents %d.', (int) ( $g['groups'] ?? 0 ), (int) ( $g['clean'] ?? 0 ), (int) ( $g['grouped'] ?? 0 ), (int) ( $g['doubtful'] ?? 0 ), (int) ( $g['ignored'] ?? 0 ), (int) ( $g['existing'] ?? 0 ) ) );
			\WP_CLI\Utils\format_items( 'table', $rows, [ 'category', 'would_create', 'would_draft', 'would_update', 'unchanged', 'skipped_price', 'skipped_trashed' ] );
			foreach ( (array) $res['drafts'] as $line ) {
				\WP_CLI::log( 'draft: ' . (string) Redactor::clean( (string) $line ) );
			}
			$p = (array) ( $res['pace'] ?? [] );
			\WP_CLI::log( sprintf( 'New offers (TASK-082): would create this run %d (units %d), queued after %d (units %d); daily cap %d, created today %d, chunk %d%s.', (int) ( $p['take_offers'] ?? 0 ), (int) ( $p['take_units'] ?? 0 ), (int) ( $p['queued_offers'] ?? 0 ), (int) ( $p['queued_units'] ?? 0 ), (int) ( $p['cap'] ?? 0 ), (int) ( $p['created_today'] ?? 0 ), (int) ( $p['chunk'] ?? 0 ), ! empty( $p['ignore_cap'] ) ? ', daily cap ignored' : '' ) );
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
		Sync::store_categories( $categories, $cats, $feed->category_parents() );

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
	 * `wp vextra protovar groups [--refresh] [--dry-run] [--all] [--list=<N>]`.
	 *
	 * @param array<int,string>   $args  Positional.
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function groups( array $args, array $assoc ): void {
		unset( $args );
		$list = isset( $assoc['list'] ) ? max( 0, (int) $assoc['list'] ) : 30;
		if ( ! empty( $assoc['refresh'] ) || ! empty( $assoc['all'] ) ) {
			$res = GroupReview::refresh( ! empty( $assoc['dry-run'] ), ! empty( $assoc['all'] ) );
			if ( is_wp_error( $res ) ) {
				\WP_CLI::error( (string) Redactor::clean( $res->get_error_message() ) );
			}
			$stats  = (array) $res['stats'];
			$review = (array) $res['review'];
			$at     = time();
		} else {
			$s      = GroupReview::stored();
			$stats  = (array) $s['stats'];
			$review = (array) $s['groups'];
			$at     = (int) $s['at'];
		}
		\WP_CLI::log( sprintf( 'Updated: %s', $at > 0 ? wp_date( 'Y-m-d H:i', $at ) : '-' ) );
		\WP_CLI::log( sprintf( 'Groups found %d: clean %d (offers %d), doubtful %d (pure duplicates %d), ignored %d, existing parents %d.', (int) ( $stats['groups'] ?? 0 ), (int) ( $stats['clean'] ?? 0 ), (int) ( $stats['grouped'] ?? 0 ), (int) ( $stats['doubtful'] ?? 0 ), (int) ( $stats['pure_dups'] ?? 0 ), (int) ( $stats['ignored'] ?? 0 ), (int) ( $stats['existing'] ?? 0 ) ) );
		$per = [];
		foreach ( $review as $g ) {
			foreach ( (array) $g['reasons'] as $code ) {
				$code         = str_starts_with( (string) $code, 'param:' ) ? (string) $code : Grouper::reason_text( (string) $code );
				$code         = str_starts_with( $code, 'param:' ) ? 'відрізняється: ' . substr( $code, 6 ) : $code;
				$per[ $code ] = ( $per[ $code ] ?? 0 ) + 1;
			}
		}
		arsort( $per );
		$rows = [];
		foreach ( $per as $reason => $n ) {
			$rows[] = [
				'reason' => $reason,
				'groups' => $n,
			];
		}
		if ( array() !== $rows ) {
			\WP_CLI\Utils\format_items( 'table', array_slice( $rows, 0, 40 ), [ 'reason', 'groups' ] );
		}
		$out = [];
		foreach ( array_slice( $review, 0, $list ) as $g ) {
			$out[] = [
				'key'       => substr( (string) $g['key'], 0, 8 ),
				'stem'      => mb_substr( (string) $g['stem'], 0, 60 ),
				'offers'    => (int) $g['n'],
				'state'     => (string) $g['state'],
				'mergeable' => ! empty( $g['mergeable'] ) ? 'yes' : 'no',
				'reasons'   => mb_substr( Grouper::reasons_text( (array) $g['reasons'] ), 0, 80 ),
			];
		}
		if ( array() !== $out ) {
			\WP_CLI\Utils\format_items( 'table', $this->redact_rows( $out ), [ 'key', 'stem', 'offers', 'state', 'mergeable', 'reasons' ] );
		}
		\WP_CLI::success( ! empty( $assoc['dry-run'] ) || ! empty( $assoc['all'] ) ? 'Dry run: nothing stored.' : 'Done.' );
	}

	/**
	 * `wp vextra protovar group-merge [--dry-run] [--existing]`.
	 *
	 * @param array<int,string>   $args  Positional.
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function group_merge( array $args, array $assoc ): void {
		unset( $args );
		$dry = ! empty( $assoc['dry-run'] );
		$res = GroupReview::merge_existing( $dry, ! empty( $assoc['existing'] ) );
		if ( is_wp_error( $res ) ) {
			\WP_CLI::error( (string) Redactor::clean( $res->get_error_message() ) );
		}
		$rows = [];
		foreach ( (array) $res['groups'] as $g ) {
			$rows[] = [
				'key'        => substr( (string) $g['key'], 0, 8 ),
				'stem'       => mb_substr( (string) $g['stem'], 0, 60 ),
				'offers'     => $g['offers'],
				'variations' => $g['units'],
				'merge_ids'  => $g['simple'],
				'redirects'  => $g['redirects'],
			];
		}
		if ( array() !== $rows ) {
			\WP_CLI\Utils\format_items( 'table', $this->redact_rows( $rows ), [ 'key', 'stem', 'offers', 'variations', 'merge_ids', 'redirects' ] );
		}
		$t = (array) $res['totals'];
		\WP_CLI::log( sprintf( 'Groups to merge %d, simple products to merge (UA) %d, 301 redirects (UA+RU) %d.', (int) $t['groups'], (int) $t['merged'], (int) $t['redirects'] ) );
		if ( $dry ) {
			\WP_CLI::success( 'Dry run: nothing written.' );
			return;
		}
		if ( isset( $res['dump'] ) ) {
			\WP_CLI::log( 'DB dump: ' . (string) $res['dump'] );
		}
		foreach ( (array) ( $res['done'] ?? [] ) as $k => $n ) {
			\WP_CLI::log( sprintf( '%s: %d', (string) $k, (int) $n ) );
		}
		\WP_CLI::success( 'Done.' );
	}

	/**
	 * `wp vextra protovar group-retarget <parent id>`.
	 *
	 * @param array<int,string>   $args  Positional.
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function group_retarget( array $args, array $assoc ): void {
		unset( $assoc );
		$id = absint( $args[0] ?? 0 );
		if ( $id <= 1 || 'product' !== get_post_type( $id ) ) {
			\WP_CLI::error( 'Parent product id required.' );
		}
		\WP_CLI::success( sprintf( 'Redirects re-pointed / confirmed: %d.', ( new Merger() )->retarget( $id ) ) );
	}

	/**
	 * `wp vextra protovar reslug [--dry-run]`.
	 *
	 * @param array<int,string>   $args  Positional.
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function reslug( array $args, array $assoc ): void {
		unset( $args );
		$dry = ! empty( $assoc['dry-run'] );
		$res = ( new Reslug() )->run( $dry );
		if ( is_wp_error( $res ) ) {
			\WP_CLI::error( (string) Redactor::clean( $res->get_error_message() ) );
		}
		$rows = [];
		foreach ( (array) $res['rows'] as $r ) {
			if ( 'ok' === $r['status'] ) {
				continue;
			}
			$rows[] = [
				'id'     => $r['id'],
				'lang'   => $r['lang'],
				'type'   => $r['type'],
				'status' => $r['status'],
				'old'    => $r['old'],
				'new'    => $r['new'],
				'step'   => $r['step'],
			];
		}
		if ( array() !== $rows ) {
			\WP_CLI\Utils\format_items( 'table', $rows, [ 'id', 'lang', 'type', 'status', 'old', 'new', 'step' ] );
		}
		$c = (array) $res['counts'];
		\WP_CLI::log( sprintf( 'Products %d: changed %d, already fine %d, skipped (slug edited by hand) %d, failed %d, with vendorCode / offer id step %d.', (int) $c['total'], (int) $c['changed'], (int) $c['ok'], (int) $c['manual'], (int) $c['failed'], (int) $c['ugly'] ) );
		if ( isset( $res['dump'] ) ) {
			\WP_CLI::log( 'DB dump: ' . wp_basename( (string) $res['dump'] ) );
		}
		if ( $dry ) {
			\WP_CLI::success( 'Dry run: nothing written.' );
			return;
		}
		if ( (int) $c['failed'] > 0 ) {
			\WP_CLI::warning( 'Some products failed (see Журнал).' );
		}
		\WP_CLI::success( 'Done.' );
	}

	/**
	 * `wp vextra protovar dups <list|notdup|apply|undo|swap> ...` (TASK-085).
	 *
	 * @param array<int,string>   $args  Positional.
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function dups( array $args, array $assoc ): void {
		$sub = (string) ( $args[0] ?? 'list' );
		switch ( $sub ) {
			case 'list':
				$this->dups_list( $assoc );
				return;
			case 'notdup':
				$a = absint( $args[1] ?? 0 );
				$b = absint( $args[2] ?? 0 );
				foreach ( [ $a, $b ] as $id ) {
					if ( $id <= 1 || ! str_starts_with( (string) get_post_meta( $id, ProductBuilder::META_ID, true ), ProductBuilder::PARTNER . ':' ) ) {
						\WP_CLI::error( sprintf( 'Product #%d is not a UA Protovar product.', $id ) );
					}
				}
				if ( $a === $b ) {
					\WP_CLI::error( 'Two different product ids required.' );
				}
				$n = DupReview::set_notdup( [ DupFinder::pair( $a, $b ) ], empty( $assoc['remove'] ) );
				\WP_CLI::success( sprintf( '%s: %d pair(s) changed. Run `dups list --refresh` to rebuild the sets.', empty( $assoc['remove'] ) ? 'Not duplicates' : 'Removed from not-duplicates', $n ) );
				return;
			case 'apply':
				$this->dups_apply( $assoc );
				return;
			case 'undo':
				$res = ( new DupApplier() )->undo( absint( $args[1] ?? 0 ), 'wp-cli', ! empty( $assoc['dry-run'] ) );
				if ( is_wp_error( $res ) ) {
					\WP_CLI::error( $res->get_error_message() );
				}
				foreach ( (array) $res['items'] as $it ) {
					\WP_CLI::log( sprintf( '#%d: slug -> %s, remove 301 from /%s/', (int) $it['id'], (string) $it['slug'], (string) $it['from'] ) );
				}
				\WP_CLI::success( ! empty( $res['dry'] ) ? 'Dry run: nothing written.' : sprintf( 'Undone: status %s, redirects removed %d.', (string) $res['status'], (int) $res['removed'] ) );
				return;
			case 'swap':
				$res = ( new DupApplier() )->swap( absint( $args[1] ?? 0 ), absint( $args[2] ?? 0 ), 'wp-cli', ! empty( $assoc['dry-run'] ) );
				if ( is_wp_error( $res ) ) {
					\WP_CLI::error( $res->get_error_message() );
				}
				\WP_CLI::success( ! empty( $res['dry'] ) ? sprintf( 'Dry run: #%d would become the winner, #%d + %d other loser(s) 301 to it. Nothing written.', (int) $res['new'], (int) $res['old'], count( (array) $res['others'] ) ) : sprintf( 'Swapped: winner #%d, other losers re-pointed %d.', (int) $res['new'], (int) $res['moved'] ) );
				return;
		}
		\WP_CLI::error( 'Unknown subcommand. Use: list, notdup, apply, undo, swap.' );
	}

	/**
	 * `dups apply`: one stored set (`--set`, optional `--winner`) or the suggestions of every stored set of a tier (`--tier`, default exact;
	 * gate-warning and too-big sets skipped). Without `--yes` = dry run.
	 *
	 * @param array<string,mixed> $assoc Flags.
	 */
	private function dups_apply( array $assoc ): void {
		$dry  = empty( $assoc['yes'] ) || ! empty( $assoc['dry-run'] );
		$app  = new DupApplier();
		$sets = DupReview::stored()['sets'];
		$todo = [];
		if ( isset( $assoc['set'] ) ) {
			$key = (string) $assoc['set'];
			if ( ! isset( $sets[ $key ] ) ) {
				foreach ( array_keys( $sets ) as $k ) {
					if ( strlen( $key ) >= 8 && str_starts_with( (string) $k, $key ) ) {
						$key = (string) $k; // Short key (8+ chars) as printed by `dups list`.
						break;
					}
				}
			}
			if ( ! isset( $sets[ $key ] ) ) {
				\WP_CLI::error( 'Unknown set key (run `dups list --refresh`).' );
			}
			$todo[ $key ] = isset( $assoc['winner'] ) ? absint( $assoc['winner'] ) : (int) $sets[ $key ]['suggested'];
		} else {
			$tier  = in_array( (string) ( $assoc['tier'] ?? 'exact' ), DupFinder::TIERS, true ) ? (string) ( $assoc['tier'] ?? 'exact' ) : 'exact';
			$limit = isset( $assoc['limit'] ) ? max( 1, (int) $assoc['limit'] ) : 50;
			foreach ( $sets as $k => $s ) {
				if ( $tier === $s['tier'] && empty( $s['big'] ) && empty( $s['gate_warn'] ) && count( $todo ) < $limit ) {
					$todo[ (string) $k ] = (int) $s['suggested'];
				}
			}
		}
		if ( array() === $todo ) {
			\WP_CLI::success( 'Nothing to apply.' );
			return;
		}
		if ( ! $dry ) {
			if ( ! $app->redirections_ok() ) {
				\WP_CLI::error( 'Rank Math Redirections is off: refused, nothing changed.' );
			}
			$dump = Sync::dump( DupApplier::DUMP_LABEL );
			if ( is_wp_error( $dump ) ) {
				\WP_CLI::error( 'DB dump failed: ' . $dump->get_error_message() );
			}
			\WP_CLI::log( 'DB dump: ' . wp_basename( (string) $dump ) );
		}
		$rows = [];
		$ok   = 0;
		$bad  = 0;
		foreach ( $todo as $key => $winner ) {
			$res = $app->apply_set( (string) $key, (int) $winner, 'wp-cli', $dry );
			if ( is_wp_error( $res ) ) {
				++$bad;
				\WP_CLI::warning( sprintf( 'Set %s: %s', substr( (string) $key, 0, 8 ), $res->get_error_message() ) );
				continue;
			}
			++$ok;
			foreach ( (array) $res['items'] as $it ) {
				$rows[] = [
					'set'    => substr( (string) $key, 0, 8 ),
					'loser'  => (int) $it['ua'],
					'ru'     => (int) $it['ru'],
					'action' => 'publish -> draft, slug -dup-' . (int) $it['ua'],
					'ua_301' => '/' . $it['ua_from'] . '/ -> /' . $it['ua_to'] . '/',
					'ru_301' => '' !== (string) $it['ru_from'] ? '/' . $it['ru_from'] . '/ -> /' . $it['ru_to'] . '/' : '-',
					'winner' => (int) $winner,
				];
			}
		}
		if ( array() !== $rows ) {
			\WP_CLI\Utils\format_items( 'table', $rows, [ 'set', 'winner', 'loser', 'ru', 'action', 'ua_301', 'ru_301' ] );
		}
		\WP_CLI::success( sprintf( '%s sets %d, refused %d.', $dry ? 'Dry run (add --yes to apply): nothing written;' : 'Applied:', $ok, $bad ) );
	}

	/**
	 * `dups list`.
	 *
	 * @param array<string,mixed> $assoc Flags.
	 */
	private function dups_list( array $assoc ): void {
		$scope = in_array( (string) ( $assoc['scope'] ?? 'groups' ), DupFinder::SCOPES, true ) ? (string) ( $assoc['scope'] ?? 'groups' ) : 'groups';
		$tier  = in_array( (string) ( $assoc['tier'] ?? '' ), DupFinder::TIERS, true ) ? (string) $assoc['tier'] : '';
		$limit = isset( $assoc['limit'] ) ? max( 1, (int) $assoc['limit'] ) : 50;
		$json  = 'json' === ( $assoc['format'] ?? 'table' );
		$data  = ! empty( $assoc['refresh'] ) || 'all' === $scope ? DupReview::refresh( $scope, 'groups' === $scope ) : DupReview::stored();
		$sets  = array_filter( (array) $data['sets'], static fn( array $s ): bool => '' === $tier || $tier === $s['tier'] );
		$sets  = array_slice( $sets, 0, $limit, true );
		if ( $json ) {
			$out = [
				'at'    => (int) $data['at'],
				'scope' => $scope,
				'stats' => $data['stats'],
				'sets'  => array_values( $sets ),
			];
			\WP_CLI::line( (string) wp_json_encode( Redactor::clean( $out ), JSON_UNESCAPED_UNICODE ) );
			return;
		}
		$st = (array) $data['stats'];
		\WP_CLI::log( sprintf( 'Updated: %s, scope %s. Candidates %d, sets %d (exact %d, likely %d, too big %d), would leave the catalog %d.', (int) $data['at'] > 0 ? wp_date( 'Y-m-d H:i', (int) $data['at'] ) : '-', $scope, (int) ( $st['candidates'] ?? 0 ), (int) ( $st['sets'] ?? 0 ), (int) ( $st['exact'] ?? 0 ), (int) ( $st['likely'] ?? 0 ), (int) ( $st['big'] ?? 0 ), (int) ( $st['losers'] ?? 0 ) ) );
		$rows = [];
		foreach ( $sets as $s ) {
			foreach ( (array) $s['members'] as $m ) {
				$rows[] = [
					'set'      => substr( (string) $s['key'], 0, 8 ),
					'tier'     => (string) $s['tier'] . ( ! empty( $s['big'] ) ? ' (big)' : '' ),
					'id'       => (int) $m['id'],
					'offer'    => (string) $m['offer'],
					'win'      => (int) $m['id'] === (int) $s['suggested'] ? '*' : '',
					'name'     => mb_substr( (string) $m['name'], 0, 50 ),
					'price'    => (float) $m['price'],
					'stock'    => (string) $m['stock'],
					'pictures' => (int) $m['pics'] . ' (' . (int) $m['shared'] . ' shared)',
					'text'     => '~' . (int) $m['text'],
					'gate'     => (int) $m['idx'],
					'diff'     => mb_substr( implode( ', ', (array) $s['diff'] ), 0, 40 ),
				];
			}
		}
		if ( array() !== $rows ) {
			\WP_CLI\Utils\format_items( 'table', $this->redact_rows( $rows ), [ 'set', 'tier', 'id', 'offer', 'win', 'name', 'price', 'stock', 'pictures', 'text', 'gate', 'diff' ] );
		}
		\WP_CLI::success( 'all' === $scope ? 'Scope all: report only, nothing stored.' : ( ! empty( $assoc['refresh'] ) ? 'Refreshed and stored.' : 'Stored list.' ) );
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

	/**
	 * `wp vextra protovar text-state [--dry-run]`.
	 *
	 * @param array<int,string>    $args  Positional.
	 * @param array<string,string> $assoc Flags.
	 */
	public function text_state( array $args, array $assoc ): void {
		unset( $args );
		global $wpdb;
		$dry = ! empty( $assoc['dry-run'] );
		$pll = Plugin::instance()->integration( 'polylang' );
		$pll = $pll instanceof Polylang && $pll->is_ready() ? $pll : null;
		$rm  = Plugin::instance()->integration( 'rankmath' );
		$rm  = $rm instanceof RankMath ? $rm : null;
		if ( ! $dry ) {
			$d = Sync::dump( 'protovar-text' );
			if ( is_wp_error( $d ) ) {
				\WP_CLI::error( 'DB dump failed, nothing changed: ' . (string) Redactor::clean( $d->get_error_message() ) );
			}
			\WP_CLI::log( 'DB dump: ' . wp_basename( $d ) );
		}
		$counts = [
			'rows'    => 0,
			'changed' => 0,
		];
		$matrix = [];
		$last   = 0;
		do {
			$ids = array_map(
				'intval',
				(array) $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->prepare(
						"SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = %s
						WHERE p.post_type = 'product' AND p.post_status <> 'trash' AND p.ID > %d ORDER BY p.ID ASC LIMIT 200",
						ProductBuilder::META_PARTNER,
						ProductBuilder::PARTNER,
						$last
					)
				)
			);
			foreach ( $ids as $id ) {
				$last = $id;
				$p    = wc_get_product( $id );
				if ( ! $p instanceof \WC_Product ) {
					continue;
				}
				++$counts['rows'];
				$text    = (string) $p->get_description( 'edit' );
				$meta    = false;
				$source  = (string) $p->get_meta( ProductBuilder::META_SOURCE, true );
				$state   = in_array( $source, TextState::SOURCES, true ) ? $source : 'feed';
				$thin_on = '' !== (string) $p->get_meta( ProductBuilder::META_THIN, true );
				if ( $source !== $state ) {
					$p->update_meta_data( ProductBuilder::META_SOURCE, $state );
					$meta = true;
				}
				if ( '' === (string) $p->get_meta( TextState::META_FEED_HASH, true ) ) {
					$p->update_meta_data( TextState::META_FEED_HASH, TextState::fingerprint( $text ) );
					$meta = true;
				}
				if ( TextState::thin( $text ) !== $thin_on ) {
					TextState::write_thin( $p, $text );
					$meta = true;
				}
				$old = (string) get_post_meta( $id, ProductIndexGate::META, true );
				if ( $dry ) {
					$res = ProductIndexGate::compute( $id, $p );
				} else {
					if ( $meta ) {
						$p->save_meta_data();
					}
					$res = (bool) ProductIndexGate::refresh( $id, wc_get_product( $id ) );
				}
				if ( $meta || $old !== ( $res ? '1' : '0' ) ) {
					++$counts['changed'];
				}
				$lang                     = null !== $pll ? $pll->post_language( $id ) : '';
				$key                      = ( '' !== $lang && null !== $pll && $lang !== $pll->default_language() ? 'RU' : 'UA' ) . ' ' . ( $p->is_type( 'variable' ) ? 'variable' : 'simple' );
				$matrix[ $key ][ $state ] = ( $matrix[ $key ][ $state ] ?? 0 ) + 1;
				$matrix[ $key ][ $res ? 'idx:yes' : 'idx:no' ] = ( $matrix[ $key ][ $res ? 'idx:yes' : 'idx:no' ] ?? 0 ) + 1;
			}
			wp_cache_flush_runtime();
		} while ( array() !== $ids );
		ksort( $matrix );
		foreach ( $matrix as $key => $row ) {
			ksort( $row );
			\WP_CLI::log( sprintf( '%-12s %s', $key, (string) wp_json_encode( $row ) ) );
		}
		\WP_CLI::log( sprintf( 'Products %d, %s %d.', $counts['rows'], $dry ? 'would change' : 'changed', $counts['changed'] ) );
		$bf = TextsCli::backfill( $dry ); // TASK-083: plain feed text of unedited feed products (overlap check), offline.
		\WP_CLI::log( sprintf( '_vx_feed_text: %s %d.', $dry ? 'would fill' : 'filled', $bf['changed'] ) );
		if ( $dry ) {
			\WP_CLI::success( 'Dry run: nothing written.' );
			return;
		}
		if ( null !== $rm ) {
			$rm->invalidate_sitemap( 'product' );
		}
		EventLog::add( 'info', 'import', sprintf( 'Стани текстів товарів: оброблено %d, змінено %d.', $counts['rows'], $counts['changed'] ) );
		\WP_CLI::success( 'Done.' );
	}
}
