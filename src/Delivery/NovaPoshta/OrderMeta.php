<?php
/**
 * Nova Poshta choice on the order (TASK-073a): read-only block on the admin order screen + a line in the order e-mails
 * (`woocommerce_email_after_order_table`, plain + HTML, customer + admin). All output escaped.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Delivery\NovaPoshta;

final class OrderMeta {

	public function register(): void {
		add_action( 'woocommerce_admin_order_data_after_shipping_address', [ $this, 'admin_box' ] );
		add_action( 'woocommerce_email_after_order_table', [ $this, 'email_line' ], 20, 4 );
	}

	/**
	 * Callback.
	 *
	 * @param mixed $order Order.
	 * @return array<string,string>|null
	 */
	private function data( $order ): ?array {
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		$wh = (string) $order->get_meta( StoreApi::META_WH, true );
		if ( '' === $wh ) {
			return null;
		}
		return [
			'city'     => (string) $order->get_meta( StoreApi::META_CITY, true ),
			'wh'       => $wh,
			'type'     => (string) $order->get_meta( StoreApi::META_WH_TYPE, true ),
			'city_ref' => (string) $order->get_meta( StoreApi::META_CITY_REF, true ),
			'wh_ref'   => (string) $order->get_meta( StoreApi::META_WH_REF, true ),
			'lang'     => (string) $order->get_meta( StoreApi::META_LANG, true ),
		];
	}

	/**
	 * Callback.
	 *
	 * @param mixed $order Order.
	 */
	public function admin_box( $order ): void {
		$d = $this->data( $order );
		if ( null === $d ) {
			return;
		}
		$type = 'postomat' === $d['type'] ? __( 'Поштомат', 'vextra-core' ) : __( 'Відділення', 'vextra-core' );
		echo '<div class="address"><p><strong>' . esc_html__( 'Нова Пошта', 'vextra-core' ) . '</strong><br>';
		echo esc_html( $d['city'] ) . '<br>' . esc_html( $type . ': ' . $d['wh'] ) . '<br>';
		echo '<small>' . esc_html( 'city ' . $d['city_ref'] . ' · wh ' . $d['wh_ref'] . ' · ' . $d['lang'] ) . '</small></p></div>';
	}

	/**
	 * Callback.
	 *
	 * @param mixed $order         Order.
	 * @param mixed $sent_to_admin Admin e-mail flag.
	 * @param mixed $plain_text    Plain text flag.
	 * @param mixed $email         E-mail object.
	 */
	public function email_line( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void {
		unset( $sent_to_admin, $email );
		$d = $this->data( $order );
		if ( null === $d ) {
			return;
		}
		$line = sprintf(
			/* translators: 1: city, 2: branch or postomat */
			__( 'Нова Пошта: %1$s, %2$s', 'vextra-core' ),
			$d['city'],
			$d['wh']
		);
		if ( $plain_text ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- tags stripped (plain-text e-mail).
			echo "\n" . wp_strip_all_tags( $line ) . "\n";
			return;
		}
		echo '<p style="margin:0 0 16px;">' . esc_html( $line ) . '</p>';
	}
}
