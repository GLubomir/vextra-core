<?php
/**
 * Pricing rules value object + storage (option `vextra_pricing_rules`, autoload off) + server-side validation.
 *
 * Format: { version:1, tiers:[{from,to|null,type,value}], categories:{ "<term_id>":{type,value} } }.
 * `type` = fixed (UAH added) | percent (of the drop price). Category ids are UA `product_cat` terms.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Pricing;

final class Rules {

	public const OPTION      = 'vextra_pricing_rules';
	public const MAX_TIERS   = 10;
	public const MAX_PERCENT = 500;
	public const MAX_FIXED   = 100000;

	/**
	 * Tiers.
	 *
	 * @var array<int,array{from:float,to:float|null,type:string,value:float}>
	 */
	private array $tiers;

	/**
	 * Category overrides by UA term id.
	 *
	 * @var array<int,array{type:string,value:float}>
	 */
	private array $categories;

	/**
	 * Constructor.
	 *
	 * @param array<int,array{from:float,to:float|null,type:string,value:float}> $tiers      Tiers (assumed valid).
	 * @param array<int,array{type:string,value:float}>                          $categories Overrides.
	 */
	public function __construct( array $tiers, array $categories = [] ) {
		$this->tiers      = $tiers;
		$this->categories = $categories;
	}

	/**
	 * ADR-009 section 5 defaults.
	 */
	public static function defaults(): self {
		return new self(
			[
				[
					'from'  => 0.0,
					'to'    => 200.0,
					'type'  => 'fixed',
					'value' => 120.0,
				],
				[
					'from'  => 200.0,
					'to'    => 500.0,
					'type'  => 'percent',
					'value' => 45.0,
				],
				[
					'from'  => 500.0,
					'to'    => 1500.0,
					'type'  => 'percent',
					'value' => 30.0,
				],
				[
					'from'  => 1500.0,
					'to'    => 5000.0,
					'type'  => 'percent',
					'value' => 22.0,
				],
				[
					'from'  => 5000.0,
					'to'    => null,
					'type'  => 'percent',
					'value' => 13.0,
				],
			]
		);
	}

	/**
	 * Saved rules (defaults when absent or broken).
	 */
	public static function load(): self {
		$raw = get_option( self::OPTION, null );
		if ( ! is_array( $raw ) ) {
			return self::defaults();
		}
		$res = self::validate( $raw, false );
		return null === $res['rules'] ? self::defaults() : $res['rules'];
	}

	/**
	 * Tiers.
	 *
	 * @return array<int,array{from:float,to:float|null,type:string,value:float}>
	 */
	public function tiers(): array {
		return $this->tiers;
	}

	/**
	 * Categories.
	 *
	 * @return array<int,array{type:string,value:float}>
	 */
	public function categories(): array {
		return $this->categories;
	}

	/**
	 * Persistable array.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		$cats = [];
		foreach ( $this->categories as $id => $o ) {
			$cats[ (string) $id ] = $o;
		}
		return [
			'version'    => 1,
			'tiers'      => $this->tiers,
			'categories' => $cats,
		];
	}

	public function save(): void {
		update_option( self::OPTION, $this->to_array(), false );
	}

	public static function reset(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Validate a payload (draft from the admin, saved option, CLI). Whole payload is rejected on any error.
	 *
	 * @param mixed $payload     Array with `tiers` and `categories`.
	 * @param bool  $check_terms Check that category ids exist as UA `product_cat` terms.
	 * @return array{rules:?self,errors:array<string,string>} Errors keyed by field (`tiers.2.value`, `categories.15.value`, `tiers`).
	 */
	public static function validate( mixed $payload, bool $check_terms = true ): array {
		$errors = [];
		if ( ! is_array( $payload ) || ! isset( $payload['tiers'] ) || ! is_array( $payload['tiers'] ) ) {
			return [
				'rules'  => null,
				'errors' => [ 'tiers' => 'Немає жодного діапазону.' ],
			];
		}

		$rows = array_values( $payload['tiers'] );
		$n    = count( $rows );
		if ( $n < 1 || $n > self::MAX_TIERS ) {
			$errors['tiers'] = 'Кількість діапазонів: від 1 до ' . self::MAX_TIERS . '.';
		}

		$tiers = [];
		$prev  = null;
		foreach ( $rows as $i => $row ) {
			$k   = $i + 1;
			$row = is_array( $row ) ? $row : [];
			$t   = [
				'from'  => 0.0,
				'to'    => null,
				'type'  => '',
				'value' => 0.0,
			];

			$from = $row['from'] ?? null;
			if ( ! is_numeric( $from ) || (float) $from < 0 ) {
				$errors[ "tiers.$k.from" ] = 'Початок діапазону має бути числом ≥ 0.';
			} else {
				$t['from'] = (float) $from;
				if ( 0 === $i && 0.0 !== $t['from'] ) {
					$errors[ "tiers.$k.from" ] = 'Перший діапазон починається з 0.';
				}
				if ( $i > 0 && null !== $prev && abs( $t['from'] - $prev ) > 0.00001 ) {
					$errors[ "tiers.$k.from" ] = 'Діапазони мають бути суцільними: початок = кінець попереднього (без розривів і накладань).';
				}
			}

			$to = $row['to'] ?? null;
			if ( $i === $n - 1 ) {
				if ( null !== $to && '' !== $to ) {
					$errors[ "tiers.$k.to" ] = 'Останній діапазон має бути без верхньої межі (∞).';
				}
				$t['to'] = null;
			} elseif ( ! is_numeric( $to ) || (float) $to <= $t['from'] ) {
				$errors[ "tiers.$k.to" ] = 'Кінець діапазону має бути числом більшим за початок.';
			} else {
				$t['to'] = (float) $to;
			}
			$prev = $t['to'];

			$type = isset( $row['type'] ) ? (string) $row['type'] : '';
			if ( ! in_array( $type, [ 'fixed', 'percent' ], true ) ) {
				$errors[ "tiers.$k.type" ] = 'Тип: фіксована сума або відсоток.';
			} else {
				$t['type'] = $type;
			}

			$msg = self::check_value( $row['value'] ?? null, $type );
			if ( null !== $msg ) {
				$errors[ "tiers.$k.value" ] = $msg;
			} else {
				$t['value'] = (float) $row['value'];
			}
			$tiers[] = $t;
		}

		$cats  = [];
		$input = $payload['categories'] ?? [];
		if ( ! is_array( $input ) ) {
			$input = [];
		}
		foreach ( $input as $term => $o ) {
			$term_id = is_array( $o ) && isset( $o['term'] ) ? $o['term'] : $term;
			$key     = (string) $term_id;
			if ( ! is_numeric( $term_id ) || (int) $term_id <= 0 || (string) (int) $term_id !== $key ) {
				$errors[ 'categories.' . self::key( $key ) . '.term' ] = 'Невідома категорія.';
				continue;
			}
			$id = (int) $term_id;
			if ( $check_terms && ! self::term_ok( $id ) ) {
				$errors[ "categories.$id.term" ] = 'Категорію не знайдено (потрібна українська категорія товарів).';
				continue;
			}
			$o    = is_array( $o ) ? $o : [];
			$type = isset( $o['type'] ) ? (string) $o['type'] : '';
			if ( ! in_array( $type, [ 'fixed', 'percent' ], true ) ) {
				$errors[ "categories.$id.type" ] = 'Тип: фіксована сума або відсоток.';
				continue;
			}
			$msg = self::check_value( $o['value'] ?? null, $type );
			if ( null !== $msg ) {
				$errors[ "categories.$id.value" ] = $msg;
				continue;
			}
			$cats[ $id ] = [
				'type'  => $type,
				'value' => (float) $o['value'],
			];
		}

		if ( array() !== $errors ) {
			return [
				'rules'  => null,
				'errors' => $errors,
			];
		}
		return [
			'rules'  => new self( $tiers, $cats ),
			'errors' => [],
		];
	}

	/**
	 * Sanitise an untrusted payload (POST form or decoded JSON) into the shape validate() expects.
	 * Strings only, comma decimals accepted, empty `to` = null. Does not validate semantics.
	 *
	 * @param mixed $raw Unslashed input.
	 * @return array{tiers:array<int,array<string,mixed>>,categories:array<int|string,array<string,mixed>>}
	 */
	public static function sanitize_payload( mixed $raw ): array {
		$out = [
			'tiers'      => [],
			'categories' => [],
		];
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		$num = static function ( mixed $v ): string {
			return is_scalar( $v ) ? str_replace( ',', '.', sanitize_text_field( (string) $v ) ) : '';
		};
		foreach ( is_array( $raw['tiers'] ?? null ) ? array_slice( $raw['tiers'], 0, self::MAX_TIERS + 1, false ) : [] as $row ) {
			$row            = is_array( $row ) ? $row : [];
			$to             = $num( $row['to'] ?? '' );
			$out['tiers'][] = [
				'from'  => $num( $row['from'] ?? '' ),
				'to'    => '' === $to ? null : $to,
				'type'  => isset( $row['type'] ) && is_scalar( $row['type'] ) ? sanitize_key( (string) $row['type'] ) : '',
				'value' => $num( $row['value'] ?? '' ),
			];
		}
		foreach ( is_array( $raw['categories'] ?? null ) ? array_slice( $raw['categories'], 0, 500, false ) : [] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			if ( '' === $num( $row['term'] ?? '' ) && '' === $num( $row['value'] ?? '' ) ) {
				continue; // Empty template row.
			}
			$out['categories'][] = [
				'term'  => $num( $row['term'] ?? '' ),
				'type'  => isset( $row['type'] ) && is_scalar( $row['type'] ) ? sanitize_key( (string) $row['type'] ) : '',
				'value' => $num( $row['value'] ?? '' ),
			];
		}
		return $out;
	}

	/**
	 * Field error text or null.
	 *
	 * @param mixed  $value Value.
	 * @param string $type  fixed|percent|''.
	 */
	private static function check_value( mixed $value, string $type ): ?string {
		if ( ! is_numeric( $value ) || (float) $value < 0 || ! is_finite( (float) $value ) ) {
			return 'Значення має бути числом ≥ 0.';
		}
		if ( 'percent' === $type && (float) $value > self::MAX_PERCENT ) {
			return 'Відсоток не більший за ' . self::MAX_PERCENT . '.';
		}
		if ( 'fixed' === $type && (float) $value > self::MAX_FIXED ) {
			return 'Фіксована сума не більша за ' . self::MAX_FIXED . ' ₴.';
		}
		return null;
	}

	/**
	 * Safe field key fragment (user input never reaches an output key unsanitised).
	 *
	 * @param string $raw Raw key.
	 */
	private static function key( string $raw ): string {
		$k = preg_replace( '/[^A-Za-z0-9_\-]/', '', $raw );
		return '' === (string) $k ? 'x' : substr( (string) $k, 0, 20 );
	}

	/**
	 * The term exists in `product_cat` and is not a non-default-language twin.
	 *
	 * @param int $id Term id.
	 */
	private static function term_ok( int $id ): bool {
		$term = get_term( $id, 'product_cat' );
		if ( ! $term instanceof \WP_Term ) {
			return false;
		}
		return ! \Vextra\Core\Catalog\TermPair::is_translation( $id );
	}
}
