<?php
/**
 * Variant grouping of Protovar offers (TASK-077, ADR-009 section 3). Pure functions: no database, no writes.
 *
 * Key (K3, research `docs/research/protovar-grouping-analysis.md`): sanitised `name_ua` without the offer's OWN Колір / Розмір values
 * (+ bracketed parts and "розмір N" removed), lower-cased, letters/digits only, plus the partner `categoryId`; md5 of that string.
 * Vendor is not part of the key. A candidate group (2..30 offers) is CLEAN when ALL of:
 *  (a) only Колір / Розмір / Об'єм / package params differ between its offers;
 *  (b) Колір or Розмір differs;
 *  (c) every attribute tuple is unique after duplicate listings (same tuple, same params, same name) collapse to one unit;
 *  (d) the names are equal once the own Колір / Розмір tokens are removed (brackets / model codes kept: a difference there = doubtful);
 *  (e) the stem has >= 2 words (or >= 12 characters).
 * Anything else is DOUBTFUL (reason codes, see reason_text()). The owner's decision (option `vextra_pv_group_decisions`) may force a
 * doubtful but mergeable group (`merge`) or keep a group simple forever (`ignore`).
 * Winner of a unit (duplicate listings of one tuple): available offer with the newest id, else the newest id (elect()).
 *
 * @package Vextra\Core
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- reads OfferDto properties.

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

final class Grouper {

	public const MIN       = 2;
	public const MAX       = 30;
	public const SIZE_SLUG = 'rozmir'; // Variation-only global attribute (Architect Q2): never a catalog filter.
	public const SIZE_DEF  = [
		'label'    => 'Розмір',
		'label_ru' => 'Размер',
	];
	private const SIZE_RE  = '/^(розмір|размер)$/iu';
	private const FILLER   = '(?:кольору|колір|кольорів|цвета|цвет|цвету)';
	private const ENDINGS  = [ '', 'ий', 'ій', 'ый', 'ой', 'ая', 'яя', 'ое', 'ее', 'ые', 'ие', 'а', 'я', 'е', 'є', 'і', 'и', 'ї', 'ого', 'ої', 'ому', 'ім', 'им', 'ым', 'их', 'ых', 'ую', 'юю', 'ою', 'ей', 'ього', 'ьої', 'ього', 'ьому', 'о', 'ова', 'ого' ];

	/**
	 * Per-request memo of the colour dictionary forms: UA value (lower) => list of word forms (lower).
	 *
	 * @var array<string,string[]>|null
	 */
	private static ?array $colour_forms = null;

	/**
	 * Variation axes of an offer: normalised [UA, RU] pairs (null = absent), `multi` = several colours in one offer.
	 *
	 * @param OfferDto $o Offer.
	 * @return array{color:array{0:string,1:string}|null,size:array{0:string,1:string}|null,volume:array{0:string,1:string}|null,multi:bool,raw:array<string,string>}
	 */
	public static function axes( OfferDto $o ): array {
		$out = [
			'color'  => null,
			'size'   => null,
			'volume' => null,
			'multi'  => false,
			'raw'    => [],
		];
		foreach ( $o->params as $pair ) {
			$name = self::param_name( (string) ( $pair[0] ?? '' ) );
			$kind = self::param_kind( $name );
			$raw  = (string) ( $pair[1] ?? '' );
			if ( 'color' === $kind && null === $out['color'] ) {
				$vals                = AttributeNormalizer::values( $raw, 'list', $name );
				$out['raw']['color'] = $raw;
				if ( count( $vals ) > 1 ) {
					// Several colours: the one named in the offer title wins (research example 3); none / several named = multi.
					$named = array_values( array_filter( $vals, static fn( array $v ): bool => AttributeNormalizer::colour_in( $o->nameUa, (string) strtok( $v[0], ' ' ) ) ) );
					if ( 1 === count( $named ) ) {
						$out['color'] = $named[0];
					} else {
						$out['multi'] = true;
						$out['color'] = [ implode( ', ', array_column( $vals, 0 ) ), implode( ', ', array_column( $vals, 1 ) ) ];
					}
				} elseif ( 1 === count( $vals ) ) {
					$out['color'] = $vals[0];
				}
			} elseif ( 'size' === $kind && null === $out['size'] ) {
				$v = self::size_value( $raw );
				if ( null !== $v ) {
					$out['size']        = $v;
					$out['raw']['size'] = $raw;
				}
			} elseif ( 'volume' === $kind && null === $out['volume'] ) {
				$vals = AttributeNormalizer::values( $raw, 'volume', $name );
				if ( 1 === count( $vals ) ) {
					$out['volume'] = $vals[0];
				}
			}
		}
		return $out;
	}

	/**
	 * Kind of a param name: color|size|volume|package|other.
	 *
	 * @param string $name Cleaned param name.
	 */
	public static function param_kind( string $name ): string {
		$cfg = AttributeNormalizer::config();
		foreach ( (array) ( $cfg['package'] ?? [] ) as $re ) {
			if ( 1 === preg_match( (string) $re, $name ) ) {
				return 'package';
			}
		}
		if ( 1 === preg_match( self::SIZE_RE, $name ) ) {
			return 'size';
		}
		foreach ( [ 'color', 'volume' ] as $slug ) {
			$def = AttributeNormalizer::globals()[ $slug ] ?? null;
			if ( is_array( $def ) && 1 === preg_match( (string) $def['match'], $name ) ) {
				return $slug;
			}
		}
		return 'other';
	}

	/**
	 * Size value -> [UA, RU]: letter sizes upper-cased (`2xl` -> `2XL`), `one size` unified, the rest through the dictionary.
	 *
	 * @param string $raw Raw value.
	 * @return array{0:string,1:string}|null
	 */
	public static function size_value( string $raw ): ?array {
		$v = trim( (string) preg_replace( '/\s+/u', ' ', TextSanitizer::value( $raw, 100 ) ), " \t.\"" );
		if ( '' === $v ) {
			return null;
		}
		if ( 1 === preg_match( '/^(\d?x{0,3}[sml]|x{1,3}s|\d?x{1,3}l)$/iu', $v ) ) {
			$v = strtoupper( $v );
			return [ $v, $v ];
		}
		if ( 1 === preg_match( '/^one\s*size$/iu', $v ) ) {
			return [ 'One Size', 'One Size' ];
		}
		if ( 1 === preg_match( '/^\d+([.,]\d+)?(\s*-\s*\d+([.,]\d+)?)?$/u', $v ) ) {
			$v = str_replace( '.', ',', (string) preg_replace( '/\s*-\s*/u', '-', $v ) );
			return [ $v, $v ];
		}
		return AttributeNormalizer::normalize( $v );
	}

	/**
	 * Display stem: the sanitised name without the offer's own colour / size tokens (and filler words like «кольору»), tidy
	 * punctuation, first letter upper. Brackets and model codes are kept.
	 *
	 * @param string   $name Sanitised name (TextSanitizer::name + fix_colour_words).
	 * @param OfferDto $o    Offer (own params).
	 * @param string   $lang uk|ru.
	 */
	public static function stem( string $name, OfferDto $o, string $lang = 'uk' ): string {
		$ax = self::axes( $o );
		$s  = $name;
		if ( null !== $ax['color'] ) {
			$s = self::strip_colours( $s, self::colour_words( $ax, $lang ) );
		}
		if ( null !== $ax['size'] ) {
			$s = self::strip_size( $s, $ax );
		}
		return self::tidy( $s );
	}

	/**
	 * UA display stem of an offer (name pipeline of ProductBuilder::plan()).
	 *
	 * @param OfferDto $o Offer.
	 */
	public static function stem_ua( OfferDto $o ): string {
		return self::stem( AttributeNormalizer::fix_colour_words( TextSanitizer::name( $o->nameUa ), 'uk' ), $o, 'uk' );
	}

	/**
	 * RU display stem ('' when the feed has no RU name).
	 *
	 * @param OfferDto $o Offer.
	 */
	public static function stem_ru( OfferDto $o ): string {
		if ( $o->ruMissing ) {
			return '';
		}
		$name = TextSanitizer::name( $o->nameRu );
		return '' === $name ? '' : self::stem( AttributeNormalizer::fix_colour_words( $name, 'ru' ), $o, 'ru' );
	}

	/**
	 * Comparable form of a stem: lower case, letters/digits only (brackets kept as their content).
	 *
	 * @param string $stem Stem.
	 */
	public static function comparable( string $stem ): string {
		$s = str_replace( 'ё', 'е', mb_strtolower( $stem, 'UTF-8' ) );
		$s = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s );
		return trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
	}

	/**
	 * Key string (K3): stem without brackets / "розмір N", comparable form, `|` partner category id.
	 *
	 * @param OfferDto $o Offer.
	 */
	public static function key_string( OfferDto $o ): string {
		$s = self::stem_ua( $o );
		$s = (string) preg_replace( '/\([^)]*\)|\[[^\]]*\]/u', ' ', $s );
		$s = (string) preg_replace( '/(?<![\p{L}])(розмір|размер|р\.)\s*\d+([.,]\d+)?/iu', ' ', $s );
		return mb_substr( self::comparable( $s ), 0, 200 ) . '|' . $o->categoryId;
	}

	/**
	 * Group key (md5 of the key string).
	 *
	 * @param OfferDto $o Offer.
	 */
	public static function key( OfferDto $o ): string {
		return md5( self::key_string( $o ) );
	}

	/**
	 * Group key format.
	 *
	 * @param mixed $key Value.
	 */
	public static function valid_key( $key ): bool {
		return is_string( $key ) && 1 === preg_match( '/^[a-f0-9]{32}$/', $key );
	}

	/**
	 * Winner among offer ids: available with the newest id, else the newest id.
	 *
	 * @param array<string,bool> $available Offer id => available.
	 */
	public static function elect( array $available ): string {
		$ids = array_map( 'strval', array_keys( $available ) );
		if ( array() === $ids ) {
			return '';
		}
		usort( $ids, [ self::class, 'newer_first' ] );
		foreach ( $ids as $id ) {
			if ( ! empty( $available[ $id ] ) ) {
				return $id;
			}
		}
		return $ids[0];
	}

	/**
	 * Sort: newest (numerically largest) id first.
	 *
	 * @param string $a Id.
	 * @param string $b Id.
	 */
	public static function newer_first( string $a, string $b ): int {
		$len = strlen( $b ) <=> strlen( $a );
		return 0 !== $len ? $len : strcmp( $b, $a );
	}

	/**
	 * Assess one candidate group.
	 *
	 * @param array<int,OfferDto> $offers   Offers sharing a key.
	 * @param string              $decision ''|merge|ignore.
	 * @return array<string,mixed> state (clean|doubtful|ignored), reasons (codes), mergeable, dups (no unique tuple), axes (varying axis
	 *                             names), units (list of {tuple, winner, ids}), stem, stem_ru, ru_ok, best (offer id).
	 */
	public static function assess( array $offers, string $decision = '' ): array {
		$offers  = array_values( $offers );
		$reasons = [];
		$info    = [];
		foreach ( $offers as $o ) {
			$ax             = self::axes( $o );
			$info[ $o->id ] = [
				'o'      => $o,
				'ax'     => $ax,
				'params' => self::other_params( $o ),
				'stem'   => self::stem_ua( $o ),
				'stemru' => self::stem_ru( $o ),
			];
		}

		// (a) non-variation params.
		$names = [];
		foreach ( $info as $row ) {
			foreach ( $row['params'] as $lc => $pv ) {
				$names[ $lc ] = $pv[0];
			}
		}
		foreach ( $names as $lc => $label ) {
			$vals = [];
			foreach ( $info as $row ) {
				$vals[ $row['params'][ $lc ][1] ?? '' ] = true;
			}
			if ( count( $vals ) > 1 ) {
				$reasons[] = 'param:' . $label;
			}
		}

		// Axes that vary + missing values.
		$varying = [];
		foreach ( [ 'color', 'size', 'volume' ] as $axis ) {
			$vals    = [];
			$missing = false;
			foreach ( $info as $row ) {
				$v = $row['ax'][ $axis ];
				if ( null === $v ) {
					$missing  = true;
					$vals[''] = true;
				} else {
					$vals[ mb_strtolower( $v[0], 'UTF-8' ) ] = true;
				}
			}
			if ( count( $vals ) > 1 ) {
				$varying[] = $axis;
				if ( $missing ) {
					$reasons[] = 'axis_missing:' . $axis;
				}
			}
		}
		if ( in_array( 'color', $varying, true ) ) {
			foreach ( $info as $row ) {
				if ( $row['ax']['multi'] ) {
					$reasons[] = 'multi_colour';
					break;
				}
			}
		}

		// Units: one per tuple of the varying axes (duplicate listings collapse).
		$units = [];
		foreach ( $info as $id => $row ) {
			$tuple = [];
			foreach ( $varying as $axis ) {
				$tuple[ $axis ] = $row['ax'][ $axis ] ?? [ '', '' ];
			}
			$tk                                 = mb_strtolower( (string) wp_json_encode( array_map( static fn( $p ): string => (string) $p[0], $tuple ) ), 'UTF-8' );
			$units[ $tk ]['tuple']              = $tuple;
			$units[ $tk ]['av'][ (string) $id ] = $row['o']->available;
		}
		$dups = false;
		foreach ( $units as $tk => $u ) {
			$units[ $tk ]['winner'] = self::elect( $u['av'] );
			$units[ $tk ]['ids']    = array_keys( $u['av'] );
			if ( count( $u['av'] ) > 1 ) {
				$dups = true;
			}
		}
		$units   = array_values( $units );
		$axes_cs = array_values( array_intersect( $varying, [ 'color', 'size' ] ) );
		if ( count( $units ) < 2 ) {
			$reasons[] = 'dups';
		} elseif ( array() === $axes_cs ) {
			$reasons[] = 'no_axis';
		}

		// (d) names equal once own colour / size are removed.
		$stems = [];
		foreach ( $info as $row ) {
			$stems[ self::comparable( $row['stem'] ) ] = true;
		}
		if ( count( $stems ) > 1 ) {
			$reasons[] = 'name';
		}

		// Best offer (parent content): available, most pictures, newest id.
		$best = '';
		foreach ( $info as $id => $row ) {
			$id = (string) $id;
			if ( '' === $best ) {
				$best = $id;
				continue;
			}
			$a = $info[ $best ]['o'];
			$b = $row['o'];
			$k = [ (int) $b->available, count( $b->pictures ) ] <=> [ (int) $a->available, count( $a->pictures ) ];
			if ( $k > 0 || ( 0 === $k && self::newer_first( $id, $best ) < 0 ) ) {
				$best = $id;
			}
		}
		$stem = '' !== $best ? (string) $info[ $best ]['stem'] : '';
		if ( ! self::stem_ok( $stem ) ) {
			$reasons[] = 'generic';
		}
		if ( count( $offers ) > self::MAX ) {
			$reasons[] = 'too_many';
		}

		$ru_stems = [];
		$ru_ok    = true;
		foreach ( $info as $row ) {
			if ( '' === $row['stemru'] ) {
				$ru_ok = false;
				break;
			}
			$ru_stems[ self::comparable( $row['stemru'] ) ] = true;
		}
		$stem_ru = '' !== $best ? (string) $info[ $best ]['stemru'] : '';
		$ru_ok   = $ru_ok && 1 === count( $ru_stems ) && self::stem_ok( $stem_ru );

		$reasons   = array_values( array_unique( $reasons ) );
		$blocking  = array_filter( $reasons, static fn( string $r ): bool => in_array( $r, [ 'dups', 'no_axis', 'multi_colour', 'too_many' ], true ) || str_starts_with( $r, 'axis_missing:' ) );
		$mergeable = array() === $blocking && count( $units ) >= 2;
		$state     = array() === $reasons ? 'clean' : 'doubtful';
		if ( 'ignore' === $decision ) {
			$state = 'ignored';
		} elseif ( 'merge' === $decision && 'doubtful' === $state && $mergeable ) {
			$state = 'clean';
		}

		return [
			'state'     => $state,
			'reasons'   => $reasons,
			'mergeable' => $mergeable,
			'dups'      => $dups,
			'pure_dups' => count( $units ) < 2,
			'axes'      => $varying,
			'units'     => $units,
			'stem'      => $stem,
			'stem_ru'   => $ru_ok ? $stem_ru : '',
			'ru_ok'     => $ru_ok,
			'best'      => $best,
			'forced'    => 'merge' === $decision && array() !== $reasons,
		];
	}

	/**
	 * Group the offers of a run into units.
	 *
	 * @param array<int,OfferDto>     $offers       Row index => offer.
	 * @param array<string,string>    $offer_parent Offer id => group key of the parent that already holds it.
	 * @param array<string,int>       $parents      Group key => UA parent id.
	 * @param array<string,string>    $decisions    Group key => merge|ignore.
	 * @param array<string,bool>|null $placed       TASK-085: offer ids already placed as duplicate losers (simple units, no group meta,
	 *                                              never a variation / merge member); null = read DupReview::loser_offers().
	 * @return array{units:array<int,array<string,mixed>>,review:array<string,array<string,mixed>>,stats:array<string,int>}
	 */
	public static function plan( array $offers, array $offer_parent, array $parents, array $decisions, ?array $placed = null ): array {
		$placed ??= DupReview::loser_offers();
		$buckets = [];
		$losers  = [];
		foreach ( $offers as $idx => $o ) {
			if ( isset( $placed[ $o->id ] ) && ! isset( $offer_parent[ $o->id ] ) ) {
				$losers[] = $idx;
				continue;
			}
			$key                     = $offer_parent[ $o->id ] ?? self::key( $o );
			$buckets[ $key ][ $idx ] = $o;
		}
		$units  = [];
		$review = [];
		$stats  = [
			'groups'    => 0,
			'clean'     => 0,
			'doubtful'  => 0,
			'ignored'   => 0,
			'existing'  => 0,
			'grouped'   => 0,
			'pure_dups' => 0,
		];
		foreach ( $buckets as $key => $members ) {
			$key = (string) $key;
			if ( isset( $parents[ $key ] ) ) {
				++$stats['existing'];
				$units[] = [
					't'   => 'g',
					'r'   => array_keys( $members ),
					'key' => $key,
					'p'   => (int) $parents[ $key ],
					'd'   => (string) ( $decisions[ $key ] ?? '' ),
				];
				continue;
			}
			if ( count( $members ) < self::MIN ) {
				foreach ( array_keys( $members ) as $idx ) {
					$units[] = [
						't' => 's',
						'r' => [ $idx ],
						'g' => null,
					];
				}
				continue;
			}
			++$stats['groups'];
			$a = self::assess( $members, (string) ( $decisions[ $key ] ?? '' ) );
			if ( 'clean' === $a['state'] ) {
				++$stats['clean'];
				$stats['grouped'] += count( $members );
				$units[]           = [
					't'   => 'g',
					'r'   => array_keys( $members ),
					'key' => $key,
					'p'   => 0,
					'd'   => (string) ( $decisions[ $key ] ?? '' ),
				];
				continue;
			}
			++$stats[ 'ignored' === $a['state'] ? 'ignored' : 'doubtful' ];
			if ( $a['pure_dups'] ) {
				++$stats['pure_dups'];
			}
			$review[ $key ] = self::review_row( $key, $members, $a );
			foreach ( array_keys( $members ) as $idx ) {
				$units[] = [
					't' => 's',
					'r' => [ $idx ],
					'g' => [ $key, $a['state'], self::reasons_text( $a['reasons'] ) ],
				];
			}
		}
		foreach ( $losers as $idx ) {
			$units[] = [
				't' => 's',
				'r' => [ $idx ],
				'g' => null, // ProductBuilder::group_meta() keeps the `duplicate` state.
			];
		}
		return [
			'units'  => $units,
			'review' => $review,
			'stats'  => $stats,
		];
	}

	/**
	 * Admin row of a doubtful / ignored group (offer ids, prices, availability, reasons).
	 *
	 * @param string              $key     Key.
	 * @param array<int,OfferDto> $members Offers.
	 * @param array<string,mixed> $a       assess().
	 * @return array<string,mixed>
	 */
	private static function review_row( string $key, array $members, array $a ): array {
		$prices = [];
		$av     = 0;
		$ids    = [];
		$cat    = '';
		foreach ( $members as $o ) {
			$ids[] = $o->id;
			$cat   = $o->categoryId;
			if ( $o->price > 0 ) {
				$prices[] = $o->price;
			}
			$av += $o->available ? 1 : 0;
		}
		return [
			'key'       => $key,
			'stem'      => mb_substr( (string) $a['stem'], 0, 200 ),
			'cat'       => $cat,
			'ids'       => array_slice( $ids, 0, 60 ),
			'n'         => count( $ids ),
			'av'        => $av,
			'min'       => array() === $prices ? 0.0 : (float) min( $prices ),
			'max'       => array() === $prices ? 0.0 : (float) max( $prices ),
			'reasons'   => array_slice( (array) $a['reasons'], 0, 10 ),
			'mergeable' => (bool) $a['mergeable'],
			'pure_dups' => (bool) $a['pure_dups'],
			'state'     => (string) $a['state'],
		];
	}

	/**
	 * Human (UA) text of reason codes.
	 *
	 * @param string[] $codes Codes.
	 */
	public static function reasons_text( array $codes ): string {
		$params = [];
		$out    = [];
		foreach ( $codes as $c ) {
			if ( str_starts_with( $c, 'param:' ) ) {
				$params[] = substr( $c, 6 );
				continue;
			}
			$out[] = self::reason_text( $c );
		}
		if ( array() !== $params ) {
			array_unshift( $out, 'відрізняється: ' . implode( ', ', $params ) );
		}
		return implode( '; ', array_filter( $out ) );
	}

	/**
	 * One reason code -> UA text (`param:*` handled by reasons_text()).
	 *
	 * @param string $code Code.
	 */
	public static function reason_text( string $code ): string {
		$axes = [
			'color'  => 'Колір',
			'size'   => 'Розмір',
			'volume' => 'Об\'єм',
		];
		if ( str_starts_with( $code, 'axis_missing:' ) ) {
			return 'немає значення «' . ( $axes[ substr( $code, 13 ) ] ?? substr( $code, 13 ) ) . '» в одній із пропозицій';
		}
		if ( str_starts_with( $code, 'param:' ) ) {
			return 'відрізняється: ' . substr( $code, 6 );
		}
		$map = [
			'dups'         => 'дублі: однакові колір і розмір',
			'no_axis'      => 'колір і розмір однакові',
			'multi_colour' => 'кілька кольорів в одній пропозиції',
			'name'         => 'назви відрізняються не лише кольором/розміром',
			'generic'      => 'загальна назва',
			'too_many'     => 'понад ' . self::MAX . ' пропозицій',
		];
		return $map[ $code ] ?? $code;
	}

	/**
	 * Stem quality gate (e).
	 *
	 * @param string $stem Stem.
	 */
	public static function stem_ok( string $stem ): bool {
		$stem = trim( $stem );
		if ( '' === $stem || 1 === preg_match( '/^[,.\-\/(]|[,.\-\/(]$/u', $stem ) ) {
			return false;
		}
		$words = preg_match_all( '/\p{L}{2,}/u', $stem );
		return $words >= 2 || mb_strlen( $stem ) >= 12;
	}

	/**
	 * Non-variation, non-package params: lower name => [label, comparable value].
	 *
	 * @param OfferDto $o Offer.
	 * @return array<string,array{0:string,1:string}>
	 */
	private static function other_params( OfferDto $o ): array {
		$out = [];
		foreach ( $o->params as $pair ) {
			$name = self::param_name( (string) ( $pair[0] ?? '' ) );
			if ( '' === $name || 'other' !== self::param_kind( $name ) ) {
				continue;
			}
			$lc = mb_strtolower( $name, 'UTF-8' );
			if ( isset( $out[ $lc ] ) ) {
				continue;
			}
			$v          = mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', TextSanitizer::value( (string) ( $pair[1] ?? '' ), 500 ) ) ), 'UTF-8' );
			$out[ $lc ] = [ mb_substr( $name, 0, 60 ), str_replace( [ '’', 'ʼ', '`' ], '\'', $v ) ];
		}
		return $out;
	}

	/**
	 * Param name cleaned (plain, apostrophes unified).
	 *
	 * @param string $name Raw.
	 */
	private static function param_name( string $name ): string {
		$name = str_replace( [ '’', 'ʼ', '`', '´', '‘' ], '\'', TextSanitizer::value( $name, 100 ) );
		return trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
	}

	/**
	 * Colour word forms to remove (lower): the own value (UA + RU + raw words) and every dictionary spelling of it.
	 *
	 * @param array<string,mixed> $ax   axes().
	 * @param string              $lang uk|ru.
	 * @return string[]
	 */
	private static function colour_words( array $ax, string $lang ): array {
		unset( $lang );
		$forms = self::colour_forms();
		$words = [];
		$known = [];
		foreach ( $forms as $list ) {
			foreach ( $list as $w ) {
				$known[ (string) $w ] = true;
			}
		}
		$vals = [ (string) $ax['color'][0], (string) $ax['color'][1] ];
		if ( ! $ax['multi'] ) {
			$vals[] = (string) ( $ax['raw']['color'] ?? '' );
		}
		foreach ( $vals as $v ) {
			foreach ( (array) preg_split( '/\s*[,;\/]\s*/u', mb_strtolower( $v, 'UTF-8' ) ) as $one ) {
				// First word of each value («рожевий з морським принтом» -> «рожевий») + every dictionary colour word in it.
				foreach ( (array) preg_split( '/\s+/u', trim( (string) $one ) ) as $n => $w ) {
					$w = (string) $w;
					if ( mb_strlen( $w ) >= 3 && ( 0 === $n || isset( $known[ $w ] ) ) ) {
						$words[ $w ] = true;
					}
				}
			}
		}
		foreach ( explode( ', ', mb_strtolower( (string) $ax['color'][0], 'UTF-8' ) ) as $ua ) {
			foreach ( $forms[ $ua ] ?? [] as $w ) {
				$words[ $w ] = true;
			}
		}
		return array_map( 'strval', array_keys( $words ) );
	}

	/**
	 * Dictionary colour spellings: UA value (lower) => [forms].
	 *
	 * @return array<string,string[]>
	 */
	private static function colour_forms(): array {
		if ( null !== self::$colour_forms ) {
			return self::$colour_forms;
		}
		$out = [];
		foreach ( (array) ( AttributeNormalizer::config()['values'] ?? [] ) as $k => $pair ) {
			$ua = mb_strtolower( (string) $pair[0], 'UTF-8' );
			$ru = mb_strtolower( (string) $pair[1], 'UTF-8' );
			foreach ( [ (string) $k, $ua, $ru ] as $f ) {
				$out[ $ua ][ $f ] = $f;
			}
		}
		self::$colour_forms = array_map( 'array_values', $out );
		return self::$colour_forms;
	}

	/**
	 * Remove colour words (any inflection of the given forms, hyphen compounds included) + adjacent filler words («кольору»).
	 *
	 * @param string   $s     Name.
	 * @param string[] $forms Colour forms (lower).
	 */
	private static function strip_colours( string $s, array $forms ): string {
		$bases = [];
		foreach ( $forms as $f ) {
			foreach ( explode( '-', str_replace( 'ё', 'е', (string) $f ) ) as $part ) {
				$base = self::base( $part );
				if ( mb_strlen( $base ) >= 3 ) {
					$bases[ $base ] = true;
				}
			}
		}
		if ( array() === $bases ) {
			return $s;
		}
		$bases = array_map( 'strval', array_keys( $bases ) );
		$s     = (string) preg_replace_callback(
			'/(?<![\p{L}\p{N}])\p{L}+(?:-\p{L}+)*(?![\p{L}\p{N}])/u',
			static function ( array $m ) use ( $bases ): string {
				$parts = explode( '-', str_replace( 'ё', 'е', mb_strtolower( $m[0], 'UTF-8' ) ) );
				$hit   = false;
				foreach ( $parts as $part ) {
					$is = false;
					foreach ( $bases as $b ) {
						if ( str_starts_with( $part, $b ) && in_array( mb_substr( $part, mb_strlen( $b ) ), self::ENDINGS, true ) ) {
							$is = true;
							break;
						}
					}
					if ( $is ) {
						$hit = true;
					} elseif ( count( $parts ) < 2 || ! in_array( $part, [ 'темно', 'світло', 'светло', 'яскраво', 'ярко', 'блідо', 'бледно', 'ніжно', 'нежно', 'сіро', 'серо', 'чорно', 'черно', 'біло', 'бело', 'синьо', 'сине', 'жовто', 'желто', 'червоно', 'красно', 'зелено', 'рожево', 'розово' ], true ) ) {
						return $m[0];
					}
				}
				return $hit ? "\x01" : $m[0];
			},
			$s
		);
		if ( false === strpos( $s, "\x01" ) ) {
			return $s;
		}
		$s = (string) preg_replace( '/\(\s*[\x01\s,]*(?:' . self::FILLER . ')?[\x01\s,]*\)/u', "\x01", $s );
		$s = (string) preg_replace( '/\x01[\s,]*' . self::FILLER . '(?![\p{L}])/iu', "\x01", $s );
		$s = (string) preg_replace( '/(?<![\p{L}])' . self::FILLER . '\s*\x01/iu', "\x01", $s );
		return str_replace( "\x01", ' ', $s );
	}

	/**
	 * Adjective base: the word without its longest known ending (min 3 letters left).
	 *
	 * @param string $word Lower-case word.
	 */
	private static function base( string $word ): string {
		$best = $word;
		foreach ( self::ENDINGS as $e ) {
			if ( '' !== $e && str_ends_with( $word, $e ) && mb_strlen( $word ) - mb_strlen( $e ) >= 3 && mb_strlen( $word ) - mb_strlen( $e ) < mb_strlen( $best ) ) {
				$best = mb_substr( $word, 0, mb_strlen( $word ) - mb_strlen( $e ) );
			}
		}
		return $best;
	}

	/**
	 * Remove the own size token (raw + normalised), with a preceding «розмір / размер / р.» word.
	 *
	 * @param string              $s  Name.
	 * @param array<string,mixed> $ax axes().
	 */
	private static function strip_size( string $s, array $ax ): string {
		$vals = array_unique( array_filter( [ trim( (string) ( $ax['raw']['size'] ?? '' ) ), (string) $ax['size'][0], (string) $ax['size'][1], str_replace( ',', '.', (string) $ax['size'][0] ) ] ) );
		usort( $vals, static fn( $a, $b ): int => mb_strlen( $b ) <=> mb_strlen( $a ) );
		$alt = implode( '|', array_map( static fn( string $v ): string => preg_replace( '/\\\\?\s+/u', '\s*', preg_quote( $v, '/' ) ) ?? '', $vals ) );
		if ( '' === $alt ) {
			return $s;
		}
		$s = (string) preg_replace( '/(?<![\p{L}\p{N}])(?:(?:розмір|размер|р-р|р\.)\s*:?\s*)?(?:' . $alt . ')(?![\p{L}\p{N}])/iu', ' ', $s );
		return (string) preg_replace( '/(?<![\p{L}])(?:розмір|размер)\s*$/iu', ' ', $s );
	}

	/**
	 * Tidy punctuation / spaces, drop empty brackets and dangling separators, first letter upper.
	 *
	 * @param string $s Text.
	 */
	public static function tidy( string $s ): string {
		$s = (string) preg_replace( '/\(\s*[,.\-\/]*\s*\)|\[\s*[,.\-\/]*\s*\]/u', ' ', $s );
		$s = (string) preg_replace( '/\s+([,.;:)\]])/u', '$1', $s );
		$s = (string) preg_replace( '/([(\[])\s+/u', '$1', $s );
		$s = (string) preg_replace( '/([,;])(?:\s*[,;])+/u', '$1', $s );
		$s = (string) preg_replace( '/\s+-\s+(?=[,;]|$)/u', ' ', $s );
		$s = (string) preg_replace( '/\s+/u', ' ', $s );
		$s = trim( $s, " \t,.;:-–—/" );
		$s = (string) preg_replace( '/\s*[(\[]$/u', '', $s );
		$s = trim( $s, " \t,.;:-–—/" );
		// First letter upper for Cyrillic only (a removed leading colour word); Latin brands / codes (`iPhone`) keep their case.
		return '' === $s || 1 !== preg_match( '/^\p{Cyrillic}/u', $s ) ? $s : mb_strtoupper( mb_substr( $s, 0, 1 ), 'UTF-8' ) . mb_substr( $s, 1 );
	}
}
