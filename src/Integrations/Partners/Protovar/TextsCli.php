<?php
/**
 * WP-CLI `wp vextra texts export|import|feed-backfill` (TASK-083). Same classes as the admin tab (TextQuery / TextsCsv): no second
 * implementation. Output never contains secrets; texts are only written by `import --yes` after a DB dump.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Plugin;

final class TextsCli {

	public function register(): void {
		\WP_CLI::add_command( 'vextra texts export', [ $this, 'export' ], [ 'shortdesc' => 'Export Protovar product texts to CSV (`;`, UTF-8 BOM). Flags mirror the worklist filters: --state=feed|composed|ai_draft|reviewed|manual --tier=T0..T3|none --thin=yes|no --gate=yes|no --lang=<slug> --category=<term id> --ru-pending --search=<name> --file=<path> (stdout when omitted). No row limit.' ] );
		\WP_CLI::add_command( 'vextra texts import', [ $this, 'import' ], [ 'shortdesc' => 'Import texts from a CSV (columns id + text|current_text, optional lang, rev). Without --yes (or with --dry-run) it only validates and prints counts + the rejected rows. A real run needs --yes and takes a protovar-texts DB dump first. Flags: --state=ai_draft|manual (default ai_draft), --allow-overwrite-approved. Up to 5 000 rows.' ] );
		\WP_CLI::add_command( 'vextra texts feed-backfill', [ $this, 'feed_backfill' ], [ 'shortdesc' => 'Copy the current description into `_vx_feed_text` for unedited products in state `feed` (no network). --dry-run writes nothing. Idempotent.' ] );
	}

	/**
	 * Polylang adapter when ready.
	 */
	private function pll(): ?Polylang {
		$p = Plugin::instance()->integration( 'polylang' );
		return $p instanceof Polylang && $p->is_ready() ? $p : null;
	}

	/**
	 * `wp vextra texts export`.
	 *
	 * @param array<int,string>    $args  Positional.
	 * @param array<string,string> $assoc Flags.
	 */
	public function export( array $args, array $assoc ): void {
		unset( $args );
		$pll  = $this->pll();
		$q    = new TextQuery( $pll );
		$f    = $q->normalize(
			[
				'state' => $assoc['state'] ?? '',
				'tier'  => $assoc['tier'] ?? '',
				'thin'  => $assoc['thin'] ?? '',
				'gate'  => $assoc['gate'] ?? '',
				'tl'    => $assoc['lang'] ?? '',
				'cat'   => $assoc['category'] ?? '',
				'ru'    => isset( $assoc['ru-pending'] ) ? '1' : '',
				's'     => $assoc['search'] ?? '',
			]
		);
		$file = isset( $assoc['file'] ) ? (string) $assoc['file'] : '';
		$out  = fopen( '' !== $file ? $file : 'php://stdout', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( false === $out ) {
			\WP_CLI::error( 'Cannot open the output file.' );
		}
		$n = ( new TextsCsv( $pll, $q ) )->export( $f, $out, 0 );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( '' !== $file ) {
			\WP_CLI::success( sprintf( '%d rows written.', $n ) );
		}
	}

	/**
	 * `wp vextra texts import <file>`.
	 *
	 * @param array<int,string>    $args  Positional.
	 * @param array<string,string> $assoc Flags.
	 */
	public function import( array $args, array $assoc ): void {
		$file = (string) ( $args[0] ?? '' );
		if ( '' === $file || ! is_file( $file ) || ! is_readable( $file ) ) {
			\WP_CLI::error( 'Usage: wp vextra texts import <file.csv> [--dry-run] [--yes]' );
		}
		$state = (string) ( $assoc['state'] ?? 'ai_draft' );
		if ( ! in_array( $state, [ 'ai_draft', 'manual' ], true ) ) {
			\WP_CLI::error( '--state must be ai_draft or manual.' );
		}
		$apply = ! empty( $assoc['yes'] ) && empty( $assoc['dry-run'] );
		$csv   = new TextsCsv( $this->pll() );
		$pre   = $csv->precheck( $file, true );
		if ( is_wp_error( $pre ) ) {
			\WP_CLI::error( $pre->get_error_message() );
		}
		if ( $apply ) {
			$d = Sync::dump( 'protovar-texts' );
			if ( is_wp_error( $d ) ) {
				\WP_CLI::error( 'DB dump failed, nothing changed: ' . (string) Redactor::clean( $d->get_error_message() ) );
			}
			\WP_CLI::log( 'DB dump: ' . wp_basename( $d ) );
		}
		$res = $csv->scan(
			$file,
			[
				'state'   => $state,
				'allow'   => ! empty( $assoc['allow-overwrite-approved'] ),
				'apply'   => $apply,
				'cli'     => true,
				'user'    => 0,
				'collect' => 'rejected',
			]
		);
		if ( is_wp_error( $res ) ) {
			\WP_CLI::error( $res->get_error_message() );
		}
		$c = $res['counts'];
		\WP_CLI::log( sprintf( 'Rows %d: new %d, changed %d, unchanged %d, rejected %d, with warnings %d%s.', $res['rows'], $c['new'], $c['changed'], $c['unchanged'], $c['rejected'], $c['warned'], $apply ? sprintf( ', applied %d', $c['applied'] ) : '' ) );
		$rows = [];
		foreach ( $res['verdicts'] as $v ) {
			$rows[] = [
				'line'    => $v['line'],
				'id'      => $v['id'],
				'result'  => 'rejected' === $v['status'] ? 'rejected: ' . $v['reason'] : $v['status'],
				'warning' => implode( ',', array_diff( (array) $v['warnings'], [ 'unchanged' ] ) ),
			];
		}
		if ( array() !== $rows ) {
			\WP_CLI\Utils\format_items( 'table', $rows, [ 'line', 'id', 'result', 'warning' ] );
		}
		if ( ! $apply ) {
			\WP_CLI::success( 'Dry run: nothing written. Add --yes for a real run.' );
			return;
		}
		TextsCsv::log_apply( 0, $res );
		\WP_CLI::success( sprintf( 'Applied %d.', $c['applied'] ) );
	}

	/**
	 * `wp vextra texts feed-backfill [--dry-run]`.
	 *
	 * @param array<int,string>    $args  Positional.
	 * @param array<string,string> $assoc Flags.
	 */
	public function feed_backfill( array $args, array $assoc ): void {
		unset( $args );
		$dry = ! empty( $assoc['dry-run'] );
		$res = self::backfill( $dry );
		\WP_CLI::log( sprintf( 'Products %d, %s %d, skipped (edited or protected) %d.', $res['rows'], $dry ? 'would fill' : 'filled', $res['changed'], $res['skipped'] ) );
		\WP_CLI::success( $dry ? 'Dry run: nothing written.' : 'Done.' );
	}

	/**
	 * Fill `_vx_feed_text` from the current description of unedited `feed` products (idempotent; also run by `protovar text-state`).
	 *
	 * @param bool $dry Count only.
	 * @return array{rows:int,changed:int,skipped:int}
	 */
	public static function backfill( bool $dry ): array {
		global $wpdb;
		$res  = [
			'rows'    => 0,
			'changed' => 0,
			'skipped' => 0,
		];
		$last = 0;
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
				++$res['rows'];
				if ( 'feed' !== TextState::state( $p ) || TextState::is_edited( $p ) ) {
					++$res['skipped'];
					continue;
				}
				$plain = TextState::plain( (string) $p->get_description( 'edit' ) );
				if ( (string) $p->get_meta( TextState::META_FEED_TEXT, true ) === $plain ) {
					continue;
				}
				++$res['changed'];
				if ( ! $dry ) {
					TextState::store_feed_text( $p, (string) $p->get_description( 'edit' ) );
					$p->save_meta_data();
				}
			}
			wp_cache_flush_runtime();
		} while ( array() !== $ids );
		if ( ! $dry && $res['changed'] > 0 ) {
			EventLog::add( 'info', 'system', sprintf( 'Тексти: _vx_feed_text заповнено для %d товарів.', $res['changed'] ) );
		}
		return $res;
	}
}
