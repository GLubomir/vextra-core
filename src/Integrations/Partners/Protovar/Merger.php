<?php
/**
 * Merge existing simple Protovar products into a variable parent (TASK-077, ADR-009 section 3 + SEO review).
 *
 * Order (a failed run never redirects to a missing page): (1) refuse when a published product would need a 301 and the Rank Math
 * Redirections module is off; (2) FREE the slugs: every merged simple (UA + RU twin) -> status `draft`, slug `<slug>-merged-<id>`,
 * original path in `_vx_merged_from_url`, SKU cleared (kept in `_vx_merged_sku`), `_vx_partner_id` moved to `_vx_merged_partner_id`
 * (the offer now lives in the variation's `_vx_partner_ids`, so the importer index never sees the draft again), state `merged`.
 * Draft first, then slug: Rank Math's auto post redirect only watches publish -> publish, so no competing redirect is created;
 * (3) the caller builds / updates the parent; (4) on success `_vx_merged_into = <parent>` and one 301 per old published URL to the
 * parent permalink in the SAME language (Rank Math adapter only; exactly one redirect per source, destination == parent; redirects that
 * pointed at the old URL are re-pointed to the parent; a source equal to the parent path is skipped + logged); on failure every
 * change of step 2 is rolled back. Nothing is deleted or trashed. retarget() follows a later parent slug change (single hop).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Integrations\RankMath\RankMath;
use Vextra\Core\Multilang\ProductSync;
use Vextra\Core\Plugin;

final class Merger {

	public const DUMP_OPTION = 'vextra_pv_group_dump_at';
	public const DUMP_LABEL  = 'protovar-group';

	/**
	 * Polylang adapter.
	 *
	 * @var Polylang
	 */
	private Polylang $pll;

	/**
	 * Rank Math adapter (null = Rank Math absent).
	 *
	 * @var RankMath|null
	 */
	private ?RankMath $rm;

	/**
	 * Constructor.
	 *
	 * @param Polylang|null $pll  Polylang adapter (default: the plugin's).
	 * @param RankMath|null $rm   Rank Math adapter (default: the plugin's when $auto).
	 * @param bool          $auto Resolve the Rank Math adapter when none is given (false = no Rank Math, e.g. module-off test).
	 */
	public function __construct( ?Polylang $pll = null, ?RankMath $rm = null, bool $auto = true ) {
		if ( null === $pll ) {
			$p   = Plugin::instance()->integration( 'polylang' );
			$pll = $p instanceof Polylang ? $p : new Polylang();
		}
		$this->pll = $pll;
		if ( null === $rm && $auto ) {
			$r  = Plugin::instance()->integration( 'rankmath' );
			$rm = $r instanceof RankMath ? $r : null;
		}
		$this->rm = $rm;
	}

	/**
	 * Hook: a merged parent's slug changed -> re-point its merged redirects (no chain through Rank Math's auto redirect).
	 */
	public function register(): void {
		add_action( 'post_updated', [ $this, 'on_post_updated' ], 20, 3 );
	}

	/**
	 * Post updated.
	 *
	 * @param mixed $post_id Post id.
	 * @param mixed $after   Post after.
	 * @param mixed $before  Post before.
	 */
	public function on_post_updated( $post_id, $after = null, $before = null ): void {
		if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post || 'product' !== $after->post_type || $after->post_name === $before->post_name || 'publish' !== $after->post_status ) {
			return;
		}
		$ua = $this->pll->translate_post( (int) $post_id, $this->pll->default_language() );
		$ua = $ua > 0 ? $ua : (int) $post_id;
		if ( 'parent' !== (string) get_post_meta( $ua, ProductBuilder::META_GROUP_ST, true ) ) {
			return;
		}
		$this->retarget( (int) $post_id );
	}

	/**
	 * Simple products that need a 301 exist while Rank Math Redirections is off -> error (no draft without redirect).
	 *
	 * @param int[] $ids UA simple product ids.
	 */
	public function precheck( array $ids ): ?\WP_Error {
		foreach ( $ids as $id ) {
			foreach ( $this->with_twin( (int) $id ) as $pid ) {
				if ( 'publish' === get_post_status( $pid ) && ( null === $this->rm || ! $this->rm->redirections_available() ) ) {
					return new \WP_Error( 'vx_pv_no_redirections', 'Модуль «Перенаправлення» Rank Math вимкнено: об\'єднання скасовано (товари не переведено в чернетки без 301).' );
				}
			}
		}
		return null;
	}

	/**
	 * DB dump once before the first real merge of existing products (label `protovar-group`).
	 *
	 * @return true|\WP_Error
	 */
	public static function ensure_dump(): bool|\WP_Error {
		if ( (int) get_option( self::DUMP_OPTION, 0 ) > 0 ) {
			return true;
		}
		$dump = Sync::dump( self::DUMP_LABEL );
		if ( is_wp_error( $dump ) ) {
			EventLog::add( 'error', 'import', 'Об\'єднання груп скасовано: не вдалося зробити резервну копію БД (' . $dump->get_error_message() . ').' );
			return $dump;
		}
		update_option( self::DUMP_OPTION, time(), false );
		EventLog::add( 'info', 'import', 'Резервну копію БД створено перед першим об\'єднанням груп: ' . wp_basename( (string) $dump ) . '.' );
		return true;
	}

	/**
	 * Merge: precheck, free the slugs, run `$build` (returns [UA parent id, RU parent id] or WP_Error), then redirects / rollback.
	 *
	 * @param int[]    $ids   UA simple product ids of the group's offers.
	 * @param callable $build Builder callback.
	 * @return array{parent:int,ru:int,merged:int,redirects:int,skipped:int}|\WP_Error
	 */
	public function merge( array $ids, callable $build ): array|\WP_Error {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $i ): bool => $i > 1 ) ) );
		$err = $this->precheck( $ids );
		if ( null !== $err ) {
			EventLog::add( 'error', 'import', $err->get_error_message() );
			return $err;
		}
		$records = $this->free( $ids );
		try {
			$res = $build();
		} catch ( \Throwable $e ) {
			$res = new \WP_Error( 'vx_pv_merge', $e->getMessage() );
		}
		if ( is_wp_error( $res ) || ! is_array( $res ) || (int) ( $res[0] ?? 0 ) <= 1 || 'publish' !== get_post_status( (int) $res[0] ) ) {
			$this->rollback( $records );
			$msg = is_wp_error( $res ) ? $res->get_error_message() : 'батьківський товар не опубліковано';
			EventLog::add( 'error', 'import', 'Об\'єднання скасовано, товари повернено: ' . $msg . '.' );
			return is_wp_error( $res ) ? $res : new \WP_Error( 'vx_pv_merge', $msg );
		}
		$out = $this->finish( $records, (int) $res[0], (int) ( $res[1] ?? 0 ) );
		return [
			'parent'    => (int) $res[0],
			'ru'        => (int) ( $res[1] ?? 0 ),
			'merged'    => count( array_filter( $records, static fn( array $r ): bool => (bool) $r['ua'] ) ), // UA products (RU twins follow).
			'redirects' => $out[0],
			'skipped'   => $out[1],
		];
	}

	/**
	 * Step 2: drafts + freed slugs + meta moves. Returns the rollback / redirect records.
	 *
	 * @param int[] $ids UA simple ids.
	 * @return array<int,array<string,mixed>>
	 */
	public function free( array $ids ): array {
		$records = [];
		foreach ( $ids as $id ) {
			$lang = $this->pll->default_language();
			foreach ( $this->with_twin( (int) $id ) as $pid ) {
				$p = wc_get_product( $pid );
				if ( ! $p instanceof \WC_Product_Simple || 'trash' === $p->get_status( 'edit' ) || 'merged' === (string) $p->get_meta( ProductBuilder::META_GROUP_ST, true ) ) {
					continue;
				}
				$rec = [
					'id'     => $pid,
					'ua'     => $pid === (int) $id,
					'lang'   => $pid === (int) $id ? $lang : 'ru',
					'status' => $p->get_status( 'edit' ),
					'slug'   => (string) $p->get_slug( 'edit' ),
					'sku'    => (string) $p->get_sku( 'edit' ),
					'pid'    => (string) $p->get_meta( ProductBuilder::META_ID, true ),
					'state'  => (string) $p->get_meta( ProductBuilder::META_GROUP_ST, true ),
					'url'    => 'publish' === $p->get_status( 'edit' ) ? (string) get_permalink( $pid ) : '',
				];
				ProductSync::guarded(
					static function () use ( $p, $rec ): void {
						$p->set_status( 'draft' );
						$p->set_sku( '' );
						if ( '' !== $rec['sku'] ) {
							$p->update_meta_data( ProductBuilder::META_MERGED_SKU, $rec['sku'] );
						}
						if ( '' !== $rec['pid'] ) {
							$p->update_meta_data( ProductBuilder::META_MERGED_ID, $rec['pid'] );
							$p->delete_meta_data( ProductBuilder::META_ID );
						}
						if ( '' !== $rec['url'] ) {
							$p->update_meta_data( ProductBuilder::META_MERGED_URL, self::path( $rec['url'] ) );
						}
						$p->update_meta_data( ProductBuilder::META_GROUP_ST, 'merged' );
						$p->save(); // publish -> draft: not watched by Rank Math auto redirects.
						if ( '' !== $rec['slug'] && ! str_contains( $rec['slug'], '-merged-' ) ) {
							$p->set_slug( $rec['slug'] . '-merged-' . $p->get_id() );
							$p->save(); // draft -> draft.
						}
					}
				);
				$records[] = $rec;
			}
		}
		return $records;
	}

	/**
	 * Undo free().
	 *
	 * @param array<int,array<string,mixed>> $records Records.
	 */
	public function rollback( array $records ): void {
		foreach ( array_reverse( $records ) as $rec ) {
			$p = wc_get_product( (int) $rec['id'] );
			if ( ! $p instanceof \WC_Product ) {
				continue;
			}
			ProductSync::guarded(
				static function () use ( $p, $rec ): void {
					$p->set_slug( (string) $rec['slug'] );
					$p->set_status( (string) $rec['status'] );
					try {
						$p->set_sku( (string) $rec['sku'] );
					} catch ( \Throwable $e ) {
						unset( $e ); // SKU taken meanwhile: kept in _vx_merged_sku.
					}
					if ( '' !== (string) $rec['pid'] ) {
						$p->update_meta_data( ProductBuilder::META_ID, (string) $rec['pid'] );
					}
					foreach ( [ ProductBuilder::META_MERGED_ID, ProductBuilder::META_MERGED_URL, ProductBuilder::META_MERGED_SKU ] as $k ) {
						$p->delete_meta_data( $k );
					}
					if ( '' === (string) $rec['state'] ) {
						$p->delete_meta_data( ProductBuilder::META_GROUP_ST );
					} else {
						$p->update_meta_data( ProductBuilder::META_GROUP_ST, (string) $rec['state'] );
					}
					$p->save();
				}
			);
		}
	}

	/**
	 * Step 4: `_vx_merged_into` + 301s. Returns [redirects written or confirmed, skipped].
	 *
	 * @param array<int,array<string,mixed>> $records   Records.
	 * @param int                            $parent_id UA parent.
	 * @param int                            $ru_parent RU parent (0 = none: RU drafts redirect to the UA parent).
	 * @return array{0:int,1:int}
	 */
	public function finish( array $records, int $parent_id, int $ru_parent ): array {
		$done = 0;
		$skip = 0;
		foreach ( $records as $rec ) {
			$target = $rec['ua'] || $ru_parent <= 0 ? $parent_id : $ru_parent;
			update_post_meta( (int) $rec['id'], ProductBuilder::META_MERGED, $target );
			if ( '' === (string) $rec['url'] ) {
				continue; // Was not public: nothing to redirect.
			}
			if ( $this->redirect( (string) $rec['url'], (string) get_permalink( $target ) ) ) {
				++$done;
			} else {
				++$skip;
			}
		}
		if ( null !== $this->rm ) {
			$this->rm->invalidate_sitemap( 'product' );
		}
		return [ $done, $skip ];
	}

	/**
	 * Already-merged drafts (UA + RU) whose parent is $parent_id get their redirects re-pointed to the current parent URL.
	 *
	 * @param int $parent_id Parent (any language).
	 * @return int Redirects re-pointed / confirmed.
	 */
	public function retarget( int $parent_id ): int {
		global $wpdb;
		$ids  = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", ProductBuilder::META_MERGED, (string) $parent_id )
		);
		$dest = (string) get_permalink( $parent_id );
		$n    = 0;
		foreach ( (array) $ids as $id ) {
			$path = (string) get_post_meta( (int) $id, ProductBuilder::META_MERGED_URL, true );
			if ( '' !== $path && $this->redirect( home_url( '/' . $path . '/' ), $dest ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Exactly one 301 from the old URL to the destination; redirects that pointed at the old URL now point at the destination.
	 *
	 * @param string $old  Old absolute URL.
	 * @param string $dest Destination absolute URL.
	 */
	public function redirect( string $old, string $dest ): bool {
		if ( null === $this->rm || ! $this->rm->redirections_available() || '' === $dest ) {
			return false;
		}
		$src = self::path( $old );
		if ( '' === $src || self::path( $dest ) === $src ) {
			EventLog::add( 'warning', 'import', 'Перенаправлення пропущено: джерело збігається з адресою батьківського товару (' . $src . ').' );
			return false;
		}
		$repoint = []; // id => previous destination: restored when the final write fails (SEC-140).
		foreach ( $this->rm->find_redirects_to( $old ) as $row ) {
			if ( $this->rm->update_redirect_destination( (int) $row['id'], $dest ) ) { // No chain A -> old -> parent.
				$repoint[ (int) $row['id'] ] = (string) ( $row['url_to'] ?? $old );
			}
		}
		$rows = $this->rm->find_redirects_from( $src );
		if ( array() === $rows ) {
			$ok = $this->rm->add_redirect( $src, $dest, 301 ) > 0;
		} else {
			$first = array_shift( $rows );
			foreach ( $rows as $extra ) {
				$this->rm->delete_redirect( (int) $extra['id'] );
			}
			$ok = untrailingslashit( (string) $first['url_to'] ) === untrailingslashit( $dest )
				|| $this->rm->update_redirect_destination( (int) $first['id'], $dest );
		}
		if ( ! $ok ) {
			foreach ( $repoint as $rid => $prev ) {
				$this->rm->update_redirect_destination( $rid, $prev ); // Put the re-pointed rows back: no 404 for the old URLs.
			}
		}
		return $ok;
	}

	/**
	 * Site-relative path without slashes (`product/slug`, `ru/product/slug`).
	 *
	 * @param string $url URL.
	 */
	public static function path( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$home = (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		if ( '' !== trim( $home, '/' ) && str_starts_with( $path, $home ) ) {
			$path = substr( $path, strlen( $home ) );
		}
		return trim( rawurldecode( $path ), '/' );
	}

	/**
	 * UA id + its RU twin id.
	 *
	 * @param int $id UA id.
	 * @return int[]
	 */
	private function with_twin( int $id ): array {
		$out = [ $id ];
		$ru  = $this->pll->translate_post( $id, 'ru' );
		if ( $ru > 1 && $ru !== $id ) {
			$out[] = $ru;
		}
		return $out;
	}
}
