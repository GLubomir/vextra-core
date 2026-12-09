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

	/**
	 * Variable builder (lazy).
	 *
	 * @var VariableBuilder|null
	 */
	private ?VariableBuilder $variable = null;

	/**
	 * Merger (lazy).
	 *
	 * @var Merger|null
	 */
	private ?Merger $merger = null;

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
	 * Variable builder (lazy).
	 */
	public function variable(): VariableBuilder {
		$this->variable ??= new VariableBuilder( $this->builder );
		return $this->variable;
	}

	/**
	 * Process one offer as a simple product (+ group meta of a doubtful / ignored group member, TASK-077).
	 *
	 * @param OfferDto                               $o       Offer.
	 * @param int                                    $term_id Mapped UA term (0 = not importable).
	 * @param Rules                                  $rules   Rules.
	 * @param bool                                   $dry     Write nothing.
	 * @param array{0:string,1:string,2:string}|null $group   [key, state, reason] or null.
	 * @return array{result:string,id:int,reasons:string[]}
	 */
	public function process( OfferDto $o, int $term_id, Rules $rules, bool $dry = false, ?array $group = null ): array {
		$res = $this->process_one( $o, $term_id, $rules, $dry );
		if ( ! $dry && $res['id'] > 1 && 'skipped_trashed' !== $res['result'] ) {
			$p = wc_get_product( $res['id'] );
			if ( $p instanceof \WC_Product_Simple ) {
				$this->builder->group_meta( $p, $group );
			}
		}
		return $res;
	}

	/**
	 * Process one group unit (TASK-077): build a new variable parent (merging existing simple products of its offers, 301s) or sync an
	 * existing parent. A failed build falls back to simple products. Counter keys: grouped, variations, merged, updated, unchanged,
	 * missing, group_error + the simple-product codes of process().
	 *
	 * @param array<int,OfferDto> $offers    Offers of the group (this run).
	 * @param int                 $term_id   Mapped UA term.
	 * @param Rules               $rules     Rules.
	 * @param string              $key       Group key.
	 * @param int                 $parent_id Existing UA parent (0 = new group).
	 * @param string              $decision  ''|merge|ignore.
	 * @param bool                $complete  Complete feed (variation missing detection).
	 * @return array<string,int>
	 */
	public function process_group( array $offers, int $term_id, Rules $rules, string $key, int $parent_id, string $decision, bool $complete ): array {
		$count  = [];
		$add    = static function ( string $k, int $n = 1 ) use ( &$count ): void {
			$count[ $k ] = ( $count[ $k ] ?? 0 ) + $n;
		};
		$by     = [];
		$losers = DupReview::loser_offers();
		foreach ( $offers as $o ) {
			if ( $o->price <= 0 || isset( $losers[ $o->id ] ) ) { // TASK-085: a duplicate loser stays a simple draft (price / stock only).
				$add( $this->process( $o, $term_id, $rules )['result'] );
				continue;
			}
			$by[ $o->id ] = $o;
		}
		if ( array() === $by && $parent_id <= 0 ) {
			return $count;
		}
		$a     = Grouper::assess( $by, $decision );
		$index = $this->index();
		$vb    = $this->variable();

		if ( $parent_id > 0 ) {
			$p = wc_get_product( $parent_id );
			if ( ! $p instanceof \WC_Product_Variable ) {
				EventLog::add( 'error', 'sync', 'Група ' . substr( $key, 0, 8 ) . ': батьківський товар #' . $parent_id . ' не знайдено або не variable.' );
				$add( 'group_error' );
				return $count;
			}
			$allow = 'clean' === $a['state'] && array() !== $by;
			if ( ! $allow && array() !== $by ) {
				$why = Grouper::reasons_text( (array) $a['reasons'] );
				if ( md5( $why ) !== (string) $p->get_meta( '_vx_group_warned', true ) ) {
					EventLog::add( 'warning', 'sync', 'Група «' . $p->get_name( 'edit' ) . '» перестала бути чистою (' . $why . '): товар залишено як є, нові пропозиції — окремими товарами.', [ 'product' => $parent_id ] );
					$p->update_meta_data( '_vx_group_warned', md5( $why ) );
					$p->save_meta_data();
				}
			}
			$simples = [];
			foreach ( array_keys( $by ) as $oid ) {
				if ( isset( $index[ (string) $oid ] ) && 'trash' !== $index[ (string) $oid ][1] ) {
					$simples[ (string) $oid ] = $index[ (string) $oid ][0];
				}
			}
			$vb->known_offers( array_keys( $simples ) ); // TASK-082: merged simple products are not new offers (no day stamp).
			$run = function () use ( $vb, $parent_id, &$by, &$a, $term_id, $rules, $complete, $allow, &$res ) {
				$fresh = wc_get_product( $parent_id );
				$res   = $vb->update( $fresh instanceof \WC_Product_Variable ? $fresh : new \WC_Product_Variable(), $by, $a, $term_id, $rules, $complete, $allow );
				return [ $parent_id, $this->ru_of( $parent_id ) ];
			};
			$res = null;
			if ( $allow && array() !== $simples ) {
				$dump = Merger::ensure_dump();
				$m    = is_wp_error( $dump ) ? $dump : $this->merger()->merge( array_values( $simples ), $run );
				if ( is_wp_error( $m ) ) {
					$add( 'group_error' );
					foreach ( $by as $o ) {
						$add( $this->process( $o, $term_id, $rules, false, [ $key, 'doubtful', $m->get_error_message() ] )['result'] );
					}
					return $count;
				}
				$add( 'merged', $m['merged'] );
				foreach ( array_keys( $simples ) as $oid ) {
					unset( $this->index[ $oid ] );
				}
				EventLog::add( 'info', 'sync', sprintf( 'Об\'єднано %d товар(ів) у «%s», 301: %d.', $m['merged'], $p->get_name( 'edit' ), $m['redirects'] ), [ 'product' => $parent_id ] );
			} elseif ( array() !== $simples ) {
				// Members that already are simple products stay simple while the group is not clean (never auto-merged).
				foreach ( $simples as $oid => $sid ) {
					$add( $this->process( $by[ $oid ], $term_id, $rules, false, [ $key, 'doubtful', Grouper::reasons_text( (array) $a['reasons'] ) ] )['result'] );
					unset( $by[ $oid ] );
				}
				$a = Grouper::assess( $by, 'merge' );
				$run();
			} else {
				$run();
			}
			if ( is_array( $res ) ) {
				$add( 'variations', (int) $res['created'] );
				$add( 'updated', (int) $res['updated'] );
				$add( 'unchanged', (int) $res['unchanged'] );
				$add( 'missing', (int) $res['missing'] );
				foreach ( (array) $res['rejected'] as $oid ) {
					if ( isset( $by[ $oid ] ) && ! isset( $simples[ $oid ] ) ) {
						$add( $this->process( $by[ $oid ], $term_id, $rules, false, [ $key, 'doubtful', Grouper::reasons_text( (array) $a['reasons'] ) ] )['result'] );
					}
				}
			}
			return $count;
		}

		// New clean group.
		$simples = [];
		foreach ( array_keys( $by ) as $oid ) {
			if ( isset( $index[ (string) $oid ] ) && 'trash' !== $index[ (string) $oid ][1] ) {
				$simples[ (string) $oid ] = $index[ (string) $oid ][0];
			}
		}
		$vb->known_offers( array_keys( $simples ) ); // TASK-082: merged simple products are not new offers (no day stamp).
		$built = null;
		$build = function () use ( $vb, $by, $a, $key, $term_id, $rules, &$built ) {
			$built = $vb->build( $by, $a, $key, $term_id, $rules );
			return is_wp_error( $built ) ? $built : [ (int) $built['id'], (int) $built['ru'] ];
		};
		if ( array() !== $simples ) {
			$dump = Merger::ensure_dump();
			$res  = is_wp_error( $dump ) ? $dump : $this->merger()->merge( array_values( $simples ), $build );
		} else {
			$res = $build();
		}
		if ( is_wp_error( $res ) || ! is_array( $built ) ) {
			$why = is_wp_error( $res ) ? $res->get_error_message() : 'помилка створення';
			EventLog::add( 'warning', 'import', 'Групу «' . (string) $a['stem'] . '» не об\'єднано (' . $why . '): пропозиції імпортуються окремими товарами.' );
			$add( 'group_error' );
			foreach ( $by as $o ) {
				$add( $this->process( $o, $term_id, $rules, false, [ $key, 'doubtful', $why ] )['result'] );
			}
			return $count;
		}
		foreach ( array_keys( $simples ) as $oid ) {
			unset( $this->index[ $oid ] );
		}
		$add( 'grouped' );
		$add( 'variations', count( array_unique( (array) $built['variations'] ) ) );
		if ( isset( $res['merged'] ) ) {
			$add( 'merged', (int) $res['merged'] );
			EventLog::add( 'info', 'import', sprintf( 'Об\'єднано %d товар(ів) у «%s», 301: %d.', (int) $res['merged'], (string) $a['stem'], (int) $res['redirects'] ), [ 'product' => (int) $built['id'] ] );
		}
		// Offers whose variation failed the gate become simple products (logged by the builder).
		foreach ( $by as $oid => $o ) {
			if ( ! isset( $built['variations'][ (string) $oid ] ) && ! isset( $simples[ (string) $oid ] ) ) {
				$add( $this->process( $o, $term_id, $rules, false, [ $key, 'doubtful', 'варіацію не створено' ] )['result'] );
			}
		}
		return $count;
	}

	/**
	 * RU twin id of a product (0 = none).
	 *
	 * @param int $id UA id.
	 */
	private function ru_of( int $id ): int {
		$pll = Plugin::instance()->integration( 'polylang' );
		$ru  = $pll instanceof Polylang ? $pll->translate_post( $id, 'ru' ) : 0;
		return $ru !== $id ? $ru : 0;
	}

	private function merger(): Merger {
		$this->merger ??= new Merger();
		return $this->merger;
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
	private function process_one( OfferDto $o, int $term_id, Rules $rules, bool $dry = false ): array {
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
