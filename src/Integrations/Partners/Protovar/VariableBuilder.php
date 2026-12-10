<?php
/**
 * Clean Protovar offer group -> WooCommerce variable product (UA parent + variations + RU twins), TASK-077. CRUD only.
 *
 * UA parent: type variable, title = group stem, slug = `SlugBuilder` stem slug (set once, TASK-079), description / brand /
 * category / pictures from the best offer, global `pa_*` attributes (varying Колір / Розмір / Об'єм = variation attributes; Розмір =
 * variation-only `pa_rozmir`), meta `_vx_partner = protovar`, `_vx_partner_id = protovar` (slug only: no offer id on the parent, so the
 * importer index never maps an offer to it), `_vx_group_key`, `_vx_group_state = parent`, `_vx_group_hint`. Parent price / stock come
 * from Woo (`WC_Product_Variable::sync`, once per group).
 * UA variation (one per distinct tuple, duplicate listings collapsed): SKU `PV-<winner id>` (kept when the winner changes later),
 * regular price `Engine::price( winner drop, parent )`, stock status = winner `available` (stock management off), first picture of the
 * winner, package weight / dimensions, meta `_vx_partner_id = protovar:<winner>`, `_vx_partner_ids` (all collapsed ids),
 * `_vx_pv_offers` (availability + drop price per id, used to re-elect the winner), `_vx_drop_price`, `_vx_pv_hash`.
 * RU twin: variable product linked by Polylang (`_vx_ru_untranslated = 1`, same rules as TASK-072) + RU variations (same SKU, RU
 * `pa_*` term slugs, RU media translation, `_vx_partner_id`), kept in line by mirror_ru() and the variation-save hook.
 * Nothing is ever deleted or trashed; a parent is never split or converted.
 *
 * @package Vextra\Core
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- reads OfferDto properties.

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Catalog\TermPair;
use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Multilang\ProductSync;
use Vextra\Core\Plugin;
use Vextra\Core\Pricing\Engine;
use Vextra\Core\Pricing\Rules;
use Vextra\Core\Seo\Transliterator;

final class VariableBuilder {

	private const AXIS_TAX = [
		'color'  => 'pa_color',
		'size'   => 'pa_' . Grouper::SIZE_SLUG,
		'volume' => 'pa_volume',
	];

	/**
	 * Product builder (shared helpers).
	 *
	 * @var ProductBuilder
	 */
	private ProductBuilder $b;

	/**
	 * Polylang adapter.
	 *
	 * @var Polylang
	 */
	private Polylang $pll;

	/**
	 * Offer ids that already are imported simple products (merged into this group now): their new variation is not a NEW offer, so it
	 * gets no `_vx_pv_created_day` stamp (TASK-082 day counter).
	 *
	 * @var array<string,bool>
	 */
	private array $known = [];

	public function __construct( ?ProductBuilder $builder = null, ?Polylang $pll = null ) {
		if ( null === $pll ) {
			$p   = Plugin::instance()->integration( 'polylang' );
			$pll = $p instanceof Polylang ? $p : new Polylang();
		}
		$this->pll = $pll;
		$this->b   = $builder ?? new ProductBuilder( $pll, new Images( $pll ) );
	}

	/**
	 * Offers of the next build() / update() that already are imported simple products (TASK-082; Importer passes them through).
	 *
	 * @param string[] $offer_ids Offer ids.
	 */
	public function known_offers( array $offer_ids ): void {
		$this->known = array_fill_keys( array_map( 'strval', $offer_ids ), true );
	}

	/**
	 * Hook: a UA Protovar variation saved outside our writes (re-price, manual edit) -> RU twin variation price / stock follow.
	 */
	public function register(): void {
		add_action( 'woocommerce_update_product_variation', [ $this, 'on_variation_saved' ], 30, 2 );
	}

	/**
	 * Mirror one UA variation to its RU twin.
	 *
	 * @param mixed $id        Variation id.
	 * @param mixed $variation Variation.
	 */
	public function on_variation_saved( $id, $variation = null ): void {
		if ( ProductSync::is_running() ) {
			return;
		}
		$v = $variation instanceof \WC_Product_Variation ? $variation : wc_get_product( (int) $id );
		if ( ! $v instanceof \WC_Product_Variation || '' === (string) $v->get_meta( ProductBuilder::META_IDS, true ) ) {
			return;
		}
		$parent = wc_get_product( $v->get_parent_id() );
		if ( $parent instanceof \WC_Product_Variable ) {
			$this->mirror_ru( $parent, false );
		}
	}

	/**
	 * UA Protovar variations: offer id => [variation id, parent id, parent group key]. One query.
	 *
	 * @return array<string,array{0:int,1:int,2:string}>
	 */
	public static function index(): array {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT v.ID AS vid, v.post_parent AS pid, m.meta_value AS ids, k.meta_value AS gk FROM {$wpdb->posts} v
				INNER JOIN {$wpdb->postmeta} m ON m.post_id = v.ID AND m.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} k ON k.post_id = v.post_parent AND k.meta_key = %s
				WHERE v.post_type = 'product_variation' AND v.post_status <> 'trash' ORDER BY v.ID ASC",
				ProductBuilder::META_IDS,
				ProductBuilder::META_GROUP_KEY
			),
			ARRAY_A
		);
		$out  = [];
		foreach ( (array) $rows as $r ) {
			foreach ( self::ids( (string) $r['ids'] ) as $oid ) {
				$out[ $oid ] ??= [ (int) $r['vid'], (int) $r['pid'], (string) $r['gk'] ];
			}
		}
		return $out;
	}

	/**
	 * UA parents: group key => parent id (not trashed). One query.
	 *
	 * @return array<string,int>
	 */
	public static function parents(): array {
		global $wpdb;
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT k.meta_value AS gk, p.ID AS id FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s AND s.meta_value = 'parent'
				INNER JOIN {$wpdb->postmeta} k ON k.post_id = p.ID AND k.meta_key = %s
				WHERE p.post_type = 'product' AND p.post_status <> 'trash' ORDER BY p.ID ASC",
				ProductBuilder::META_GROUP_ST,
				ProductBuilder::META_GROUP_KEY
			),
			ARRAY_A
		);
		$out  = [];
		foreach ( (array) $rows as $r ) {
			if ( Grouper::valid_key( (string) $r['gk'] ) ) {
				$out[ (string) $r['gk'] ] ??= (int) $r['id'];
			}
		}
		return $out;
	}

	/**
	 * Offer ids of a `_vx_partner_ids` value.
	 *
	 * @param string $raw Comma list.
	 * @return string[]
	 */
	public static function ids( string $raw ): array {
		$out = [];
		foreach ( explode( ',', $raw ) as $id ) {
			$id = trim( $id );
			if ( 1 === preg_match( '/^[A-Za-z0-9_\-]{1,40}$/', $id ) ) {
				$out[] = $id;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Current winner of a UA variation from its stored offer states (one function for Sync, PreFlight and Merger).
	 *
	 * @param \WC_Product $v UA variation.
	 */
	public static function winner( \WC_Product $v ): string {
		$states = json_decode( (string) $v->get_meta( ProductBuilder::META_OFFERS, true ), true );
		$av     = [];
		foreach ( self::ids( (string) $v->get_meta( ProductBuilder::META_IDS, true ) ) as $id ) {
			$av[ $id ] = is_array( $states ) && ! empty( $states[ $id ][0] );
		}
		return Grouper::elect( $av );
	}

	/**
	 * Create the parent + variations + RU twin for a clean group. Returns WP_Error when no variation passes the gate (nothing written).
	 *
	 * @param array<string,OfferDto> $offers  Offer id => offer (whole group).
	 * @param array<string,mixed>    $a       Grouper::assess().
	 * @param string                 $key     Group key.
	 * @param int                    $term_id Mapped UA term.
	 * @param Rules                  $rules   Rules.
	 * @return array{id:int,ru:int,status:string,variations:array<string,int>}|\WP_Error
	 */
	public function build( array $offers, array $a, string $key, int $term_id, Rules $rules ): array|\WP_Error {
		if ( $term_id <= 0 || ! CategoryMap::term_ok( $term_id ) ) {
			return new \WP_Error( 'vx_pv_group_term', 'категорію не зіставлено' );
		}
		$units = $this->passing_units( $offers, (array) $a['units'], $term_id, $rules );
		if ( array() === $units ) {
			return new \WP_Error( 'vx_pv_group_empty', 'жодна варіація не пройшла перевірку (ціна / фото)' );
		}
		$best = $offers[ (string) $a['best'] ] ?? reset( $offers );
		$plan = $this->b->plan( $best, $term_id );
		$stem = (string) $a['stem'];
		$slug = $this->b->slugs()->resolve( $stem, 'uk', [], 'parent', $this->slug_ids( $key ) );

		try {
			$p = new \WC_Product_Variable();
			$p->set_name( $stem );
			$p->set_slug( $slug );
			$p->set_status( 'draft' );
			$p->set_catalog_visibility( 'visible' );
			$p->set_manage_stock( false );
			$p->set_category_ids( [ $term_id ] );
			$this->parent_content( $p, $best, $plan, $a, $units, $term_id );
			$p->update_meta_data( ProductBuilder::META_PARTNER, ProductBuilder::PARTNER );
			$p->update_meta_data( ProductBuilder::META_ID, ProductBuilder::PARTNER );
			$p->update_meta_data( ProductBuilder::META_GROUP_KEY, $key );
			$p->update_meta_data( ProductBuilder::META_GROUP_ST, 'parent' );
			$p->update_meta_data( ProductBuilder::META_SYNCED, time() );
			$id = (int) $p->save();
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'vx_pv_group_create', $e->getMessage() );
		}
		if ( $id <= 1 ) {
			return new \WP_Error( 'vx_pv_group_create', 'Товар не створено.' );
		}
		$this->pll->set_post_language( $id, $this->pll->default_language() );
		$this->b->brand( $id, (string) $plan['vendor'] );
		$pics = $this->b->images()->attach( (array) $plan['pics'], $id, $slug, $stem, $best->id );

		$made = [];
		foreach ( $units as $u ) {
			$vid = $this->save_variation( null, $id, $u, $offers, $rules, $slug, $stem );
			if ( $vid > 0 ) {
				foreach ( (array) $u['ids'] as $oid ) {
					$made[ (string) $oid ] = $vid;
				}
			}
		}
		\WC_Product_Variable::sync( $id );
		$p = wc_get_product( $id );
		if ( ! $p instanceof \WC_Product_Variable ) {
			return new \WP_Error( 'vx_pv_group_create', 'Товар зник після створення.' );
		}
		$this->b->set_images( $p, $pics, (array) $plan['pics'] );
		$reasons = array() === $made ? [ 'немає варіацій' ] : [];
		if ( ! $p->get_image_id( 'edit' ) ) {
			$reasons[] = 'немає фото';
		}
		$status = $this->publish_gate( $p, $reasons, $key );
		$p->save();
		$ru = $this->create_twin( $p, $best, $plan, $a, $term_id, $status );
		EventLog::add( 'info', 'import', sprintf( 'Створено товар з варіаціями «%s»: %d варіацій з %d пропозицій.', $stem, count( array_unique( $made ) ), count( $offers ) ), [ 'product' => $id ] );
		return [
			'id'         => $id,
			'ru'         => $ru,
			'status'     => $status,
			'variations' => $made,
		];
	}

	/**
	 * Sync an existing parent with the current offers of its group: known offers update their variation (winner re-elected, price,
	 * stock, content by hash), new tuples become new variations when `$allow_new`, offers of a variation missing from a complete feed
	 * are flagged; the variation goes out of stock only when ALL its offers are gone. Never splits, never changes the type or URL.
	 *
	 * @param \WC_Product_Variable   $p         UA parent.
	 * @param array<string,OfferDto> $offers    Offer id => offer (current members, may be empty).
	 * @param array<string,mixed>    $a         Grouper::assess() of the members (units used for new variations).
	 * @param int                    $term_id   Mapped term (0 = keep).
	 * @param Rules                  $rules     Rules.
	 * @param bool                   $complete  Complete feed (missing detection allowed).
	 * @param bool                   $allow_new New variations allowed (group still clean or decision merge).
	 * @return array{created:int,updated:int,unchanged:int,missing:int,rejected:string[]}
	 */
	public function update( \WC_Product_Variable $p, array $offers, array $a, int $term_id, Rules $rules, bool $complete, bool $allow_new ): array {
		$out      = [
			'created'   => 0,
			'updated'   => 0,
			'unchanged' => 0,
			'missing'   => 0,
			'rejected'  => [],
		];
		$id       = $p->get_id();
		$slug     = (string) $p->get_slug( 'edit' );
		$stem     = (string) $p->get_name( 'edit' );
		$children = [];
		$by_offer = [];
		foreach ( $p->get_children() as $cid ) {
			$v = wc_get_product( $cid );
			if ( ! $v instanceof \WC_Product_Variation || '' === (string) $v->get_meta( ProductBuilder::META_IDS, true ) ) {
				continue;
			}
			$children[ $cid ] = $v;
			foreach ( self::ids( (string) $v->get_meta( ProductBuilder::META_IDS, true ) ) as $oid ) {
				$by_offer[ $oid ] = $cid;
			}
		}
		$touched = [];
		$changed = false;
		foreach ( (array) $a['units'] as $u ) {
			$vid = 0;
			foreach ( (array) $u['ids'] as $oid ) {
				if ( isset( $by_offer[ (string) $oid ] ) ) {
					$vid = $by_offer[ (string) $oid ];
					break;
				}
			}
			if ( 0 === $vid ) {
				$vid = $this->match_tuple( $children, (array) $u['tuple'] );
			}
			if ( $vid > 0 ) {
				$touched[ $vid ]                        = true;
				$res                                    = $this->refresh_variation( $children[ $vid ], $u, $offers, $rules, $slug, $stem );
				$out[ $res ? 'updated' : 'unchanged' ] += 1;
				$changed                                = $changed || $res;
				continue;
			}
			if ( ! $allow_new ) {
				foreach ( (array) $u['ids'] as $oid ) {
					$out['rejected'][] = (string) $oid;
				}
				continue;
			}
			$units = $this->passing_units( $offers, [ $u ], $term_id > 0 ? $term_id : (int) ( $p->get_category_ids()[0] ?? 0 ), $rules );
			if ( array() === $units ) {
				continue;
			}
			$this->ensure_axis_options( $p, $units[0] );
			$p   = wc_get_product( $id );
			$p   = $p instanceof \WC_Product_Variable ? $p : null;
			$nid = null === $p ? 0 : $this->save_variation( null, $id, $units[0], $offers, $rules, $slug, $stem );
			if ( $nid > 0 ) {
				++$out['created'];
				$changed         = true;
				$touched[ $nid ] = true;
				EventLog::add( 'info', 'sync', 'Нова варіація у товарі «' . $stem . '» (пропозиція #' . (string) $units[0]['winner'] . ').', [ 'product' => $id ] );
			}
			if ( null === $p ) {
				break;
			}
		}
		if ( $complete ) {
			foreach ( $children as $cid => $v ) {
				if ( isset( $touched[ $cid ] ) ) {
					continue;
				}
				if ( $this->mark_missing( $v ) ) {
					++$out['missing'];
					$changed = true;
				}
			}
		}
		$p = wc_get_product( $id );
		if ( $p instanceof \WC_Product_Variable ) {
			if ( $this->refresh_parent( $p, $offers, $a, $term_id ) ) {
				$changed = true;
			}
			if ( $changed ) {
				\WC_Product_Variable::sync( $id );
				$p = wc_get_product( $id );
				if ( $p instanceof \WC_Product_Variable ) {
					if ( 'draft' === $p->get_status( 'edit' ) && '' !== (string) $p->get_meta( ProductBuilder::META_DRAFT, true ) && $p->get_image_id( 'edit' ) && array() !== $p->get_children() ) {
						$this->publish_gate( $p, [], (string) $p->get_meta( ProductBuilder::META_GROUP_KEY, true ) );
						$p->save();
					}
					$this->mirror_ru( $p, true );
				}
			} else {
				$p->update_meta_data( ProductBuilder::META_SYNCED, time() );
				$p->save_meta_data();
			}
		}
		return $out;
	}

	/**
	 * Every offer of a parent left the feed: all variations out of stock (flagged), parent stays published.
	 *
	 * @param int $parent_id UA parent.
	 */
	public function parent_missing( int $parent_id ): bool {
		$p = wc_get_product( $parent_id );
		if ( ! $p instanceof \WC_Product_Variable ) {
			return false;
		}
		$any = false;
		foreach ( $p->get_children() as $cid ) {
			$v = wc_get_product( $cid );
			if ( $v instanceof \WC_Product_Variation && '' !== (string) $v->get_meta( ProductBuilder::META_IDS, true ) && $this->mark_missing( $v ) ) {
				$any = true;
			}
		}
		if ( $any ) {
			\WC_Product_Variable::sync( $parent_id );
			$fresh = wc_get_product( $parent_id );
			if ( $fresh instanceof \WC_Product_Variable ) {
				$this->mirror_ru( $fresh, false );
			}
		}
		return $any;
	}

	/**
	 * Bring the RU twin (parent + variations) in line with the UA parent: RU variations created / updated (SKU, price, stock, image,
	 * package, partner id, RU attribute slugs). No-op without a RU parent.
	 *
	 * @param \WC_Product_Variable $ua      UA parent.
	 * @param bool                 $resync  Run ProductSync for the parent fields first.
	 */
	public function mirror_ru( \WC_Product_Variable $ua, bool $resync ): void {
		ProductSync::lookup_any_language(); // Direct lookup-table writes (option «direct updates») see the RU terms too.
		try {
			$this->mirror_ru_inner( $ua, $resync );
		} finally {
			ProductSync::lookup_language_done();
		}
	}

	/**
	 * Body of mirror_ru().
	 *
	 * @param \WC_Product_Variable $ua     UA parent.
	 * @param bool                 $resync Run ProductSync first.
	 */
	private function mirror_ru_inner( \WC_Product_Variable $ua, bool $resync ): void {
		$ru_id = $this->pll->translate_post( $ua->get_id(), 'ru' );
		if ( $ru_id <= 0 || $ru_id === $ua->get_id() ) {
			return;
		}
		if ( $resync ) {
			( new ProductSync( $this->pll ) )->sync_from( $ua, true, false );
		}
		$ru = wc_get_product( $ru_id );
		if ( ! $ru instanceof \WC_Product_Variable ) {
			return;
		}
		$twins = [];
		foreach ( $ru->get_children() as $cid ) {
			$c = wc_get_product( $cid );
			if ( $c instanceof \WC_Product_Variation ) {
				$twins[ (string) $c->get_sku( 'edit' ) ] = $c;
			}
		}
		$dirty = false;
		ProductSync::guarded(
			function () use ( $ua, $ru_id, &$twins, &$dirty ): void {
				foreach ( $ua->get_children() as $cid ) {
					$v = wc_get_product( $cid );
					if ( ! $v instanceof \WC_Product_Variation || '' === (string) $v->get_sku( 'edit' ) ) {
						continue;
					}
					$t = $twins[ (string) $v->get_sku( 'edit' ) ] ?? null;
					if ( $this->mirror_variation( $v, $t, $ru_id ) ) {
						$dirty = true;
					}
				}
			}
		);
		if ( $dirty ) {
			\WC_Product_Variable::sync( $ru_id );
		}
	}

	/**
	 * Units whose winner passes the gate (price, usable picture), each extended with the computed price.
	 *
	 * @param array<string,OfferDto>         $offers  Offers.
	 * @param array<int,array<string,mixed>> $units   assess() units.
	 * @param int                            $term_id Term.
	 * @param Rules                          $rules   Rules.
	 * @return array<int,array<string,mixed>>
	 */
	private function passing_units( array $offers, array $units, int $term_id, Rules $rules ): array {
		$out = [];
		foreach ( $units as $u ) {
			$w = $offers[ (string) $u['winner'] ] ?? null;
			if ( ! $w instanceof OfferDto ) {
				continue;
			}
			$price = $w->price > 0 ? Engine::price( $w->price, null, $rules, [ $term_id ] ) : new \WP_Error( 'vx_price', 'немає ціни' );
			$pic   = '';
			foreach ( $w->pictures as $url ) {
				if ( Images::url_ok( (string) $url ) ) {
					$pic = (string) $url;
					break;
				}
			}
			if ( is_wp_error( $price ) || '' === $pic ) {
				EventLog::add( 'warning', 'import', 'Протовар #' . $w->id . ': варіацію не створено — ' . ( is_wp_error( $price ) ? 'немає ціни' : 'немає придатного фото' ) . '.' );
				continue;
			}
			$u['pic'] = $pic;
			$out[]    = $u;
		}
		return $out;
	}

	/**
	 * Create (null) or rewrite a UA variation from a unit.
	 *
	 * @param \WC_Product_Variation|null $v      Existing variation.
	 * @param int                        $pid    Parent id.
	 * @param array<string,mixed>        $u      Unit (+ pic).
	 * @param array<string,OfferDto>     $offers Offers.
	 * @param Rules                      $rules  Rules.
	 * @param string                     $slug   Parent slug (file names).
	 * @param string                     $stem   Parent title (alt).
	 * @return int Variation id (0 = failed).
	 */
	private function save_variation( ?\WC_Product_Variation $v, int $pid, array $u, array $offers, Rules $rules, string $slug, string $stem ): int {
		$w = $offers[ (string) $u['winner'] ];
		try {
			$new = null === $v;
			$v ??= new \WC_Product_Variation();
			if ( $new ) {
				$v->set_parent_id( $pid );
				$v->set_status( 'publish' );
				$v->set_manage_stock( false );
				$attrs = [];
				$label = [];
				foreach ( (array) $u['tuple'] as $axis => $pair ) {
					$tax = self::AXIS_TAX[ $axis ] ?? '';
					$tid = '' === $tax ? 0 : $this->b->ensure_term( $tax, (string) $pair[0], (string) $pair[1] );
					$t   = $tid > 0 ? get_term( $tid, $tax ) : null;
					if ( $t instanceof \WP_Term ) {
						$attrs[ $tax ] = $t->slug;
						$label[]       = mb_strtolower( (string) $pair[0], 'UTF-8' );
					}
				}
				$v->set_attributes( $attrs );
				if ( array() === array_intersect_key( $this->known, array_flip( array_map( 'strval', (array) $u['ids'] ) ) ) ) {
					$v->update_meta_data( ProductBuilder::META_CREATED_DAY, NewQueue::today() ); // A new offer, not a merged simple product.
				}
				$vslug = $slug . ( array() !== $label ? '-' . ( new Transliterator() )->transliterate( implode( ' ', $label ), 'uk', 30 ) : '' );
				$img   = $this->b->images()->attach( [ (string) ( $u['pic'] ?? '' ) ], $pid, $vslug, $stem . ( array() !== $label ? ', ' . implode( ', ', $label ) : '' ), $w->id );
				$v->set_image_id( $img[0] ?? 0 );
			}
			$this->variation_fields( $v, $u, $offers, $pid, $rules );
			$vid = (int) $v->save();
			if ( $new && $vid > 0 ) {
				$sku = 'PV-' . preg_replace( '/[^A-Za-z0-9\-]/', '', (string) $u['winner'] );
				try {
					$v->set_sku( $sku );
					$v->save();
				} catch ( \Throwable $e ) {
					EventLog::add( 'warning', 'import', 'Варіація без SKU ' . $sku . ' (зайнятий): ' . $e->getMessage(), [ 'product' => $pid ] );
				}
			}
			return $vid;
		} catch ( \Throwable $e ) {
			EventLog::add( 'error', 'import', 'Протовар #' . $w->id . ': варіацію не збережено (' . $e->getMessage() . ').', [ 'product' => $pid ] );
			return 0;
		}
	}

	/**
	 * Price / stock / package / partner meta of a UA variation (no save).
	 *
	 * @param \WC_Product_Variation  $v      Variation.
	 * @param array<string,mixed>    $u      Unit.
	 * @param array<string,OfferDto> $offers Offers.
	 * @param int                    $pid    Parent id (price rules: product override + category of the parent).
	 * @param Rules                  $rules  Rules.
	 */
	private function variation_fields( \WC_Product_Variation $v, array $u, array $offers, int $pid, Rules $rules ): void {
		$states = json_decode( (string) $v->get_meta( ProductBuilder::META_OFFERS, true ), true );
		$states = is_array( $states ) ? $states : [];
		$ids    = self::ids( (string) $v->get_meta( ProductBuilder::META_IDS, true ) );
		foreach ( (array) $u['ids'] as $oid ) {
			$oid = (string) $oid;
			$o   = $offers[ $oid ] ?? null;
			if ( $o instanceof OfferDto ) {
				$states[ $oid ] = [ $o->available ? 1 : 0, round( $o->price, 2 ) ];
				$ids[]          = $oid;
			}
		}
		$ids = array_values( array_unique( array_map( 'strval', $ids ) ) );
		$av  = [];
		foreach ( $ids as $oid ) {
			$av[ $oid ] = ! empty( $states[ $oid ][0] ) && isset( $offers[ $oid ] );
		}
		$winner = Grouper::elect( $av );
		$w      = $offers[ $winner ] ?? $offers[ (string) $u['winner'] ];
		$drop   = (float) $w->price;
		$price  = $drop > 0 ? Engine::price( $drop, $pid, $rules ) : null;
		if ( is_array( $price ) && (string) $price['price'] !== (string) $v->get_regular_price( 'edit' ) ) {
			$v->set_regular_price( (string) $price['price'] );
		}
		$v->set_stock_status( $w->available ? 'instock' : 'outofstock' );
		$pkg = (array) AttributeNormalizer::classify( $w->params )['package'];
		$v->set_weight( isset( $pkg['weight'] ) ? wc_format_decimal( $pkg['weight'] ) : '' );
		$v->set_length( isset( $pkg['length'] ) ? wc_format_decimal( $pkg['length'] ) : '' );
		$v->set_width( isset( $pkg['width'] ) ? wc_format_decimal( $pkg['width'] ) : '' );
		$v->set_height( isset( $pkg['height'] ) ? wc_format_decimal( $pkg['height'] ) : '' );
		if ( abs( (float) $v->get_meta( ProductBuilder::META_DROP, true ) - $drop ) > 0.001 ) {
			$v->update_meta_data( ProductBuilder::META_DROP, wc_format_decimal( $drop, 2 ) );
			$v->update_meta_data( ProductBuilder::META_DROP_AT, current_time( 'mysql' ) );
		}
		$v->update_meta_data( ProductBuilder::META_PARTNER, ProductBuilder::PARTNER );
		$v->update_meta_data( ProductBuilder::META_ID, ProductBuilder::PARTNER . ':' . $w->id );
		$v->update_meta_data( ProductBuilder::META_IDS, implode( ',', $ids ) );
		$v->update_meta_data( ProductBuilder::META_OFFERS, (string) wp_json_encode( array_intersect_key( $states, array_flip( $ids ) ) ) );
		$v->update_meta_data( ProductBuilder::META_HASH, self::unit_hash( $u, $offers ) );
		$v->update_meta_data( ProductBuilder::META_SYNCED, time() );
		$v->delete_meta_data( ProductBuilder::META_MISSING );
	}

	/**
	 * Update an existing UA variation when its unit hash changed (or it was missing-flagged).
	 *
	 * @param \WC_Product_Variation  $v      Variation.
	 * @param array<string,mixed>    $u      Unit.
	 * @param array<string,OfferDto> $offers Offers.
	 * @param Rules                  $rules  Rules.
	 * @param string                 $slug   Parent slug.
	 * @param string                 $stem   Parent title.
	 * @return bool Written.
	 */
	private function refresh_variation( \WC_Product_Variation $v, array $u, array $offers, Rules $rules, string $slug, string $stem ): bool {
		$known   = self::ids( (string) $v->get_meta( ProductBuilder::META_IDS, true ) );
		$present = array_values( array_filter( $known, static fn( string $id ): bool => isset( $offers[ $id ] ) ) );
		// Offers of the variation that are not in this unit but still in the feed elsewhere are kept as they are (no split).
		$u['ids'] = array_values( array_unique( array_merge( array_map( 'strval', (array) $u['ids'] ), $present ) ) );
		$fresh    = '' === (string) $v->get_meta( ProductBuilder::META_MISSING, true )
			&& self::unit_hash( $u, $offers ) === (string) $v->get_meta( ProductBuilder::META_HASH, true )
			&& array() === array_diff( $u['ids'], $known );
		if ( $fresh ) {
			if ( (int) $v->get_meta( ProductBuilder::META_SYNCED, true ) < time() - ProductBuilder::SYNC_REFRESH ) {
				$v->update_meta_data( ProductBuilder::META_SYNCED, time() );
				$v->save_meta_data();
			}
			return false;
		}
		$before = [ $v->get_regular_price( 'edit' ), $v->get_stock_status( 'edit' ), (string) $v->get_meta( ProductBuilder::META_ID, true ) ];
		$this->variation_fields( $v, $u, $offers, $v->get_parent_id(), $rules );
		$this->refresh_variation_picture( $v, $u, $offers, $slug, $stem );
		$v->save();
		$after = [ $v->get_regular_price( 'edit' ), $v->get_stock_status( 'edit' ), (string) $v->get_meta( ProductBuilder::META_ID, true ) ];
		if ( $before[2] !== $after[2] ) {
			EventLog::add( 'info', 'sync', 'Варіація: переможець змінився (' . $before[2] . ' → ' . $after[2] . ').', [ 'product' => $v->get_parent_id() ] );
		}
		return true;
	}

	/**
	 * Variation picture (TASK-087 C6): attached when missing; replaced when the winner's first usable feed picture changed AND the current
	 * image is still a feed image (carries the source-URL sha1 meta: an image the owner uploaded stays). Untouched while the parent has
	 * `_vx_lock_content`. Idempotent: an unchanged feed picture (same URL sha1) writes nothing; the media is deduped by source URL.
	 *
	 * @param \WC_Product_Variation  $v      Variation (not saved).
	 * @param array<string,mixed>    $u      Unit.
	 * @param array<string,OfferDto> $offers Offers.
	 * @param string                 $slug   Parent slug.
	 * @param string                 $stem   Parent title.
	 */
	private function refresh_variation_picture( \WC_Product_Variation $v, array $u, array $offers, string $slug, string $stem ): void {
		$w = $offers[ (string) $u['winner'] ] ?? null;
		if ( ! $w instanceof OfferDto ) {
			return;
		}
		$url = '';
		foreach ( $w->pictures as $cand ) {
			if ( Images::url_ok( (string) $cand ) ) {
				$url = (string) $cand;
				break;
			}
		}
		if ( '' === $url ) {
			return;
		}
		$cur = (int) $v->get_image_id( 'edit' );
		if ( $cur > 0 ) {
			$sha = (string) get_post_meta( $cur, Images::SHA_META, true );
			if ( '' === $sha || sha1( $url ) === $sha ) {
				return; // Owner's own image, or already the feed picture.
			}
		}
		$parent = wc_get_product( $v->get_parent_id() );
		if ( $parent instanceof \WC_Product && self::content_locked( $parent ) ) {
			return;
		}
		$img = $this->b->images()->attach( [ $url ], $v->get_parent_id(), $slug, $stem, $w->id );
		if ( ! empty( $img[0] ) ) {
			$v->set_image_id( (int) $img[0] );
		}
	}

	/**
	 * Parent gallery refresh (TASK-087 C6): re-attach the plan's pictures when their list changed and the current featured image is still a
	 * feed image (or none). Called only from refresh_parent(), i.e. never under `_vx_lock_content`.
	 *
	 * @param \WC_Product_Variable $p    Parent (not saved).
	 * @param array<string,mixed>  $plan ProductBuilder::plan( best ).
	 * @param OfferDto             $best Best offer.
	 */
	private function refresh_parent_pictures( \WC_Product_Variable $p, array $plan, OfferDto $best ): void {
		$urls = array_values( (array) $plan['pics'] );
		if ( array() === $urls || md5( (string) wp_json_encode( $urls ) ) === (string) $p->get_meta( ProductBuilder::META_PICS, true ) ) {
			return;
		}
		$cur = (int) $p->get_image_id( 'edit' );
		if ( $cur > 0 && '' === (string) get_post_meta( $cur, Images::SHA_META, true ) ) {
			return; // The owner replaced the featured image: it wins.
		}
		$ids = $this->b->images()->attach( $urls, $p->get_id(), (string) $p->get_slug( 'edit' ), (string) $p->get_name( 'edit' ), $best->id );
		if ( array() !== $ids ) {
			$this->b->set_images( $p, $ids, $urls );
		}
	}

	/**
	 * `_vx_lock_content` set (non-empty, not '0').
	 *
	 * @param \WC_Product $p Product.
	 */
	private static function content_locked( \WC_Product $p ): bool {
		$v = (string) $p->get_meta( ProductBuilder::META_LOCK, true );
		return '' !== $v && '0' !== $v;
	}

	/**
	 * Variation of these children carrying the tuple (attribute slugs), 0 = none.
	 *
	 * @param array<int,\WC_Product_Variation>       $children Children.
	 * @param array<string,array{0:string,1:string}> $tuple Tuple.
	 */
	private function match_tuple( array $children, array $tuple ): int {
		if ( array() === $tuple ) {
			return 0;
		}
		$want = [];
		foreach ( $tuple as $axis => $pair ) {
			$tax = self::AXIS_TAX[ $axis ] ?? '';
			$tid = '' === $tax ? 0 : $this->b->ensure_term( $tax, (string) $pair[0], (string) $pair[1] );
			$t   = $tid > 0 ? get_term( $tid, $tax ) : null;
			if ( ! $t instanceof \WP_Term ) {
				return 0;
			}
			$want[ $tax ] = $t->slug;
		}
		foreach ( $children as $cid => $v ) {
			$have = $v->get_attributes( 'edit' );
			$ok   = true;
			foreach ( $want as $tax => $slug ) {
				if ( (string) ( $have[ $tax ] ?? '' ) !== $slug ) {
					$ok = false;
					break;
				}
			}
			if ( $ok && count( $have ) === count( $want ) ) {
				return (int) $cid;
			}
		}
		return 0;
	}

	/**
	 * A new variation's values exist as options of the parent's variation attributes (parent saved when it changed).
	 *
	 * @param \WC_Product_Variable $p Parent.
	 * @param array<string,mixed>  $u Unit.
	 */
	private function ensure_axis_options( \WC_Product_Variable $p, array $u ): void {
		$attrs = $p->get_attributes( 'edit' );
		$dirty = false;
		$pos   = count( $attrs );
		foreach ( (array) $u['tuple'] as $axis => $pair ) {
			$tax = self::AXIS_TAX[ $axis ] ?? '';
			$tid = '' === $tax ? 0 : $this->b->ensure_term( $tax, (string) $pair[0], (string) $pair[1] );
			if ( $tid <= 0 ) {
				continue;
			}
			$a = $attrs[ $tax ] ?? null;
			if ( ! $a instanceof \WC_Product_Attribute ) {
				$a = new \WC_Product_Attribute();
				$a->set_id( function_exists( 'wc_attribute_taxonomy_id_by_name' ) ? (int) wc_attribute_taxonomy_id_by_name( $tax ) : 0 );
				$a->set_name( $tax );
				$a->set_options( [] );
				$a->set_position( $pos++ );
				$a->set_visible( true );
			}
			$opts = array_map( 'intval', (array) $a->get_options() );
			if ( ! in_array( $tid, $opts, true ) || ! $a->get_variation() ) {
				$opts[] = $tid;
				$a->set_options( array_values( array_unique( $opts ) ) );
				$a->set_variation( true );
				$attrs[ $tax ] = $a;
				$dirty         = true;
			}
		}
		if ( $dirty ) {
			$p->set_attributes( $attrs );
			$p->save();
		}
	}

	/**
	 * Parent description / attributes / brand / pictures / meta (create and content update).
	 *
	 * @param \WC_Product_Variable           $p       Parent.
	 * @param OfferDto                       $best    Best offer.
	 * @param array<string,mixed>            $plan    ProductBuilder::plan( best ).
	 * @param array<string,mixed>            $a       assess().
	 * @param array<int,array<string,mixed>> $units   Units with variations.
	 * @param int                            $term_id Term.
	 */
	private function parent_content( \WC_Product_Variable $p, OfferDto $best, array $plan, array $a, array $units, int $term_id ): void {
		$attrs = (array) $plan['attrs'];
		$axes  = (array) $a['axes'];
		foreach ( $axes as $axis ) {
			$slug = 'size' === $axis ? Grouper::SIZE_SLUG : $axis;
			$vals = [];
			foreach ( $units as $u ) {
				$pair = $u['tuple'][ $axis ] ?? null;
				if ( is_array( $pair ) ) {
					$vals[ mb_strtolower( (string) $pair[0], 'UTF-8' ) ] = [ (string) $pair[0], (string) $pair[1] ];
				}
			}
			$attrs['global'][ $slug ] = array_values( $vals );
			if ( 'size' === $axis ) {
				$attrs['local'] = array_values( array_filter( (array) $attrs['local'], static fn( $pair ): bool => 1 !== preg_match( '/^(розмір|размер)$/iu', (string) $pair[0] ) ) );
			}
		}
		$list = $this->b->attributes( $attrs );
		foreach ( $axes as $axis ) {
			$tax = self::AXIS_TAX[ $axis ];
			if ( isset( $list[ $tax ] ) ) {
				$list[ $tax ]->set_variation( true );
			}
		}
		$p->set_attributes( $list );
		TextState::apply_feed_text( $p, (string) $plan['desc'] ); // Description + state + hash + thin only while the text is not protected (TASK-081).
		$p->update_meta_data( ProductBuilder::META_SKU, mb_substr( sanitize_text_field( $best->vendorCode ), 0, 64 ) );
		$p->update_meta_data( ProductBuilder::META_GROUP, AttributeNormalizer::group_hint( (string) $plan['name_ua'], $term_id ) );
		$p->update_meta_data( ProductBuilder::META_CHASH, self::content_hash( $best, $a ) );
		$p->update_meta_data( ProductBuilder::META_HASH, md5( $best->id . '|' . self::content_hash( $best, $a ) ) );
	}

	/**
	 * Parent content refresh when the best offer's content changed (not when `_vx_lock_content`). Title kept unless the stem changed;
	 * slug never. Saves only on change.
	 *
	 * @param \WC_Product_Variable   $p       Parent.
	 * @param array<string,OfferDto> $offers  Offers.
	 * @param array<string,mixed>    $a       assess().
	 * @param int                    $term_id Term.
	 * @return bool Saved.
	 */
	private function refresh_parent( \WC_Product_Variable $p, array $offers, array $a, int $term_id ): bool {
		$best = $offers[ (string) ( $a['best'] ?? '' ) ] ?? null;
		if ( ! $best instanceof OfferDto ) {
			return false;
		}
		$locked = '' !== (string) $p->get_meta( ProductBuilder::META_LOCK, true ) && '0' !== (string) $p->get_meta( ProductBuilder::META_LOCK, true );
		if ( $locked || self::content_hash( $best, $a ) === (string) $p->get_meta( ProductBuilder::META_CHASH, true ) ) {
			return false;
		}
		$term  = $term_id > 0 ? $term_id : (int) ( $p->get_category_ids()[0] ?? 0 );
		$plan  = $this->b->plan( $best, $term );
		$units = [];
		foreach ( $p->get_children() as $cid ) {
			$v = wc_get_product( $cid );
			if ( ! $v instanceof \WC_Product_Variation ) {
				continue;
			}
			$tuple = [];
			foreach ( (array) $a['axes'] as $axis ) {
				$tax  = self::AXIS_TAX[ $axis ];
				$slug = (string) ( $v->get_attributes( 'edit' )[ $tax ] ?? '' );
				$t    = '' === $slug ? null : get_term_by( 'slug', $slug, $tax );
				if ( $t instanceof \WP_Term ) {
					$ru             = $this->pll->translate_term( (int) $t->term_id, 'ru' );
					$rt             = $ru > 0 ? get_term( $ru, $tax ) : null;
					$tuple[ $axis ] = [ html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' ), $rt instanceof \WP_Term ? html_entity_decode( $rt->name, ENT_QUOTES, 'UTF-8' ) : html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' ) ];
				}
			}
			$units[] = [ 'tuple' => $tuple ];
		}
		if ( '' !== (string) $a['stem'] && (string) $a['stem'] !== (string) $p->get_name( 'edit' ) ) {
			$this->b->refresh_alts( $p, (string) $p->get_name( 'edit' ), (string) $a['stem'] );
			$p->set_name( (string) $a['stem'] );
		}
		$this->parent_content( $p, $best, $plan, $a, $units, $term );
		$this->refresh_parent_pictures( $p, $plan, $best );
		$this->b->brand( $p->get_id(), (string) $plan['vendor'] );
		$p->save();
		$ru_id = $this->pll->translate_post( $p->get_id(), 'ru' );
		$t     = $ru_id > 0 ? wc_get_product( $ru_id ) : null;
		if ( $t instanceof \WC_Product && '1' === (string) $t->get_meta( ProductBuilder::META_RU, true ) ) {
			$t->set_name( '' !== (string) $a['stem_ru'] ? (string) $a['stem_ru'] : (string) $a['stem'] );
			TextState::apply_feed_text( $t, (string) $plan['desc'] ); // Own state / lock / hash / thin (TASK-081).
			ProductSync::guarded( static fn() => $t->save() );
		}
		return true;
	}

	/**
	 * Publish gate of a parent: >= 1 variation, picture, mapped category; else draft + reason (promoted by a later sync).
	 *
	 * @param \WC_Product_Variable $p       Parent (not saved).
	 * @param string[]             $reasons Reasons.
	 * @param string               $key     Group key (log).
	 */
	private function publish_gate( \WC_Product_Variable $p, array $reasons, string $key ): string {
		if ( array() === $reasons ) {
			$p->set_status( 'publish' );
			$p->delete_meta_data( ProductBuilder::META_DRAFT );
			return 'publish';
		}
		$p->set_status( 'draft' );
		$p->update_meta_data( ProductBuilder::META_DRAFT, implode( '; ', $reasons ) );
		EventLog::add( 'warning', 'import', 'Група ' . substr( $key, 0, 8 ) . ': чернетка — ' . implode( '; ', $reasons ) . '.', [ 'product' => $p->get_id() ] );
		return 'draft';
	}

	/**
	 * Out of stock + `_vx_pv_missing_since` once (never deleted).
	 *
	 * @param \WC_Product_Variation $v Variation.
	 */
	private function mark_missing( \WC_Product_Variation $v ): bool {
		$first = '' === (string) $v->get_meta( ProductBuilder::META_MISSING, true );
		if ( ! $first && 'outofstock' === $v->get_stock_status( 'edit' ) ) {
			return false;
		}
		if ( $first ) {
			$v->update_meta_data( ProductBuilder::META_MISSING, current_time( 'mysql' ) );
			EventLog::add( 'warning', 'sync', 'Варіація зникла з фіду партнера: «немає в наявності» (не видаляється).', [ 'product' => $v->get_parent_id() ] );
		}
		$v->set_stock_status( 'outofstock' );
		$v->update_meta_data( ProductBuilder::META_SYNCED, time() );
		$v->save();
		return true;
	}

	/**
	 * Uniqueness-ladder ids of a parent (no vendorCode; the group key stands in for the offer id).
	 *
	 * @param string $key Group key.
	 * @return array<string,string>
	 */
	private function slug_ids( string $key ): array {
		return [ 'offer' => substr( $key, 0, 8 ) ];
	}

	/**
	 * Create + link the RU variable twin; ProductSync mirrors attributes / images; RU variations via mirror_ru().
	 *
	 * @param \WC_Product_Variable $ua      UA parent (saved).
	 * @param OfferDto             $best    Best offer.
	 * @param array<string,mixed>  $plan    plan( best ).
	 * @param array<string,mixed>  $a       assess().
	 * @param int                  $term_id UA term.
	 * @param string               $status  UA status.
	 * @return int RU id (0 = none).
	 */
	private function create_twin( \WC_Product_Variable $ua, OfferDto $best, array $plan, array $a, int $term_id, string $status ): int {
		$ru_term = TermPair::in_language( $term_id, 'ru' );
		if ( $ru_term <= 0 ) {
			EventLog::add( 'warning', 'import', 'Група: у категорії немає RU-двійника, RU-товар не створено.', [ 'product' => $ua->get_id() ] );
			return 0;
		}
		$title = '' !== (string) $a['stem_ru'] ? (string) $a['stem_ru'] : (string) $a['stem'];
		try {
			$t = new \WC_Product_Variable();
			$t->set_name( $title );
			$t->set_slug( $this->b->slugs()->resolve( $title, '' !== (string) $a['stem_ru'] ? 'ru' : 'uk', [], 'parent', $this->slug_ids( (string) $ua->get_meta( ProductBuilder::META_GROUP_KEY, true ) ) ) );
			$t->set_status( $status );
			$t->set_catalog_visibility( 'visible' );
			$t->set_manage_stock( false );
			$t->set_attributes( $this->b->local_only( $ua ) );
			$t->update_meta_data( ProductBuilder::META_PARTNER, ProductBuilder::PARTNER );
			$t->update_meta_data( ProductBuilder::META_RU, '1' );
			TextState::apply_feed_text( $t, (string) $plan['desc'] ); // Own state / hash / thin (TASK-081).
			$ru_id = (int) $t->save();
		} catch ( \Throwable $e ) {
			EventLog::add( 'error', 'import', 'Група «' . (string) $a['stem'] . '»: RU-товар не створено (' . $e->getMessage() . ').', [ 'product' => $ua->get_id() ] );
			return 0;
		}
		if ( $ru_id <= 1 ) {
			return 0;
		}
		unset( $best );
		$this->pll->set_post_language( $ru_id, 'ru' );
		$this->pll->save_post_translations(
			[
				$this->pll->default_language() => $ua->get_id(),
				'ru'                           => $ru_id,
			]
		);
		clean_object_term_cache( [ $ru_id ], 'product' );
		$twin = wc_get_product( $ru_id );
		if ( $twin instanceof \WC_Product ) {
			$twin->set_category_ids( [ $ru_term ] );
			ProductSync::guarded( static fn() => $twin->save() );
		}
		$fresh = wc_get_product( $ua->get_id() );
		if ( $fresh instanceof \WC_Product_Variable ) {
			$this->mirror_ru( $fresh, true );
		}
		$this->b->ru_alts( $ru_id, $title );
		return $ru_id;
	}

	/**
	 * Create / align one RU variation. Returns true when written.
	 *
	 * @param \WC_Product_Variation      $v     UA variation.
	 * @param \WC_Product_Variation|null $t     RU twin (null = create).
	 * @param int                        $ru_id RU parent.
	 */
	private function mirror_variation( \WC_Product_Variation $v, ?\WC_Product_Variation $t, int $ru_id ): bool {
		$attrs = [];
		foreach ( $v->get_attributes( 'edit' ) as $tax => $slug ) {
			$term                   = taxonomy_exists( (string) $tax ) ? get_term_by( 'slug', (string) $slug, (string) $tax ) : false;
			$ru                     = $term instanceof \WP_Term ? $this->pll->translate_term( (int) $term->term_id, 'ru' ) : 0;
			$rt                     = $ru > 0 ? get_term( $ru, (string) $tax ) : null;
			$attrs[ (string) $tax ] = $rt instanceof \WP_Term ? $rt->slug : (string) $slug;
		}
		$img  = (int) $v->get_image_id( 'edit' );
		$img  = $img > 0 ? $this->pll->media_in_language( $img, 'ru' ) : 0;
		$want = [
			'regular_price' => (string) $v->get_regular_price( 'edit' ),
			'stock_status'  => (string) $v->get_stock_status( 'edit' ),
			'weight'        => (string) $v->get_weight( 'edit' ),
			'length'        => (string) $v->get_length( 'edit' ),
			'width'         => (string) $v->get_width( 'edit' ),
			'height'        => (string) $v->get_height( 'edit' ),
			'image_id'      => $img,
		];
		$new  = null === $t;
		if ( $new ) {
			$t = new \WC_Product_Variation();
			$t->set_parent_id( $ru_id );
			$t->set_status( 'publish' );
			$t->set_manage_stock( false );
			$t->set_attributes( $attrs );
		}
		$dirty = $new;
		foreach ( $want as $k => $val ) {
			if ( (string) $t->{'get_' . $k}( 'edit' ) !== (string) $val ) {
				$t->{'set_' . $k}( $val );
				$dirty = true;
			}
		}
		$pid = (string) $v->get_meta( ProductBuilder::META_ID, true );
		if ( (string) $t->get_meta( ProductBuilder::META_ID, true ) !== $pid ) {
			$t->update_meta_data( ProductBuilder::META_ID, $pid );
			$t->update_meta_data( ProductBuilder::META_PARTNER, ProductBuilder::PARTNER );
			$dirty = true;
		}
		$missing = (string) $v->get_meta( ProductBuilder::META_MISSING, true );
		if ( (string) $t->get_meta( ProductBuilder::META_MISSING, true ) !== $missing ) {
			if ( '' === $missing ) {
				$t->delete_meta_data( ProductBuilder::META_MISSING );
			} else {
				$t->update_meta_data( ProductBuilder::META_MISSING, $missing );
			}
			$dirty = true;
		}
		if ( ! $dirty ) {
			return false;
		}
		try {
			$t->save();
			if ( $new ) {
				$t->set_sku( (string) $v->get_sku( 'edit' ) ); // Allowed for twin variations (ProductSync::allow_twin_sku).
				$t->save();
			}
		} catch ( \Throwable $e ) {
			EventLog::add( 'warning', 'import', 'RU-варіацію не збережено: ' . $e->getMessage(), [ 'product' => $ru_id ] );
		}
		return true;
	}

	/**
	 * Hash of a unit's offers (any price / availability / content change => the variation is refreshed).
	 *
	 * @param array<string,mixed>    $u      Unit.
	 * @param array<string,OfferDto> $offers Offers.
	 */
	public static function unit_hash( array $u, array $offers ): string {
		$parts = [];
		$ids   = array_map( 'strval', (array) $u['ids'] );
		sort( $ids );
		foreach ( $ids as $id ) {
			$parts[] = isset( $offers[ $id ] ) ? $id . ':' . ProductBuilder::hash( $offers[ $id ] ) : $id . ':-';
		}
		return md5( implode( '|', $parts ) );
	}

	/**
	 * Parent content hash: best offer content + stem + variation axes.
	 *
	 * @param OfferDto            $best Best offer.
	 * @param array<string,mixed> $a    assess().
	 */
	public static function content_hash( OfferDto $best, array $a ): string {
		return md5( ProductBuilder::content_hash( $best ) . '|' . (string) $a['stem'] . '|' . (string) $a['stem_ru'] . '|' . implode( ',', (array) $a['axes'] ) );
	}
}
