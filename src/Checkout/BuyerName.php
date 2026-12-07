<?php
/**
 * Buyer name rule (TASK-073a): first + last name together must be at least two words of at least two letters each (Unicode).
 * Same wiring as `Phone`: Store API address validation (`woocommerce_blocks_validate_location_address_fields`, group billing / shipping)
 * and the classic `woocommerce_after_checkout_validation`. An empty name is left to Woo's own required check.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Checkout;

final class BuyerName {

	public const ERROR_CODE = 'vx_invalid_name';

	public function register(): void {
		add_action( 'woocommerce_blocks_validate_location_address_fields', [ $this, 'validate_address' ], 10, 3 );
		add_action( 'woocommerce_after_checkout_validation', [ $this, 'validate_classic' ], 10, 2 );
	}

	/**
	 * At least two words, each with at least two letters.
	 *
	 * @param string $first First name.
	 * @param string $last  Last name.
	 */
	public static function is_valid( string $first, string $last ): bool {
		$words = preg_split( '/\s+/u', trim( $first . ' ' . $last ), -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $words ) || count( $words ) < 2 ) {
			return false;
		}
		foreach ( $words as $word ) {
			if ( preg_match_all( '/\p{L}/u', $word ) < 2 ) {
				return false;
			}
		}
		return true;
	}

	public static function message(): string {
		return __( 'Вкажіть прізвище та ім\'я', 'vextra-core' );
	}

	/**
	 * Callback.
	 *
	 * @param mixed $errors WP_Error.
	 * @param mixed $fields Address fields.
	 * @param mixed $group  billing|shipping|other.
	 */
	public function validate_address( $errors, $fields = [], $group = '' ): void {
		if ( ! $errors instanceof \WP_Error || ! is_array( $fields ) || ! in_array( $group, [ 'billing', 'shipping' ], true ) ) {
			return;
		}
		$first = isset( $fields['first_name'] ) && is_string( $fields['first_name'] ) ? $fields['first_name'] : '';
		$last  = isset( $fields['last_name'] ) && is_string( $fields['last_name'] ) ? $fields['last_name'] : '';
		if ( '' === trim( $first . $last ) ) {
			return;
		}
		if ( ! self::is_valid( $first, $last ) ) {
			$errors->add( self::ERROR_CODE, self::message() );
		}
	}

	/**
	 * Callback.
	 *
	 * @param mixed $data   Posted data.
	 * @param mixed $errors WP_Error.
	 */
	public function validate_classic( $data, $errors = null ): void {
		if ( ! is_array( $data ) || ! $errors instanceof \WP_Error ) {
			return;
		}
		foreach ( [ 'billing', 'shipping' ] as $group ) {
			$first = isset( $data[ $group . '_first_name' ] ) && is_string( $data[ $group . '_first_name' ] ) ? $data[ $group . '_first_name' ] : '';
			$last  = isset( $data[ $group . '_last_name' ] ) && is_string( $data[ $group . '_last_name' ] ) ? $data[ $group . '_last_name' ] : '';
			if ( '' !== trim( $first . $last ) && ! self::is_valid( $first, $last ) ) {
				$errors->add( $group . '_name_validation', self::message(), [ 'id' => $group . '_first_name' ] );
			}
		}
	}
}
