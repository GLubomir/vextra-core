<?php
/**
 * Read side of the Nova Poshta directory (TASK-073a): search for the checkout picker and exact lookups for the server validation.
 * All SQL is prepared; LIKE values escaped. Search = prefix on the lowercased city name, number / substring inside one city for warehouses.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Delivery\NovaPoshta;

final class Directory {

	public const MAX_RESULTS = 20;

	public static function lower( string $text ): string {
		return mb_strtolower( trim( $text ), 'UTF-8' );
	}

	/**
	 * Cities that have at least one active warehouse, matching a prefix of the UA or RU name.
	 *
	 * @param string $q    Query (min 2 chars checked by the caller).
	 * @param string $lang uk|ru (label language).
	 * @return array<int,array{ref:string,label:string}>
	 */
	public function search_cities( string $q, string $lang ): array {
		global $wpdb;
		$t    = Schema::cities();
		$low  = self::lower( $q );
		$like = $wpdb->esc_like( $low ) . '%';
		$col  = 'ru' === $lang ? 'lc_ru' : 'lc_uk';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table / column names are internal constants.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ref, name_uk, name_ru FROM {$t} WHERE active = 1 AND wh_count > 0 AND ( lc_uk LIKE %s OR lc_ru LIKE %s ) ORDER BY ( {$col} = %s ) DESC, wh_count DESC, name_uk ASC LIMIT %d",
				$like,
				$like,
				$low,
				self::MAX_RESULTS
			),
			ARRAY_A
		);
		// phpcs:enable
		$out = [];
		foreach ( (array) $rows as $row ) {
			$out[] = [
				'ref'   => (string) $row['ref'],
				'label' => self::pick( (string) $row['name_uk'], (string) $row['name_ru'], $lang ),
			];
		}
		return $out;
	}

	/**
	 * Active warehouses of one city.
	 *
	 * @param string $city_ref City ref.
	 * @param string $q        Optional number / text filter.
	 * @param string $type     branch|postomat|all.
	 * @param string $lang     uk|ru.
	 * @return array<int,array{ref:string,label:string,type:string,number:int}>
	 */
	public function search_warehouses( string $city_ref, string $q, string $type, string $lang ): array {
		global $wpdb;
		$t     = Schema::warehouses();
		$where = [ 'city_ref = %s', 'active = 1' ];
		$args  = [ $city_ref ];
		if ( 'all' === $type ) {
			$where[] = "type IN ('branch','postomat')";
		} else {
			$where[] = 'type = %s';
			$args[]  = 'postomat' === $type ? 'postomat' : 'branch';
		}
		$order = 'number ASC, ref ASC';
		$q     = trim( $q );
		if ( '' !== $q ) {
			if ( ctype_digit( $q ) ) {
				$where[] = '( CAST(number AS CHAR) LIKE %s OR name_uk LIKE %s )';
				$args[]  = $wpdb->esc_like( $q ) . '%';
				$args[]  = '%' . $wpdb->esc_like( '№' . $q ) . '%';
				$order   = '( number = %d ) DESC, number ASC';
				$tail    = [ (int) $q ];
			} else {
				$col     = 'ru' === $lang ? 'name_ru' : 'name_uk';
				$where[] = "( {$col} LIKE %s OR name_uk LIKE %s )";
				$args[]  = '%' . $wpdb->esc_like( $q ) . '%';
				$args[]  = '%' . $wpdb->esc_like( $q ) . '%';
			}
		}
		$args = array_merge( $args, $tail ?? [], [ self::MAX_RESULTS ] );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- internal constants / fixed fragments only.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT ref, number, type, name_uk, name_ru FROM {$t} WHERE " . implode( ' AND ', $where ) . " ORDER BY {$order} LIMIT %d", $args ),
			ARRAY_A
		);
		// phpcs:enable
		$out = [];
		foreach ( (array) $rows as $row ) {
			$out[] = [
				'ref'    => (string) $row['ref'],
				'label'  => self::pick( (string) $row['name_uk'], (string) $row['name_ru'], $lang ),
				'type'   => (string) $row['type'],
				'number' => (int) $row['number'],
			];
		}
		return $out;
	}

	/**
	 * Exact city lookup.
	 *
	 * @param string $ref City ref.
	 * @return array<string,mixed>|null name_uk, name_ru, active.
	 */
	public function city( string $ref ): ?array {
		global $wpdb;
		$t = Schema::cities();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT ref, name_uk, name_ru, active, wh_count FROM {$t} WHERE ref = %s", $ref ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Exact warehouse lookup.
	 *
	 * @param string $ref Warehouse ref.
	 * @return array<string,mixed>|null ref, city_ref, number, type, name_uk, name_ru, active.
	 */
	public function warehouse( string $ref ): ?array {
		global $wpdb;
		$t = Schema::warehouses();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT ref, city_ref, number, type, name_uk, name_ru, active FROM {$t} WHERE ref = %s", $ref ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Label in the requested language, RU falls back to UA.
	 *
	 * @param string $uk   UA text.
	 * @param string $ru   RU text.
	 * @param string $lang uk|ru.
	 */
	public static function pick( string $uk, string $ru, string $lang ): string {
		return 'ru' === $lang && '' !== $ru ? $ru : $uk;
	}

	/**
	 * Counts for status / AC checks.
	 *
	 * @return array{cities:int,cities_searchable:int,warehouses:int,postomats:int,inactive:int}
	 */
	public function counts(): array {
		global $wpdb;
		$c = Schema::cities();
		$w = Schema::warehouses();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table names, no user input.
		return [
			'cities'            => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$c} WHERE active = 1" ),
			'cities_searchable' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$c} WHERE active = 1 AND wh_count > 0" ),
			'warehouses'        => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$w} WHERE active = 1 AND type = 'branch'" ),
			'postomats'         => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$w} WHERE active = 1 AND type = 'postomat'" ),
			'inactive'          => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$w} WHERE active = 0" ),
		];
		// phpcs:enable
	}
}
