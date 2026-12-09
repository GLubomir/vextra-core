<?php
/**
 * Pre-flight of a Protovar order (TASK-074, ADR-009 section 8). Pure: lines + compact list in, UA failure reasons out (empty = OK).
 *
 * Checks per line: Protovar product (no mixed carts, no deleted products), offer present in `GET /products?compact=1`, `available`,
 * current partner drop price <= our unit price (line total incl. tax after discounts / qty); and `cod_sum` >= sum(drop x qty).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

final class PreFlight {

	/**
	 * Index the compact list by offer id.
	 *
	 * @param array<int,mixed> $compact `items[] {id, available, drop, ...}`.
	 * @return array<int,array<string,mixed>>
	 */
	public static function index( array $compact ): array {
		$out = [];
		foreach ( $compact as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && is_numeric( $row['id'] ) ) {
				$out[ (int) $row['id'] ] = $row;
			}
		}
		return $out;
	}

	/**
	 * Check.
	 *
	 * @param array<int,array{item_id:int,name:string,partner_id:int,qty:int,total:float,missing:bool}> $lines   All order lines.
	 * @param array<int,mixed>                                                                          $compact Compact list.
	 * @param int                                                                                       $cod_sum Payload cod_sum.
	 * @return array<int,string> Reasons (UA).
	 */
	public static function check( array $lines, array $compact, int $cod_sum ): array {
		$index   = self::index( $compact );
		$reasons = [];
		$drop    = 0.0;
		foreach ( $lines as $line ) {
			$label = '«' . mb_substr( wp_strip_all_tags( (string) $line['name'] ), 0, 80 ) . '» (позиція #' . (int) $line['item_id'] . ')';
			if ( $line['missing'] ) {
				$reasons[] = $label . ': товар видалено з магазину';
				continue;
			}
			if ( -1 === (int) $line['partner_id'] ) {
				$reasons[] = $label . ': варіація без id пропозиції Protovar';
				continue;
			}
			if ( (int) $line['partner_id'] <= 0 ) {
				$reasons[] = $label . ': не товар Protovar (змішаний кошик)';
				continue;
			}
			$row = $index[ (int) $line['partner_id'] ] ?? null;
			if ( null === $row ) {
				$reasons[] = $label . ': немає в каталозі Protovar (id ' . (int) $line['partner_id'] . ')';
				continue;
			}
			if ( ! self::truthy( $row['available'] ?? false ) ) {
				$reasons[] = $label . ': немає в наявності у Protovar';
				continue;
			}
			$price = isset( $row['drop'] ) && is_numeric( $row['drop'] ) ? (float) $row['drop'] : -1.0;
			if ( $price <= 0 ) {
				$reasons[] = $label . ': Protovar не повернув дроп-ціну';
				continue;
			}
			$unit = $line['qty'] > 0 ? round( (float) $line['total'] / (int) $line['qty'], 2 ) : 0.0;
			if ( $price > $unit ) {
				$reasons[] = sprintf( '%s: дроп-ціна %s ₴ вища за нашу ціну %s ₴', $label, self::fmt( $price ), self::fmt( $unit ) );
				continue;
			}
			$drop += $price * (int) $line['qty'];
		}
		if ( array() === $reasons && $cod_sum < (int) ceil( round( $drop, 2 ) ) ) {
			$reasons[] = sprintf( 'сума накладеного платежу %d ₴ менша за суму дроп-цін %s ₴', $cod_sum, self::fmt( $drop ) );
		}
		return $reasons;
	}

	/**
	 * TASK-077: a variation line whose winner offer is unavailable in the compact list switches to the CURRENT winner among the offers
	 * collapsed into the variation (`alt_ids`: available first, newest id; Grouper::elect). Lines without alternatives are unchanged.
	 *
	 * @param array<int,array<string,mixed>> $lines   Protovar lines (`OrderPayload::lines()`).
	 * @param array<int,mixed>               $compact Compact list.
	 * @return array<int,array<string,mixed>>
	 */
	public static function reelect( array $lines, array $compact ): array {
		$index = self::index( $compact );
		foreach ( $lines as $n => $line ) {
			$alts = array_map( 'intval', (array) ( $line['alt_ids'] ?? [] ) );
			$id   = (int) ( $line['partner_id'] ?? 0 );
			if ( count( $alts ) < 2 || $id <= 0 || ( isset( $index[ $id ] ) && self::truthy( $index[ $id ]['available'] ?? false ) ) ) {
				continue;
			}
			$av = [];
			foreach ( $alts as $alt ) {
				$av[ (string) $alt ] = isset( $index[ $alt ] ) && self::truthy( $index[ $alt ]['available'] ?? false );
			}
			$win = (int) Grouper::elect( $av );
			if ( $win > 0 && $win !== $id && ! empty( $av[ (string) $win ] ) ) {
				$lines[ $n ]['partner_id'] = $win;
			}
		}
		return $lines;
	}

	/**
	 * Truthy partner flag (`true`, `1`, `"true"`, `"1"`).
	 *
	 * @param mixed $v Value.
	 */
	private static function truthy( mixed $v ): bool {
		return true === $v || 1 === $v || ( is_string( $v ) && in_array( strtolower( $v ), [ '1', 'true', 'yes' ], true ) );
	}

	private static function fmt( float $v ): string {
		return rtrim( rtrim( number_format( $v, 2, '.', '' ), '0' ), '.' );
	}
}
