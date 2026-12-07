<?php
/**
 * Feed params -> global filterable attributes, local attributes and Woo package fields (TASK-072, ADR-009 section 3).
 *
 * Normalisation runs BEFORE any term is created: trim, one apostrophe/quote form, case (first letter upper, rest lower, known
 * abbreviations kept), RU -> UA synonyms from `data/attribute-dictionary.php`, multi-values split on `, ; /` (list kinds only),
 * duplicates removed, empty / `-` / `n/a` dropped. Pure functions: no database access.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

final class AttributeNormalizer {

	/**
	 * Loaded config.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $config = null;

	/**
	 * Config array (data file, loaded once).
	 *
	 * @return array<string,mixed>
	 */
	public static function config(): array {
		if ( null === self::$config ) {
			$data         = require __DIR__ . '/data/attribute-dictionary.php';
			self::$config = is_array( $data ) ? $data : [];
		}
		return self::$config;
	}

	/**
	 * Global attribute definitions: slug => {label, label_ru, match, kind}.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function globals(): array {
		return (array) ( self::config()['global'] ?? [] );
	}

	/**
	 * Classify the params of one offer.
	 *
	 * @param array<int,array{0:string,1:string}> $params [name, value] pairs.
	 * @return array{global:array<string,array<int,array{0:string,1:string}>>,local:array<int,array{0:string,1:string}>,package:array<string,float>,colour:array{0:string,1:string}|null}
	 */
	public static function classify( array $params ): array {
		$cfg     = self::config();
		$out     = [
			'global'  => [],
			'local'   => [],
			'package' => [],
			'colour'  => null,
		];
		$seen_lc = [];
		foreach ( $params as $pair ) {
			$name  = self::clean_name( (string) ( $pair[0] ?? '' ) );
			$value = (string) ( $pair[1] ?? '' );
			if ( '' === $name ) {
				continue;
			}
			$field = self::package_field( $name );
			if ( null !== $field ) {
				self::package( $out['package'], $field, $value );
				continue;
			}
			if ( 1 === preg_match( (string) $cfg['exclude'], $name ) ) {
				continue;
			}
			$slug = self::global_slug( $name );
			if ( null !== $slug ) {
				$def = self::globals()[ $slug ];
				foreach ( self::values( $value, (string) $def['kind'], $name ) as $pairv ) {
					$key = mb_strtolower( $pairv[0], 'UTF-8' );
					if ( isset( $out['global'][ $slug ][ $key ] ) ) {
						continue;
					}
					$out['global'][ $slug ][ $key ] = $pairv;
				}
				continue;
			}
			$clean = TextSanitizer::value( $value, 500 );
			$lc    = mb_strtolower( $name, 'UTF-8' );
			if ( '' === $clean || isset( $seen_lc[ $lc ] ) || self::is_empty( $clean ) ) {
				continue;
			}
			$seen_lc[ $lc ] = true;
			$out['local'][] = [ mb_substr( $name, 0, 100 ), $clean ];
		}
		foreach ( $out['global'] as $slug => $vals ) {
			$out['global'][ $slug ] = array_values( $vals );
		}
		if ( isset( $out['global']['color'] ) && 1 === count( $out['global']['color'] ) ) {
			$out['colour'] = $out['global']['color'][0];
		}
		return $out;
	}

	/**
	 * Normalised [UA, RU] values of one param.
	 *
	 * @param string $raw  Raw value.
	 * @param string $kind list|volume|single.
	 * @param string $name Param name (unit for volume).
	 * @return array<int,array{0:string,1:string}>
	 */
	public static function values( string $raw, string $kind, string $name = '' ): array {
		$raw = TextSanitizer::value( $raw, 500 );
		if ( 'volume' === $kind ) {
			$v = self::volume( $raw, $name );
			return '' === $v ? [] : [ [ $v, $v ] ];
		}
		$parts = 'list' === $kind ? preg_split( '/\s*[,;\/]\s*/u', $raw ) : [ $raw ];
		$out   = [];
		foreach ( (array) $parts as $part ) {
			$pair = self::normalize( (string) $part );
			if ( null === $pair ) {
				continue;
			}
			$out[ mb_strtolower( $pair[0], 'UTF-8' ) ] = $pair;
		}
		return array_values( $out );
	}

	/**
	 * One value -> [UA, RU] or null when empty.
	 *
	 * @param string $value Value.
	 * @return array{0:string,1:string}|null
	 */
	public static function normalize( string $value ): ?array {
		$value = self::unify( $value );
		if ( self::is_empty( $value ) ) {
			return null;
		}
		$key  = mb_strtolower( $value, 'UTF-8' );
		$dict = (array) ( self::config()['values'] ?? [] );
		if ( isset( $dict[ $key ] ) ) {
			return [ (string) $dict[ $key ][0], (string) $dict[ $key ][1] ];
		}
		$cased = self::cased( $value );
		$cased = mb_substr( $cased, 0, 100 );
		return [ $cased, $cased ];
	}

	/**
	 * Group hint: lower-case name stem without colour / size tokens and bracketed codes, plus the mapped term id.
	 *
	 * @param string $name    Sanitised name.
	 * @param int    $term_id Mapped UA term id.
	 */
	public static function group_hint( string $name, int $term_id ): string {
		$s     = mb_strtolower( $name, 'UTF-8' );
		$s     = (string) preg_replace( '/\([^)]*\)|\[[^\]]*\]/u', ' ', $s );
		$s     = (string) preg_replace( '/(розмір|размер|р\.)\s*\d+([.,]\d+)?/u', ' ', $s );
		$stems = (array) ( self::config()['colour_stems'] ?? [] );
		if ( array() !== $stems ) {
			$alt = implode( '|', array_map( static fn( $x ): string => preg_quote( (string) $x, '/' ), $stems ) );
			$s   = (string) preg_replace( '/(?<![\p{L}])(?:' . $alt . ')[\p{L}]*(?:-[\p{L}]+)?/u', ' ', $s );
		}
		$s = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $s );
		$s = trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
		return mb_substr( $s, 0, 150 ) . '|' . $term_id;
	}

	/**
	 * Colour words of the OTHER language in a name -> this language's dictionary form (whole words, nominative forms of the
	 * dictionary only): UA name `... рожевый` -> `... рожевий`, RU name `... чорний` -> `... чёрный`. First-letter case is kept.
	 *
	 * @param string $name Sanitised name.
	 * @param string $lang uk|ru (language of the name).
	 */
	public static function fix_colour_words( string $name, string $lang ): string {
		$stems = (array) ( self::config()['colour_stems'] ?? [] );
		$map   = [];
		foreach ( (array) ( self::config()['values'] ?? [] ) as $key => $pair ) {
			$ua = mb_strtolower( (string) $pair[0], 'UTF-8' );
			$ru = mb_strtolower( (string) $pair[1], 'UTF-8' );
			if ( $ua === $ru || ! self::starts_with_any( $ua, $stems ) ) {
				continue;
			}
			$target = 'ru' === $lang ? $ru : $ua;
			foreach ( array_unique( [ (string) $key, $ua, $ru ] ) as $form ) {
				if ( $form !== $target ) {
					$map[ $form ] = $target;
				}
			}
		}
		if ( array() === $map ) {
			return $name;
		}
		$alt = implode( '|', array_map( static fn( $w ): string => preg_quote( (string) $w, '/' ), array_keys( $map ) ) );
		return (string) preg_replace_callback(
			'/(?<![\p{L}])(' . $alt . ')(?![\p{L}])/iu',
			static function ( array $m ) use ( $map ): string {
				$to    = $map[ mb_strtolower( $m[1], 'UTF-8' ) ] ?? $m[1];
				$first = mb_substr( $m[1], 0, 1 );
				return mb_strtoupper( $first, 'UTF-8' ) === $first && mb_strtolower( $first, 'UTF-8' ) !== $first ? mb_strtoupper( mb_substr( $to, 0, 1 ), 'UTF-8' ) . mb_substr( $to, 1 ) : $to;
			},
			$name
		);
	}

	/**
	 * Brand name for a vendor: alias map (data `brand_aliases` + filter `vextra/protovar/brand_aliases`), else the vendor itself.
	 *
	 * @param string $vendor Sanitised vendor.
	 */
	public static function brand( string $vendor ): string {
		$key = mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $vendor ) ), 'UTF-8' );
		/**
		 * Brand aliases: normalised vendor (lower-case, single spaces) => brand term name.
		 *
		 * @param array<string,string> $aliases Aliases.
		 */
		$aliases = (array) apply_filters( 'vextra/protovar/brand_aliases', (array) ( self::config()['brand_aliases'] ?? [] ) );
		return isset( $aliases[ $key ] ) && is_string( $aliases[ $key ] ) && '' !== $aliases[ $key ] ? $aliases[ $key ] : $vendor;
	}

	/**
	 * Is a colour value already named in the title (stem match).
	 *
	 * @param string $title  Title.
	 * @param string $colour Colour value.
	 */
	public static function colour_in( string $title, string $colour ): bool {
		$t = str_replace( 'ё', 'е', mb_strtolower( $title, 'UTF-8' ) );
		$c = str_replace( 'ё', 'е', mb_strtolower( $colour, 'UTF-8' ) );
		if ( '' === $c ) {
			return true;
		}
		$len  = mb_strlen( $c );
		$stem = mb_substr( $c, 0, max( 4, $len - 3 ) );
		return false !== mb_strpos( $t, $stem );
	}

	/**
	 * Param name cleaned (plain, one line, apostrophes unified).
	 *
	 * @param string $name Raw.
	 */
	private static function clean_name( string $name ): string {
		return self::unify( TextSanitizer::value( $name, 100 ) );
	}

	/**
	 * Starts with one of the stems.
	 *
	 * @param string   $word  Word.
	 * @param string[] $stems Stems.
	 */
	private static function starts_with_any( string $word, array $stems ): bool {
		foreach ( $stems as $s ) {
			if ( '' !== $s && str_starts_with( $word, (string) $s ) ) {
				return true;
			}
		}
		return false;
	}

	private static function global_slug( string $name ): ?string {
		foreach ( self::globals() as $slug => $def ) {
			if ( 1 === preg_match( (string) $def['match'], $name ) ) {
				return (string) $slug;
			}
		}
		return null;
	}

	private static function package_field( string $name ): ?string {
		foreach ( (array) ( self::config()['package'] ?? [] ) as $field => $re ) {
			if ( 1 === preg_match( (string) $re, $name ) ) {
				return (string) $field;
			}
		}
		return null;
	}

	/**
	 * Store a package value (numeric only; `dims` = `A x B x C` cm).
	 *
	 * @param array<string,float> $pkg   Package fields (by ref).
	 * @param string              $field weight|length|width|height|dims.
	 * @param string              $raw   Raw value.
	 */
	private static function package( array &$pkg, string $field, string $raw ): void {
		$raw = str_replace( ',', '.', trim( $raw ) );
		if ( 'dims' === $field ) {
			if ( 1 === preg_match( '/^(\d+(?:\.\d+)?)\s*[xх×*]\s*(\d+(?:\.\d+)?)\s*[xх×*]\s*(\d+(?:\.\d+)?)\s*(см)?$/iu', $raw, $m ) ) {
				$pkg += [
					'length' => (float) $m[1],
					'width'  => (float) $m[2],
					'height' => (float) $m[3],
				];
			}
			return;
		}
		if ( ! is_numeric( $raw ) || (float) $raw <= 0 || (float) $raw > 10000 ) {
			return;
		}
		$pkg[ $field ] = round( (float) $raw, 3 );
	}

	/**
	 * Volume `200` + `Об'єм, мл` -> `200 мл`; `1.1` + `, л` -> `1,1 л`; a value with its own unit keeps it.
	 *
	 * @param string $raw  Value.
	 * @param string $name Param name.
	 */
	private static function volume( string $raw, string $name ): string {
		$raw = trim( str_replace( '.', ',', $raw ) );
		if ( 1 === preg_match( '/^(\d+(?:,\d+)?)\s*(мл|л|ml|l)?$/iu', $raw, $m ) ) {
			$unit = isset( $m[2] ) && '' !== $m[2] ? mb_strtolower( $m[2], 'UTF-8' ) : ( 1 === preg_match( '/,\s*л$/iu', $name ) ? 'л' : 'мл' );
			$unit = 'ml' === $unit ? 'мл' : ( 'l' === $unit ? 'л' : $unit );
			$num  = rtrim( rtrim( $m[1], '0' ), ',' );
			$num  = false !== strpos( $m[1], ',' ) ? $num : $m[1];
			if ( '' === $num || '0' === $num ) {
				return '';
			}
			return $num . ' ' . $unit;
		}
		$pair = self::normalize( $raw );
		return null === $pair ? '' : $pair[0];
	}

	private static function unify( string $value ): string {
		$value = str_replace( [ '’', 'ʼ', '`', '´', '‘' ], '\'', $value );
		$value = str_replace( [ '«', '»', '„', '“', '”' ], '"', $value );
		$value = (string) preg_replace( '/\s+/u', ' ', $value );
		return trim( $value, " \t.\"" );
	}

	private static function is_empty( string $value ): bool {
		$drop = array_map( 'strval', (array) ( self::config()['drop'] ?? [] ) );
		return in_array( mb_strtolower( trim( $value ), 'UTF-8' ), $drop, true );
	}

	/**
	 * First letter upper, rest lower; known abbreviations (LED, USB...) stay upper.
	 *
	 * @param string $value Value.
	 */
	private static function cased( string $value ): string {
		$abbr  = array_map( 'strval', (array) ( self::config()['abbr'] ?? [] ) );
		$lower = mb_strtolower( $value, 'UTF-8' );
		$out   = mb_strtoupper( mb_substr( $lower, 0, 1 ), 'UTF-8' ) . mb_substr( $lower, 1 );
		return (string) preg_replace_callback(
			'/(?<![\p{L}\p{N}])[\p{L}\p{N}]+(?![\p{L}\p{N}])/u',
			static function ( array $m ) use ( $abbr ): string {
				$up = mb_strtoupper( $m[0], 'UTF-8' );
				return in_array( $up, $abbr, true ) && mb_strlen( $up ) > 1 ? $up : $m[0];
			},
			$out
		);
	}
}
