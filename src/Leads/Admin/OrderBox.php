<?php
/**
 * Meta box «Доставка: Нова Пошта» on the order edit screen (TASK-080b), HPOS + legacy. Only for quick orders (`_vx_source = one_click` or status
 * `vx-quick`). City + warehouse editor (JS combobox over the public NP REST), saved with the Update button; the server validates the refs with
 * `StoreApi::resolve()` and writes through `StoreApi::write_choice()` (no free text is ever stored). The «Готовність до Protovar» readout is
 * `OrderPayload::build()` on the order as saved: no HTTP, no write. Buyer name / phone stay in Woo's billing fields (the phone is normalised on save).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads\Admin;

use Vextra\Core\Admin\Assets;
use Vextra\Core\Admin\Ui;
use Vextra\Core\Checkout\Phone;
use Vextra\Core\Delivery\NovaPoshta\Directory;
use Vextra\Core\Delivery\NovaPoshta\StoreApi;
use Vextra\Core\Integrations\Partners\Protovar\OrderPayload;
use Vextra\Core\Leads\QuickOrder;
use Vextra\Core\Leads\QuickStatus;

final class OrderBox {

	private const FIELD_NONCE = 'vx_np_box_nonce';

	public function register(): void {
		add_action( 'add_meta_boxes', [ $this, 'add' ], 20, 2 );
		add_action( 'woocommerce_process_shop_order_meta', [ $this, 'save' ], 60, 2 ); // After Woo's own order-data save (priority 40).
	}

	/**
	 * Quick order = created by «Купити в один клік» or still waiting in the quick status.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function eligible( \WC_Order $order ): bool {
		return QuickOrder::SOURCE === (string) $order->get_meta( '_vx_source', true ) || QuickStatus::QUICK === $order->get_status();
	}

	/**
	 * Callback: `add_meta_boxes` ( $post_type | $screen_id, $post | $order ).
	 *
	 * @param mixed $screen_or_type Screen id / post type.
	 * @param mixed $object         WP_Post (legacy) or WC_Order (HPOS).
	 */
	public function add( $screen_or_type, $object = null ): void {
		$order = $this->order_from( $object );
		if ( null === $order || ! self::eligible( $order ) ) {
			return;
		}
		$screens = [ 'shop_order' ];
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box( 'vx-np-order', __( 'Доставка: Нова Пошта', 'vextra-core' ), [ $this, 'render' ], $screen, 'normal', 'high' );
		}
	}

	/**
	 * @param mixed $object WP_Post|WC_Order|mixed.
	 */
	private function order_from( $object ): ?\WC_Order {
		if ( $object instanceof \WC_Order ) {
			return $object;
		}
		if ( $object instanceof \WP_Post ) {
			$order = wc_get_order( $object->ID );
			return $order instanceof \WC_Order ? $order : null;
		}
		return null;
	}

	/**
	 * Meta box body.
	 *
	 * @param mixed $post_or_order WP_Post (legacy) or WC_Order (HPOS).
	 */
	public function render( $post_or_order ): void {
		$order = $this->order_from( $post_or_order );
		if ( null === $order ) {
			return;
		}
		$dir = new Directory();
		$ok  = $dir->counts()['cities_searchable'] > 0;
		$js  = VEXTRA_CORE_DIR . 'assets/admin/leads-order.js';
		wp_enqueue_script( 'vextra-leads-order', plugins_url( 'assets/admin/leads-order.js', VEXTRA_CORE_FILE ), [], Assets::ver( $js ), [ 'in_footer' => true ] );

		$city_ref = (string) $order->get_meta( StoreApi::META_CITY_REF, true );
		$city     = (string) $order->get_meta( StoreApi::META_CITY, true );
		$wh_ref   = (string) $order->get_meta( StoreApi::META_WH_REF, true );
		$wh       = (string) $order->get_meta( StoreApi::META_WH, true );

		echo '<div class="vx-admin vx-protovar-box vx-npbox" data-vx-np-rest="' . esc_url( rest_url( 'vextra/v1/np/' ) ) . '" data-vx-np-empty="' . ( $ok ? '0' : '1' ) . '">';
		wp_nonce_field( 'vx_np_box_' . $order->get_id(), self::FIELD_NONCE );

		if ( ! $ok ) {
			echo Ui::notice( 'warning', __( 'Довідник НП порожній. Запустіть синхронізацію довідника (WP-CLI: wp vextra np sync), потім оновіть сторінку.', 'vextra-core' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped helper.
		}

		echo '<div class="vx-field vx-npbox__city"><label class="vx-label" for="vx-np-city">' . esc_html__( 'Місто', 'vextra-core' ) . '</label>';
		echo '<div class="vx-npbox__combo"><input type="text" id="vx-np-city" class="vx-input" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="vx-np-city-list" aria-describedby="vx-np-live" placeholder="' . esc_attr__( 'Почніть вводити: Київ, Львів…', 'vextra-core' ) . '" value="' . esc_attr( $city ) . '"' . ( $ok ? '' : ' disabled' ) . '>';
		echo '<ul id="vx-np-city-list" class="vx-npbox__list" role="listbox" aria-label="' . esc_attr__( 'Міста', 'vextra-core' ) . '" hidden></ul></div>';
		echo '<input type="hidden" name="vx_np_city_ref" id="vx-np-city-ref" value="' . esc_attr( $city_ref ) . '"></div>';

		echo '<div class="vx-field vx-npbox__wh"><label class="vx-label" for="vx-np-wh">' . esc_html__( 'Відділення або поштомат', 'vextra-core' ) . '</label>';
		echo '<input type="search" id="vx-np-wh-q" class="vx-input vx-input--sm" autocomplete="off" aria-label="' . esc_attr__( 'Пошук відділення за номером або адресою', 'vextra-core' ) . '" placeholder="' . esc_attr__( 'Пошук за номером або адресою', 'vextra-core' ) . '" disabled>';
		echo '<select id="vx-np-wh" class="vx-input" disabled>';
		echo '<option value="' . esc_attr( $wh_ref ) . '">' . esc_html( '' !== $wh ? $wh : __( 'Спершу оберіть місто', 'vextra-core' ) ) . '</option></select>';
		echo '<input type="hidden" name="vx_np_wh_ref" id="vx-np-wh-ref" value="' . esc_attr( $wh_ref ) . '"></div>';
		echo '<p id="vx-np-live" class="vx-npbox__live" role="status" aria-live="polite"></p>';
		echo '<p class="vx-hint">' . esc_html__( 'Оберіть значення зі списку й натисніть «Оновити» біля замовлення. Ім\'я, прізвище та телефон покупця вказуються у полях «Платіжна адреса» вище.', 'vextra-core' ) . '</p>';

		$this->readiness( $order );
		echo '</div>';
	}

	/**
	 * «Готовність до Protovar» (display only; computed from the order as saved).
	 *
	 * @param \WC_Order $order Order.
	 */
	private function readiness( \WC_Order $order ): void {
		$lines  = OrderPayload::lines( $order );
		$pv     = array_values( array_filter( $lines, static fn( array $l ): bool => $l['partner_id'] > 0 && ! $l['missing'] ) );
		$errors = OrderPayload::build( $order, $pv )['errors'];
		echo '<div class="vx-npbox__ready"><h3 class="vx-npbox__h">' . esc_html__( 'Готовність до Protovar', 'vextra-core' ) . ' <small>' . esc_html__( '(за збереженим замовленням, оновлюється після збереження)', 'vextra-core' ) . '</small></h3>';
		if ( array() === $errors ) {
			echo Ui::notice( 'success', QuickStatus::QUICK === $order->get_status() ? __( 'Готово до передачі в Protovar. Змініть статус на «В обробці».', 'vextra-core' ) : __( 'Дані для Protovar заповнені.', 'vextra-core' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped helper.
		} else {
			echo '<ul class="vx-npbox__missing">';
			foreach ( $errors as $e ) {
				echo '<li>' . esc_html( mb_strtoupper( mb_substr( (string) $e, 0, 1 ) ) . mb_substr( (string) $e, 1 ) ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/**
	 * Save with the Update button.
	 *
	 * @param mixed $order_id Order id.
	 * @param mixed $maybe    WC_Order on HPOS.
	 */
	public function save( $order_id, $maybe = null ): void {
		$order_id = absint( $order_id );
		if ( $order_id <= 0 || ! isset( $_POST[ self::FIELD_NONCE ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified next.
			return;
		}
		if ( false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::FIELD_NONCE ] ) ), 'vx_np_box_' . $order_id ) || ! current_user_can( 'edit_shop_order', $order_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			return;
		}
		$order = $maybe instanceof \WC_Order && $maybe->get_id() === $order_id ? $maybe : wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! self::eligible( $order ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified above.
		$city = StoreApi::sanitize_ref( isset( $_POST['vx_np_city_ref'] ) ? wp_unslash( $_POST['vx_np_city_ref'] ) : '' );
		$wh   = StoreApi::sanitize_ref( isset( $_POST['vx_np_wh_ref'] ) ? wp_unslash( $_POST['vx_np_wh_ref'] ) : '' );
		// phpcs:enable
		$dirty = false;

		$stored_city = (string) $order->get_meta( StoreApi::META_CITY_REF, true );
		$stored_wh   = (string) $order->get_meta( StoreApi::META_WH_REF, true );
		if ( ( '' !== $city || '' !== $wh ) && ( $city !== $stored_city || $wh !== $stored_wh ) ) {
			$api = new StoreApi( new Directory() );
			$res = $api->resolve( $city, $wh );
			if ( is_wp_error( $res ) ) {
				if ( class_exists( '\WC_Admin_Meta_Boxes' ) ) {
					\WC_Admin_Meta_Boxes::add_error( sprintf( /* translators: %s: reason */ __( 'Доставку Нової Пошти не збережено: %s', 'vextra-core' ), $res->get_error_message() ) );
				}
			} else {
				$api->write_choice( $order, $res, $city, $wh, 'uk' ); // The owner reads Ukrainian: names are stored in UA.
				$order->add_order_note(
					sprintf(
						/* translators: 1: city, 2: warehouse */
						__( 'Доставку Нової Пошти внесено вручну: %1$s, %2$s.', 'vextra-core' ),
						(string) $order->get_meta( StoreApi::META_CITY, true ),
						(string) $order->get_meta( StoreApi::META_WH, true )
					)
				);
				$dirty = true;
			}
		}

		// Phone in the format the Protovar pre-flight wants (only when it is already a valid number).
		$raw  = (string) $order->get_billing_phone();
		$norm = '' !== $raw ? Phone::normalise( $raw ) : null;
		if ( null !== $norm && $norm !== $raw ) {
			$order->set_billing_phone( $norm );
			$dirty = true;
		}
		if ( $dirty ) {
			$order->save();
		}
	}
}
