<?php
/**
 * One-off migration `wp vextra protovar reslug` (TASK-079): published Protovar products (simple + variable parents, UA + RU) get the
 * SlugBuilder slug, one 301 old URL -> new URL per product through the Rank Math adapter (`Merger::redirect()`: exactly one source row, redirects
 * that pointed at the old URL are re-pointed = no chains; merged parents `Merger::retarget()`).
 *
 * - Only slugs produced by the OLD rule (`translit(name, 60)` or that + `-N`, N 2..9) are migrated; any other slug counts as edited by hand and is
 *   skipped + listed. A slug that is already one of the product's own ladder candidates is kept (idempotent: a second run changes nothing).
 * - Drafts (incl. `-merged-<id>` drafts) are never touched. Redirections module off = refuse (real run).
 * - The slug is written with ONE `$wpdb->update` of `post_name` (+ cache clean), not `wp_update_post`: Rank Math's auto post redirect watches
 *   `post_updated` and would add a second / foreign row. The 301 is written by us right after; when it fails the slug is rolled back.
 * - Inputs are our own DB values, no request data; the redirect source / destination are built from our permalinks.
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

final class Reslug {

	public const DUMP_LABEL = 'protovar-slug';

	/**
	 * Polylang adapter.
	 *
	 * @var Polylang
	 */
	private Polylang $pll;

	/**
	 * Rank Math adapter (null = absent).
	 *
	 * @var RankMath|null
	 */
	private ?RankMath $rm;

	/**
	 * Slug rule.
	 *
	 * @var SlugBuilder
	 */
	private SlugBuilder $slugs;

	/**
	 * Redirect writer.
	 *
	 * @var Merger
	 */
	private Merger $merger;

	/**
	 * Constructor.
	 *
	 * @param Polylang|null    $pll    Polylang adapter.
	 * @param RankMath|null    $rm     Rank Math adapter.
	 * @param SlugBuilder|null $slugs  Slug rule.
	 * @param Merger|null      $merger Redirect writer.
	 */
	public function __construct( ?Polylang $pll = null, ?RankMath $rm = null, ?SlugBuilder $slugs = null, ?Merger $merger = null ) {
		if ( null === $pll ) {
			$p   = Plugin::instance()->integration( 'polylang' );
			$pll = $p instanceof Polylang ? $p : new Polylang();
		}
		if ( null === $rm ) {
			$r  = Plugin::instance()->integration( 'rankmath' );
			$rm = $r instanceof RankMath ? $r : null;
		}
		$this->pll    = $pll;
		$this->rm     = $rm;
		$this->slugs  = $slugs ?? new SlugBuilder( $pll, null, $rm );
		$this->merger = $merger ?? new Merger( $pll, $rm );
	}

	/**
	 * Run (or plan with `$dry`).
	 *
	 * @param bool $dry Plan only: no write at all.
	 * @return array{rows:array<int,array<string,mixed>>,counts:array<string,int>,dump?:string}|\WP_Error
	 */
	public function run( bool $dry ): array|\WP_Error {
		$redirections = null !== $this->rm && $this->rm->redirections_available();
		if ( ! $dry && ! $redirections ) {
			return new \WP_Error( 'vx_pv_no_redirections', 'Модуль «Перенаправлення» Rank Math вимкнено: зміна slug скасована (без 301 старі адреси дали б 404).' );
		}
		$ids    = $this->ids();
		$dump   = '';
		$lines  = [];
		$counts = [
			'total'   => count( $ids ),
			'changed' => 0,
			'ok'      => 0,
			'manual'  => 0,
			'failed'  => 0,
			'ugly'    => 0,
		];
		if ( ! $dry && array() !== $ids ) {
			$d = Sync::dump( self::DUMP_LABEL );
			if ( is_wp_error( $d ) ) {
				EventLog::add( 'error', 'import', 'Зміна slug скасована: не вдалося зробити резервну копію БД (' . $d->get_error_message() . ').' );
				return $d;
			}
			$dump = $d;
			EventLog::add( 'info', 'import', 'Резервну копію БД створено перед зміною slug товарів: ' . wp_basename( $dump ) . '.' );
		}
		foreach ( $ids as $id ) {
			$row = $this->one( (int) $id, $dry );
			if ( 'changed' === $row['status'] ) {
				++$counts['changed'];
				if ( (int) $row['step'] >= SlugBuilder::STEP_VND ) {
					++$counts['ugly'];
				}
			} elseif ( isset( $counts[ $row['status'] ] ) ) {
				++$counts[ $row['status'] ];
			}
			$lines[] = $row;
		}
		if ( ! $dry && null !== $this->rm && $counts['changed'] > 0 ) {
			$this->rm->invalidate_sitemap( 'product' );
		}
		if ( ! $dry ) {
			EventLog::add( 'info', 'import', sprintf( 'Slug товарів: змінено %d, без змін %d, пропущено вручну змінених %d, помилок %d, з артикулом/id %d.', $counts['changed'], $counts['ok'], $counts['manual'], $counts['failed'], $counts['ugly'] ) );
		}
		$out = [
			'rows'   => $lines,
			'counts' => $counts,
		];
		if ( '' !== $dump ) {
			$out['dump'] = $dump;
		}
		return $out;
	}

	/**
	 * Published Protovar products of every language (simple + variable), oldest first.
	 *
	 * @return int[]
	 */
	private function ids(): array {
		$ids = get_posts(
			[
				'post_type'        => 'product',
				'post_status'      => 'publish',
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'lang'             => '',
				'no_found_rows'    => true,
				'suppress_filters' => false,
				'meta_key'         => ProductBuilder::META_PARTNER, // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'       => ProductBuilder::PARTNER, // phpcs:ignore WordPress.DB.SlowDBQuery
			]
		);
		$ids = array_map( 'intval', (array) $ids );
		$out = [];
		foreach ( $ids as $id ) {
			if ( $id > 1 && 'merged' !== (string) get_post_meta( $id, ProductBuilder::META_GROUP_ST, true ) ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * One product.
	 *
	 * @param int  $id  Product id.
	 * @param bool $dry Plan only.
	 * @return array<string,mixed>
	 */
	private function one( int $id, bool $dry ): array {
		$p    = wc_get_product( $id );
		$row  = [
			'id'     => $id,
			'lang'   => '',
			'type'   => '',
			'old'    => '',
			'new'    => '',
			'step'   => 0,
			'status' => 'failed',
		];
		$slug = (string) get_post_field( 'post_name', $id );
		if ( ! $p instanceof \WC_Product ) {
			return $row;
		}
		$def         = $this->pll->default_language();
		$lang        = $this->pll->post_language( $id );
		$lang        = '' === $lang ? $def : $lang;
		$role        = $p instanceof \WC_Product_Variable ? 'parent' : 'simple';
		$ua_id       = $lang === $def ? $id : $this->pll->translate_post( $id, $def );
		$ua          = $ua_id > 1 && $ua_id !== $id ? wc_get_product( $ua_id ) : $p;
		$ua          = $ua instanceof \WC_Product ? $ua : $p;
		$title       = (string) $p->get_name( 'edit' );
		$tokens      = $this->tokens( $p );
		$name        = $this->undecorate( $title, $tokens['colour'] );
		$offer       = 'parent' === $role ? substr( (string) $ua->get_meta( ProductBuilder::META_GROUP_KEY, true ), 0, 8 ) : (string) preg_replace( '/^protovar:/', '', (string) $ua->get_meta( ProductBuilder::META_ID, true ) );
		$ids         = [
			'vendor' => 'parent' === $role ? '' : (string) $ua->get_meta( ProductBuilder::META_SKU, true ),
			'offer'  => $offer,
		];
		$row['lang'] = $lang;
		$row['type'] = $role;
		$row['old']  = $slug;
		$cands       = $this->slugs->candidates( $name, $lang, $tokens, $role, $ids );
		if ( in_array( $slug, array_column( $cands, 0 ), true ) ) {
			$row['status'] = 'ok';
			$row['new']    = $slug;
			return $row;
		}
		if ( ! $this->slugs->is_old_rule( $slug, array_unique( [ $title, $name ] ), $lang ) ) {
			$row['status'] = 'manual';
			$row['new']    = '(slug змінено вручну)';
			if ( ! $dry ) {
				EventLog::add( 'info', 'import', sprintf( 'Slug «%s» (#%d) змінено вручну, пропущено.', $slug, $id ), [ 'product' => $id ] );
			}
			return $row;
		}
		$new           = $this->slugs->resolve( $name, $lang, $tokens, $role, $ids, $id, true, $dry );
		$row['new']    = $new;
		$row['step']   = $this->slugs->last_step();
		$row['status'] = 'changed';
		if ( $new === $slug ) {
			$row['status'] = 'ok';
			return $row;
		}
		if ( SlugBuilder::STEP_BAD === $row['step'] ) {
			$row['status'] = 'failed';
			return $row;
		}
		if ( $dry ) {
			return $row;
		}
		if ( ! $this->apply( $id, $slug, $new, 'parent' === $role ) ) {
			$row['status'] = 'failed';
		}
		return $row;
	}

	/**
	 * Write the slug + the 301; roll the slug back when the redirect cannot be written.
	 *
	 * @param int    $id     Product id.
	 * @param string $old    Old slug.
	 * @param string $fresh    New slug.
	 * @param bool   $is_parent Variable parent (re-point the redirects of merged products).
	 */
	private function apply( int $id, string $old, string $fresh, bool $is_parent ): bool {
		$old_url = (string) get_permalink( $id );
		$this->write_slug( $id, $fresh );
		$fresh_url = (string) get_permalink( $id );
		if ( '' === $old_url || '' === $fresh_url || ! $this->merger->redirect( $old_url, $fresh_url ) ) {
			$this->write_slug( $id, $old );
			EventLog::add( 'error', 'import', sprintf( 'Slug #%d не змінено: 301 з «%s» не записано, slug повернено.', $id, $old ), [ 'product' => $id ] );
			return false;
		}
		if ( $is_parent ) {
			$this->merger->retarget( $id );
		}
		$p = wc_get_product( $id );
		if ( $p instanceof \WC_Product ) {
			ProductSync::guarded(
				static function () use ( $id, $p ): void {
					do_action( 'woocommerce_update_product', $id, $p ); // Flush the fragments that hold the permalink (no twin write: guarded).
				}
			);
		}
		EventLog::add( 'info', 'import', sprintf( 'Slug #%d: «%s» -> «%s» (301).', $id, $old, $fresh ), [ 'product' => $id ] );
		return true;
	}

	/**
	 * `post_name` of one product (see class doc for why not wp_update_post).
	 *
	 * @param int    $id   Product id (> 1).
	 * @param string $slug Slug.
	 */
	private function write_slug( int $id, string $slug ): void {
		global $wpdb;
		if ( $id <= 1 || '' === $slug ) {
			return;
		}
		$wpdb->update( $wpdb->posts, [ 'post_name' => $slug ], [ 'ID' => $id ], [ '%s' ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		clean_post_cache( $id );
	}

	/**
	 * Slug tokens of a stored product in its own language (term names, local `Модель` attribute).
	 *
	 * @param \WC_Product $p Product.
	 * @return array<string,string>
	 */
	private function tokens( \WC_Product $p ): array {
		$one   = function ( string $tax ) use ( $p ): string {
			$names = taxonomy_exists( $tax ) ? wp_get_post_terms( $p->get_id(), $tax, [ 'fields' => 'names' ] ) : [];
			return is_array( $names ) && 1 === count( $names ) ? (string) reset( $names ) : '';
		};
		$pairs = [];
		foreach ( $p->get_attributes( 'edit' ) as $a ) {
			if ( $a instanceof \WC_Product_Attribute && ! $a->is_taxonomy() ) {
				$pairs[] = [ $a->get_name(), implode( ', ', array_map( 'strval', $a->get_options() ) ) ];
			}
		}
		return [
			'colour' => $one( 'pa_color' ),
			'volume' => $one( 'pa_volume' ),
			'size'   => $p instanceof \WC_Product_Variable ? '' : $one( 'pa_' . Grouper::SIZE_SLUG ),
			'model'  => SlugBuilder::model_from_pairs( $pairs ),
		];
	}

	/**
	 * Title without the `, <colour>` tail that ProductBuilder::plan() appends when the name lacks the colour.
	 *
	 * @param string $title  Stored title.
	 * @param string $colour Colour term name.
	 */
	private function undecorate( string $title, string $colour ): string {
		if ( '' === $colour ) {
			return $title;
		}
		$tail = ', ' . mb_strtolower( $colour, 'UTF-8' );
		$len  = mb_strlen( $tail );
		if ( mb_strlen( $title ) > $len && mb_substr( $title, -$len ) === $tail ) {
			return mb_substr( $title, 0, mb_strlen( $title ) - $len );
		}
		return $title;
	}
}
