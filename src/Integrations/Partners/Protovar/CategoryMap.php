<?php
/**
 * Partner category -> our UA `product_cat` mapping (TASK-072). Option `vextra_pv_category_map` (autoload off):
 * `{ "<partner cat id>": { term: <UA product_cat id>, import: bool, name: "<partner name when saved>" } }`.
 *
 * Validation: the term must exist in `product_cat` and be a default-language (UA) term; `import = 1` requires a term.
 * `name` guards against partner renumbering: the importer skips a mapped category whose feed name no longer equals the saved name
 * (ids moved by one between the ADR-009 survey and 2026-12-07, so an id alone is not a safe key).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Catalog\TermPair;

final class CategoryMap {

	public const OPTION = 'vextra_pv_category_map';

	/**
	 * Saved map.
	 *
	 * @return array<string,array{term:int,import:bool,name:string}>
	 */
	public static function all(): array {
		$raw = get_option( self::OPTION, [] );
		$out = [];
		foreach ( is_array( $raw ) ? $raw : [] as $id => $row ) {
			$id = (string) $id;
			if ( ! ctype_digit( $id ) || ! is_array( $row ) ) {
				continue;
			}
			$out[ $id ] = [
				'term'   => absint( $row['term'] ?? 0 ),
				'import' => ! empty( $row['import'] ),
				'name'   => isset( $row['name'] ) && is_string( $row['name'] ) ? $row['name'] : '',
			];
		}
		return $out;
	}

	/**
	 * Mapped categories with import ON: partner id => UA term id.
	 *
	 * @return array<string,int>
	 */
	public static function importable(): array {
		$out = [];
		foreach ( self::all() as $id => $row ) {
			if ( $row['import'] && $row['term'] > 0 && self::term_ok( $row['term'] ) ) {
				$out[ $id ] = $row['term'];
			}
		}
		return $out;
	}

	/**
	 * Validate one row. Returns an error text or null.
	 *
	 * @param int  $term   Term id (0 = none).
	 * @param bool $import Import flag.
	 */
	public static function validate_row( int $term, bool $import ): ?string {
		if ( $import && $term <= 0 ) {
			return 'Для імпорту оберіть категорію магазину.';
		}
		if ( $term > 0 && ! self::term_ok( $term ) ) {
			return 'Категорія магазину не існує або не українська.';
		}
		return null;
	}

	/**
	 * Merge rows into the saved map (a row with no term and import off is removed). All rows are validated first; nothing is
	 * saved when one fails.
	 *
	 * @param array<string,array{term:int,import:bool}> $rows  Partner id => row.
	 * @param array<int,string>                         $names Partner id => name to STAMP (only rows listed here get a new name; others keep the saved one).
	 * @return array<string,string> Errors by partner id (empty = saved).
	 */
	public static function merge( array $rows, array $names = [] ): array {
		$errors = [];
		$map    = self::all();
		foreach ( $rows as $id => $row ) {
			$id = (string) $id;
			if ( ! ctype_digit( $id ) || strlen( $id ) > 12 ) {
				continue;
			}
			$term   = absint( $row['term'] ?? 0 );
			$import = ! empty( $row['import'] );
			$err    = self::validate_row( $term, $import );
			if ( null !== $err ) {
				$errors[ $id ] = $err;
				continue;
			}
			if ( 0 === $term && ! $import ) {
				unset( $map[ $id ] );
				continue;
			}
			$name       = $names[ (int) $id ] ?? ( $map[ $id ]['name'] ?? '' );
			$map[ $id ] = [
				'term'   => $term,
				'import' => $import,
				'name'   => mb_substr( sanitize_text_field( (string) $name ), 0, 200 ),
			];
		}
		if ( array() === $errors ) {
			self::save( $map );
		}
		return $errors;
	}

	/**
	 * Store a whole (already validated) map; used by merge() and by CategoryMapper::move() / confirm().
	 *
	 * @param array<string,array{term:int,import:bool,name:string}> $map Partner id => row.
	 */
	public static function save( array $map ): void {
		ksort( $map, SORT_NATURAL );
		update_option( self::OPTION, $map, false );
	}

	/**
	 * Term exists in `product_cat` and is not a non-default-language twin.
	 *
	 * @param int $term_id Term id.
	 */
	public static function term_ok( int $term_id ): bool {
		$term = get_term( $term_id, 'product_cat' );
		return $term instanceof \WP_Term && ! TermPair::is_translation( $term_id );
	}
}
