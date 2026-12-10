<?php
/**
 * «Можливі групи» (TASK-077): the cached list of doubtful / ignored offer groups + the owner's decisions.
 *
 * The list is NEVER computed on a page view: every complete import / sync run stores it (Sync::start), and the Action Scheduler job
 * `vextra/protovar/groups_refresh` (admin «Оновити», CLI `wp vextra protovar groups --refresh`) recomputes it from the feed.
 * Option `vextra_pv_group_review` (autoload no): {at, stats, groups: key => row}. The offers of the listed groups are kept in a
 * private run-directory file (0600, `vxpv-groups-<per-site random>.json`, SEC-135) so «Об'єднати» can build the parent without a feed download.
 * Decisions: option `vextra_pv_group_decisions` (autoload no) key `[a-f0-9]{32}` => merge|ignore, capped at 5 000 entries.
 *
 * @package Vextra\Core
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- reads OfferDto properties.

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Plugin;
use Vextra\Core\Pricing\Rules;

final class GroupReview {

	public const OPTION    = 'vextra_pv_group_review';
	public const DECISIONS = 'vextra_pv_group_decisions';
	public const HOOK      = 'vextra/protovar/groups_refresh';
	public const MAX       = 5000;
	private const FILE_OPT = 'vextra_pv_groups_file';
	private const LEGACY   = 'vxpv-groups.json';

	public function register(): void {
		add_action( self::HOOK, [ $this, 'on_refresh' ] );
	}

	/**
	 * AS: recompute from the feed.
	 */
	public function on_refresh(): void {
		$res = self::refresh( false, false );
		if ( is_wp_error( $res ) ) {
			EventLog::add( 'error', 'import', 'Можливі групи не оновлено: ' . $res->get_error_message() );
		}
	}

	/**
	 * Queue one refresh.
	 *
	 * @return string queued|already|busy|unavailable
	 */
	public static function enqueue(): string {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return 'unavailable';
		}
		if ( Sync::locked() ) {
			return 'busy';
		}
		if ( as_has_scheduled_action( self::HOOK, [], Sync::GROUP ) ) {
			return 'already';
		}
		as_enqueue_async_action( self::HOOK, [], Sync::GROUP, true );
		return 'queued';
	}

	/**
	 * Decisions (sanitised).
	 *
	 * @return array<string,string>
	 */
	public static function decisions(): array {
		$raw = get_option( self::DECISIONS, [] );
		$out = [];
		foreach ( is_array( $raw ) ? $raw : [] as $k => $v ) {
			if ( Grouper::valid_key( (string) $k ) && in_array( $v, [ 'merge', 'ignore' ], true ) ) {
				$out[ (string) $k ] = (string) $v;
			}
		}
		return $out;
	}

	/**
	 * Store / remove a decision ('' removes).
	 *
	 * @param string $key      Group key.
	 * @param string $decision merge|ignore|''.
	 */
	public static function decide( string $key, string $decision ): bool {
		if ( ! Grouper::valid_key( $key ) || ! in_array( $decision, [ 'merge', 'ignore', '' ], true ) ) {
			return false;
		}
		$all = self::decisions();
		if ( '' === $decision ) {
			unset( $all[ $key ] );
		} else {
			unset( $all[ $key ] );
			$all[ $key ] = $decision;
			if ( count( $all ) > self::MAX ) {
				$all = array_slice( $all, -self::MAX, null, true ); // Oldest decisions dropped first.
			}
		}
		update_option( self::DECISIONS, $all, false );
		return true;
	}

	/**
	 * Stored list.
	 *
	 * @return array{at:int,stats:array<string,int>,groups:array<string,array<string,mixed>>}
	 */
	public static function stored(): array {
		$raw = get_option( self::OPTION, [] );
		$raw = is_array( $raw ) ? $raw : [];
		return [
			'at'     => (int) ( $raw['at'] ?? 0 ),
			'stats'  => is_array( $raw['stats'] ?? null ) ? $raw['stats'] : [],
			'groups' => is_array( $raw['groups'] ?? null ) ? $raw['groups'] : [],
		];
	}

	/**
	 * Store the list + the offers of its groups.
	 *
	 * @param array<string,array<string,mixed>> $review Grouper::plan() review rows.
	 * @param array<string,int>                 $stats  Stats.
	 * @param array<string,array<int,OfferDto>> $offers Key => offers of the listed groups.
	 */
	public static function store( array $review, array $stats, array $offers ): void {
		update_option(
			self::OPTION,
			[
				'at'     => time(),
				'stats'  => $stats,
				'groups' => $review,
			],
			false
		);
		$dir = ( new Feed() )->private_dir();
		if ( is_wp_error( $dir ) ) {
			return;
		}
		$data = [];
		foreach ( $offers as $key => $list ) {
			if ( isset( $review[ $key ] ) ) {
				$data[ $key ] = array_map( [ Sync::class, 'offer_to_array' ], array_values( $list ) );
			}
		}
		$file  = self::path( $dir, true );
		$umask = umask( 0077 );
		try {
			file_put_contents( $file, (string) wp_json_encode( $data, JSON_UNESCAPED_UNICODE ), LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			@chmod( $file, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		} finally {
			umask( $umask );
		}
		if ( is_file( $dir . '/' . self::LEGACY ) ) {
			wp_delete_file( $dir . '/' . self::LEGACY ); // Old fixed-name file (pre SEC-135) is never read again.
		}
	}

	/**
	 * Path of the offers file: fixed prefix + a per-site random suffix kept in a non-autoloaded option (generated once).
	 *
	 * @param string $dir    Private dir.
	 * @param bool   $create Generate the suffix when missing.
	 */
	public static function path( string $dir, bool $create = false ): string {
		$suffix = preg_replace( '/[^a-z0-9]/', '', (string) get_option( self::FILE_OPT, '' ) );
		if ( strlen( (string) $suffix ) < 16 ) {
			if ( ! $create ) {
				return '';
			}
			$suffix = strtolower( wp_generate_password( 24, false, false ) );
			update_option( self::FILE_OPT, $suffix, false );
		}
		return $dir . '/vxpv-groups-' . $suffix . '.json';
	}

	/**
	 * May this file be read? Refuses a file that is group/world accessible or owned by another account (POSIX only: Windows reports
	 * synthetic modes/owners, so the check is skipped there). Arguments let the dev check inject modes.
	 *
	 * @param string   $file  Path.
	 * @param int|null $perms Mode override (tests).
	 * @param int|null $owner Owner uid override (tests).
	 */
	public static function trusted( string $file, ?int $perms = null, ?int $owner = null ): bool {
		if ( ! is_file( $file ) ) {
			return false;
		}
		if ( null === $perms && null === $owner && 'Windows' === PHP_OS_FAMILY ) {
			return true;
		}
		$perms = $perms ?? (int) fileperms( $file );
		$owner = $owner ?? (int) fileowner( $file );
		if ( ( $perms & 0077 ) !== 0 ) {
			return false;
		}
		return ! function_exists( 'posix_geteuid' ) || posix_geteuid() === $owner;
	}

	/**
	 * Re-sanitise an offer read back from the file: same rules as the feed parser (trim, https pictures) plus the picture host allow-list
	 * (Images::url_ok), no markup/control characters, non-negative price.
	 *
	 * @param OfferDto $o Offer.
	 */
	public static function clean_offer( OfferDto $o ): OfferDto {
		$txt  = static fn( string $v ): string => trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $v ) );
		$pics = [];
		foreach ( $o->pictures as $u ) {
			$u = trim( (string) $u );
			if ( 0 === strpos( $u, 'https://' ) && Images::url_ok( $u ) ) {
				$pics[] = $u;
			}
		}
		$params = [];
		foreach ( $o->params as $p ) {
			$n = $txt( (string) $p[0] );
			$v = $txt( (string) $p[1] );
			if ( '' !== $n && '' !== $v ) {
				$params[] = [ $n, $v ];
			}
		}
		return new OfferDto(
			preg_replace( '/[^A-Za-z0-9._:-]/', '', trim( $o->id ) ) ?? '',
			$txt( $o->nameUa ),
			$txt( $o->nameRu ),
			$o->price > 0 && is_finite( $o->price ) ? $o->price : 0.0,
			$o->available,
			$txt( $o->categoryId ),
			$pics,
			$txt( $o->vendorCode ),
			$txt( $o->vendor ),
			$txt( $o->description ),
			$params,
			$o->ruMissing
		);
	}

	/**
	 * Remove one row from the stored list (after a merge).
	 *
	 * @param string $key Key.
	 */
	public static function forget( string $key ): void {
		$s = self::stored();
		if ( isset( $s['groups'][ $key ] ) ) {
			unset( $s['groups'][ $key ] );
			update_option( self::OPTION, $s, false );
		}
	}

	/**
	 * Offers of a listed group (from the private file), validated against the stored row's offer ids. Null = not available.
	 *
	 * @param string $key Key.
	 * @return array<int,OfferDto>|null
	 */
	public static function offers_for( string $key ): ?array {
		$row = self::stored()['groups'][ $key ] ?? null;
		$dir = ( new Feed() )->private_dir();
		if ( ! is_array( $row ) || is_wp_error( $dir ) ) {
			return null;
		}
		$file = self::path( $dir );
		if ( '' === $file || ! is_file( $file ) ) {
			return null;
		}
		if ( ! self::trusted( $file ) ) {
			EventLog::add( 'error', 'import', 'Файл пропозицій груп відхилено: небезпечні права доступу або чужий власник (SEC-135).' );
			return null;
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! is_array( $data ) || ! isset( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
			return null;
		}
		$out = [];
		foreach ( $data[ $key ] as $arr ) {
			$o = self::clean_offer( Sync::offer_from_array( (array) $arr ) );
			if ( Grouper::key( $o ) !== $key ) {
				return null; // File and list out of step: refuse.
			}
			$out[] = $o;
		}
		$ids = array_map( static fn( OfferDto $o ): string => $o->id, $out );
		sort( $ids );
		$want = array_map( 'strval', (array) $row['ids'] );
		sort( $want );
		return $ids === $want ? $out : null;
	}

	/**
	 * Recompute from the feed: offers of mapped categories (import ON) + already imported ids (or the whole feed with `$all`).
	 *
	 * @param bool $dry Do not store.
	 * @param bool $all Whole feed (report only, implies dry).
	 * @return array{stats:array<string,int>,review:array<string,array<string,mixed>>}|\WP_Error
	 */
	public static function refresh( bool $dry, bool $all ): array|\WP_Error {
		$res = ( new Sync() )->collect( [ 'all' => $all ] );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$offers = [];
		foreach ( $res['rows'] as $i => $row ) {
			$offers[ $i ] = Sync::offer_from_array( (array) $row[0] );
		}
		$plan = Grouper::plan( $offers, $res['offer_parent'], VariableBuilder::parents(), self::decisions() );
		if ( ! $dry && ! $all ) {
			self::store( $plan['review'], $plan['stats'], self::offers_by_key( $offers, $plan['review'] ) );
		}
		return [
			'stats'  => $plan['stats'],
			'review' => $plan['review'],
		];
	}

	/**
	 * «Об'єднати» one listed group now (decision `merge` stored first; removed again when the merge fails). Same path as the automatic
	 * merge: duplicates collapse, existing simple products become 301'd drafts, RU twin built.
	 *
	 * @param string              $key    Group key (already validated against the stored list by the caller).
	 * @param array<int,OfferDto> $offers Offers from offers_for().
	 * @return array<string,int>|\WP_Error
	 */
	public static function merge_key( string $key, array $offers ): array|\WP_Error {
		$cat   = '' !== ( $offers[0]->categoryId ?? '' ) ? $offers[0]->categoryId : '';
		$terms = CategoryMap::importable();
		$term  = (int) ( $terms[ $cat ] ?? 0 );
		if ( $term <= 0 ) {
			return new \WP_Error( 'vx_pv_group_term', 'Категорію партнера не зіставлено або імпорт вимкнено.' );
		}
		$sync = new Sync();
		$lock = $sync->acquire();
		if ( '' === $lock ) {
			return new \WP_Error( 'vx_pv_locked', 'Зараз триває інший запуск.' );
		}
		self::decide( $key, 'merge' );
		try {
			$parent = (int) ( VariableBuilder::parents()[ $key ] ?? 0 );
			$res    = ( new Importer() )->process_group( $offers, $term, Rules::load(), $key, $parent, 'merge', false );
		} catch ( \Throwable $e ) {
			$res = [ 'group_error' => 1 ];
			EventLog::add( 'error', 'import', 'Об\'єднання групи перервано: ' . $e->getMessage() );
		} finally {
			$sync->release( $lock );
		}
		if ( ! empty( $res['group_error'] ) || ( empty( $res['grouped'] ) && empty( $res['variations'] ) && 0 === $parent ) ) {
			self::decide( $key, '' );
			return new \WP_Error( 'vx_pv_group_merge', 'Групу не об\'єднано (подробиці в Журналі).' );
		}
		self::forget( $key );
		return $res;
	}

	/**
	 * CLI `group-merge`: clean groups among the already imported offers (existing simple products -> variable parents + 301s).
	 * Dry run lists the groups, merges and redirects; the real run takes a `protovar-group` DB dump first (failure aborts).
	 *
	 * @param bool $dry      Dry run.
	 * @param bool $existing Only offers that are already imported (no new products).
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function merge_existing( bool $dry, bool $existing ): array|\WP_Error {
		$sync = new Sync();
		$c    = $sync->collect( [] );
		if ( is_wp_error( $c ) ) {
			return $c;
		}
		$imp    = new Importer();
		$index  = $imp->index( true );
		$offers = [];
		$terms  = [];
		foreach ( (array) $c['rows'] as $i => $row ) {
			$o = Sync::offer_from_array( (array) $row[0] );
			if ( $existing && ! isset( $index[ $o->id ] ) ) {
				continue;
			}
			$offers[ $i ] = $o;
			$terms[ $i ]  = (int) $row[1];
		}
		$plan = Grouper::plan( $offers, (array) $c['offer_parent'], VariableBuilder::parents(), self::decisions() );
		$todo = [];
		foreach ( $plan['units'] as $u ) {
			if ( 'g' !== $u['t'] || (int) $u['p'] > 0 ) {
				continue;
			}
			$list = [];
			$sim  = [];
			$term = 0;
			foreach ( (array) $u['r'] as $ri ) {
				$list[] = $offers[ $ri ];
				$term   = max( $term, $terms[ $ri ] );
				if ( isset( $index[ $offers[ $ri ]->id ] ) ) {
					$sim[] = $index[ $offers[ $ri ]->id ][0];
				}
			}
			$a      = Grouper::assess( $list, (string) $u['d'] );
			$todo[] = [
				'key'    => (string) $u['key'],
				'stem'   => (string) $a['stem'],
				'offers' => $list,
				'term'   => $term,
				'simple' => $sim,
				'units'  => count( (array) $a['units'] ),
			];
		}
		$out = [
			'stats'  => $plan['stats'],
			'groups' => [],
			'totals' => [
				'groups'    => 0,
				'merged'    => 0,
				'redirects' => 0,
			],
		];
		$pll = Plugin::instance()->integration( 'polylang' );
		foreach ( $todo as $t ) {
			$urls = 0;
			foreach ( $t['simple'] as $sid ) {
				$ids = [ (int) $sid ];
				if ( $pll instanceof Polylang ) {
					$ru = $pll->translate_post( (int) $sid, 'ru' );
					if ( $ru > 0 && $ru !== (int) $sid ) {
						$ids[] = $ru;
					}
				}
				foreach ( $ids as $pid ) {
					$urls += 'publish' === get_post_status( $pid ) ? 1 : 0;
				}
			}
			$out['groups'][] = [
				'key'       => $t['key'],
				'stem'      => $t['stem'],
				'offers'    => count( $t['offers'] ),
				'units'     => $t['units'],
				'simple'    => implode( ',', $t['simple'] ),
				'redirects' => $urls,
			];
			++$out['totals']['groups'];
			$out['totals']['merged']    += count( $t['simple'] );
			$out['totals']['redirects'] += $urls;
		}
		if ( $dry || array() === $todo ) {
			return $out;
		}
		$lock = $sync->acquire();
		if ( '' === $lock ) {
			return new \WP_Error( 'vx_pv_locked', 'Інший запуск ще триває.' );
		}
		try {
			$dump = Sync::dump( Merger::DUMP_LABEL );
			if ( is_wp_error( $dump ) ) {
				EventLog::add( 'error', 'import', 'Об\'єднання груп скасовано: не вдалося зробити резервну копію БД (' . $dump->get_error_message() . ').' );
				return new \WP_Error( 'vx_pv_dump_failed', 'Резервну копію БД не створено: ' . $dump->get_error_message() );
			}
			update_option( Merger::DUMP_OPTION, time(), false );
			$out['dump'] = wp_basename( (string) $dump );
			$rules       = Rules::load();
			$out['done'] = [];
			foreach ( $todo as $t ) {
				$res = $imp->process_group( $t['offers'], (int) $t['term'], $rules, $t['key'], 0, '', false );
				foreach ( $res as $k => $n ) {
					$out['done'][ $k ] = (int) ( $out['done'][ $k ] ?? 0 ) + (int) $n;
				}
			}
		} finally {
			$sync->release( $lock );
		}
		return $out;
	}

	/**
	 * Offers grouped by key for the listed groups.
	 *
	 * @param array<int,OfferDto>               $offers Offers.
	 * @param array<string,array<string,mixed>> $review Review rows.
	 * @return array<string,array<int,OfferDto>>
	 */
	public static function offers_by_key( array $offers, array $review ): array {
		$out = [];
		foreach ( $offers as $o ) {
			$k = Grouper::key( $o );
			if ( isset( $review[ $k ] ) ) {
				$out[ $k ][] = $o;
			}
		}
		return $out;
	}
}
