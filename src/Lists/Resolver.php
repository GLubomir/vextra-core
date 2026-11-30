<?php
/**
 * Id resolution of the public list routes (TASK-051a): the wishlist / compare ids sent by the browser are the language-neutral keys of the
 * lists (ids of the default-language products, but ANY language id is accepted), mapped here to the products of the REQUEST language.
 *
 * Result of `resolve()`:
 * - `keep`: product ids of the request language in the REQUESTED order (de-duplicated), published, not hidden, not password-protected and
 *   still renderable (`Listable::renderable`);
 * - `gone`: ids (as sent) with no such product in ANY language (unknown, trashed, draft, hidden, protected);
 * - `untranslated`: ids (as sent) that are fine in some language but have no usable twin in the request language.
 *
 * One lookup-table read (`Pool::light`) covers every language of every id; no per-id query.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Lists;

use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Plugin;
use Vextra\Core\Recommend\Pool;
use Vextra\Core\Support\Listable;

final class Resolver {

	/**
	 * Resolve ids for a language.
	 *
	 * @param int[]  $ids  Ids as sent (order kept).
	 * @param string $lang Request language slug ('' = no Polylang).
	 * @return array{keep:int[],gone:int[],untranslated:int[]}
	 */
	public static function resolve( array $ids, string $lang ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		self::prime( $ids ); // One post + term cache read for the sent ids: the Polylang twin lookups below then cost no query per id.
		$pll = Plugin::instance()->integration( 'polylang' );
		$all = $pll instanceof Polylang && $pll->is_ready() ? $pll->languages() : [];

		// Every candidate twin of every id, in the request language first.
		$twins = [];
		$pool  = [];
		foreach ( $ids as $id ) {
			$mine = Pool::twin( $id, $lang );
			$list = [];
			foreach ( $all as $other ) {
				$twin = $other === $lang ? $mine : Pool::twin( $id, (string) $other );
				if ( $twin > 0 ) {
					$list[ (string) $other ] = $twin;
				}
			}
			if ( [] === $all && $mine > 0 ) {
				$list[''] = $mine;
			}
			$twins[ $id ] = [
				'own'   => $mine,
				'other' => $list,
			];
			$pool         = array_merge( $pool, array_values( $list ) );
			if ( $mine > 0 ) {
				$pool[] = $mine;
			}
		}
		self::prime( $pool );
		$facts = Pool::light( $pool );
		$ok    = static function ( int $id ) use ( $facts ): bool {
			$row = $facts[ $id ] ?? [];
			return array() !== $row && 'publish' === $row['status'] && empty( $row['hidden'] ) && empty( $row['protected'] );
		};

		$keep         = [];
		$gone         = [];
		$untranslated = [];
		foreach ( $ids as $id ) {
			$own = $twins[ $id ]['own'];
			if ( $own > 0 && $ok( $own ) ) {
				$keep[ $own ] = $own;
				continue;
			}
			$elsewhere = false;
			foreach ( $twins[ $id ]['other'] as $twin ) {
				if ( $ok( $twin ) ) {
					$elsewhere = true;
					break;
				}
			}
			if ( $elsewhere ) {
				$untranslated[] = $id;
			} else {
				$gone[] = $id;
			}
		}

		// A product that turned unlisted since a cache rebuild is gone too (no query).
		$listed = array_flip( Listable::renderable( array_values( $keep ) ) );
		foreach ( $keep as $own ) {
			if ( ! isset( $listed[ $own ] ) ) {
				unset( $keep[ $own ] );
				$gone[] = $own;
			}
		}

		return [
			'keep'         => array_values( $keep ),
			'gone'         => array_values( array_unique( $gone ) ),
			'untranslated' => array_values( array_unique( $untranslated ) ),
		];
	}

	/**
	 * Prime post and term caches of products (posts, all product taxonomies incl. the Polylang language / translation terms, post meta).
	 *
	 * @param int[] $ids Post ids (any language).
	 */
	private static function prime( array $ids ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( array() === $ids ) {
			return;
		}
		_prime_post_caches( $ids, false, false );
		update_object_term_cache( $ids, 'product' );
	}

	/**
	 * Request language of a route: the whitelisted `lang` param, else the current / default language. `null` for a rejected value.
	 *
	 * @param mixed $asked The `lang` param (null = not given).
	 */
	public static function language( $asked ): ?string {
		if ( null === $asked ) {
			return Pool::current_language();
		}
		$pll = Plugin::instance()->integration( 'polylang' );
		if ( ! is_string( $asked ) || ! $pll instanceof Polylang || ! $pll->is_ready() || ! in_array( $asked, $pll->languages(), true ) ) {
			return null;
		}
		return $asked;
	}

	/**
	 * Ids of a validated `ids` param as sent (`1,2,3`), de-duplicated, order kept.
	 *
	 * @param mixed $raw Param.
	 * @return int[]
	 */
	public static function parse_ids( $raw ): array {
		return array_values( array_unique( array_filter( array_map( 'absint', explode( ',', (string) $raw ) ) ) ) );
	}
}
