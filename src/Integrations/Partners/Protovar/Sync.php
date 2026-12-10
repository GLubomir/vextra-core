<?php
/**
 * Protovar import + 2-hourly sync pipeline (TASK-072, ADR-009 section 6). Action Scheduler, group `vextra-protovar`.
 *
 * Actions: `vextra_pv_feed_sync` (recurring every 2 h; "Оновити зараз" enqueues it once with arg `manual`), `vextra_pv_import`
 * (admin button; DB dump `protovar-import` before the first write, abort when the dump fails) and `vextra_pv_sync_batch`
 * (self-rescheduling, 50 offers per action). One run at a time: option lock `vextra_pv_sync_lock` (stale after 30 min without a
 * heartbeat). The start step streams both feeds once, keeps only offers of mapped categories (import ON, partner name unchanged) and
 * already-imported ids, and writes them to a private run file (0600, deleted at the end); batches read that file. Offers missing from a
 * complete feed are set out of stock (never deleted). Stats: option `vextra_pv_sync_stats`. CLI runs the same steps inline.
 * TASK-082: NEW offers are paced by NewQueue (daily cap + per-run chunk, deterministic order); updates are never limited. One product
 * sitemap invalidation per run that created something.
 *
 * @package Vextra\Core
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- reads OfferDto properties.

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Backup\Dumper;
use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\RankMath\RankMath;
use Vextra\Core\Plugin;
use Vextra\Core\Pricing\Rules;

final class Sync {

	public const HOOK        = 'vextra_pv_feed_sync';
	public const IMPORT_HOOK = 'vextra_pv_import';
	public const BATCH_HOOK  = 'vextra_pv_sync_batch';
	public const GROUP       = EventLog::GROUP;
	public const LOCK        = 'vextra_pv_sync_lock';
	public const RUN         = 'vextra_pv_sync_run';
	public const STATS       = 'vextra_pv_sync_stats';
	public const CATS        = 'vextra_pv_feed_categories';
	public const INTERVAL    = 2 * HOUR_IN_SECONDS;
	public const STALE       = 30 * MINUTE_IN_SECONDS;
	public const BATCH       = 50;
	public const KEEP_DUMPS  = 5;
	public const DAILY_CAP   = 500; // TASK-082: new offers per site day (option `vextra_pv_daily_cap`, filter `vextra/protovar/daily_cap`).
	public const NEW_PER_RUN = 50; // TASK-082: new offers per run (filter `vextra/protovar/new_per_run`, CLI `--chunk`).

	private const COUNTERS = [ 'created', 'created_draft', 'updated', 'unchanged', 'skipped_price', 'skipped_unmapped', 'skipped_trashed', 'error', 'missing', 'would_create', 'would_draft', 'would_update', 'grouped', 'variations', 'merged', 'group_error' ];

	/**
	 * Importer (lazy).
	 *
	 * @var Importer|null
	 */
	private ?Importer $importer = null;

	public function register(): void {
		add_action( self::HOOK, [ $this, 'on_sync' ], 10, 1 );
		add_action( self::IMPORT_HOOK, [ $this, 'on_import' ] );
		add_action( self::BATCH_HOOK, [ $this, 'on_batch' ], 10, 2 );
		( new GroupReview() )->register(); // TASK-077: «Можливі групи» refresh job.
		( new VariableBuilder() )->register(); // TASK-077: RU twin variation follows a UA variation save.
		( new Merger() )->register(); // TASK-077: merged redirects follow a parent slug change.
		( new DupReview() )->register(); // TASK-085: «Дублікати» refresh job.
		( new DupApplier() )->register(); // TASK-085: loser 301s follow a winner / parent slug change.
		// After `init` (taxonomies registered) and only in admin / cron / CLI: no Action Scheduler query on front-end requests.
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			add_action( 'init', [ self::class, 'ensure_scheduled' ], 30 );
		}
	}

	/**
	 * One recurring sync (2 h) while the feed is configured and something is mapped for import.
	 */
	public static function ensure_scheduled(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) || ! did_action( 'action_scheduler_init' ) ) {
			return;
		}
		$active = ( new Feed() )->is_configured() && array() !== CategoryMap::importable();
		$has    = as_has_scheduled_action( self::HOOK, [], self::GROUP );
		if ( $active && ! $has ) {
			as_schedule_recurring_action( time() + 10 * MINUTE_IN_SECONDS, self::INTERVAL, self::HOOK, [], self::GROUP, true );
		} elseif ( ! $active && $has && function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, [], self::GROUP );
		}
	}

	/**
	 * "Оновити зараз": one queued manual run at most; refused while a run holds the lock.
	 *
	 * @return string queued|busy|already|unavailable
	 */
	public static function enqueue_now(): string {
		return self::enqueue( self::HOOK, [ 'manual' ] );
	}

	/**
	 * Admin "Імпортувати".
	 *
	 * @return string queued|busy|already|unavailable
	 */
	public static function enqueue_import(): string {
		return self::enqueue( self::IMPORT_HOOK, [] );
	}

	/**
	 * Enqueue an async action unless a run is active or the same action is already pending.
	 *
	 * @param string            $hook Hook.
	 * @param array<int,string> $args Args.
	 */
	private static function enqueue( string $hook, array $args ): string {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return 'unavailable';
		}
		if ( self::locked() ) {
			return 'busy';
		}
		if ( as_has_scheduled_action( $hook, $args, self::GROUP ) || as_has_scheduled_action( self::BATCH_HOOK, null, self::GROUP ) ) {
			return 'already';
		}
		as_enqueue_async_action( $hook, $args, self::GROUP, true );
		return 'queued';
	}

	/**
	 * Is a run holding a fresh lock.
	 */
	public static function locked(): bool {
		$lock = get_option( self::LOCK );
		return is_array( $lock ) && (int) ( $lock['at'] ?? 0 ) > time() - self::STALE;
	}

	/**
	 * AS: scheduled / manual sync.
	 *
	 * @param mixed $trigger `manual` for "Оновити зараз".
	 */
	public function on_sync( $trigger = '' ): void {
		$this->start( 'sync', [ 'trigger' => is_string( $trigger ) ? sanitize_key( $trigger ) : '' ] );
	}

	/**
	 * AS: admin import.
	 */
	public function on_import(): void {
		$this->start( 'import', [] );
	}

	/**
	 * AS: one batch.
	 *
	 * @param mixed $run    Run id.
	 * @param mixed $offset Offset.
	 */
	public function on_batch( $run = '', $offset = 0 ): void {
		$next = $this->batch( (string) $run, (int) $offset );
		if ( null !== $next && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::BATCH_HOOK, [ (string) $run, $next ], self::GROUP );
		}
	}

	/**
	 * Read the feed once: rows of mapped categories (import ON, partner name unchanged) + already-imported offers (simple products and
	 * variations), missing simple products / parents of a complete feed, offer -> parent group key. Options: limit, category, all
	 * (every offer, report only), skip_missing, quiet (read-only report: no stored feed categories, no renumbering log rows).
	 *
	 * @param array<string,mixed> $opts Options.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function collect( array $opts ): array|\WP_Error {
		$feed = ( new Feed() )->quiet( ! empty( $opts['quiet'] ) );
		if ( ! $feed->is_configured() ) {
			return new \WP_Error( 'vx_pv_feed_not_configured', 'Фіди не задані.' );
		}
		$limit  = max( 0, (int) ( $opts['limit'] ?? 0 ) );
		$only   = isset( $opts['category'] ) ? (string) $opts['category'] : '';
		$all    = ! empty( $opts['all'] );
		$quiet  = ! empty( $opts['quiet'] );
		$map    = CategoryMap::all();
		$terms  = CategoryMap::importable();
		$terms  = '' !== $only ? ( isset( $terms[ $only ] ) ? [ $only => $terms[ $only ] ] : [] ) : $terms;
		$index  = $this->importer()->index( true );
		$vindex = VariableBuilder::index();
		$rows   = [];
		$seen   = [];
		$check  = [];
		$total  = 0;
		foreach ( $feed->offers() as $o ) {
			++$total;
			$seen[ $o->id ] = true;
			$cat            = $o->categoryId;
			$term           = 0;
			if ( isset( $terms[ $cat ] ) ) {
				if ( ! isset( $check[ $cat ] ) ) {
					$check[ $cat ] = $this->name_ok( $cat, (string) ( $map[ $cat ]['name'] ?? '' ), $feed, ! $quiet );
				}
				$term = $check[ $cat ] ? $terms[ $cat ] : 0;
			}
			if ( '' !== $only && $cat !== $only ) {
				continue;
			}
			if ( ! $all && $term <= 0 && ! isset( $index[ $o->id ] ) && ! isset( $vindex[ $o->id ] ) ) {
				continue;
			}
			if ( $limit > 0 && count( $rows ) >= $limit ) {
				continue;
			}
			$rows[] = [ self::offer_to_array( $o ), $term ];
		}
		if ( null !== $feed->error() ) {
			return $feed->error();
		}
		if ( ! $quiet ) {
			$this->save_categories( $feed );
		}

		$partial = $limit > 0 || '' !== $only || ! empty( $opts['skip_missing'] ) || 0 === $total;
		$missing = [];
		$gone    = [];
		if ( ! $partial ) {
			foreach ( $index as $offer => $row ) {
				if ( ! isset( $seen[ (string) $offer ] ) && 'trash' !== $row[1] ) {
					$missing[] = $row[0];
				}
			}
			$alive = [];
			foreach ( $vindex as $offer => $row ) {
				if ( isset( $seen[ (string) $offer ] ) ) {
					$alive[ $row[1] ] = true;
				}
			}
			foreach ( $vindex as $row ) {
				if ( ! isset( $alive[ $row[1] ] ) ) {
					$gone[ $row[1] ] = $row[1];
				}
			}
		}
		$offer_parent = [];
		foreach ( $vindex as $offer => $row ) {
			if ( Grouper::valid_key( $row[2] ) ) {
				$offer_parent[ (string) $offer ] = $row[2];
			}
		}
		return [
			'rows'         => $rows,
			'total'        => $total,
			'partial'      => $partial,
			'missing'      => $missing,
			'gone_parents' => array_values( $gone ),
			'offer_parent' => $offer_parent,
			'vindex'       => $vindex,
		];
	}

	/**
	 * Start a run. Options: dry (bool), limit (int), category (partner id), inline (bool: CLI loops the batches itself),
	 * trigger (string), skip_missing (bool); WP-CLI only (ignored elsewhere, never read from AS args / REST / POST): ignore_cap (bool,
	 * skips the daily cap, the per-run chunk stays), chunk (int 1..500, per-run chunk of this run).
	 * Offers are grouped (TASK-077) BEFORE batching: a group unit (new / existing variable parent) is never split across batches.
	 * New units are then paced (TASK-082, NewQueue): at most min( chunk, cap - created today ) new offers per run, the rest waits.
	 *
	 * @param string              $mode import|sync.
	 * @param array<string,mixed> $opts Options.
	 * @return array<string,mixed>|\WP_Error Summary (inline / dry) or the queued run.
	 */
	public function start( string $mode, array $opts ): array|\WP_Error {
		$mode   = 'import' === $mode ? 'import' : 'sync';
		$dry    = ! empty( $opts['dry'] );
		$inline = ! empty( $opts['inline'] ) || $dry;
		$t0     = microtime( true );

		if ( ! ( new Feed() )->is_configured() ) {
			return new \WP_Error( 'vx_pv_feed_not_configured', 'Фіди не задані.' );
		}

		$run = '';
		if ( ! $dry ) {
			$run = wp_generate_password( 12, false );
			if ( ! $this->lock( $run ) ) {
				return new \WP_Error( 'vx_pv_locked', 'Інший запуск ще триває.' );
			}
			$created = $this->importer()->builder()->ensure_attributes();
			if ( array() !== $created ) {
				$this->unlock();
				if ( ! $inline && function_exists( 'as_schedule_single_action' ) ) {
					as_schedule_single_action( time() + MINUTE_IN_SECONDS, 'import' === $mode ? self::IMPORT_HOOK : self::HOOK, 'import' === $mode ? [] : [ 'manual' ], self::GROUP );
				}
				return new \WP_Error( 'vx_pv_attributes_created', 'Створено атрибути (' . implode( ', ', $created ) . '); запуск повториться (CLI: запустіть команду ще раз).' );
			}
		}

		$c = $this->collect( $opts );
		if ( is_wp_error( $c ) ) {
			if ( ! $dry ) {
				$this->unlock();
				$this->save_stats( $mode, [ 'status' => 'error' ], $c->get_error_message(), $t0 );
			}
			return $c;
		}
		$rows   = (array) $c['rows'];
		$offers = [];
		foreach ( $rows as $i => $row ) {
			$offers[ $i ] = self::offer_from_array( (array) $row[0] );
		}
		$parents = VariableBuilder::parents();
		$plan    = Grouper::plan( $offers, (array) $c['offer_parent'], $parents, GroupReview::decisions() );

		if ( ! $dry && ! $c['partial'] ) {
			GroupReview::store( $plan['review'], $plan['stats'], GroupReview::offers_by_key( $offers, $plan['review'] ) ); // Whole feed, before the pace trim.
		}
		// TASK-082: new units beyond the daily cap / per-run chunk wait for a later run; updates pass through untouched.
		$pace                     = $this->pace( $rows, $plan, $c, $offers, $parents, $opts );
		[ $rows, $plan['units'] ] = NewQueue::compact( $rows, $pace['units'] );
		unset( $offers );

		if ( $dry ) {
			return $this->dry( $rows, (int) $c['total'], $plan ) + [ 'pace' => $pace['stats'] ];
		}

		if ( 'import' === $mode ) {
			$dump = self::dump( 'protovar-import' );
			if ( is_wp_error( $dump ) ) {
				$this->unlock();
				$msg = 'Імпорт скасовано: не вдалося зробити резервну копію БД (' . $dump->get_error_message() . ').';
				EventLog::add( 'error', 'import', $msg );
				$this->save_stats( $mode, [ 'status' => 'error' ], $msg, $t0 );
				return new \WP_Error( 'vx_pv_dump_failed', $msg );
			}
			update_option( Merger::DUMP_OPTION, time(), false ); // The import dump also covers the first group merge.
			EventLog::add( 'info', 'import', 'Резервну копію БД створено перед імпортом: ' . wp_basename( (string) $dump ) . '.' );
		}

		if ( ! empty( $pace['stats']['ignore_cap'] ) ) {
			EventLog::add( 'warning', $mode, 'Денний ліміт нових товарів пропущено для цього запуску (--ignore-cap, користувач wp-cli); ліміт за запуск діє.' );
		}

		$file = $this->run_file( $run );
		if ( is_wp_error( $file ) || ! $this->write_run( $file, $rows, (array) $c['missing'], $plan['units'], (array) $c['gone_parents'], ! $c['partial'] ) ) {
			$this->unlock();
			return new \WP_Error( 'vx_pv_run_file', 'Не вдалося записати файл запуску.' );
		}
		update_option(
			self::RUN,
			array_fill_keys( self::COUNTERS, 0 ) + [
				'run'     => $run,
				'mode'    => $mode,
				'trigger' => (string) ( $opts['trigger'] ?? '' ),
				'total'   => count( $rows ),
				'missing' => 0,
				'feed'    => (int) $c['total'],
				'started' => time(),
				'dl'      => 0,
				'queued'  => (int) $pace['stats']['queued_offers'],
				'whole'   => $c['partial'] ? 0 : 1, // TASK-085: a complete run refreshes «Дублікати» at the end.
			],
			false
		);
		if ( (int) ( $opts['limit'] ?? 0 ) <= 0 && '' === (string) ( $opts['category'] ?? '' ) ) {
			NewQueue::save_snapshot( $pace['stats'] ); // Admin «У черзі»: only runs that saw every import-ON category.
		}

		if ( ! $inline ) {
			as_enqueue_async_action( self::BATCH_HOOK, [ $run, 0 ], self::GROUP );
			return [ 'run' => $run ];
		}
		$offset = 0;
		while ( null !== $offset ) {
			$offset = $this->batch( $run, $offset );
			if ( isset( $opts['tick'] ) && is_callable( $opts['tick'] ) ) {
				call_user_func( $opts['tick'], (array) get_option( self::RUN, [] ) );
			}
		}
		$stats = get_option( self::STATS, [] );
		return is_array( $stats ) ? (array) ( $stats['last'] ?? [] ) : [];
	}

	/**
	 * Pace the new units of a plan (TASK-082). `ignore_cap` / `chunk` are honoured only under WP-CLI.
	 *
	 * @param array<int,array{0:array<int,mixed>,1:int}> $rows    Rows.
	 * @param array<string,mixed>                        $plan    Grouper::plan().
	 * @param array<string,mixed>                        $c       collect().
	 * @param array<int,OfferDto>                        $offers  Row index => offer.
	 * @param array<string,int>                          $parents VariableBuilder::parents().
	 * @param array<string,mixed>                        $opts    Run options.
	 * @return array{units:array<int,array<string,mixed>>,queue:array<int,array<string,mixed>>,stats:array<string,mixed>}
	 */
	private function pace( array $rows, array $plan, array $c, array $offers, array $parents, array $opts ): array {
		$cli    = defined( 'WP_CLI' ) && WP_CLI;
		$replan = static function ( array $idx ) use ( $offers, $c, $parents ): array {
			$sub = array_intersect_key( $offers, array_flip( $idx ) );
			return (array) Grouper::plan( $sub, (array) $c['offer_parent'], $parents, GroupReview::decisions() )['units'];
		};
		return NewQueue::select(
			$rows,
			(array) $plan['units'],
			$this->importer()->index(),
			(array) ( $c['vindex'] ?? [] ),
			array_map( 'strval', array_keys( CategoryMap::importable() ) ),
			[
				'cap'        => NewQueue::cap(),
				'created'    => NewQueue::created_today(),
				'chunk'      => NewQueue::chunk( $cli ? max( 0, (int) ( $opts['chunk'] ?? 0 ) ) : 0 ),
				'ignore_cap' => $cli && ! empty( $opts['ignore_cap'] ),
			],
			$replan
		);
	}

	/**
	 * Read-only queue report (CLI `queue`): feed read once, no lock, no dump, no option / meta / post writes.
	 *
	 * @return array{stats:array<string,mixed>,queue:array<int,array<string,mixed>>,feed:int}|\WP_Error
	 */
	public function queue_report(): array|\WP_Error {
		$c = $this->collect( [ 'quiet' => true ] );
		if ( is_wp_error( $c ) ) {
			return $c;
		}
		$rows   = (array) $c['rows'];
		$offers = [];
		foreach ( $rows as $i => $row ) {
			$offers[ $i ] = self::offer_from_array( (array) $row[0] );
		}
		$parents = VariableBuilder::parents();
		$plan    = Grouper::plan( $offers, (array) $c['offer_parent'], $parents, GroupReview::decisions() );
		$pace    = $this->pace( $rows, $plan, $c, $offers, $parents, [] );
		return [
			'stats' => $pace['stats'],
			'queue' => $pace['queue'],
			'feed'  => (int) $c['total'],
		];
	}

	/**
	 * Process one batch of the run: units (single offers / whole groups, never split), then missing simple products, then parents whose
	 * offers all left the feed. Returns the next offset (unit index) or null when the run is finished.
	 *
	 * @param string $run    Run id.
	 * @param int    $offset Offset into units + missing + gone parents.
	 */
	public function batch( string $run, int $offset ): ?int {
		$state = get_option( self::RUN );
		if ( ! is_array( $state ) || ( $state['run'] ?? '' ) !== $run || ! $this->owns_lock( $run ) ) {
			return null; // Stale action of a finished / replaced run.
		}
		$file = $this->run_file( $run );
		$data = is_wp_error( $file ) ? null : $this->read_run( $file );
		if ( null === $data ) {
			$this->finish( $run, $state, 'Файл запуску втрачено.' );
			return null;
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- long image downloads in one batch.
		}
		$this->heartbeat( $run );

		/**
		 * Batch size of the Protovar import / sync (default 50 offers; a group is never split, so a batch may run over).
		 *
		 * @param int $size Offers per batch.
		 */
		$size  = max( 1, min( 200, (int) apply_filters( 'vextra/protovar/batch_size', self::BATCH ) ) );
		$rows  = (array) $data['rows'];
		$units = (array) $data['units'];
		$miss  = (array) $data['missing'];
		$gone  = (array) $data['gone'];
		$nu    = count( $units );
		$nm    = count( $miss );
		$total = $nu + $nm + count( $gone );
		$rules = Rules::load();
		$imp   = $this->importer();
		$dl0   = $imp->builder()->images()->downloads;
		$done  = 0;
		$i     = $offset;

		// No wp_defer_term_counting(): with deferred counts Polylang fails to link new term translation pairs (verified 3.9.2).
		try {
			for ( ; $i < $total && $done < $size; $i++ ) {
				if ( $i < $nu ) {
					$u = (array) $units[ $i ];
					if ( 'g' === ( $u['t'] ?? '' ) ) {
						$list = [];
						$term = 0;
						foreach ( (array) $u['r'] as $ri ) {
							$list[] = self::offer_from_array( (array) $rows[ (int) $ri ][0] );
							$term   = max( $term, (int) $rows[ (int) $ri ][1] );
						}
						$res = $imp->process_group( $list, $term, $rules, (string) $u['key'], (int) $u['p'], (string) $u['d'], ! empty( $data['complete'] ) );
						foreach ( $res as $k => $n ) {
							$state[ $k ] = (int) ( $state[ $k ] ?? 0 ) + (int) $n;
						}
						$done += count( $list );
						continue;
					}
					$ri  = (int) ( $u['r'][0] ?? 0 );
					$g   = is_array( $u['g'] ?? null ) ? array_map( 'strval', (array) $u['g'] ) : null;
					$res = $imp->process( self::offer_from_array( (array) $rows[ $ri ][0] ), (int) $rows[ $ri ][1], $rules, false, $g );
					$key = (string) $res['result'];
				} elseif ( $i < $nu + $nm ) {
					$key = $imp->mark_missing( (int) $miss[ $i - $nu ] ) ? 'missing' : 'unchanged';
				} else {
					$key = $imp->variable()->parent_missing( (int) $gone[ $i - $nu - $nm ] ) ? 'missing' : 'unchanged';
				}
				$state[ $key ] = (int) ( $state[ $key ] ?? 0 ) + 1;
				++$done;
			}
		} catch ( \Throwable $e ) {
			EventLog::add( 'error', 'sync', 'Пакет синхронізації перервано: ' . $e->getMessage() );
			$state['error'] = (int) ( $state['error'] ?? 0 ) + 1;
			++$i; // Skip the failing unit.
		}
		$state['dl'] = (int) ( $state['dl'] ?? 0 ) + ( $imp->builder()->images()->downloads - $dl0 );
		update_option( self::RUN, $state, false );

		if ( $i < $total ) {
			return $i;
		}
		$this->finish( $run, $state, '' );
		return null;
	}

	/**
	 * Close a run: stats, summary row, lock + run file released.
	 *
	 * @param string              $run   Run id.
	 * @param array<string,mixed> $state Counters.
	 * @param string              $error Error ('' = ok).
	 */
	private function finish( string $run, array $state, string $error ): void {
		$file = $this->run_file( $run );
		if ( is_string( $file ) && is_file( $file ) ) {
			wp_delete_file( $file );
		}
		$mode = (string) ( $state['mode'] ?? 'sync' );
		$this->save_stats( $mode, $state + [ 'status' => '' === $error ? 'ok' : 'error' ], $error, (float) ( $state['started'] ?? time() ) );
		delete_option( self::RUN );
		$this->unlock();
		if ( '' === $error && ! empty( $state['whole'] ) ) {
			DupReview::enqueue(); // TASK-085: recompute the duplicate sets + failover alerts (Action Scheduler, deduped).
		}
		$queued = (int) ( $state['queued'] ?? 0 );
		$msg    = sprintf(
			'%s: створено %d (чернеток %d), оновлено %d, без змін %d, без ціни %d, зникли %d, помилок %d, фото завантажено %d; групи: нових товарів з варіаціями %d, варіацій %d, об\'єднано товарів %d, помилок груп %d; нових сьогодні %d/%d, у черзі %d.',
			'import' === $mode ? 'Імпорт' : 'Синхронізація',
			(int) ( $state['created'] ?? 0 ) + (int) ( $state['created_draft'] ?? 0 ),
			(int) ( $state['created_draft'] ?? 0 ),
			(int) ( $state['updated'] ?? 0 ),
			(int) ( $state['unchanged'] ?? 0 ),
			(int) ( $state['skipped_price'] ?? 0 ),
			(int) ( $state['missing'] ?? 0 ),
			(int) ( $state['error'] ?? 0 ),
			(int) ( $state['dl'] ?? 0 ),
			(int) ( $state['grouped'] ?? 0 ),
			(int) ( $state['variations'] ?? 0 ),
			(int) ( $state['merged'] ?? 0 ),
			(int) ( $state['group_error'] ?? 0 ),
			NewQueue::created_today(),
			NewQueue::cap(),
			$queued
		);

		$type = 'import' === $mode ? 'import' : 'sync';
		EventLog::add( '' === $error ? 'info' : 'error', $type, '' === $error ? $msg : $error );
		if ( $queued > 0 ) {
			EventLog::add( 'info', $type, sprintf( 'Ліміт створення нових товарів: відкладено %d пропозицій до наступного запуску/доби.', $queued ) );
		}
		// One product-sitemap invalidation per run that created something (TASK-082), not one per product.
		if ( (int) ( $state['created'] ?? 0 ) + (int) ( $state['created_draft'] ?? 0 ) + (int) ( $state['grouped'] ?? 0 ) + (int) ( $state['variations'] ?? 0 ) > 0 ) {
			$rm = Plugin::instance()->integration( 'rankmath' );
			if ( $rm instanceof RankMath ) {
				$rm->invalidate_sitemap( 'product' );
			}
		}
	}

	/**
	 * DB dump through the vextra-core Dumper. Local environment only: filter `vextra/protovar/dump_dir` may point the dump at another
	 * directory (the check script uses a missing one to prove that a failed dump aborts the run).
	 *
	 * @param string $label Label.
	 * @return string|\WP_Error Path.
	 */
	public static function dump( string $label ): string|\WP_Error {
		$dir = null;
		if ( 'local' === wp_get_environment_type() && has_filter( 'vextra/protovar/dump_dir' ) ) {
			/**
			 * Dump directory override (dev/test only; ignored outside the local environment).
			 *
			 * @param string|null $dir Null = VX_BACKUP_DIR.
			 */
			$dir = apply_filters( 'vextra/protovar/dump_dir', null );
			$dir = is_string( $dir ) ? $dir : null;
		}
		$res = ( new Dumper() )->run( Dumper::sanitize_label( $label ), [], self::KEEP_DUMPS, $dir ); // Retention: newest 5 per label.
		return is_wp_error( $res ) ? $res : (string) $res['path'];
	}

	/**
	 * Dry-run summary per category + the grouping plan (groups found / clean / doubtful, would-be parents).
	 *
	 * @param array<int,array{0:array<string,mixed>,1:int}> $rows  Rows.
	 * @param int                                           $total Feed offers.
	 * @param array<string,mixed>                           $plan  Grouper::plan().
	 * @return array<string,mixed>
	 */
	private function dry( array $rows, int $total, array $plan ): array {
		$rules = Rules::load();
		$imp   = $this->importer();
		$cats  = [];
		$draft = [];
		$group = [];
		foreach ( (array) $plan['units'] as $u ) {
			if ( 'g' === $u['t'] ) {
				foreach ( (array) $u['r'] as $ri ) {
					$group[ (int) $ri ] = (int) $u['p'] > 0 ? 'would_update' : 'would_group';
				}
			}
		}
		foreach ( $rows as $i => $row ) {
			$o            = self::offer_from_array( (array) $row[0] );
			$c            = $o->categoryId;
			$cats[ $c ] ??= array_fill_keys( array_merge( self::COUNTERS, [ 'would_group' ] ), 0 );
			if ( isset( $group[ $i ] ) ) {
				++$cats[ $c ][ $group[ $i ] ];
				continue;
			}
			$res = $imp->process( $o, (int) $row[1], $rules, true );
			++$cats[ $c ][ $res['result'] ];
			if ( 'would_draft' === $res['result'] ) {
				$draft[] = '#' . $o->id . ': ' . implode( '; ', $res['reasons'] );
			}
		}
		return [
			'feed'       => $total,
			'categories' => $cats,
			'drafts'     => $draft,
			'groups'     => $plan['stats'],
		];
	}

	/**
	 * Mapped category still carries the name saved with the mapping (partner renumbering guard).
	 *
	 * @param string $cat   Partner id.
	 * @param string $saved Saved name ('' = legacy row, accepted).
	 * @param Feed   $feed  Feed (categories already read).
	 * @param bool   $log   Write the Журнал alert (false = read-only report).
	 */
	private function name_ok( string $cat, string $saved, Feed $feed, bool $log = true ): bool {
		$cats = $feed->categories();
		$now  = is_array( $cats ) ? (string) ( $cats[ (int) $cat ] ?? '' ) : '';
		if ( '' === $saved || '' === $now || CategoryMapper::same_name( $saved, $now ) ) {
			return true;
		}
		if ( ! $log ) {
			return false;
		}
		EventLog::add( 'error', 'import', sprintf( 'Категорію партнера #%s перейменовано/перенумеровано («%s» → «%s»): нові товари з неї не імпортуються, перевірте мапінг.', $cat, $saved, $now ) );
		return false;
	}

	/**
	 * Store partner category names + offer counts for the admin tab.
	 *
	 * @param Feed $feed Feed after offers().
	 */
	private function save_categories( Feed $feed ): void {
		$cats = $feed->categories();
		if ( ! is_array( $cats ) || array() === $cats ) {
			return;
		}
		self::store_categories( $cats, $feed->category_counts(), $feed->category_parents() );
	}

	/**
	 * Option `vextra_pv_feed_categories`: { at, cats: { id: [name, count, parentId?] } } (an old 2-element entry = no parent).
	 * Afterwards logs the renumbering alerts once (CategoryMapper::log_renumber_alerts).
	 *
	 * @param array<int,string> $cats    Names.
	 * @param array<string,int> $counts  Counts.
	 * @param array<int,int>    $parents Parent ids (id => parent id), optional.
	 */
	public static function store_categories( array $cats, array $counts, array $parents = [] ): void {
		$out = [];
		foreach ( $cats as $id => $name ) {
			$row = [ mb_substr( sanitize_text_field( (string) $name ), 0, 200 ), (int) ( $counts[ (string) $id ] ?? 0 ) ];
			if ( ( $parents[ (int) $id ] ?? 0 ) > 0 ) {
				$row[] = (int) $parents[ (int) $id ];
			}
			$out[ (string) $id ] = $row;
		}
		update_option(
			self::CATS,
			[
				'at'   => time(),
				'cats' => $out,
			],
			false
		);
		CategoryMapper::log_renumber_alerts();
	}

	/**
	 * Save the last-run stats.
	 *
	 * @param string              $mode  Mode.
	 * @param array<string,mixed> $state Counters.
	 * @param string              $error Error.
	 * @param float               $t0    Start (unix).
	 */
	private function save_stats( string $mode, array $state, string $error, float $t0 ): void {
		$stats           = get_option( self::STATS, [] );
		$stats           = is_array( $stats ) ? $stats : [];
		$row             = array_intersect_key( $state, array_flip( array_merge( self::COUNTERS, [ 'status', 'total', 'feed', 'dl', 'trigger', 'queued' ] ) ) );
		$row['mode']     = $mode;
		$row['started']  = (int) $t0;
		$row['finished'] = time();
		$row['message']  = (string) Redactor::clean( $error );
		$stats['last']   = $row;
		$stats[ $mode ]  = $row;
		update_option( self::STATS, $stats, false );
	}

	/**
	 * Take the run lock for a one-off job (CLI group merge, admin «Об'єднати»). Returns the lock id or '' when busy.
	 */
	public function acquire(): string {
		$run = wp_generate_password( 12, false );
		return $this->lock( $run ) ? $run : '';
	}

	/**
	 * Release a lock taken by acquire().
	 *
	 * @param string $run Lock id.
	 */
	public function release( string $run ): void {
		if ( '' !== $run && $this->owns_lock( $run ) ) {
			$this->unlock();
		}
	}

	private function lock( string $run ): bool {
		$data = [
			'run' => $run,
			'at'  => time(),
		];
		if ( add_option( self::LOCK, $data, '', false ) ) {
			return true;
		}
		$lock = get_option( self::LOCK );
		if ( is_array( $lock ) && (int) ( $lock['at'] ?? 0 ) > time() - self::STALE ) {
			return false;
		}
		EventLog::add( 'warning', 'sync', 'Звільнено застарілий замок синхронізації (> 30 хв).' );
		delete_option( self::LOCK );
		delete_option( self::RUN );
		return add_option( self::LOCK, $data, '', false );
	}

	private function owns_lock( string $run ): bool {
		$lock = get_option( self::LOCK );
		return is_array( $lock ) && ( $lock['run'] ?? '' ) === $run;
	}

	private function heartbeat( string $run ): void {
		update_option(
			self::LOCK,
			[
				'run' => $run,
				'at'  => time(),
			],
			false
		);
	}

	private function unlock(): void {
		delete_option( self::LOCK );
	}

	/**
	 * Private run file path.
	 *
	 * @param string $run Run id.
	 * @return string|\WP_Error
	 */
	private function run_file( string $run ): string|\WP_Error {
		$dir = ( new Feed() )->private_dir();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		return $dir . '/vxpv-run-' . preg_replace( '/[^A-Za-z0-9]/', '', $run ) . '.json';
	}

	/**
	 * Write the run file (0600).
	 *
	 * @param string                                        $file     Path.
	 * @param array<int,array{0:array<string,mixed>,1:int}> $rows     Rows.
	 * @param array<int,int>                                $missing  Missing simple product ids.
	 * @param array<int,array<string,mixed>>                $units    Grouper::plan() units.
	 * @param array<int,int>                                $gone     Parents whose offers all left the feed.
	 * @param bool                                          $complete Complete feed.
	 */
	private function write_run( string $file, array $rows, array $missing, array $units, array $gone, bool $complete ): bool {
		$umask = umask( 0077 );
		try {
			$ok = false !== file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions
				$file,
				(string) wp_json_encode(
					[
						'rows'     => $rows,
						'missing'  => $missing,
						'units'    => $units,
						'gone'     => $gone,
						'complete' => $complete,
					],
					JSON_UNESCAPED_UNICODE
				)
			); // phpcs:ignore WordPress.WP.AlternativeFunctions
			@chmod( $file, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		} finally {
			umask( $umask );
		}
		return $ok;
	}

	/**
	 * Read the run file.
	 *
	 * @param string $file Path.
	 * @return array{rows:array<int,mixed>,missing:array<int,int>,units:array<int,mixed>,gone:array<int,int>,complete:bool}|null
	 */
	private function read_run( string $file ): ?array {
		if ( ! is_file( $file ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $data ) || ! isset( $data['rows'], $data['missing'], $data['units'] ) ) {
			return null;
		}
		return [
			'rows'     => (array) $data['rows'],
			'missing'  => array_map( 'intval', (array) $data['missing'] ),
			'units'    => (array) $data['units'],
			'gone'     => array_map( 'intval', (array) ( $data['gone'] ?? [] ) ),
			'complete' => ! empty( $data['complete'] ),
		];
	}

	/**
	 * DTO -> array (run file, group review file).
	 *
	 * @param OfferDto $o Offer.
	 * @return array<int,mixed>
	 */
	public static function offer_to_array( OfferDto $o ): array {
		return [ $o->id, $o->nameUa, $o->nameRu, $o->price, $o->available, $o->categoryId, $o->pictures, $o->vendorCode, $o->vendor, $o->description, $o->params, $o->ruMissing ];
	}

	/**
	 * Array -> DTO.
	 *
	 * @param array<int,mixed> $a Array.
	 */
	public static function offer_from_array( array $a ): OfferDto {
		$params = [];
		foreach ( (array) ( $a[10] ?? [] ) as $p ) {
			if ( is_array( $p ) ) {
				$params[] = [ (string) ( $p[0] ?? '' ), (string) ( $p[1] ?? '' ) ];
			}
		}
		return new OfferDto(
			(string) ( $a[0] ?? '' ),
			(string) ( $a[1] ?? '' ),
			(string) ( $a[2] ?? '' ),
			(float) ( $a[3] ?? 0 ),
			(bool) ( $a[4] ?? false ),
			(string) ( $a[5] ?? '' ),
			array_map( 'strval', (array) ( $a[6] ?? [] ) ),
			(string) ( $a[7] ?? '' ),
			(string) ( $a[8] ?? '' ),
			(string) ( $a[9] ?? '' ),
			$params,
			(bool) ( $a[11] ?? false )
		);
	}

	private function importer(): Importer {
		$this->importer ??= new Importer();
		return $this->importer;
	}
}
