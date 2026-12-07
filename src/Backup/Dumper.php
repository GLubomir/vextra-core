<?php
/**
 * Streaming SQL dump (gzip) of the prefixed tables into VX_BACKUP_DIR. No WP-CLI dependency (usable from Action Scheduler / importers).
 *
 * Format: one row per line inside multi-row INSERT (`(..),` / `(..);`); every newline inside values is escaped, so the Verifier counts
 * lines starting with `(`. Restore is manual (docs/system/modules/backup.md).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Backup;

use Vextra\Core\Support\Log;

final class Dumper {

	private const BATCH_ROWS  = 500;
	private const BATCH_BYTES = 1048576;

	/**
	 * Types printed as bare numbers (tiny, short, long, int24, longlong, float, double, decimal, newdecimal, year).
	 */
	private const NUMERIC_TYPES = [ 0, 1, 2, 3, 4, 5, 8, 9, 13, 246 ];

	/**
	 * API for importers: full dump of all prefixed tables, no retention.
	 *
	 * @param string $label Label (sanitised).
	 * @return string|\WP_Error Absolute file path.
	 */
	public function dump( string $label ) {
		$result = $this->run( $label );
		return is_wp_error( $result ) ? $result : $result['path'];
	}

	/**
	 * Full-featured run.
	 *
	 * @param string            $label  Label (sanitised).
	 * @param array<int,string> $tables Optional table names (with or without prefix); empty = all prefixed tables.
	 * @param int               $keep   Keep the newest N dumps of this label (0 = no pruning).
	 * @param string|null       $dir    Backup dir override (tests); null = VX_BACKUP_DIR.
	 * @return array{path:string,size:int,seconds:float,pruned:int}|\WP_Error
	 */
	public function run( string $label, array $tables = [], int $keep = 0, ?string $dir = null ) {
		$start = microtime( true );
		$dir   = $this->guard( $dir );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		if ( ! function_exists( 'gzopen' ) ) {
			return new \WP_Error( 'vx_backup_gz', 'PHP zlib extension is missing.' );
		}

		global $wpdb;
		$link = $wpdb->dbh;
		if ( ! $link instanceof \mysqli ) {
			return new \WP_Error( 'vx_backup_link', 'No mysqli connection.' );
		}

		$all = $this->all_tables();
		if ( array() === $all ) {
			return new \WP_Error( 'vx_backup_empty', 'No tables with the site prefix found.' );
		}
		$list = $this->resolve_tables( $tables, $all );
		if ( is_wp_error( $list ) ) {
			return $list;
		}

		$label = self::sanitize_label( $label );
		$base  = $dir . '/' . $label . '-';
		$stamp = wp_date( 'Ymd-His' );
		// Same-second collision: wait for the next second so names stay unique and sortable.
		for ( $i = 0; $i < 3 && file_exists( $base . $stamp . '.sql.gz' ); $i++ ) {
			usleep( 500000 );
			$stamp = wp_date( 'Ymd-His' );
		}
		$final = $base . $stamp . '.sql.gz';
		if ( file_exists( $final ) ) {
			return new \WP_Error( 'vx_backup_exists', 'Target file already exists.' );
		}
		$part = $final . '.part';

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged
		}

		$umask = umask( 0077 ); // SEC-118: the dump (.part and final) is never group/world readable, even for a moment.
		try {
			$gz = @gzopen( $part, 'wb6' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		} finally {
			umask( $umask );
		}
		if ( false === $gz ) {
			return new \WP_Error( 'vx_backup_open', 'Cannot create the dump file.' );
		}

		$prev_charset = (string) $link->character_set_name();
		if ( 'utf8mb4' !== $prev_charset ) {
			$link->set_charset( 'utf8mb4' );
		}

		$error = $this->write_dump( $gz, $link, $list );

		if ( 'utf8mb4' !== $prev_charset && '' !== $prev_charset ) {
			$link->set_charset( $prev_charset );
		}
		$closed = gzclose( $gz );

		if ( is_wp_error( $error ) || ! $closed ) {
			$this->unlink_quiet( $part );
			Log::error( 'Dump failed.', [ 'label' => $label ], 'backup' );
			return is_wp_error( $error ) ? $error : new \WP_Error( 'vx_backup_close', 'Cannot finalise the dump file.' );
		}
		if ( ! @rename( $part, $final ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename
			$this->unlink_quiet( $part );
			return new \WP_Error( 'vx_backup_rename', 'Cannot move the dump file into place.' );
		}
		@chmod( $final, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.chmod_chmod

		$pruned = $keep >= 1 ? $this->prune( $dir, $label, $keep, $final ) : 0;
		clearstatcache( true, $final );
		$size = (int) filesize( $final );
		Log::info(
			'Dump written.',
			[
				'file'   => basename( $final ),
				'bytes'  => $size,
				'tables' => count( $list ),
				'pruned' => $pruned,
			],
			'backup'
		);

		return [
			'path'    => $final,
			'size'    => $size,
			'seconds' => round( microtime( true ) - $start, 2 ),
			'pruned'  => $pruned,
		];
	}

	/**
	 * Validate the backup dir (checked before anything is created).
	 *
	 * @param string|null $dir Dir override; null = VX_BACKUP_DIR.
	 * @return string|\WP_Error Normalised real path (forward slashes, no trailing slash).
	 */
	public function guard( ?string $dir = null ) {
		if ( null === $dir ) {
			$dir = defined( 'VX_BACKUP_DIR' ) ? (string) VX_BACKUP_DIR : '';
		}
		if ( '' === trim( $dir ) ) {
			return new \WP_Error( 'vx_backup_dir_undefined', 'VX_BACKUP_DIR is not defined or empty.' );
		}
		$real = realpath( $dir );
		if ( false === $real || ! is_dir( $real ) ) {
			return new \WP_Error( 'vx_backup_dir_missing', 'Backup directory does not exist (it is never created automatically).' );
		}
		if ( ! is_writable( $real ) ) {
			return new \WP_Error( 'vx_backup_dir_unwritable', 'Backup directory is not writable.' );
		}
		$norm = strtolower( rtrim( str_replace( '\\', '/', $real ), '/' ) );
		$root = realpath( ABSPATH );
		$root = false === $root ? strtolower( rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) ) : strtolower( rtrim( str_replace( '\\', '/', $root ), '/' ) );
		if ( $norm === $root || str_starts_with( $norm . '/', $root . '/' ) ) {
			return new \WP_Error( 'vx_backup_dir_in_webroot', 'Backup directory must be outside the web root (ABSPATH).' );
		}
		return rtrim( str_replace( '\\', '/', $real ), '/' );
	}

	/**
	 * Label to `[a-z0-9-]`, max 40, empty -> `db`.
	 *
	 * @param string $label Raw label.
	 */
	public static function sanitize_label( string $label ): string {
		$label = strtolower( $label );
		$label = (string) preg_replace( '/[^a-z0-9]+/', '-', $label );
		$label = trim( substr( trim( $label, '-' ), 0, 40 ), '-' );
		return '' === $label ? 'db' : $label;
	}

	/**
	 * All tables starting with the site prefix.
	 *
	 * @return array<int,string>
	 */
	private function all_tables(): array {
		global $wpdb;
		$rows = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
		$out  = [];
		foreach ( (array) $rows as $name ) {
			if ( 1 === preg_match( '/^[A-Za-z0-9_]+$/', (string) $name ) ) {
				$out[] = (string) $name;
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * Resolve requested names against the allowed list.
	 *
	 * @param array<int,string> $wanted Requested names.
	 * @param array<int,string> $all    Allowed names.
	 * @return array<int,string>|\WP_Error
	 */
	private function resolve_tables( array $wanted, array $all ) {
		global $wpdb;
		if ( array() === $wanted ) {
			return $all;
		}
		$out = [];
		foreach ( $wanted as $name ) {
			$name = trim( (string) $name );
			if ( in_array( $name, $all, true ) ) {
				$out[] = $name;
			} elseif ( in_array( $wpdb->prefix . $name, $all, true ) ) {
				$out[] = $wpdb->prefix . $name;
			} else {
				return new \WP_Error( 'vx_backup_table', 'Unknown table: ' . preg_replace( '/[^A-Za-z0-9_;., -]/', '?', $name ) );
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Write header, every table and footer.
	 *
	 * @param resource          $gz   gz handle.
	 * @param \mysqli           $link Connection.
	 * @param array<int,string> $list Tables.
	 * @return true|\WP_Error
	 */
	private function write_dump( $gz, \mysqli $link, array $list ) {
		global $wpdb;
		$header  = "-- Vextra DB dump (TASK-070)\n";
		$header .= '-- WordPress ' . get_bloginfo( 'version' ) . ' | DB ' . $link->server_info . ' | ' . wp_date( 'c' ) . "\n";
		$header .= '-- Tables: ' . implode( ', ', $list ) . "\n\n";
		$header .= "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\nSET sql_mode='NO_AUTO_VALUE_ON_ZERO';\n\n";
		if ( false === gzwrite( $gz, $header ) ) {
			return new \WP_Error( 'vx_backup_write', 'Write failed.' );
		}

		foreach ( $list as $table ) {
			$q   = '`' . $table . '`';
			$res = $link->query( 'SHOW CREATE TABLE ' . $q );
			$row = $res instanceof \mysqli_result ? $res->fetch_row() : null;
			if ( $res instanceof \mysqli_result ) {
				$res->free();
			}
			if ( ! is_array( $row ) || ! isset( $row[1] ) ) {
				return new \WP_Error( 'vx_backup_create', 'SHOW CREATE TABLE failed for ' . $table );
			}
			$ddl = "-- Table: {$table}\nDROP TABLE IF EXISTS {$q};\n" . $row[1] . ";\n\n";
			if ( false === gzwrite( $gz, $ddl ) ) {
				return new \WP_Error( 'vx_backup_write', 'Write failed.' );
			}

			$res = $link->query( 'SELECT * FROM ' . $q, MYSQLI_USE_RESULT );
			if ( ! $res instanceof \mysqli_result ) {
				return new \WP_Error( 'vx_backup_select', 'SELECT failed for ' . $table );
			}
			$kinds = [];
			foreach ( $res->fetch_fields() as $i => $f ) {
				if ( in_array( $f->type, self::NUMERIC_TYPES, true ) ) {
					$kinds[ $i ] = 'n';
				} elseif ( 63 === $f->charsetnr || 16 === $f->type ) {
					$kinds[ $i ] = 'b';
				} else {
					$kinds[ $i ] = 's';
				}
			}

			$buf   = '';
			$count = 0;
			$head  = 'INSERT INTO ' . $q . " VALUES\n";
			while ( $r = $res->fetch_row() ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
				$vals = [];
				foreach ( $r as $i => $v ) {
					if ( null === $v ) {
						$vals[] = 'NULL';
					} elseif ( 'n' === $kinds[ $i ] ) {
						$vals[] = (string) $v;
					} elseif ( 'b' === $kinds[ $i ] ) {
						$vals[] = '' === $v ? "''" : '0x' . bin2hex( (string) $v );
					} else {
						$vals[] = "'" . $link->real_escape_string( (string) $v ) . "'";
					}
				}
				$buf .= ( '' === $buf ? '' : ",\n" ) . '(' . implode( ',', $vals ) . ')';
				++$count;
				if ( $count >= self::BATCH_ROWS || strlen( $buf ) >= self::BATCH_BYTES ) {
					if ( false === gzwrite( $gz, $head . $buf . ";\n" ) ) {
						$res->free();
						return new \WP_Error( 'vx_backup_write', 'Write failed.' );
					}
					$buf   = '';
					$count = 0;
				}
			}
			$res->free();
			if ( '' !== $buf && false === gzwrite( $gz, $head . $buf . ";\n" ) ) {
				return new \WP_Error( 'vx_backup_write', 'Write failed.' );
			}
			gzwrite( $gz, "\n" );
		}
		unset( $wpdb );

		if ( false === gzwrite( $gz, "SET FOREIGN_KEY_CHECKS=1;\n-- Dump completed\n" ) ) {
			return new \WP_Error( 'vx_backup_write', 'Write failed.' );
		}
		return true;
	}

	/**
	 * Delete dumps of the same label beyond the newest N (strict name match; the fresh file is never deleted).
	 *
	 * @param string $dir   Backup dir.
	 * @param string $label Sanitised label.
	 * @param int    $keep  Keep count.
	 * @param string $fresh Path just written.
	 */
	private function prune( string $dir, string $label, int $keep, string $fresh ): int {
		$names = [];
		$re    = '/^' . preg_quote( $label, '/' ) . '-\d{8}-\d{6}\.sql\.gz$/';
		$dh    = @opendir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $dh ) {
			return 0;
		}
		while ( false !== ( $f = readdir( $dh ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			if ( 1 === preg_match( $re, $f ) ) {
				$names[] = $f;
			}
		}
		closedir( $dh );
		rsort( $names, SORT_STRING );
		$pruned = 0;
		foreach ( array_slice( $names, $keep ) as $name ) {
			$path = $dir . '/' . $name;
			if ( str_replace( '\\', '/', $fresh ) === $path ) {
				continue;
			}
			if ( @unlink( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink
				++$pruned;
			}
		}
		return $pruned;
	}

	private function unlink_quiet( string $path ): void {
		if ( file_exists( $path ) ) {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink
		}
	}
}
