<?php
/**
 * Per-product markup override on the product edit screen (TASK-072, ADR-009 section 5): meta `_vx_price_override_type`
 * (`none|fixed|percent`) + `_vx_price_override_value`, shown in the General tab pricing area of products that have a drop price.
 *
 * Only for users with `edit_products` (render) / `edit_product` on the post (save). The Woo product save verifies its own nonce
 * (`woocommerce_meta_nonce`) before `woocommerce_admin_process_product_object` fires. Values are validated like the rules
 * (number >= 0, percent <= 500, fixed <= 100 000). Saving with an override re-prices the product immediately through the same
 * Engine math (floor drop + 1, round up to ...9); a markup below 1 UAH is clamped by the floor and reported in a notice. Removing the
 * override re-prices by category / tiers. Runs before `PriceGuard` (priority 20).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Admin;

use Vextra\Core\Pricing\Engine;
use Vextra\Core\Pricing\Rules;

final class ProductPricingFields {

	private const NOTICE = 'vx_core_pv_override_notice_';
	private const TYPES  = [
		'none'    => 'Без перекриття (правила)',
		'fixed'   => '₴ (фіксовано)',
		'percent' => '%',
	];

	public function register(): void {
		add_action( 'woocommerce_product_options_pricing', [ $this, 'fields' ] );
		add_action( 'woocommerce_admin_process_product_object', [ $this, 'save' ], 10 );
		add_action( 'admin_notices', [ $this, 'notices' ] );
	}

	/**
	 * Render the fields (pricing area of the General tab).
	 */
	public function fields(): void {
		global $product_object;
		if ( ! current_user_can( 'edit_products' ) || ! $product_object instanceof \WC_Product ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			return;
		}
		$drop = (float) $product_object->get_meta( '_vx_drop_price', true );
		if ( $drop <= 0 ) {
			return;
		}
		$type  = (string) $product_object->get_meta( Engine::META_TYPE, true );
		$type  = isset( self::TYPES[ $type ] ) ? $type : 'none';
		$value = (string) $product_object->get_meta( Engine::META_VALUE, true );

		echo '<div class="options_group vx-pv-override" data-drop="' . esc_attr( (string) $drop ) . '">';
		echo '<p class="form-field"><label>' . esc_html__( 'Дроп-ціна', 'vextra-core' ) . '</label><span>' . esc_html( wc_format_localized_price( (string) $drop ) ) . ' ₴</span></p>';
		echo '<p class="form-field"><label for="vx_pv_override_type">' . esc_html__( 'Націнка товару', 'vextra-core' ) . '</label><select id="vx_pv_override_type" name="_vx_price_override_type">';
		foreach ( self::TYPES as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $type, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		echo '<p class="form-field"><label for="vx_pv_override_value">' . esc_html__( 'Значення', 'vextra-core' ) . '</label><input type="number" min="0" step="0.01" id="vx_pv_override_value" name="_vx_price_override_value" value="' . esc_attr( $value ) . '" style="width:8em"> <span id="vx_pv_override_hint" class="description" aria-live="polite"></span></p>';
		echo '</div>';
		$js = '(function(){var b=document.querySelector(".vx-pv-override");if(!b)return;var d=parseFloat(b.getAttribute("data-drop"))||0,t=document.getElementById("vx_pv_override_type"),v=document.getElementById("vx_pv_override_value"),h=document.getElementById("vx_pv_override_hint");'
			. 'function u(){var k=t.value,x=parseFloat(String(v.value).replace(",","."));if(k==="none"){h.textContent="' . esc_js( __( 'ціна за правилами націнки', 'vextra-core' ) ) . '";return;}if(!isFinite(x)||x<0){h.textContent="";return;}'
			. 'var m=k==="percent"?d*x/100:x,r=Math.round((d+m)*100)/100;r=Math.max(r,d+1);var n=Math.ceil(r-1e-9);n+=(9-n%10+10)%10;h.textContent="→ "+n+" ₴"+(m<1?" (' . esc_js( __( 'мінімум: дроп + 1', 'vextra-core' ) ) . ')":"");}'
			. 't.addEventListener("change",u);v.addEventListener("input",u);u();})();';
		wp_print_inline_script_tag( $js );
	}

	/**
	 * Save (before the product object is saved).
	 *
	 * @param \WC_Product $product Product with the submitted values.
	 */
	public function save( $product ): void {
		if ( ! $product instanceof \WC_Product || $product->get_id() <= 0 || ! current_user_can( 'edit_product', $product->get_id() ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			return;
		}
		// Nonce: verified by WooCommerce (`woocommerce_meta_nonce`) before this hook fires.
		if ( ! isset( $_POST['_vx_price_override_type'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}
		$drop = (float) $product->get_meta( '_vx_drop_price', true );
		if ( $drop <= 0 ) {
			return;
		}
		$type  = sanitize_key( wp_unslash( $_POST['_vx_price_override_type'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw   = isset( $_POST['_vx_price_override_value'] ) ? str_replace( ',', '.', sanitize_text_field( wp_unslash( $_POST['_vx_price_override_value'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$had   = in_array( (string) $product->get_meta( Engine::META_TYPE, true ), [ 'fixed', 'percent' ], true );
		$error = self::check( $type, $raw );
		if ( null !== $error ) {
			$this->queue( 'error', $error );
			return;
		}
		if ( 'none' === $type ) {
			$product->delete_meta_data( Engine::META_TYPE );
			$product->delete_meta_data( Engine::META_VALUE );
			if ( ! $had ) {
				return;
			}
			$r = Engine::price( $drop, null, Rules::load(), array_map( 'intval', $product->get_category_ids() ) );
		} else {
			$value = (float) $raw;
			$product->update_meta_data( Engine::META_TYPE, $type );
			$product->update_meta_data( Engine::META_VALUE, wc_format_decimal( $value, 2 ) );
			// Same math as Engine's product override: one tier holding the override (no smoothing, floor + round to 9).
			$one = new Rules(
				[
					[
						'from'  => 0.0,
						'to'    => null,
						'type'  => $type,
						'value' => $value,
					],
				]
			);
			$r   = Engine::price( $drop, null, $one );
			if ( ! is_wp_error( $r ) && (float) $r['markup'] < 1 ) {
				/* translators: %s: minimum price */
				$this->queue( 'warning', sprintf( __( 'Націнка менша за 1 ₴: ціну піднято до мінімальної (дроп + 1, округлено до …9) — %s ₴.', 'vextra-core' ), (string) $r['price'] ) );
			}
		}
		if ( ! is_wp_error( $r ) ) {
			$product->set_regular_price( (string) $r['price'] );
		}
	}

	/**
	 * Validation like `Rules::check_value()`.
	 *
	 * @param string $type  Type.
	 * @param string $value Raw value.
	 */
	public static function check( string $type, string $value ): ?string {
		if ( ! isset( self::TYPES[ $type ] ) ) {
			return __( 'Націнка товару: невідомий тип.', 'vextra-core' );
		}
		if ( 'none' === $type ) {
			return null;
		}
		if ( ! is_numeric( $value ) || (float) $value < 0 || ! is_finite( (float) $value ) ) {
			return __( 'Націнка товару: значення має бути числом ≥ 0. Не збережено.', 'vextra-core' );
		}
		if ( 'percent' === $type && (float) $value > Rules::MAX_PERCENT ) {
			return __( 'Націнка товару: відсоток не більший за 500. Не збережено.', 'vextra-core' );
		}
		if ( 'fixed' === $type && (float) $value > Rules::MAX_FIXED ) {
			return __( 'Націнка товару: фіксована сума не більша за 100 000 ₴. Не збережено.', 'vextra-core' );
		}
		return null;
	}

	public function notices(): void {
		$uid = get_current_user_id();
		if ( $uid <= 0 ) {
			return;
		}
		$msgs = get_transient( self::NOTICE . $uid );
		if ( ! is_array( $msgs ) ) {
			return;
		}
		delete_transient( self::NOTICE . $uid );
		foreach ( $msgs as $m ) {
			if ( is_array( $m ) && isset( $m[0], $m[1] ) ) {
				printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( 'error' === $m[0] ? 'error' : 'warning' ), esc_html( (string) $m[1] ) );
			}
		}
	}

	private function queue( string $level, string $msg ): void {
		$uid = get_current_user_id();
		if ( $uid <= 0 ) {
			return;
		}
		$old   = get_transient( self::NOTICE . $uid );
		$old   = is_array( $old ) ? $old : [];
		$old[] = [ $level, $msg ];
		set_transient( self::NOTICE . $uid, $old, 300 );
	}
}
