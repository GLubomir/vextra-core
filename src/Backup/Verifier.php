<?php
/**
 * Dump integrity check: gzip stream reaches EOF cleanly, footer is the last line, per table 1 DROP + 1 CREATE and row lines == live COUNT(*).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Backup;

final class Verifier {

	/**
	 * Verify a dump file.
	 *
	 * @param string $file Absolute path of a `.sql.gz` dump.
	 * @return array{ok:bool,error:string,rows:array<int,array{table:string,file:int,live:string,status:string}>}
	 */
	public function verify( string $file ): array {
		$out = [
			'ok'    => false,
			'error' => '',
			'rows'  => [],
		];
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			$out['error'] = 'File not found or not readable.';
			return $out;
		}
		$gz = @gzopen( $file, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $gz ) {
			$out['error'] = 'Cannot open as gzip.';
			return $out;
		}

		$declared = [];
		$creates  = [];
		$drops    = [];
		$rowcount = [];
		$current  = '';
		$last     = '';
		$carry    = '';
		while ( ! gzeof( $gz ) ) {
			$chunk = gzread( $gz, 1048576 );
			if ( false === $chunk ) {
				$out['error'] = 'gzip read error (corrupt stream).';
				gzclose( $gz );
				return $out;
			}
			$carry .= $chunk;
			$pos    = strrpos( $carry, "\n" );
			if ( false === $pos ) {
				continue;
			}
			$block = substr( $carry, 0, $pos );
			$carry = substr( $carry, $pos + 1 );
			foreach ( explode( "\n", $block ) as $line ) {
				$this->scan( $line, $declared, $creates, $drops, $rowcount, $current );
				if ( '' !== $line ) {
					$last = $line;
				}
			}
		}
		gzclose( $gz );
		if ( '' !== $carry ) {
			$this->scan( $carry, $declared, $creates, $drops, $rowcount, $current );
			$last = $carry;
		}

		if ( '-- Dump completed' !== trim( $last ) ) {
			$out['error'] = 'Footer "-- Dump completed" is missing (truncated file).';
			return $out;
		}

		global $wpdb;
		$ok = true;
		foreach ( $declared as $table ) {
			$in_file = $rowcount[ $table ] ?? 0;
			$live    = 'missing';
			$status  = 'DIFF';
			if ( 1 === ( $creates[ $table ] ?? 0 ) && 1 === ( $drops[ $table ] ?? 0 ) && 1 === preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
				if ( null !== $exists ) {
					$count = $wpdb->get_var( 'SELECT COUNT(*) FROM `' . $table . '`' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifier validated above.
					$live  = (string) (int) $count;
					if ( (int) $count === $in_file ) {
						$status = 'OK';
					}
				}
			}
			if ( 'OK' !== $status ) {
				$ok = false;
			}
			$out['rows'][] = [
				'table'  => $table,
				'file'   => $in_file,
				'live'   => $live,
				'status' => $status,
			];
		}
		if ( array() === $declared ) {
			$out['error'] = 'No tables declared in the header.';
			return $out;
		}
		$out['ok'] = $ok;
		return $out;
	}

	/**
	 * Classify one dump line.
	 *
	 * @param string            $line     Dump line.
	 * @param array<int,string> $declared Tables of the header.
	 * @param array<string,int> $creates  CREATE counts.
	 * @param array<string,int> $drops    DROP counts.
	 * @param array<string,int> $rowcount Row counts.
	 * @param string            $current  Table of the current INSERT.
	 */
	private function scan( string $line, array &$declared, array &$creates, array &$drops, array &$rowcount, string &$current ): void {
		if ( '' === $line ) {
			return;
		}
		$c = $line[0];
		if ( '(' === $c ) {
			if ( '' !== $current ) {
				$rowcount[ $current ] = ( $rowcount[ $current ] ?? 0 ) + 1;
			}
			return;
		}
		if ( 'I' === $c && 1 === preg_match( '/^INSERT INTO `([A-Za-z0-9_]+)` VALUES$/', $line, $m ) ) {
			$current = $m[1];
			return;
		}
		if ( 'D' === $c && 1 === preg_match( '/^DROP TABLE IF EXISTS `([A-Za-z0-9_]+)`;$/', $line, $m ) ) {
			$drops[ $m[1] ] = ( $drops[ $m[1] ] ?? 0 ) + 1;
			return;
		}
		if ( 'C' === $c && 1 === preg_match( '/^CREATE TABLE `([A-Za-z0-9_]+)`/', $line, $m ) ) {
			$creates[ $m[1] ] = ( $creates[ $m[1] ] ?? 0 ) + 1;
			return;
		}
		if ( '-' === $c && str_starts_with( $line, '-- Tables: ' ) ) {
			$declared = array_values( array_filter( array_map( 'trim', explode( ',', substr( $line, 11 ) ) ) ) );
		}
	}
}
