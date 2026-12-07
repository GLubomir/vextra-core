<?php
/**
 * COD gateway rules (TASK-073a): title / description stored in Ukrainian and translated at render (the order language wins), and only COD is
 * offered while every cart item is a Protovar product. TASK-074 QA: the stored UA `instructions` (thank-you page + customer e-mails) are translated
 * the same way, also outside the settings screen in admin (e-mails sent from the order screen run in the order locale via
 * `Multilang\OrderLanguage::localize_gateways()`, which re-reads this option). A mixed cart keeps the other enabled gateways (today only COD is enabled anyway).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Delivery\NovaPoshta;

use Vextra\Core\Integrations\Partners\Protovar\ProductBuilder;

final class Gateways {

	public const TITLE_UK        = 'Накладений платіж';
	public const DESCRIPTION_UK  = 'Оплата при отриманні у відділенні Нової Пошти';
	public const INSTRUCTIONS_UK = 'Оплата готівкою при отриманні.';

	public function register(): void {
		// Block checkout data and the Store API order title read the stored settings, not get_title(): translate at option read.
		add_filter( 'option_woocommerce_cod_settings', [ $this, 'settings' ] );
		add_filter( 'woocommerce_gateway_title', [ $this, 'title' ], 20, 2 );
		add_filter( 'woocommerce_gateway_description', [ $this, 'description' ], 20, 2 );
		add_filter( 'woocommerce_available_payment_gateways', [ $this, 'available' ], 30 );
	}

	/**
	 * Translate the stored UA COD title / description under the active locale (front end, REST, AJAX; not the admin settings screen).
	 *
	 * @param mixed $settings Option value.
	 * @return mixed
	 */
	public function settings( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}
		if ( isset( $settings['instructions'] ) && ! self::on_settings_screen() && self::INSTRUCTIONS_UK === $settings['instructions'] ) {
			$settings['instructions'] = __( 'Оплата готівкою при отриманні.', 'vextra-core' );
		}
		if ( is_admin() && ! wp_doing_ajax() ) {
			return $settings;
		}
		if ( isset( $settings['title'] ) ) {
			$settings['title'] = $this->title( $settings['title'], 'cod' );
		}
		if ( isset( $settings['description'] ) ) {
			$settings['description'] = $this->description( $settings['description'], 'cod' );
		}
		return $settings;
	}

	/**
	 * Woo > Settings (the owner edits the stored UA text there; never show a translation in the form).
	 */
	private static function on_settings_screen(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection only.
		return is_admin() && ! wp_doing_ajax() && isset( $_GET['page'] ) && 'wc-settings' === sanitize_key( wp_unslash( $_GET['page'] ) );
	}

	/**
	 * Callback.
	 *
	 * @param mixed $title Title.
	 * @param mixed $id    Gateway id.
	 * @return mixed
	 */
	public function title( $title, $id = '' ) {
		if ( 'cod' === $id && ( self::TITLE_UK === $title || '' === $title ) ) {
			return __( 'Накладений платіж', 'vextra-core' );
		}
		return $title;
	}

	/**
	 * Callback.
	 *
	 * @param mixed $description Description.
	 * @param mixed $id          Gateway id.
	 * @return mixed
	 */
	public function description( $description, $id = '' ) {
		if ( 'cod' === $id && ( self::DESCRIPTION_UK === $description || '' === $description ) ) {
			return __( 'Оплата при отриманні у відділенні Нової Пошти', 'vextra-core' );
		}
		return $description;
	}

	/**
	 * Callback.
	 *
	 * @param mixed $gateways Available gateways.
	 * @return mixed
	 */
	public function available( $gateways ) {
		if ( ! is_array( $gateways ) || is_admin() || ! isset( $gateways['cod'] ) ) {
			return $gateways;
		}
		if ( self::cart_is_all_partner() ) {
			return [ 'cod' => $gateways['cod'] ];
		}
		return $gateways;
	}

	/**
	 * Non-empty cart, every line a Protovar product.
	 */
	public static function cart_is_all_partner(): bool {
		if ( ! function_exists( 'WC' ) || ! \WC()->cart instanceof \WC_Cart || \WC()->cart->is_empty() ) {
			return false;
		}
		foreach ( \WC()->cart->get_cart() as $item ) {
			$product = $item['data'] ?? null;
			if ( ! $product instanceof \WC_Product ) {
				return false;
			}
			$base = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
			if ( ! $base instanceof \WC_Product || ProductBuilder::PARTNER !== (string) $base->get_meta( ProductBuilder::META_PARTNER ) ) {
				return false;
			}
		}
		return true;
	}
}
