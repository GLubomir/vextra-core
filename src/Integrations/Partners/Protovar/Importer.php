<?php
/**
 * Offer -> product decision shared by `import` and the 2-hourly sync (TASK-072, ADR-009 sections 3, 6).
 *
 * Identity = `_vx_partner_id` (`protovar:<offer id>`) on the UA product; an existing offer always takes the update path (never a second
 * product). Offers without a price are skipped (warning, nothing written). New offers are created only in mapped categories with
 * import ON. Unchanged offers (hash `_vx_pv_hash`) are not touched unless they are missing-flagged or gated drafts. Trashed products are
 * left alone (never re-created). This class never deletes or trashes anything.
 *
 * @package Vextra\Core
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- reads OfferDto properties.

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Plugin;
use Vextra\Core\Pricing\Rules;

final class Importer {

	/**
	 * Builder.
	 *
	 * @var ProductBuilder
	 */
	private ProductBuilder $builder;

	/**
	 * Offer id => [product id, status] (memo).
	 *
	 * @var array<string,array{0:int,1:string}>|null
	 */
	private ?array $index = null;

	public function __construct( ?ProductBuilder $builder = null ) {
		if ( null === $builder ) {
			$pll     = Plugin::instance()->integration( 'polylang' );
			$pll     = $pll instanceof Polylang ? $pll : new Polylang();
			$builder = new ProductBuilder( $pll, new Images( $pll ) );
		}
		$this->builder = $builder;
	}

	public function builder(): ProductBuilder {
		return $this->builder;
	}

	/**
	 * Imported offers: offer id => [UA product id, post status] (one query, trashed included so they are never re-created).
	 *
	 * @param bool $fresh Re-read.
	 * @return array<string,array{0:int,1:string}>
	 */
	public function index( bool $fresh = false ): array {
		if ( null !== $this->index && ! $fresh ) {
			return $this->index;
		}
		global $wpdb;
		$rows        = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT m.meta_value AS pid, m.post_id AS id, p.post_status AS st FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_type = 'product' ORDER BY m.post_id ASC",
				ProductBuilder::META_ID
			),
			ARRAY_A
		);
		$this->index = [];
		$prefix      = ProductBuilder::PARTNER . ':';
		foreach ( (array) $rows as $row ) {
			$pid = (string) $row['pid'];
			if ( ! str_starts_with( $pid, $prefix ) ) {
				continue;
			}
			$offer = substr( $pid, strlen( $prefix ) );
			if ( isset( $this->index[ $offer ] ) ) {
				EventLog::add( 'error', 'import', 'Дубль _vx_partner_id для пропозиції #' . $offer . ' (товари ' . $this->index[ $offer ][0] . ' і ' . (int) $row['id'] . ').' );
				continue;
			}
			$this->index[ $offer ] = [ (int) $row['id'], (string) $row['st'] ];
		}
		return $this->index;
	}

	/**
	 * Process one offer. Result codes: created, created_draft, updated, unchanged, skipped_price, skipped_unmapped, skipped_trashed,
	 * error; dry run: would_create, would_draft, would_update.
	 *
	 * @param OfferDto $o       Offer.
	 * @param int      $term_id Mapped UA term for its category (0 = not importable).
	 * @param Rules    $rules   Rules (loaded once per batch).
	 * @param bool     $dry     Write nothing.
	 * @return array{result:string,id:int,reasons:string[]}
	 */
	public function process( OfferDto $o, int $term_id, Rules $rules, bool $dry = false ): array {
		$index = $this->index();
		$known = $index[ $o->id ] ?? null;

		if ( $o->price <= 0 ) {
			if ( ! $dry ) {
				EventLog::add( 'warning', 'import', 'Протовар #' . $o->id . ': немає ціни у фіді, пропущено.' );
			}
			return $this->res( 'skipped_price', $known[0] ?? 0 );
		}
		if ( null !== $known && 'trash' === $known[1] ) {
			return $this->res( 'skipped_trashed', $known[0] );
		}

		if ( null !== $known ) {
			$p = wc_get_product( $known[0] );
			if ( ! $p instanceof \WC_Product ) {
				return $this->res( 'error', $known[0], [ 'товар не знайдено' ] );
			}
			$forced = '' !== (string) $p->get_meta( ProductBuilder::META_MISSING, true ) || ( 'draft' === $p->get_status( 'edit' ) && '' !== (string) $p->get_meta( ProductBuilder::META_DRAFT, true ) );
			if ( ! $forced && ProductBuilder::hash( $o ) === (string) $p->get_meta( ProductBuilder::META_HASH, true ) ) {
				if ( ! $dry && (int) $p->get_meta( ProductBuilder::META_SYNCED, true ) < time() - ProductBuilder::SYNC_REFRESH ) {
					$p->update_meta_data( ProductBuilder::META_SYNCED, time() ); // Confirmed by the feed; meta only, post_modified untouched.
					$p->save_meta_data();
				}
				return $this->res( 'unchanged', $known[0] );
			}
			if ( $dry ) {
				return $this->res( 'would_update', $known[0] );
			}
			try {
				$plan = $this->builder->plan( $o, $term_id );
				$res  = $this->builder->update( $p, $o, $term_id, $plan, $rules );
			} catch ( \Throwable $e ) {
				EventLog::add( 'error', 'sync', 'Протовар #' . $o->id . ': ' . $e->getMessage(), [ 'product' => $known[0] ] );
				return $this->res( 'error', $known[0], [ $e->getMessage() ] );
			}
			return $this->res( array() === $res['changed'] ? 'unchanged' : 'updated', $known[0] );
		}

		if ( $term_id <= 0 ) {
			return $this->res( 'skipped_unmapped', 0 );
		}
		$plan = $this->builder->plan( $o, $term_id );
		if ( $dry ) {
			return $this->res( array() === $plan['reasons'] ? 'would_create' : 'would_draft', 0, (array) $plan['reasons'] );
		}
		try {
			$res = $this->builder->create( $o, $term_id, $plan, $rules );
		} catch ( \Throwable $e ) {
			$res = new \WP_Error( 'vx_pv_create', $e->getMessage() );
		}
		if ( is_wp_error( $res ) ) {
			EventLog::add( 'error', 'import', 'Протовар #' . $o->id . ': товар не створено (' . $res->get_error_message() . ').' );
			return $this->res( 'error', 0, [ $res->get_error_message() ] );
		}
		$this->index[ $o->id ] = [ $res['id'], $res['status'] ];
		return $this->res( 'publish' === $res['status'] ? 'created' : 'created_draft', $res['id'] );
	}

	/**
	 * Imported product whose offer left the feed.
	 *
	 * @param int $product_id UA product id.
	 */
	public function mark_missing( int $product_id ): bool {
		$p = wc_get_product( $product_id );
		if ( ! $p instanceof \WC_Product || 'trash' === $p->get_status( 'edit' ) ) {
			return false;
		}
		return $this->builder->mark_missing( $p );
	}

	/**
	 * Result row.
	 *
	 * @param string   $result  Code.
	 * @param int      $id      Product id.
	 * @param string[] $reasons Reasons.
	 * @return array{result:string,id:int,reasons:string[]}
	 */
	private function res( string $result, int $id, array $reasons = [] ): array {
		return [
			'result'  => $result,
			'id'      => $id,
			'reasons' => $reasons,
		];
	}
}
