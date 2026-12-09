<?php
/**
 * Bulk actions of the text worklist (TASK-083): set tier, mark reviewed. Checked rows only (max 100 ids), every id re-checked
 * server-side (Protovar product in an editable status + `edit_product`). Writes go through `TextState::transition()` inside
 * `ProductIndexGate::batch()` (the same path as the product box); no `_vx_idx` / `_vx_thin` meta hacks.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Seo\ProductIndexGate;

final class TextBulk {

	public const MAX_IDS = 100;

	/**
	 * Adapter.
	 *
	 * @var Polylang|null
	 */
	private ?Polylang $pll;

	/**
	 * Query helper.
	 *
	 * @var TextQuery
	 */
	private TextQuery $query;

	public function __construct( ?Polylang $pll ) {
		$this->pll   = $pll;
		$this->query = new TextQuery( $pll );
	}

	/**
	 * Apply one bulk action.
	 *
	 * @param string           $action `tier:T0..T3|none` or `reviewed`.
	 * @param array<int,mixed> $ids    Posted ids.
	 * @param int              $user   Acting user id.
	 * @return array{changed:int,skipped:int,empty:int,foreign:int,error:string} `error` = `too_many|bad_action|none` ('' = ok).
	 */
	public function run( string $action, array $ids, int $user ): array {
		$res = [
			'changed' => 0,
			'skipped' => 0,
			'empty'   => 0,
			'foreign' => 0,
			'error'   => '',
		];
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $i ): bool => $i > 0 ) ) );
		if ( array() === $ids ) {
			$res['error'] = 'none';
			return $res;
		}
		if ( count( $ids ) > self::MAX_IDS ) {
			$res['error'] = 'too_many';
			return $res;
		}
		$tier = null;
		if ( 'reviewed' !== $action ) {
			$t = 1 === preg_match( '/^tier:(T[0-3]|none)$/', $action, $m ) ? $m[1] : '';
			if ( '' === $t ) {
				$res['error'] = 'bad_action';
				return $res;
			}
			$tier = 'none' === $t ? '' : $t;
		}

		$ok = $this->query->protovar_ids( $ids );
		update_meta_cache( 'post', $ok );
		foreach ( $ids as $id ) {
			if ( ! in_array( $id, $ok, true ) || ! current_user_can( 'edit_product', $id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
				++$res['foreign'];
				continue;
			}
			$p = wc_get_product( $id );
			if ( ! $p instanceof \WC_Product ) {
				++$res['foreign'];
				continue;
			}
			if ( null !== $tier ) {
				if ( (string) $p->get_meta( TextState::META_TIER, true ) === $tier ) {
					++$res['skipped'];
					continue;
				}
				ProductIndexGate::batch(
					$id,
					static function () use ( $p, $tier ): void {
						if ( '' === $tier ) {
							$p->delete_meta_data( TextState::META_TIER );
						} else {
							$p->update_meta_data( TextState::META_TIER, $tier );
						}
						$p->save_meta_data();
					}
				);
				++$res['changed'];
				continue;
			}
			// Mark reviewed (same rules as the box).
			if ( '' === TextState::plain( (string) $p->get_description( 'edit' ) ) ) {
				++$res['empty'];
				++$res['skipped'];
				continue;
			}
			if ( 'reviewed' === TextState::state( $p ) && (int) $p->get_meta( TextState::META_REVIEWER, true ) > 0 ) {
				++$res['skipped'];
				continue;
			}
			$is_ru = $this->is_ru( $id );
			ProductIndexGate::batch(
				$id,
				static function () use ( $p, $user, $is_ru ): void {
					TextState::transition( $p, 'reviewed', $user, $is_ru );
					$p->save_meta_data();
				}
			);
			++$res['changed'];
		}
		EventLog::add( 'info', 'system', sprintf( 'Тексти: масова дія «%1$s» (користувач #%2$d): змінено %3$d, пропущено %4$d.', 'reviewed' === $action ? 'перевірено' : 'рівень', $user, $res['changed'], $res['skipped'] + $res['foreign'] ) );
		return $res;
	}

	/**
	 * RU twin = non-default-language member.
	 *
	 * @param int $id Product id.
	 */
	private function is_ru( int $id ): bool {
		if ( null === $this->pll ) {
			return false;
		}
		$lang = $this->pll->post_language( $id );
		return '' !== $lang && $lang !== $this->pll->default_language();
	}
}
