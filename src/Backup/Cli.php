<?php
/**
 * WP-CLI: `wp vextra db dump|verify` (TASK-070). CLI only, no web entry point.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Backup;

final class Cli {

	/**
	 * Dumper.
	 *
	 * @var Dumper
	 */
	private Dumper $dumper;

	/**
	 * Verifier.
	 *
	 * @var Verifier
	 */
	private Verifier $verifier;

	public function __construct( Dumper $dumper, Verifier $verifier ) {
		$this->dumper   = $dumper;
		$this->verifier = $verifier;
	}

	public function register(): void {
		\WP_CLI::add_command(
			'vextra db dump',
			[ $this, 'dump' ],
			[ 'shortdesc' => 'Write a gzip SQL dump of the prefixed tables into VX_BACKUP_DIR. Flags: --label=<label> (default db), --tables=<csv>, --keep=<N> (keep newest N dumps of the label).' ]
		);
		\WP_CLI::add_command(
			'vextra db verify',
			[ $this, 'verify' ],
			[ 'shortdesc' => 'Check a dump: gzip integrity, footer, per-table CREATE and row counts against live COUNT(*). Usage: wp vextra db verify <file>. Exit 1 on any problem.' ]
		);
	}

	/**
	 * Dump command.
	 *
	 * @param array<int,string>   $args  Positional.
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function dump( array $args, array $assoc ): void {
		unset( $args );
		$keep = 0;
		if ( isset( $assoc['keep'] ) ) {
			if ( ! ctype_digit( (string) $assoc['keep'] ) || (int) $assoc['keep'] < 1 ) {
				\WP_CLI::error( '--keep must be an integer >= 1.' );
			}
			$keep = (int) $assoc['keep'];
		}
		$tables = [];
		if ( isset( $assoc['tables'] ) ) {
			$tables = array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc['tables'] ) ), 'strlen' ) );
		}
		$res = $this->dumper->run( isset( $assoc['label'] ) ? (string) $assoc['label'] : 'db', $tables, $keep );
		if ( is_wp_error( $res ) ) {
			\WP_CLI::error( $res->get_error_message() );
		}
		\WP_CLI::line( 'File: ' . $res['path'] );
		\WP_CLI::line( 'Size: ' . size_format( $res['size'], 2 ) );
		\WP_CLI::line( 'Duration: ' . $res['seconds'] . ' s' );
		if ( $keep > 0 ) {
			\WP_CLI::line( 'Pruned: ' . $res['pruned'] );
		}
	}

	/**
	 * Verify command.
	 *
	 * @param array<int,string>   $args  Positional (file).
	 * @param array<string,mixed> $assoc Flags (unused).
	 */
	public function verify( array $args, array $assoc ): void {
		unset( $assoc );
		if ( empty( $args[0] ) ) {
			\WP_CLI::error( 'Usage: wp vextra db verify <file>' );
		}
		$res = $this->verifier->verify( (string) $args[0] );
		if ( '' !== $res['error'] ) {
			\WP_CLI::error( $res['error'] );
		}
		\WP_CLI\Utils\format_items( 'table', $res['rows'], [ 'table', 'file', 'live', 'status' ] );
		\WP_CLI::line( 'Note: a mismatch is expected if the site wrote to the DB after the dump.' );
		if ( ! $res['ok'] ) {
			\WP_CLI::error( 'Verification FAILED.' );
		}
		\WP_CLI::success( 'Verification OK.' );
	}
}
