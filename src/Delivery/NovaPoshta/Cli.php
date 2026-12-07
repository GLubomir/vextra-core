<?php
/**
 * WP-CLI for the Nova Poshta module (TASK-073a): `wp vextra np sync|search|apply-config|status`.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Delivery\NovaPoshta;

final class Cli {

	/**
	 * Sync service.
	 *
	 * @var Sync
	 */
	private Sync $sync;

	/**
	 * Directory.
	 *
	 * @var Directory
	 */
	private Directory $directory;

	/**
	 * Config.
	 *
	 * @var Config
	 */
	private Config $config;

	public function __construct( Sync $sync, Directory $directory, Config $config ) {
		$this->sync      = $sync;
		$this->directory = $directory;
		$this->config    = $config;
	}

	public function register(): void {
		\WP_CLI::add_command( 'vextra np sync', [ $this, 'sync' ], [ 'shortdesc' => 'Refresh the Nova Poshta directory. Flag: --limit-pages=<N> (partial run, nothing is deactivated).' ] );
		\WP_CLI::add_command( 'vextra np search', [ $this, 'search' ], [ 'shortdesc' => 'Search the directory: `search <q> [--city=<ref>] [--type=branch|postomat|all] [--lang=uk|ru]` (no --city = cities).' ] );
		\WP_CLI::add_command( 'vextra np apply-config', [ $this, 'apply_config' ], [ 'shortdesc' => 'Idempotent: shipping zone "Україна" with the NP method only, COD gateway on.' ] );
		\WP_CLI::add_command( 'vextra np status', [ $this, 'status' ], [ 'shortdesc' => 'Directory counts, last sync stats, schedule.' ] );
	}

	public function sync( array $args, array $assoc ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$stats = $this->sync->run( max( 0, (int) ( $assoc['limit-pages'] ?? 0 ) ) );
		if ( ! empty( $stats['locked'] ) ) {
			\WP_CLI::error( 'locked: another sync run is active.' );
		}
		\WP_CLI::line( (string) wp_json_encode( $stats, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
		if ( '' !== (string) $stats['error'] ) {
			\WP_CLI::error( 'Sync failed, old data kept: ' . $stats['error'] );
		}
		\WP_CLI::success( 'Done.' );
	}

	public function search( array $args, array $assoc ): void {
		$q    = (string) ( $args[0] ?? '' );
		$lang = 'ru' === ( $assoc['lang'] ?? 'uk' ) ? 'ru' : 'uk';
		if ( isset( $assoc['city'] ) ) {
			$type = in_array( $assoc['type'] ?? 'all', [ 'branch', 'postomat', 'all' ], true ) ? (string) ( $assoc['type'] ?? 'all' ) : 'all';
			$rows = $this->directory->search_warehouses( strtolower( (string) $assoc['city'] ), $q, $type, $lang );
		} else {
			$rows = $this->directory->search_cities( $q, $lang );
		}
		foreach ( $rows as $r ) {
			\WP_CLI::line( $r['ref'] . '  ' . $r['label'] . ( isset( $r['type'] ) ? '  [' . $r['type'] . ']' : '' ) );
		}
		\WP_CLI::line( count( $rows ) . ' row(s)' );
	}

	public function apply_config( array $args, array $assoc ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$report = $this->config->apply();
		foreach ( $report['changes'] as $line ) {
			\WP_CLI::line( '+ ' . $line );
		}
		foreach ( $report['foreign'] as $line ) {
			\WP_CLI::warning( 'not touched (not ours): ' . $line );
		}
		\WP_CLI::success( [] === $report['changes'] ? 'no changes' : count( $report['changes'] ) . ' change(s) applied.' );
	}

	public function status( array $args, array $assoc ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$counts = $this->directory->counts();
		$stats  = get_option( Sync::STATS, [] );
		\WP_CLI::line(
			(string) wp_json_encode(
				[
					'directory' => $counts,
					'last_sync' => $stats,
				],
				JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
			)
		);
		$next = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( Sync::HOOK, [], Sync::GROUP ) : false;
		\WP_CLI::line( 'schedule: ' . ( $next ? gmdate( 'c', (int) $next ) : 'none' ) );
		\WP_CLI::line( 'key: ' . ( defined( 'VX_NOVAPOSHTA_API_KEY' ) && '' !== VX_NOVAPOSHTA_API_KEY ? 'set' : 'not set (public directory)' ) );
	}
}
