<?php
/**
 * Composed spec summary of a Protovar product (TASK-084, plan docs/seo/product-descriptions-plan.md section 5.6): 1-3 short sentences built from the
 * feed params already stored on the product, printed by the theme above the saved description.
 *
 * A USER helper, never SEO text: pure render-time function of product data, no write, no query beyond the term caches the product page already
 * primed, memoised per request. The index gate (`ProductIndexGate`), `TextState`, `_vx_thin`, the worklist and the overlap check never call it and never
 * see its output (the saved description is the only text they measure). It never sets or reads the text state `composed` as "block shown".
 *
 * Visibility: filter `vextra/composed/enabled` (false = off everywhere) wins; then product meta `_vx_composed` (`off` hides, `on` shows); `auto` (empty)
 * shows only for a text the gate treats as thin (`_vx_thin` = 1) in state `feed`, or state `composed`; never for `ai_draft|reviewed|manual` or a long feed text.
 *
 * Variant choice: `( crc32( family : id ) & 0x7FFFFFFF ) % count` (the mask makes 32-bit and 64-bit PHP agree).
 *
 * Slots (all optional): kind, material, volume, colour, purpose (global `pa_*` terms), brand (`product_brand`), size, set_count (local attributes matched by
 * label). Variation-axis attributes are never slots. A template needs ALL of its slots; each slot is used once per block; max 3 sentences; the block exists
 * only when one sentence used >= 2 slots. A feed value stands only after a colon / dash, inside guillemets or as number + unit.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

final class ComposedSummary {

	public const META = '_vx_composed';

	/**
	 * Stored values of the per-product switch (empty = auto, not stored).
	 */
	public const MODES = [ 'off', 'on' ];

	private const MAX_SENTENCES = 3;
	private const LIST_CAP      = 3;
	private const VALUE_MAX     = 60;
	private const JOIN_MAX      = 90;

	private const TAX_SLOTS = [
		'pa_kind'     => 'kind',
		'pa_material' => 'material',
		'pa_volume'   => 'volume',
		'pa_color'    => 'colour',
		'pa_purpose'  => 'purpose',
	];

	/**
	 * Memo `id:locale` => result.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private static array $memo = [];

	/**
	 * Template data of the current locale.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $data = null;

	/**
	 * Locale the template data was evaluated in.
	 *
	 * @var string
	 */
	private static string $data_locale = '';

	/**
	 * Group of a top-level category (memo).
	 *
	 * @var array<int,string>
	 */
	private static array $groups = [];

	/**
	 * Summary of a product, or `[]` when nothing must render.
	 *
	 * @param int   $product_id Product id (a variation id resolves to its parent).
	 * @param mixed $product    A `WC_Product` the caller already loaded (reused, no second load); anything else is ignored.
	 * @return array{sentences:string[]}|array{}
	 */
	public static function get( int $product_id, $product = null ): array {
		$p = $product instanceof \WC_Product && $product->get_id() === $product_id ? $product : ( $product_id > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null );
		if ( ! $p instanceof \WC_Product ) {
			return [];
		}
		if ( $p->is_type( 'variation' ) ) {
			$parent = wc_get_product( $p->get_parent_id() );
			$p      = $parent instanceof \WC_Product ? $parent : $p;
		}
		$key = $p->get_id() . ':' . determine_locale();
		if ( isset( self::$memo[ $key ] ) ) {
			return self::$memo[ $key ];
		}
		$out = [];
		if ( self::visible( $p ) ) {
			$sentences = self::compose( $p );
			if ( [] !== $sentences ) {
				$out = [ 'sentences' => $sentences ];
			}
		}
		self::$memo[ $key ] = $out;
		return $out;
	}

	/**
	 * Forget the memo and the template data (checks, locale switches).
	 */
	public static function reset(): void {
		self::$memo        = [];
		self::$data        = null;
		self::$data_locale = '';
		self::$groups      = [];
	}

	/**
	 * Render decision (see class docblock).
	 *
	 * @param \WC_Product $p Product.
	 */
	public static function visible( \WC_Product $p ): bool {
		if ( ! (bool) apply_filters( 'vextra/composed/enabled', true, $p->get_id() ) ) {
			return false;
		}
		$id = $p->get_id();
		if ( ProductBuilder::PARTNER !== self::meta( $id, ProductBuilder::META_PARTNER ) ) {
			return false;
		}
		$mode = self::meta( $id, self::META );
		if ( 'off' === $mode ) {
			return false;
		}
		if ( 'on' === $mode ) {
			return true;
		}
		$state = self::meta( $id, ProductBuilder::META_SOURCE );
		$state = in_array( $state, TextState::SOURCES, true ) ? $state : 'feed'; // Same rule as `TextState::state()` (empty / unknown = legacy = feed).
		if ( 'composed' === $state ) {
			return true;
		}
		return 'feed' === $state && '1' === self::meta( $id, ProductBuilder::META_THIN );
	}

	/**
	 * Own `_vx_*` flag of a product through the post meta cache the product query already primed (`get_post_meta()` costs no query on a product
	 * page, while `$product->get_meta()` would read the product's whole meta from the database once more: ADR-004 budget). Read-only.
	 *
	 * @param int    $id  Product id.
	 * @param string $key Meta key.
	 */
	private static function meta( int $id, string $key ): string {
		$v = get_post_meta( $id, $key, true );
		return is_scalar( $v ) ? (string) $v : '';
	}

	/**
	 * Sentences of a product ignoring the visibility rule (box preview, checks). No write.
	 *
	 * @param \WC_Product $p Product.
	 * @return string[]
	 */
	public static function compose( \WC_Product $p ): array {
		$slots = self::slots( $p );
		if ( count( $slots ) < 2 ) {
			return [];
		}
		$data    = self::data();
		$group   = self::group( $p->get_id(), $data );
		$used    = [];
		$out     = [];
		$multi   = false;
		$flavour = false; // A group-specific family is used at most once per block: the category wording never repeats inside one summary.
		foreach ( [ 1, 2, 3 ] as $pos ) {
			if ( count( $out ) >= self::MAX_SENTENCES ) {
				break;
			}
			foreach ( (array) ( $data['positions'][ $pos ] ?? [] ) as $family ) {
				$names = explode( ',', (string) $family );
				if ( array_intersect( $names, $used ) !== [] || array_diff( $names, array_keys( $slots ) ) !== [] ) {
					continue;
				}
				$own      = ! $flavour && 'default' !== $group ? $data['groups'][ $group ][ $family ] ?? null : null;
				$variants = $own ?? $data['groups']['default'][ $family ] ?? [];
				if ( ! is_array( $variants ) || [] === $variants ) {
					continue;
				}
				$variants = array_values( $variants );
				$args     = [];
				foreach ( $names as $n ) {
					$args[] = $slots[ $n ];
				}
				$start    = ( crc32( $family . ':' . $p->get_id() ) & 0x7FFFFFFF ) % count( $variants );
				$sentence = '';
				for ( $k = 0; $k < count( $variants ); $k++ ) { // The hashed variant first; the next ones only when it would repeat an opener of this block.
					$try = self::fill( (string) $variants[ ( $start + $k ) % count( $variants ) ], $args );
					if ( '' !== $try && ! self::repeats( $try, $out ) ) {
						$sentence = $try;
						break;
					}
				}
				if ( '' === $sentence ) {
					continue;
				}
				$out[]   = $sentence;
				$flavour = $flavour || null !== $own;
				$used    = array_merge( $used, $names );
				$multi   = $multi || count( $names ) >= 2;
				break;
			}
		}
		return $multi ? $out : [];
	}

	/**
	 * Slot values of a product (only valid, printable ones).
	 *
	 * @param \WC_Product $p Product.
	 * @return array<string,string>
	 */
	public static function slots( \WC_Product $p ): array {
		$id    = $p->get_id();
		$data  = self::data();
		$slots = [];
		foreach ( $p->get_attributes() as $name => $attr ) {
			if ( ! $attr instanceof \WC_Product_Attribute || $attr->get_variation() || ! $attr->get_visible() ) {
				continue;
			}
			if ( $attr->is_taxonomy() ) {
				$slot = self::TAX_SLOTS[ (string) $name ] ?? '';
				if ( '' === $slot ) {
					continue;
				}
				$terms = get_the_terms( $id, (string) $name ); // Object term cache primed by the product query: no query per attribute.
				$vals  = is_array( $terms ) ? array_map( 'strval', wp_list_pluck( $terms, 'name' ) ) : [];
			} else {
				$label = trim( (string) $attr->get_name() );
				$slot  = '';
				foreach ( (array) ( $data['local'] ?? [] ) as $s => $re ) {
					if ( 1 === preg_match( (string) $re, $label ) ) {
						$slot = (string) $s;
						break;
					}
				}
				if ( '' === $slot ) {
					continue;
				}
				$vals = array_map( 'strval', $attr->get_options() );
			}
			if ( isset( $slots[ $slot ] ) || ( 'purpose' === $slot && ( isset( $slots['purpose'] ) || isset( $slots['purpose_for'] ) ) ) ) {
				continue;
			}
			if ( 'purpose' === $slot ) {
				[ $nouns, $for ] = self::split_purpose( $vals );
				if ( '' !== $nouns ) {
					$slots['purpose'] = $nouns;
				}
				if ( '' !== $for ) {
					$slots['purpose_for'] = $for;
				}
				continue;
			}
			$value = self::parse( $slot, $vals );
			if ( '' !== $value ) {
				$slots[ $slot ] = $value;
			}
		}
		$brand = self::brand( $id );
		if ( '' !== $brand ) {
			$slots['brand'] = $brand;
		}
		return $slots;
	}

	/**
	 * Count phrase with the right noun form («2 предмети», «5 предметів», «21 предмет»). UA and RU share the Slavic rule; the three forms are
	 * explicit msgids (the plugin ships no uk catalogue, so `_n()` would fall back to the English rule on the UA site).
	 *
	 * @param int $n Count.
	 */
	public static function count_phrase( int $n ): string {
		$m10  = $n % 10;
		$m100 = $n % 100;
		if ( 1 === $m10 && 11 !== $m100 ) {
			$i = 0;
		} elseif ( $m10 >= 2 && $m10 <= 4 && ( $m100 < 12 || $m100 > 14 ) ) {
			$i = 1;
		} else {
			$i = 2;
		}
		$forms = [
			/* translators: %d: item count (1, 21, 31 ...). */
			__( '%d предмет', 'vextra-core' ),
			/* translators: %d: item count (2-4, 22-24 ...). */
			__( '%d предмети', 'vextra-core' ),
			/* translators: %d: item count (0, 5-20, 25-30 ...). */
			__( '%d предметів', 'vextra-core' ),
		];
		return sprintf( $forms[ $i ], $n );
	}

	/**
	 * Template data of the current locale (filterable, memoised per locale).
	 *
	 * @return array<string,mixed>
	 */
	private static function data(): array {
		$locale = determine_locale();
		if ( null === self::$data || self::$data_locale !== $locale ) {
			$factory = require __DIR__ . '/data/composed-templates.php';
			$data    = is_callable( $factory ) ? (array) $factory() : [];
			$data    = (array) apply_filters( 'vextra/composed/templates', $data );
			if ( ! isset( $data['groups']['default'] ) ) {
				$data['groups']['default'] = [];
			}
			self::$data        = $data;
			self::$data_locale = $locale;
		}
		return self::$data;
	}

	/**
	 * Template group of a product: the top-level `product_cat` ancestor of its lowest-id category (RU slugs through the group map), else `default`.
	 *
	 * @param int                 $id   Product id.
	 * @param array<string,mixed> $data Template data.
	 */
	private static function group( int $id, array $data ): string {
		$terms = get_the_terms( $id, 'product_cat' );
		if ( ! is_array( $terms ) || [] === $terms ) {
			return 'default';
		}
		usort( $terms, static fn( $a, $b ): int => $a->term_id <=> $b->term_id );
		$term = $terms[0];
		if ( isset( self::$groups[ $term->term_id ] ) ) {
			return self::$groups[ $term->term_id ];
		}
		$top = $term;
		$anc = get_ancestors( (int) $term->term_id, 'product_cat', 'taxonomy' );
		if ( [] !== $anc ) {
			$root = get_term( (int) end( $anc ), 'product_cat' );
			$top  = $root instanceof \WP_Term ? $root : $term;
		}
		$slug                           = (string) ( $data['group_map'][ $top->slug ] ?? $top->slug );
		$group                          = isset( $data['groups'][ $slug ] ) ? $slug : 'default';
		self::$groups[ $term->term_id ] = $group;
		return $group;
	}

	/**
	 * Brand name (first `product_brand` term by id, the same rule as the theme view-model), plain, one value.
	 *
	 * @param int $id Product id.
	 */
	private static function brand( int $id ): string {
		$terms = get_the_terms( $id, 'product_brand' );
		if ( ! is_array( $terms ) || [] === $terms ) {
			return '';
		}
		usort( $terms, static fn( $a, $b ): int => $a->term_id <=> $b->term_id );
		$v = self::clean( (string) $terms[0]->name );
		return '' !== $v && mb_strlen( $v, 'UTF-8' ) <= 40 ? $v : '';
	}

	/**
	 * Value of a slot from raw values ('' = not usable).
	 *
	 * @param string   $slot Slot.
	 * @param string[] $vals Raw values.
	 */
	private static function parse( string $slot, array $vals ): string {
		$clean = [];
		foreach ( $vals as $v ) {
			$v = self::clean( $v );
			if ( '' !== $v && mb_strlen( $v, 'UTF-8' ) <= self::VALUE_MAX && ! in_array( $v, $clean, true ) ) {
				$clean[] = $v;
			}
		}
		if ( [] === $clean ) {
			return '';
		}
		switch ( $slot ) {
			case 'volume':
				foreach ( $clean as $v ) {
					if ( 1 === preg_match( '/^(\d+(?:[.,]\d+)?)\s*(мл|л|ml|l)$/iu', $v, $m ) && (float) str_replace( ',', '.', $m[1] ) > 0 ) {
						return $m[1] . ' ' . mb_strtolower( $m[2], 'UTF-8' );
					}
				}
				return '';
			case 'size':
				foreach ( $clean as $v ) {
					$v = (string) preg_replace( '/\s*[×xXхХ*]\s*/u', ' × ', $v );
					if ( 1 === preg_match( '/^(\d+(?:[.,]\d+)?)( × \d+(?:[.,]\d+)?){0,2}\s*(мм|см|м)$/iu', $v ) && 1 !== preg_match( '/(^|[^\d.,])0+([.,]0+)?(?![\d.,])/u', $v ) ) {
						return (string) preg_replace( '/\s+/u', ' ', $v );
					}
				}
				return '';
			case 'set_count':
				foreach ( $clean as $v ) {
					if ( 1 === preg_match( '/^(\d{1,3})(\s*(шт|штук)\.?)?$/iu', $v, $m ) && (int) $m[1] >= 2 ) {
						return self::count_phrase( (int) $m[1] );
					}
				}
				return '';
			default:
				$clean = array_map( [ self::class, 'lower' ], $clean );
				$clean = array_slice( $clean, 0, self::LIST_CAP );
				while ( [] !== $clean && mb_strlen( implode( ', ', $clean ), 'UTF-8' ) > self::JOIN_MAX ) {
					array_pop( $clean );
				}
				return implode( ', ', $clean );
		}
	}

	/**
	 * Plain printable value: no tags, no quotes, one space, '' for placeholders ("-", "—", "немає", "0", ...).
	 *
	 * @param string $v Raw value.
	 */
	private static function clean( string $v ): string {
		$v = html_entity_decode( wp_strip_all_tags( $v ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$v = (string) preg_replace( '/["“”„«»]/u', '', $v );
		$v = trim( (string) preg_replace( '/\s+/u', ' ', str_replace( [ "\xC2\xA0", "\xE2\x80\xAF" ], ' ', $v ) ), " \t\n\r,;:" );
		if ( '' === $v || 1 === preg_match( '/^[\p{Pd}\-.\s_?]*$/u', $v ) || 1 === preg_match( '/^(0+([.,]0+)?|немає|нет|н\/д|n\/a|none|null|-+)$/iu', $v ) ) {
			return '';
		}
		return $v;
	}

	/**
	 * Lower-case a value unless it is an acronym or a brand-like mixed-case token (LED, iPhone, USB).
	 *
	 * @param string $v Value.
	 */
	private static function lower( string $v ): string {
		if ( mb_strtoupper( $v, 'UTF-8' ) === $v || 1 === preg_match( '/\p{Ll}\p{Lu}|\p{Lu}.*\p{Lu}/u', $v ) ) {
			return $v;
		}
		return mb_strtolower( $v, 'UTF-8' );
	}

	/**
	 * Would a sentence repeat an opener of the block: the same first three words, or a second «У/В характеристиках…» sentence?
	 *
	 * @param string   $sentence Candidate.
	 * @param string[] $done     Sentences already in the block.
	 */
	private static function repeats( string $sentence, array $done ): bool {
		$head = static fn( string $s ): string => mb_strtolower( implode( ' ', array_slice( preg_split( '/\s+/u', $s ) ?: [], 0, 3 ) ), 'UTF-8' );
		$spec = static fn( string $s ): bool => 1 === preg_match( '/^[УВ] характеристиках/u', $s );
		foreach ( $done as $d ) {
			if ( $head( $d ) === $head( $sentence ) || ( $spec( $d ) && $spec( $sentence ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Purpose values split into nouns (`purpose`, printed after a colon / dash) and «для …» values (`purpose_for`, printed after «Підходить для:»).
	 * Adjective-like values («настільна», «пошукові», «настольная») are dropped: they would print as wrong grammar.
	 *
	 * @param string[] $vals Raw values.
	 * @return array{0:string,1:string} [ nouns, for-list ] ('' = none).
	 */
	private static function split_purpose( array $vals ): array {
		$nouns = [];
		$for   = [];
		foreach ( $vals as $v ) {
			$v = self::clean( $v );
			if ( '' === $v || mb_strlen( $v, 'UTF-8' ) > self::VALUE_MAX ) {
				continue;
			}
			if ( 1 === preg_match( '/^для\s+(.+)$/iu', $v, $m ) ) {
				$r = self::lower( trim( $m[1] ) );
				if ( '' !== $r && ! in_array( $r, $for, true ) ) {
					$for[] = $r;
				}
				continue;
			}
			$l = mb_strtolower( $v, 'UTF-8' );
			if ( in_array( $l, [ 'шампанське', 'шампанское', 'мартіні', 'мартини' ], true ) || 1 !== preg_match( '/(ні|ові|ий|ій|на|ова|ове|ськ[ае]|ьк[ае]|ая|яя|ые|ие|ый|ой|ое|ее)$/u', $l ) ) {
				$l = self::lower( $v );
				if ( ! in_array( $l, $nouns, true ) ) {
					$nouns[] = $l;
				}
			}
		}
		$join = static function ( array $items ): string {
			$items = array_slice( $items, 0, self::LIST_CAP );
			while ( [] !== $items && mb_strlen( implode( ', ', $items ), 'UTF-8' ) > self::JOIN_MAX ) {
				array_pop( $items );
			}
			return implode( ', ', $items );
		};
		return [ $join( $nouns ), $join( $for ) ];
	}

	/**
	 * Fill a template; '' when the result is not clean (stray placeholder, double space, dangling separator).
	 *
	 * @param string   $tpl  Template.
	 * @param string[] $args Slot values in placeholder order.
	 */
	private static function fill( string $tpl, array $args ): string {
		try {
			$s = vsprintf( $tpl, $args );
		} catch ( \Throwable $e ) {
			return '';
		}
		$s = trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
		if ( '' === $s || str_contains( $s, '%' ) || 1 === preg_match( '/(,\s*,|[,;:\x{2014}-]\s*[.,;:]|\s[,;.]|[\x{2014}:;,-]\s*$)/u', $s ) ) {
			return '';
		}
		$first = mb_substr( $s, 0, 1, 'UTF-8' );
		return mb_strtoupper( $first, 'UTF-8' ) . mb_substr( $s, 1, null, 'UTF-8' );
	}
}
