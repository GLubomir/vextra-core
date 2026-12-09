<?php
/**
 * Offer -> WooCommerce product writes for the Protovar importer and sync (TASK-072, ADR-009 sections 3-4). CRUD only.
 *
 * UA product: simple, SKU `PV-<offer id>`, stock management off, status from `available`, regular price = `Pricing\Engine`, one
 * `product_cat` (the mapped UA term), Woo weight/dimensions from package params, global `pa_*` (normalised, UA + RU twin terms) and
 * local attributes, brand from `vendor`, sideloaded pictures, partner meta. Slug: set ONCE on create from the sanitised, undecorated
 * name (Seo\Transliterator, <= 60 chars, WP `-2` suffixes); never written again. Display title = name + colour when the colour is
 * not named (RU twin: RU colour form).
 * RU twin: Polylang translation with the RU feed name, the UA description, the RU category twin, meta `_vx_ru_untranslated = 1`;
 * SKU, price, stock, images, `pa_*`, brand, dimensions are mirrored by `Multilang\ProductSync` (never duplicated here).
 * Never written: Rank Math fields, rating / review meta, comments. Nothing is ever deleted or trashed.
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
use Vextra\Core\Pricing\Engine;
use Vextra\Core\Pricing\Rules;
use Vextra\Core\Seo\Transliterator;

final class ProductBuilder {

	public const PARTNER         = 'protovar';
	public const META_PARTNER    = '_vx_partner';
	public const META_ID         = '_vx_partner_id';
	public const META_SKU        = '_vx_partner_sku';
	public const META_DROP       = '_vx_drop_price';
	public const META_DROP_AT    = '_vx_drop_price_at';
	public const META_SOURCE     = '_vx_desc_source';
	public const META_THIN       = '_vx_thin';
	public const META_GROUP      = '_vx_group_hint';
	public const META_SYNCED     = '_vx_stock_synced_at';
	public const META_HASH       = '_vx_pv_hash';
	public const META_CHASH      = '_vx_pv_content_hash';
	public const META_PICS       = '_vx_pv_pics';
	public const META_MISSING    = '_vx_pv_missing_since';
	public const META_DRAFT      = '_vx_pv_draft_reason';
	public const META_LOCK       = '_vx_lock_content';
	public const META_RU         = '_vx_ru_untranslated';
	public const META_GROUP_KEY  = '_vx_group_key'; // TASK-077: md5 group key (UA parent + doubtful / ignored simple products).
	public const META_GROUP_ST   = '_vx_group_state'; // parent | doubtful | ignored | merged.
	public const META_GROUP_WHY  = '_vx_group_reason';
	public const META_IDS        = '_vx_partner_ids'; // UA variation: comma list of every offer id collapsed into it.
	public const META_OFFERS     = '_vx_pv_offers'; // UA variation: JSON {offer id: [available 0|1, drop price]} of the last sync.
	public const META_MERGED     = '_vx_merged_into';
	public const META_MERGED_URL = '_vx_merged_from_url';
	public const META_MERGED_ID  = '_vx_merged_partner_id';
	public const META_MERGED_SKU = '_vx_merged_sku';
	public const THIN_CHARS      = 150;
	public const CONTENT_VERSION = 2; // Bump when the mapping rules change: every imported product gets one content update (slugs never).
	public const SYNC_REFRESH    = 12 * HOUR_IN_SECONDS; // `_vx_stock_synced_at` (unix; Recommend stale check 72 h) refresh of unchanged offers.
	private const BRAND_TAX      = 'product_brand';

	public const META_CREATED_DAY = '_vx_pv_created_day'; // TASK-082: site-local `Y-m-d` of the creation (UA simple product / UA variation); NewQueue counts it.

	/**
	 * Polylang adapter.
	 *
	 * @var Polylang
	 */
	private Polylang $pll;

	/**
	 * Picture sideloader.
	 *
	 * @var Images
	 */
	private Images $images;

	/**
	 * Transliterator.
	 *
	 * @var Transliterator
	 */
	private Transliterator $translit;

	/**
	 * Slug rule.
	 *
	 * @var SlugBuilder
	 */
	private SlugBuilder $slugs;

	/**
	 * Twin sync.
	 *
	 * @var ProductSync
	 */
	private ProductSync $sync;

	/**
	 * Term memo: "tax|lc name" => UA term id.
	 *
	 * @var array<string,int>
	 */
	private array $terms = [];

	public function __construct( Polylang $pll, Images $images ) {
		$this->pll      = $pll;
		$this->images   = $images;
		$this->translit = new Transliterator();
		$this->slugs    = new SlugBuilder( $pll, $this->translit );
		$this->sync     = new ProductSync( $pll );
	}

	public function images(): Images {
		return $this->images;
	}

	/**
	 * Full offer hash (any change => the offer is processed).
	 *
	 * @param OfferDto $o Offer.
	 */
	public static function hash( OfferDto $o ): string {
		return md5( (string) wp_json_encode( [ round( $o->price, 2 ), $o->available, self::content_hash( $o ) ] ) );
	}

	/**
	 * Content hash (name, description, params, pictures, vendor).
	 *
	 * @param OfferDto $o Offer.
	 */
	public static function content_hash( OfferDto $o ): string {
		return md5( (string) wp_json_encode( [ self::CONTENT_VERSION, $o->nameUa, $o->nameRu, $o->description, $o->params, $o->pictures, $o->vendor, $o->vendorCode ] ) );
	}

	/**
	 * Computed fields of an offer (no writes).
	 *
	 * @param OfferDto $o       Offer.
	 * @param int      $term_id Mapped UA term (0 = none).
	 * @return array<string,mixed>
	 */
	public function plan( OfferDto $o, int $term_id ): array {
		$name_ua = AttributeNormalizer::fix_colour_words( TextSanitizer::name( $o->nameUa ), 'uk' );
		$name_ru = TextSanitizer::name( $o->nameRu );
		$name_ru = AttributeNormalizer::fix_colour_words( '' === $name_ru ? $name_ua : $name_ru, 'ru' );
		$attrs   = AttributeNormalizer::classify( $o->params );

		$title_ua = $name_ua;
		$title_ru = $name_ru;
		if ( null !== $attrs['colour'] ) {
			if ( ! AttributeNormalizer::colour_in( $name_ua, $attrs['colour'][0] ) ) {
				$title_ua .= ', ' . mb_strtolower( $attrs['colour'][0], 'UTF-8' );
			}
			if ( ! AttributeNormalizer::colour_in( $name_ru, $attrs['colour'][1] ) && ! AttributeNormalizer::colour_in( $name_ru, $attrs['colour'][0] ) ) {
				$title_ru .= ', ' . mb_strtolower( $attrs['colour'][1], 'UTF-8' );
			}
		}

		$pics    = array_values( array_unique( $o->pictures ) ); // All go to Images (rejections are logged there).
		$usable  = array_filter( $pics, [ Images::class, 'url_ok' ] );
		$vendor  = TextSanitizer::value( $o->vendor, 100 );
		$vendor  = 'vextra' === mb_strtolower( trim( $vendor ), 'UTF-8' ) ? '' : AttributeNormalizer::brand( $vendor );
		$reasons = [];
		if ( '' === $name_ua ) {
			$reasons[] = 'немає назви';
		}
		if ( $o->price <= 0 ) {
			$reasons[] = 'немає ціни';
		}
		if ( array() === $usable ) {
			$reasons[] = 'немає придатних фото';
		}
		if ( $term_id <= 0 || ! CategoryMap::term_ok( $term_id ) ) {
			$reasons[] = 'категорію не зіставлено';
		}

		return [
			'name_ua'  => $name_ua,
			'name_ru'  => $name_ru,
			'title_ua' => $title_ua,
			'title_ru' => $title_ru,
			'desc'     => TextSanitizer::description_html( $o->description ),
			'desc_len' => TextSanitizer::length( $o->description ),
			'attrs'    => $attrs,
			'pics'     => $pics,
			'vendor'   => $vendor,
			'sku'      => 'PV-' . preg_replace( '/[^A-Za-z0-9\-]/', '', $o->id ),
			'reasons'  => $reasons,
			'ru_lack'  => $o->ruMissing,
		];
	}

	/**
	 * Create the UA product + RU twin.
	 *
	 * @param OfferDto            $o       Offer.
	 * @param int                 $term_id Mapped UA term.
	 * @param array<string,mixed> $plan    plan().
	 * @param Rules               $rules   Pricing rules.
	 * @return array{id:int,ru:int,status:string}|\WP_Error
	 */
	public function create( OfferDto $o, int $term_id, array $plan, Rules $rules ): array|\WP_Error {
		$price = Engine::price( $o->price, null, $rules, [ $term_id ] );
		if ( is_wp_error( $price ) ) {
			return $price;
		}
		$slug = $this->slugs->resolve( (string) $plan['name_ua'], 'uk', SlugBuilder::tokens_for_offer( $o, (array) $plan['attrs'], 'uk' ), 'simple', $this->slug_ids( $o ) );

		try {
			$p = new \WC_Product_Simple();
			$p->set_name( (string) $plan['title_ua'] );
			$p->set_slug( $slug );
			$p->set_status( 'draft' );
			$p->set_catalog_visibility( 'visible' );
			$p->set_manage_stock( false );
			$p->set_stock_status( $o->available ? 'instock' : 'outofstock' );
			$p->set_sku( (string) $plan['sku'] );
			$p->set_regular_price( (string) $price['price'] );
			$p->set_category_ids( [ $term_id ] );
			$this->content( $p, $o, $plan, $term_id );
			$p->update_meta_data( self::META_PARTNER, self::PARTNER );
			$p->update_meta_data( self::META_ID, self::PARTNER . ':' . $o->id );
			$p->update_meta_data( self::META_DROP, wc_format_decimal( $o->price, 2 ) );
			$p->update_meta_data( self::META_DROP_AT, current_time( 'mysql' ) );
			$p->update_meta_data( self::META_SYNCED, time() );
			$p->update_meta_data( self::META_HASH, self::hash( $o ) );
			$p->update_meta_data( self::META_CREATED_DAY, NewQueue::today() );
			$id = (int) $p->save();
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'vx_pv_create', $e->getMessage() );
		}
		if ( $id <= 1 ) {
			return new \WP_Error( 'vx_pv_create', 'Товар не створено.' );
		}
		$this->pll->set_post_language( $id, $this->pll->default_language() );
		$this->brand( $id, (string) $plan['vendor'] );

		$pics = $this->images->attach( (array) $plan['pics'], $id, $slug, (string) $plan['title_ua'], $o->id );
		$p    = wc_get_product( $id );
		if ( ! $p instanceof \WC_Product ) {
			return new \WP_Error( 'vx_pv_create', 'Товар зник після створення.' );
		}
		$this->set_images( $p, $pics, (array) $plan['pics'] );
		$reasons = (array) $plan['reasons'];
		if ( array() === $pics && ! in_array( 'немає придатних фото', $reasons, true ) ) {
			$reasons[] = 'жодне фото не завантажилось';
		}
		$status = $this->gate( $p, $reasons, $o->id );
		$p->save();

		$ru = $this->create_twin( $p, $o, $plan, $term_id, $status );
		return [
			'id'     => $id,
			'ru'     => $ru,
			'status' => $status,
		];
	}

	/**
	 * Update an imported product: price / stock always, content only when it changed and is not locked. Saves only on change.
	 *
	 * @param \WC_Product         $p       UA product.
	 * @param OfferDto            $o       Offer.
	 * @param int                 $term_id Mapped UA term (0 = category no longer mapped: content still synced, category kept).
	 * @param array<string,mixed> $plan    plan().
	 * @param Rules               $rules   Rules.
	 * @return array{changed:string[],status:string}
	 */
	public function update( \WC_Product $p, OfferDto $o, int $term_id, array $plan, Rules $rules ): array {
		$changed = [];
		$id      = $p->get_id();

		$old_drop = (float) $p->get_meta( self::META_DROP, true );
		if ( abs( $old_drop - $o->price ) > 0.001 ) {
			$p->update_meta_data( self::META_DROP, wc_format_decimal( $o->price, 2 ) );
			$p->update_meta_data( self::META_DROP_AT, current_time( 'mysql' ) );
			$changed[] = 'drop';
		}
		$new = $this->price_for( $p, $o->price, $rules );
		if ( null !== $new && (string) $new !== (string) $p->get_regular_price( 'edit' ) ) {
			$p->set_regular_price( (string) $new );
			$changed[] = 'price';
		}

		$want = $o->available ? 'instock' : 'outofstock';
		if ( $p->get_stock_status( 'edit' ) !== $want ) {
			$p->set_stock_status( $want );
			$changed[] = 'stock';
		}
		if ( '' !== (string) $p->get_meta( self::META_MISSING, true ) ) {
			$p->delete_meta_data( self::META_MISSING );
			$changed[] = 'returned';
			EventLog::add( 'info', 'sync', 'Протовар #' . $o->id . ': товар знову є у фіді.', [ 'product' => $id ] );
		}

		$content = self::content_hash( $o ) !== (string) $p->get_meta( self::META_CHASH, true );
		$locked  = '' !== (string) $p->get_meta( self::META_LOCK, true ) && '0' !== (string) $p->get_meta( self::META_LOCK, true );
		$ru_plan = null;
		if ( $content && ! $locked ) {
			$cat = $term_id > 0 ? $term_id : ( (array) $p->get_category_ids() )[0] ?? 0;
			$this->refresh_alts( $p, (string) $p->get_name( 'edit' ), (string) $plan['title_ua'] );
			$p->set_name( (string) $plan['title_ua'] );
			$this->content( $p, $o, $plan, (int) $cat );
			$this->brand( $id, (string) $plan['vendor'] );
			$pics_hash = md5( (string) wp_json_encode( array_values( (array) $plan['pics'] ) ) );
			if ( $pics_hash !== (string) $p->get_meta( self::META_PICS, true ) ) {
				$ids = $this->images->attach( (array) $plan['pics'], $id, (string) $p->get_slug( 'edit' ), (string) $plan['title_ua'], $o->id );
				if ( array() !== $ids ) {
					$this->set_images( $p, $ids, (array) $plan['pics'] );
				}
			}
			$changed[] = 'content';
			$ru_plan   = $plan;
		}

		$status = $p->get_status( 'edit' );
		if ( 'draft' === $status && '' !== (string) $p->get_meta( self::META_DRAFT, true ) ) {
			if ( ! $p->get_image_id( 'edit' ) && array() !== (array) $plan['pics'] ) {
				$ids = $this->images->attach( (array) $plan['pics'], $id, (string) $p->get_slug( 'edit' ), (string) $p->get_name( 'edit' ), $o->id );
				$this->set_images( $p, $ids, (array) $plan['pics'] );
			}
			$reasons = array_values( array_diff( (array) $plan['reasons'], [ 'категорію не зіставлено' ] ) );
			if ( ! $p->get_image_id( 'edit' ) && ! in_array( 'немає придатних фото', $reasons, true ) ) {
				$reasons[] = 'жодне фото не завантажилось';
			}
			$new_status = $this->gate( $p, $reasons, $o->id );
			if ( 'publish' === $new_status ) {
				$changed[] = 'published';
				$status    = 'publish';
			}
		}

		$hash = self::hash( $o );
		if ( $hash !== (string) $p->get_meta( self::META_HASH, true ) ) {
			$p->update_meta_data( self::META_HASH, $hash );
		}
		if ( array() === $changed ) {
			$p->save_meta_data();
			return [
				'changed' => [],
				'status'  => $status,
			];
		}
		$p->update_meta_data( self::META_SYNCED, time() );
		$p->save(); // ProductSync mirrors price / stock / pictures / pa_* / brand to the RU twin.

		$ru_id = $this->pll->translate_post( $id, 'ru' );
		if ( $ru_id > 0 && $ru_id !== $id ) {
			$this->update_twin( $ru_id, $p, $o, $ru_plan, $status );
		}
		return [
			'changed' => $changed,
			'status'  => $status,
		];
	}

	/**
	 * Offer missing from the feed: out of stock, `_vx_pv_missing_since` set once, never deleted.
	 *
	 * @param \WC_Product $p UA product.
	 * @return bool True when something was written.
	 */
	public function mark_missing( \WC_Product $p ): bool {
		$first = '' === (string) $p->get_meta( self::META_MISSING, true );
		if ( ! $first && 'outofstock' === $p->get_stock_status( 'edit' ) ) {
			return false;
		}
		if ( $first ) {
			$p->update_meta_data( self::META_MISSING, current_time( 'mysql' ) );
			EventLog::add( 'warning', 'sync', 'Товар зник із фіду партнера: «немає в наявності» (не видаляється).', [ 'product' => $p->get_id() ] );
		}
		$p->set_stock_status( 'outofstock' );
		$p->update_meta_data( self::META_SYNCED, time() );
		$p->save();
		return true;
	}

	/**
	 * Global attribute taxonomies of the allow-list exist (created when missing; RU labels stored as Polylang strings).
	 *
	 * @return string[] Taxonomies created in this request (their terms can be written only in a later request).
	 */
	public function ensure_attributes(): array {
		$created = [];
		if ( ! function_exists( 'wc_attribute_taxonomy_id_by_name' ) || ! function_exists( 'wc_create_attribute' ) ) {
			return $created;
		}
		foreach ( AttributeNormalizer::globals() + [ Grouper::SIZE_SLUG => Grouper::SIZE_DEF ] as $slug => $def ) {
			$tax = 'pa_' . $slug;
			if ( wc_attribute_taxonomy_id_by_name( $tax ) <= 0 ) {
				$res = wc_create_attribute(
					[
						'name'         => (string) $def['label'],
						'slug'         => (string) $slug,
						'type'         => 'select',
						'order_by'     => 'name',
						'has_archives' => false,
					]
				);
				if ( is_wp_error( $res ) ) {
					EventLog::add( 'error', 'import', 'Атрибут не створено: ' . $def['label'] . ' (' . $res->get_error_message() . ')' );
					continue;
				}
				$created[] = $tax;
				EventLog::add( 'info', 'import', 'Створено атрибут ' . $def['label'] . ' (' . $tax . ').' );
			}
			$this->pll->set_string_translation( 'ru', (string) $def['label'], (string) $def['label_ru'] );
		}
		return $created;
	}

	/**
	 * Slug service (TASK-079): deterministic unique product slugs, set once at creation.
	 */
	public function slugs(): SlugBuilder {
		return $this->slugs;
	}

	/**
	 * Uniqueness-ladder ids of an offer (vendorCode, partner offer id).
	 *
	 * @param OfferDto $o Offer.
	 * @return array<string,string>
	 */
	private function slug_ids( OfferDto $o ): array {
		return [
			'vendor' => $o->vendorCode,
			'offer'  => $o->id,
		];
	}

	/**
	 * UA term id of a normalised value (UA term found or created, RU twin ensured).
	 *
	 * @param string $tax     Taxonomy.
	 * @param string $ua_name UA name.
	 * @param string $ru_name RU name.
	 */
	public function ensure_term( string $tax, string $ua_name, string $ru_name ): int {
		$ua_name = mb_substr( sanitize_text_field( $ua_name ), 0, 100 );
		$ru_name = mb_substr( sanitize_text_field( $ru_name ), 0, 100 );
		$key     = $tax . '|' . mb_strtolower( $ua_name, 'UTF-8' );
		if ( isset( $this->terms[ $key ] ) ) {
			return $this->terms[ $key ];
		}
		if ( '' === $ua_name || ! taxonomy_exists( $tax ) ) {
			return 0;
		}
		$default = $this->pll->default_language();
		$ua      = $this->find_term( $tax, $ua_name, $default );
		if ( $ua <= 0 ) {
			$ua = $this->insert_term( $tax, $ua_name, 'uk', $default );
		}
		if ( $ua <= 0 ) {
			return 0;
		}
		if ( '' === $this->pll->term_language( $ua ) ) {
			$this->pll->set_term_language( $ua, $default );
		}
		if ( $this->pll->translate_term( $ua, 'ru' ) <= 0 ) {
			$ru_name = '' === $ru_name ? $ua_name : $ru_name;
			$ru      = $this->find_term( $tax, $ru_name, 'ru', true );
			if ( $ru > 0 && count( $this->pll->term_translations( $ru ) ) > 1 ) {
				$ru = 0; // That RU term already belongs to another group.
			}
			if ( $ru <= 0 ) {
				$ru = $this->insert_term( $tax, $ru_name, 'ru', 'ru' );
			}
			if ( $ru > 0 ) {
				clean_object_term_cache( [ $ua, $ru ], 'term' ); // Fresh language lookups before Polylang validates the pair.
				$this->pll->save_term_translations(
					[
						$default => $ua,
						'ru'     => $ru,
					]
				);
			}
		}
		$this->terms[ $key ] = $ua;
		return $ua;
	}

	/**
	 * Group meta of a simple product (doubtful / ignored group member, TASK-077); null = not in a candidate group. Meta-only save.
	 *
	 * @param \WC_Product                            $p Product.
	 * @param array{0:string,1:string,2:string}|null $g [key, state, reason].
	 */
	public function group_meta( \WC_Product $p, ?array $g ): void {
		$want = null === $g ? [ '', '', '' ] : [ (string) $g[0], (string) $g[1], mb_substr( (string) $g[2], 0, 300 ) ];
		$have = [ (string) $p->get_meta( self::META_GROUP_KEY, true ), (string) $p->get_meta( self::META_GROUP_ST, true ), (string) $p->get_meta( self::META_GROUP_WHY, true ) ];
		if ( $want === $have || in_array( $have[1], [ 'parent', 'merged', DupReview::STATE ], true ) ) {
			return;
		}
		foreach ( [ self::META_GROUP_KEY, self::META_GROUP_ST, self::META_GROUP_WHY ] as $i => $k ) {
			if ( '' === $want[ $i ] ) {
				$p->delete_meta_data( $k );
			} else {
				$p->update_meta_data( $k, $want[ $i ] );
			}
		}
		$p->save_meta_data();
	}

	/**
	 * Name, description, attributes, package, meta shared by create and content update.
	 *
	 * @param \WC_Product         $p       Product.
	 * @param OfferDto            $o       Offer.
	 * @param array<string,mixed> $plan    plan().
	 * @param int                 $term_id UA term (group hint).
	 */
	private function content( \WC_Product $p, OfferDto $o, array $plan, int $term_id ): void {
		TextState::apply_feed_text( $p, (string) $plan['desc'] ); // Description + state + hash + thin, only while the text is not protected (TASK-081).
		$p->set_attributes( $this->attributes( (array) $plan['attrs'] ) );
		$pkg = (array) $plan['attrs']['package'];
		$p->set_weight( isset( $pkg['weight'] ) ? wc_format_decimal( $pkg['weight'] ) : '' );
		$p->set_length( isset( $pkg['length'] ) ? wc_format_decimal( $pkg['length'] ) : '' );
		$p->set_width( isset( $pkg['width'] ) ? wc_format_decimal( $pkg['width'] ) : '' );
		$p->set_height( isset( $pkg['height'] ) ? wc_format_decimal( $pkg['height'] ) : '' );
		$p->update_meta_data( self::META_SKU, mb_substr( sanitize_text_field( $o->vendorCode ), 0, 64 ) );
		$p->update_meta_data( self::META_GROUP, AttributeNormalizer::group_hint( (string) $plan['name_ua'], $term_id ) );
		$p->update_meta_data( self::META_CHASH, self::content_hash( $o ) );
	}

	/**
	 * Woo attribute objects: global `pa_*` (UA term ids) first, then local attributes.
	 *
	 * @param array<string,mixed> $attrs AttributeNormalizer::classify().
	 * @return array<string,\WC_Product_Attribute>
	 */
	public function attributes( array $attrs ): array {
		$out = [];
		$pos = 0;
		foreach ( (array) $attrs['global'] as $slug => $pairs ) {
			$tax = 'pa_' . $slug;
			$aid = function_exists( 'wc_attribute_taxonomy_id_by_name' ) ? (int) wc_attribute_taxonomy_id_by_name( $tax ) : 0;
			if ( $aid <= 0 || ! taxonomy_exists( $tax ) ) {
				continue;
			}
			$ids = [];
			foreach ( (array) $pairs as $pair ) {
				$t = $this->ensure_term( $tax, (string) $pair[0], (string) $pair[1] );
				if ( $t > 0 ) {
					$ids[] = $t;
				}
			}
			if ( array() === $ids ) {
				continue;
			}
			$a = new \WC_Product_Attribute();
			$a->set_id( $aid );
			$a->set_name( $tax );
			$a->set_options( array_values( array_unique( $ids ) ) );
			$a->set_position( $pos++ );
			$a->set_visible( true );
			$a->set_variation( false );
			$out[ $tax ] = $a;
		}
		foreach ( (array) $attrs['local'] as $pair ) {
			$name = (string) $pair[0];
			$key  = sanitize_title( $name );
			if ( '' === $key || isset( $out[ $key ] ) ) {
				continue;
			}
			$a = new \WC_Product_Attribute();
			$a->set_id( 0 );
			$a->set_name( $name );
			$a->set_options( [ str_replace( '|', '/', (string) $pair[1] ) ] );
			$a->set_position( $pos++ );
			$a->set_visible( true );
			$a->set_variation( false );
			$out[ $key ] = $a;
		}
		return $out;
	}

	/**
	 * Featured + gallery images and the picture-list hash.
	 *
	 * @param \WC_Product       $p    Product.
	 * @param array<int,int>    $ids  Attachment ids (order kept).
	 * @param array<int,string> $urls Picture URLs of the plan.
	 */
	public function set_images( \WC_Product $p, array $ids, array $urls ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$p->set_image_id( $ids[0] ?? 0 );
		$p->set_gallery_image_ids( array_slice( $ids, 1 ) );
		if ( array() !== $ids ) {
			$p->update_meta_data( self::META_PICS, md5( (string) wp_json_encode( array_values( $urls ) ) ) );
		}
	}

	/**
	 * Publish gating: publish only with SKU, price > 0, >= 1 image and a valid category; else draft + reason (promoted later).
	 *
	 * @param \WC_Product $p        Product (status set, not saved).
	 * @param string[]    $reasons  Reasons from the plan.
	 * @param string      $offer_id Offer id.
	 * @return string publish|draft
	 */
	public function gate( \WC_Product $p, array $reasons, string $offer_id ): string {
		if ( DupReview::STATE === (string) $p->get_meta( self::META_GROUP_ST, true ) ) {
			$p->set_status( 'draft' ); // TASK-085: a duplicate loser is never published by the import / sync (only the owner's undo).
			return 'draft';
		}
		if ( '' === (string) $p->get_sku( 'edit' ) ) {
			$reasons[] = 'немає SKU';
		}
		if ( (float) $p->get_regular_price( 'edit' ) <= 0 ) {
			$reasons[] = 'немає ціни';
		}
		if ( ! $p->get_image_id( 'edit' ) ) {
			$reasons[] = 'немає фото';
		}
		$reasons = array_values( array_unique( $reasons ) );
		if ( array() === $reasons ) {
			$p->set_status( 'publish' );
			$p->delete_meta_data( self::META_DRAFT );
			return 'publish';
		}
		$p->set_status( 'draft' );
		$p->update_meta_data( self::META_DRAFT, implode( '; ', $reasons ) );
		EventLog::add( 'warning', 'import', 'Протовар #' . $offer_id . ': чернетка — ' . implode( '; ', $reasons ) . '.', [ 'product' => $p->get_id() ] );
		return 'draft';
	}

	/**
	 * Selling price for an existing product (product override > category > tiers, all inside Engine).
	 *
	 * @param \WC_Product $p     Product.
	 * @param float       $drop  Drop price.
	 * @param Rules       $rules Rules.
	 */
	private function price_for( \WC_Product $p, float $drop, Rules $rules ): ?int {
		$r = Engine::price( $drop, $p->get_id(), $rules );
		return is_wp_error( $r ) ? null : (int) $r['price'];
	}

	/**
	 * Create + link the RU twin and let ProductSync mirror the shared fields.
	 *
	 * @param \WC_Product         $ua      UA product (saved).
	 * @param OfferDto            $o       Offer.
	 * @param array<string,mixed> $plan    plan().
	 * @param int                 $term_id UA term.
	 * @param string              $status  UA status.
	 * @return int RU id (0 = not created).
	 */
	private function create_twin( \WC_Product $ua, OfferDto $o, array $plan, int $term_id, string $status ): int {
		$ru_term = TermPair::in_language( $term_id, 'ru' );
		if ( $ru_term <= 0 ) {
			EventLog::add( 'warning', 'import', 'Протовар #' . $o->id . ': у категорії немає RU-двійника, RU-товар не створено.', [ 'product' => $ua->get_id() ] );
			return 0;
		}
		try {
			$t = new \WC_Product_Simple();
			$t->set_name( (string) $plan['title_ru'] );
			$t->set_slug( $this->slugs->resolve( (string) $plan['name_ru'], 'ru', SlugBuilder::tokens_for_offer( $o, (array) $plan['attrs'], 'ru' ), 'simple', $this->slug_ids( $o ) ) );
			$t->set_status( $status );
			$t->set_catalog_visibility( 'visible' );
			$t->set_manage_stock( false );
			$t->set_stock_status( $ua->get_stock_status( 'edit' ) );
			$t->set_regular_price( (string) $ua->get_regular_price( 'edit' ) );
			$t->set_attributes( $this->local_only( $ua ) );
			$t->update_meta_data( self::META_PARTNER, self::PARTNER );
			$t->update_meta_data( self::META_RU, '1' );
			TextState::apply_feed_text( $t, (string) $plan['desc'] ); // Own state / hash / thin (TASK-081).
			$ru_id = (int) $t->save();
		} catch ( \Throwable $e ) {
			EventLog::add( 'error', 'import', 'Протовар #' . $o->id . ': RU-товар не створено (' . $e->getMessage() . ').', [ 'product' => $ua->get_id() ] );
			return 0;
		}
		if ( $ru_id <= 1 ) {
			return 0;
		}
		// Language first, terms second: Polylang maps the terms of a post to the post's language on save, so a twin saved with RU
		// terms while it still had the default language would end up on the UA terms.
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
			ProductSync::guarded( static fn() => $twin->save() ); // No reverse sync from the half-built twin.
		}
		$fresh = wc_get_product( $ua->get_id() );
		if ( $fresh instanceof \WC_Product ) {
			$this->sync->sync_from( $fresh, true, false );
		}
		$this->ru_alts( $ru_id, (string) $plan['title_ru'] );
		return $ru_id;
	}

	/**
	 * Keep the RU twin in line after a UA update: status follows UA (publish/draft); while untranslated, name / description /
	 * local attributes follow the feed (a translated twin keeps its own texts).
	 *
	 * @param int                      $ru_id  RU id.
	 * @param \WC_Product              $ua     UA product.
	 * @param OfferDto                 $o      Offer.
	 * @param array<string,mixed>|null $plan   plan() when the content changed.
	 * @param string                   $status UA status.
	 */
	private function update_twin( int $ru_id, \WC_Product $ua, OfferDto $o, ?array $plan, string $status ): void {
		unset( $o );
		$t = wc_get_product( $ru_id );
		if ( ! $t instanceof \WC_Product ) {
			return;
		}
		$dirty = false;
		if ( $t->get_status( 'edit' ) !== $status && in_array( $status, [ 'publish', 'draft' ], true ) ) {
			$t->set_status( $status );
			$dirty = true;
		}
		if ( null !== $plan && '1' === (string) $t->get_meta( self::META_RU, true ) ) {
			$this->refresh_alts( $t, (string) $t->get_name( 'edit' ), (string) $plan['title_ru'] );
			$t->set_name( (string) $plan['title_ru'] );
			TextState::apply_feed_text( $t, (string) $plan['desc'] ); // Own state / lock / hash: a protected RU text is kept (TASK-081).
			$attrs = $t->get_attributes( 'edit' );
			foreach ( $attrs as $key => $a ) {
				if ( $a instanceof \WC_Product_Attribute && ! $a->is_taxonomy() ) {
					unset( $attrs[ $key ] );
				}
			}
			$t->set_attributes( $attrs + $this->local_only( $ua ) );
			$dirty = true;
		}
		if ( $dirty ) {
			ProductSync::guarded( static fn() => $t->save() );
			if ( null !== $plan ) {
				$this->ru_alts( $ru_id, (string) $plan['title_ru'] );
			}
		}
	}

	/**
	 * Title changed: pictures whose alt still is the old-name pattern get the new one (a shared picture carrying another product's
	 * name is left alone).
	 *
	 * @param \WC_Product $p   Product.
	 * @param string      $old Old title.
	 * @param string      $new New title.
	 */
	public function refresh_alts( \WC_Product $p, string $old, string $new ): void {
		if ( $old === $new || '' === $old ) {
			return;
		}
		$ids = array_merge( [ (int) $p->get_image_id( 'edit' ) ], array_map( 'intval', (array) $p->get_gallery_image_ids( 'edit' ) ) );
		$n   = 0;
		foreach ( $ids as $aid ) {
			++$n;
			if ( $aid > 0 && (string) get_post_meta( $aid, '_wp_attachment_image_alt', true ) === Images::alt( $old, $n ) ) {
				update_post_meta( $aid, '_wp_attachment_image_alt', Images::alt( $new, $n ) );
				wp_update_post(
					[
						'ID'         => $aid,
						'post_title' => Images::alt( $new, $n ),
					]
				);
			}
		}
	}

	/**
	 * Local (non-taxonomy) attributes of a product, cloned.
	 *
	 * @param \WC_Product $p Product.
	 * @return array<string,\WC_Product_Attribute>
	 */
	public function local_only( \WC_Product $p ): array {
		$out = [];
		foreach ( $p->get_attributes( 'edit' ) as $key => $a ) {
			if ( $a instanceof \WC_Product_Attribute && ! $a->is_taxonomy() ) {
				$out[ (string) $key ] = clone $a;
			}
		}
		return $out;
	}

	/**
	 * RU alt / title on the RU media translations of the twin (only fresh copies still carrying the UA alt; shared ones are kept).
	 *
	 * @param int    $ru_id RU product.
	 * @param string $name  RU display title.
	 */
	public function ru_alts( int $ru_id, string $name ): void {
		$t = wc_get_product( $ru_id );
		if ( ! $t instanceof \WC_Product ) {
			return;
		}
		$ids = array_merge( [ (int) $t->get_image_id( 'edit' ) ], array_map( 'intval', (array) $t->get_gallery_image_ids( 'edit' ) ) );
		$n   = 0;
		foreach ( $ids as $aid ) {
			++$n;
			if ( $aid <= 0 || 'ru' !== $this->pll->post_language( $aid ) ) {
				continue;
			}
			$alt     = Images::alt( $name, $n );
			$current = (string) get_post_meta( $aid, '_wp_attachment_image_alt', true );
			$source  = $this->pll->translate_post( $aid, $this->pll->default_language() );
			$copied  = $source > 0 && $source !== $aid && (string) get_post_meta( $source, '_wp_attachment_image_alt', true ) === $current;
			// Only a fresh copy (alt still the UA one) is localised: a RU media translation shared with another product keeps its alt.
			if ( $current !== $alt && ( '' === $current || $copied ) ) {
				update_post_meta( $aid, '_wp_attachment_image_alt', $alt );
				wp_update_post(
					[
						'ID'         => $aid,
						'post_title' => $alt,
					]
				);
			}
		}
	}

	/**
	 * Brand from `vendor`: UA `product_brand` term found/created + RU twin (`<slug>-ru`); empty vendor = no brand.
	 *
	 * @param int    $id     UA product id.
	 * @param string $vendor Sanitised vendor.
	 */
	public function brand( int $id, string $vendor ): void {
		if ( ! taxonomy_exists( self::BRAND_TAX ) ) {
			return;
		}
		if ( '' === $vendor ) {
			wp_set_object_terms( $id, [], self::BRAND_TAX );
			return;
		}
		$term = $this->ensure_term( self::BRAND_TAX, $vendor, $vendor );
		if ( $term > 0 ) {
			wp_set_object_terms( $id, [ $term ], self::BRAND_TAX );
		}
	}

	/**
	 * Term with this exact name (case-insensitive) in a language (language-less terms accepted unless `$strict`), 0 when none.
	 *
	 * @param string $tax     Taxonomy.
	 * @param string $name    Name.
	 * @param string $default Wanted language.
	 * @param bool   $strict  Only terms of exactly that language.
	 */
	private function find_term( string $tax, string $name, string $default, bool $strict = false ): int {
		$found = get_terms(
			[
				'taxonomy'               => $tax,
				'name'                   => $name,
				'hide_empty'             => false,
				'lang'                   => '',
				'update_term_meta_cache' => false,
			]
		);
		if ( ! is_array( $found ) ) {
			return 0;
		}
		foreach ( $found as $t ) {
			if ( ! $t instanceof \WP_Term || mb_strtolower( html_entity_decode( $t->name, ENT_QUOTES, 'UTF-8' ), 'UTF-8' ) !== mb_strtolower( $name, 'UTF-8' ) ) {
				continue;
			}
			$lang = $this->pll->term_language( (int) $t->term_id );
			if ( $default === $lang || ( '' === $lang && ! $strict ) ) {
				return (int) $t->term_id;
			}
		}
		return 0;
	}

	/**
	 * Insert a term with a transliterated slug of its language (`-ru` when the slug is taken), language set.
	 *
	 * @param string $tax   Taxonomy.
	 * @param string $name  Name.
	 * @param string $table uk|ru transliteration table.
	 * @param string $lang  Polylang language.
	 */
	private function insert_term( string $tax, string $name, string $table, string $lang ): int {
		$slug = $this->translit->transliterate( $name, $table, 60 );
		$slug = '' === $slug ? sanitize_title( $name ) : $slug;
		if ( 'ru' === $lang && get_term_by( 'slug', $slug, $tax ) instanceof \WP_Term ) {
			$slug .= '-ru'; // Same pattern as the demo twins (slugs are unique per language in this store).
		}
		$res = wp_insert_term(
			$name,
			$tax,
			[
				'slug' => $slug,
				'lang' => $lang,
			]
		);
		if ( is_wp_error( $res ) ) {
			$existing = (int) $res->get_error_data( 'term_exists' );
			if ( $existing > 0 && $this->pll->term_language( $existing ) === $lang ) {
				return $existing;
			}
			EventLog::add( 'warning', 'import', 'Термін не створено (' . $tax . '): ' . $res->get_error_message() );
			return 0;
		}
		$tid = (int) $res['term_id'];
		$this->pll->set_term_language( $tid, $lang );
		return $tid;
	}
}
