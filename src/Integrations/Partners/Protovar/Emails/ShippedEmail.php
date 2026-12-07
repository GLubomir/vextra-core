<?php
/**
 * Customer e-mail "Відправлено" (TASK-074): TTN + Nova Poshta tracking link, in the order language (`_vx_order_lang` -> Polylang locale,
 * same source as `Multilang\OrderLanguage`). Content is built inline (Woo e-mail header/footer actions), no template file, no theme override.
 * Sent only by `StatusMapper` (once per TTN); never in dry_run (no partner order exists).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar\Emails;

use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Multilang\OrderLanguage;
use Vextra\Core\Plugin;

final class ShippedEmail extends \WC_Email {

	public const ID = 'vx_pv_shipped';

	/**
	 * TTN of the current send (digits only).
	 *
	 * @var string
	 */
	private string $ttn = '';

	public function __construct() {
		$this->id             = self::ID;
		$this->customer_email = true;
		$this->title          = 'Відправлено (ТТН Нової Пошти)';
		$this->description    = 'Лист покупцю, коли Protovar передав замовлення Новій Пошті: номер ТТН і посилання на відстеження. Мова = мова замовлення.';
		$this->email_group    = 'orders';
		$this->placeholders   = [
			'{order_number}' => '',
			'{order_date}'   => '',
		];
		parent::__construct();
	}

	/**
	 * Tracking URL (TTN digits only).
	 *
	 * @param string $ttn TTN.
	 */
	public static function tracking_url( string $ttn ): string {
		return 'https://novaposhta.ua/tracking/?cargo_number=' . rawurlencode( (string) preg_replace( '/\D+/', '', $ttn ) );
	}

	public function get_default_subject() {
		/* translators: {order_number} placeholder stays as is */
		return __( 'Замовлення №{order_number} відправлено', 'vextra-core' );
	}

	public function get_default_heading() {
		return __( 'Ваше замовлення відправлено', 'vextra-core' );
	}

	/**
	 * Subject resolved in the active (order) locale; a text saved by the owner is kept.
	 */
	public function get_subject() {
		$subject = $this->format_string( $this->saved( 'subject' ) ?? $this->get_default_subject() );
		return apply_filters( 'woocommerce_email_subject_' . $this->id, $subject, $this->object, $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Woo hook.
	}

	public function get_heading() {
		$heading = $this->format_string( $this->saved( 'heading' ) ?? $this->get_default_heading() );
		return apply_filters( 'woocommerce_email_heading_' . $this->id, $heading, $this->object, $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Woo hook.
	}

	/**
	 * Owner-saved text of a field, null when none.
	 *
	 * @param string $field Field key.
	 */
	private function saved( string $field ): ?string {
		$saved = get_option( $this->get_option_key(), [] );
		return is_array( $saved ) && isset( $saved[ $field ] ) && '' !== trim( (string) $saved[ $field ] ) ? (string) $saved[ $field ] : null;
	}

	/**
	 * Send.
	 *
	 * @param int    $order_id Order id.
	 * @param string $ttn      TTN.
	 * @return bool Sent.
	 */
	public function trigger( $order_id, $ttn = '' ): bool {
		$order = wc_get_order( absint( $order_id ) );
		$ttn   = (string) preg_replace( '/\D+/', '', (string) $ttn );
		if ( ! $order instanceof \WC_Order || '' === $ttn ) {
			return false;
		}
		$this->object    = $order;
		$this->ttn       = $ttn;
		$this->recipient = (string) $order->get_billing_email();

		$opened = $this->enter_locale( $order );
		try {
			$this->placeholders['{order_number}'] = $order->get_order_number();
			$this->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
			$sent                                 = method_exists( $this, 'send_notification' )
				? (bool) $this->send_notification()
				: ( $this->is_enabled() && '' !== $this->get_recipient() && (bool) $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() ) );
		} finally {
			if ( $opened ) {
				restore_previous_locale();
			}
		}
		return $sent;
	}

	/**
	 * Switch to the order locale ('' / same = no switch).
	 *
	 * @param \WC_Order $order Order.
	 */
	private function enter_locale( \WC_Order $order ): bool {
		$pll  = Plugin::instance()->integration( 'polylang' );
		$lang = sanitize_key( (string) $order->get_meta( OrderLanguage::META, true ) );
		if ( ! $pll instanceof Polylang || '' === $lang ) {
			return false;
		}
		$locale = $pll->locale_of( $lang );
		return '' !== $locale && get_locale() !== $locale && (bool) switch_to_locale( $locale );
	}

	public function get_content_html() {
		ob_start();
		do_action( 'woocommerce_email_header', $this->get_heading(), $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Woo hook.
		$order = $this->object;
		if ( $order instanceof \WC_Order ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: order number */
					__( 'Замовлення №%s передано Новій Пошті.', 'vextra-core' ),
					$order->get_order_number()
				)
			) . '</p>';
			echo '<p>' . esc_html__( 'Номер ТТН:', 'vextra-core' ) . ' <strong>' . esc_html( $this->ttn ) . '</strong></p>';
			echo '<p><a href="' . esc_url( self::tracking_url( $this->ttn ) ) . '">' . esc_html__( 'Відстежити посилку на сайті Нової Пошти', 'vextra-core' ) . '</a></p>';
			echo '<p>' . esc_html__( 'Оплата при отриманні у відділенні (накладений платіж). Доставку оплачує отримувач за тарифами перевізника.', 'vextra-core' ) . '</p>';
			do_action( 'woocommerce_email_order_details', $order, false, false, $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Woo hook.
		}
		do_action( 'woocommerce_email_footer', $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Woo hook.
		return (string) ob_get_clean();
	}

	public function get_content_plain() {
		$order = $this->object;
		$lines = [ wp_strip_all_tags( $this->get_heading() ), '' ];
		if ( $order instanceof \WC_Order ) {
			/* translators: %s: order number */
			$lines[] = sprintf( __( 'Замовлення №%s передано Новій Пошті.', 'vextra-core' ), $order->get_order_number() );
			$lines[] = __( 'Номер ТТН:', 'vextra-core' ) . ' ' . $this->ttn;
			$lines[] = __( 'Відстежити посилку на сайті Нової Пошти', 'vextra-core' ) . ': ' . self::tracking_url( $this->ttn );
			$lines[] = __( 'Оплата при отриманні у відділенні (накладений платіж). Доставку оплачує отримувач за тарифами перевізника.', 'vextra-core' );
		}
		return implode( "\n", $lines ) . "\n";
	}
}
