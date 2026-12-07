<?php
/**
 * Nova Poshta directory sync (TASK-073a): streams cities and warehouses page by page, writes only new / changed rows (content hash),
 * deactivates (never deletes) rows NP stopped listing, one run at a time (option lock with TTL), weekly Action Scheduler job `vextra/np/sync`.
 * A failed run keeps the old data and records the error in the stats option `vextra_np_sync`.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Delivery\NovaPoshta;

final class Sync {

	public const HOOK        = 'vextra/np/sync';
	public const GROUP       = 'vextra';
	public const STATS       = 'vextra_np_sync';
	public const LOCK        = 'vextra_np_sync_lock';
	public const LOCK_TTL    = 1800;
	public const SCHEDULE_OK = 'vextra_np_sync_scheduled';
	public const PAGE_SIZE   = 500;

	private const T_POSTOMAT = 'f9316480-5f2d-425d-bc2c-ac7cd29decf0';
	private const T_BRANCH   = [ '841339c7-591a-42e2-8233-7a0a00f0ed6f', '9a68df70-0267-42a8-bb5c-37f427e36ee4' ];
	private const T_CARGO    = '95dc212d-479c-4ffb-a7ab';

	/**
	 * API client.
	 *
	 * @var Client
	 */
	private Client $client;

	/**
	 * Unknown TypeOfWarehouse refs seen in this run (ref => count).
	 *
	 * @var array<string,int>
	 */
	private array $unknown_types = [];

	public function __construct( ?Client $client = null ) {
		$this->client = $client ?? new Client();
	}

	public function register(): void {
		add_action( self::HOOK, [ $this, 'run_scheduled' ] );
		add_action( 'init', [ __CLASS__, 'ensure_scheduled' ], 20 );
	}

	/**
	 * Weekly recurring job, exactly one (idempotent; flag option avoids an AS query on every request).
	 */
	public static function ensure_scheduled(): void {
		if ( '1' === (string) get_option( self::SCHEDULE_OK, '' ) ) {
			return;
		}
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) || ! did_action( 'action_scheduler_init' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::HOOK, [], self::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, WEEK_IN_SECONDS, self::HOOK, [], self::GROUP, true );
		}
		update_option( self::SCHEDULE_OK, '1', true );
	}

	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, [], self::GROUP );
		}
		delete_option( self::SCHEDULE_OK );
	}

	public function run_scheduled(): void {
		$this->run();
	}

	/**
	 * Full refresh.
	 *
	 * @param int $limit_pages 0 = all pages; N = at most N pages per endpoint (partial run: nothing is deactivated).
	 * @return array<string,mixed> Stats (`error` non-empty on failure, `locked` true when another run is active).
	 */
	public function run( int $limit_pages = 0 ): array {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,Squiz.PHP.DiscouragedFunctions
		}
		if ( ! $this->acquire() ) {
			return [
				'locked' => true,
				'error'  => 'locked',
			];
		}
		Schema::maybe_install();
		$run                 = time();
		$stats               = [
			'started'     => gmdate( 'c', $run ),
			'finished'    => '',
			'duration'    => 0,
			'cities'      => [
				'seen'        => 0,
				'inserted'    => 0,
				'changed'     => 0,
				'unchanged'   => 0,
				'deactivated' => 0,
			],
			'warehouses'  => [
				'seen'        => 0,
				'inserted'    => 0,
				'changed'     => 0,
				'unchanged'   => 0,
				'deactivated' => 0,
				'postomats'   => 0,
				'cargo'       => 0,
				'skipped'     => 0,
			],
			'partial'     => $limit_pages > 0,
			'peak_memory' => 0,
			'error'       => '',
		];
		$t0                  = microtime( true );
		$mem0                = memory_get_peak_usage( true );
		$this->unknown_types = [];

		try {
			$err = $this->sync_endpoint( 'cities', $run, $limit_pages, $stats );
			if ( '' === $err ) {
				$err = $this->sync_endpoint( 'warehouses', $run, $limit_pages, $stats );
			}
			if ( '' === $err ) {
				if ( $limit_pages <= 0 ) {
					$stats['cities']['deactivated']     = $this->deactivate( Schema::cities(), $run );
					$stats['warehouses']['deactivated'] = $this->deactivate( Schema::warehouses(), $run );
				}
				$this->refresh_city_counts();
			}
			$stats['error'] = $err;
		} catch ( \Throwable $e ) {
			$stats['error'] = 'exception: ' . mb_substr( $e->getMessage(), 0, 200 );
		}

		$stats['duration']      = round( microtime( true ) - $t0, 1 );
		$stats['finished']      = gmdate( 'c' );
		$stats['peak_memory']   = memory_get_peak_usage( true );
		$stats['memory_delta']  = max( 0, $stats['peak_memory'] - $mem0 );
		$stats['unknown_types'] = $this->unknown_types;
		if ( '' !== $stats['error'] ) {
			// Keep the last good numbers; record only the failure.
			$prev           = get_option( self::STATS, [] );
			$prev           = is_array( $prev ) ? $prev : [];
			$prev['error']  = $stats['error'];
			$prev['failed'] = $stats['finished'];
			update_option( self::STATS, $prev, false );
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error( 'NP sync failed: ' . $stats['error'], [ 'source' => 'vextra-np' ] );
			}
		} else {
			update_option( self::STATS, $stats, false );
		}
		$this->release();
		return $stats;
	}

	/**
	 * Callback.
	 *
	 * @param string              $kind        cities|warehouses.
	 * @param int                 $run         Run id.
	 * @param int                 $limit_pages Page cap (0 = none).
	 * @param array<string,mixed> $stats       Stats (by reference).
	 * @return string Error text, '' on success.
	 */
	private function sync_endpoint( string $kind, int $run, int $limit_pages, array &$stats ): string {
		$page = 1;
		while ( true ) {
			$data = 'cities' === $kind ? $this->client->cities( $page, self::PAGE_SIZE ) : $this->client->warehouses( $page, self::PAGE_SIZE );
			if ( is_wp_error( $data ) ) {
				return $kind . ' page ' . $page . ': ' . $data->get_error_message();
			}
			if ( [] === $data ) {
				break;
			}
			$rows = [];
			foreach ( $data as $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				++$stats[ $kind ]['seen'];
				$row = 'cities' === $kind ? $this->map_city( $item ) : $this->map_warehouse( $item, $stats );
				if ( null !== $row ) {
					$rows[ $row['ref'] ] = $row;
				} elseif ( 'warehouses' === $kind ) {
					++$stats['warehouses']['skipped'];
				}
			}
			$count = count( $data );
			unset( $data );
			$this->write( 'cities' === $kind ? Schema::cities() : Schema::warehouses(), $kind, $rows, $run, $stats );
			unset( $rows );
			$this->trim_memory();
			$this->touch_lock();

			if ( $count < self::PAGE_SIZE || ( $limit_pages > 0 && $page >= $limit_pages ) ) {
				break;
			}
			++$page;
			usleep( 300000 ); // Be gentle with the public API.
		}
		return '';
	}

	/**
	 * Callback.
	 *
	 * @param array<string,mixed> $c API city.
	 * @return array<string,mixed>|null
	 */
	private function map_city( array $c ): ?array {
		$ref = (string) ( $c['Ref'] ?? '' );
		$uk  = trim( (string) ( $c['Description'] ?? '' ) );
		if ( 1 !== preg_match( '/^[0-9a-f\-]{36}$/i', $ref ) || '' === $uk ) {
			return null;
		}
		$ru          = trim( (string) ( $c['DescriptionRu'] ?? '' ) );
		$ru          = '' === $ru ? $uk : $ru;
		$row         = [
			'ref'      => strtolower( $ref ),
			'name_uk'  => mb_substr( $uk, 0, 190 ),
			'name_ru'  => mb_substr( $ru, 0, 190 ),
			'lc_uk'    => mb_substr( Directory::lower( $uk ), 0, 190 ),
			'lc_ru'    => mb_substr( Directory::lower( $ru ), 0, 190 ),
			'area_ref' => strtolower( (string) ( $c['Area'] ?? '' ) ),
			'kind'     => mb_substr( (string) ( $c['SettlementTypeDescription'] ?? '' ), 0, 60 ),
		];
		$row['hash'] = md5( implode( '|', $row ) );
		return $row;
	}

	/**
	 * Callback.
	 *
	 * @param array<string,mixed> $w     API warehouse.
	 * @param array<string,mixed> $stats Stats (by reference; type counters).
	 * @return array<string,mixed>|null Null = not selectable / closed.
	 */
	private function map_warehouse( array $w, array &$stats ): ?array {
		$ref  = strtolower( (string) ( $w['Ref'] ?? '' ) );
		$city = strtolower( (string) ( $w['CityRef'] ?? '' ) );
		$uk   = trim( (string) ( $w['Description'] ?? '' ) );
		if ( 1 !== preg_match( '/^[0-9a-f\-]{36}$/', $ref ) || 1 !== preg_match( '/^[0-9a-f\-]{36}$/', $city ) || '' === $uk ) {
			return null;
		}
		if ( 'Working' !== (string) ( $w['WarehouseStatus'] ?? '' ) || '1' === (string) ( $w['DenyToSelect'] ?? '0' ) ) {
			return null;
		}
		$type_ref = strtolower( (string) ( $w['TypeOfWarehouse'] ?? '' ) );
		$category = (string) ( $w['CategoryOfWarehouse'] ?? '' );
		if ( self::T_POSTOMAT === $type_ref || 'Postomat' === $category ) {
			$type = 'postomat';
		} elseif ( str_starts_with( $type_ref, self::T_CARGO ) ) {
			$type = 'cargo';
		} elseif ( in_array( $type_ref, self::T_BRANCH, true ) ) {
			$type = 'branch';
		} else {
			$type                             = 'branch';
			$this->unknown_types[ $type_ref ] = ( $this->unknown_types[ $type_ref ] ?? 0 ) + 1;
		}
		if ( 'postomat' === $type ) {
			++$stats['warehouses']['postomats'];
		} elseif ( 'cargo' === $type ) {
			++$stats['warehouses']['cargo'];
		}
		$ru          = trim( (string) ( $w['DescriptionRu'] ?? '' ) );
		$row         = [
			'ref'      => $ref,
			'city_ref' => $city,
			'number'   => (int) ( $w['Number'] ?? 0 ),
			'type'     => $type,
			'name_uk'  => mb_substr( $uk, 0, 255 ),
			'name_ru'  => mb_substr( '' === $ru ? $uk : $ru, 0, 255 ),
		];
		$row['hash'] = md5( implode( '|', $row ) );
		return $row;
	}

	/**
	 * Write one page: new / changed rows by INSERT .. ON DUPLICATE KEY UPDATE, unchanged rows only get the run id.
	 *
	 * @param string                            $table Table.
	 * @param string                            $kind  cities|warehouses.
	 * @param array<string,array<string,mixed>> $rows  Rows by ref.
	 * @param int                               $run   Run id.
	 * @param array<string,mixed>               $stats Stats (by reference).
	 */
	private function write( string $table, string $kind, array $rows, int $run, array &$stats ): void {
		global $wpdb;
		if ( [] === $rows ) {
			return;
		}
		$refs = array_keys( $rows );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- internal table, placeholders generated below.
		$in       = implode( ',', array_fill( 0, count( $refs ), '%s' ) );
		$existing = [];
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT ref, hash, active FROM {$table} WHERE ref IN ({$in})", $refs ), ARRAY_A ) as $e ) {
			$existing[ (string) $e['ref'] ] = $e;
		}
		$now       = current_time( 'mysql', true );
		$unchanged = [];
		$values    = [];
		foreach ( $rows as $ref => $row ) {
			$known = $existing[ $ref ] ?? null;
			if ( null !== $known && $known['hash'] === $row['hash'] && 1 === (int) $known['active'] ) {
				$unchanged[] = $ref;
				continue;
			}
			++$stats[ $kind ][ null === $known ? 'inserted' : 'changed' ];
			if ( 'cities' === $kind ) {
				$values[] = $wpdb->prepare( '(%s,%s,%s,%s,%s,%s,%s,1,%s,%d,%s)', $row['ref'], $row['name_uk'], $row['name_ru'], $row['lc_uk'], $row['lc_ru'], $row['area_ref'], $row['kind'], $row['hash'], $run, $now );
			} else {
				$values[] = $wpdb->prepare( '(%s,%s,%d,%s,%s,%s,1,%s,%d,%s)', $row['ref'], $row['city_ref'], $row['number'], $row['type'], $row['name_uk'], $row['name_ru'], $row['hash'], $run, $now );
			}
		}
		$stats[ $kind ]['unchanged'] += count( $unchanged );
		if ( [] !== $values ) {
			if ( 'cities' === $kind ) {
				$cols = 'ref,name_uk,name_ru,lc_uk,lc_ru,area_ref,kind,active,hash,seen,synced_at';
				$upd  = 'name_uk=VALUES(name_uk),name_ru=VALUES(name_ru),lc_uk=VALUES(lc_uk),lc_ru=VALUES(lc_ru),area_ref=VALUES(area_ref),kind=VALUES(kind),active=1,hash=VALUES(hash),seen=VALUES(seen),synced_at=VALUES(synced_at)';
			} else {
				$cols = 'ref,city_ref,number,type,name_uk,name_ru,active,hash,seen,synced_at';
				$upd  = 'city_ref=VALUES(city_ref),number=VALUES(number),type=VALUES(type),name_uk=VALUES(name_uk),name_ru=VALUES(name_ru),active=1,hash=VALUES(hash),seen=VALUES(seen),synced_at=VALUES(synced_at)';
			}
			$wpdb->query( "INSERT INTO {$table} ({$cols}) VALUES " . implode( ',', $values ) . " ON DUPLICATE KEY UPDATE {$upd}" );
		}
		if ( [] !== $unchanged ) {
			$in2 = implode( ',', array_fill( 0, count( $unchanged ), '%s' ) );
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET seen = %d WHERE ref IN ({$in2})", array_merge( [ $run ], $unchanged ) ) );
		}
		// phpcs:enable
	}

	/**
	 * Rows not seen in the finished full run become inactive (never deleted).
	 *
	 * @param string $table Table.
	 * @param int    $run   Run id.
	 */
	private function deactivate( string $table, int $run ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- internal table.
		return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET active = 0 WHERE active = 1 AND seen <> %d", $run ) );
	}

	private function refresh_city_counts(): void {
		global $wpdb;
		$c = Schema::cities();
		$w = Schema::warehouses();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- internal tables, no input.
		$wpdb->query( "UPDATE {$c} c LEFT JOIN ( SELECT city_ref, COUNT(*) n FROM {$w} WHERE active = 1 AND type IN ('branch','postomat') GROUP BY city_ref ) x ON x.city_ref = c.ref SET c.wh_count = COALESCE(x.n,0) WHERE c.wh_count <> COALESCE(x.n,0)" );
	}

	private function trim_memory(): void {
		global $wpdb;
		if ( ! empty( $wpdb->queries ) ) {
			$wpdb->queries = [];
		}
	}

	private function acquire(): bool {
		if ( add_option( self::LOCK, (string) time(), '', false ) ) {
			return true;
		}
		$ts = (int) get_option( self::LOCK, 0 );
		if ( $ts > 0 && ( time() - $ts ) < self::LOCK_TTL ) {
			return false;
		}
		update_option( self::LOCK, (string) time(), false ); // Stale lock (crashed run): take over.
		return true;
	}

	private function touch_lock(): void {
		update_option( self::LOCK, (string) time(), false );
	}

	private function release(): void {
		delete_option( self::LOCK );
	}
}
