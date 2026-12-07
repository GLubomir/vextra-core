<?php
/**
 * Admin e-mail for partner forwarding (TASK-074): kind `attention` (pre-flight / send failure) or `refused` (refusal / return).
 * Recipient = this e-mail's Woo setting (default: the Woo "new order" recipient, else admin_email). Always in the site language.
 * Plain facts only: order number + total, reasons, link to the order. No customer name / phone / address, no API data.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar\Emails;

final class AttentionEmail extends \WC_Email {

	public const ID = 'vx_pv_attention';

	/**
	 * Kind of the current send.
	 *
	 * @var string
	 */
	private string $kind = 'attention';

	/**
	 * Reasons (UA).
	 *
	 * @var array<int,string>
	 */
	private array $reasons = [];

	public function __construct() {
		$this->id           = self::ID;
		$this->title        = 'Protovar: замовлення потребує уваги / відмова';
		$this->description  = 'Лист адміністратору: замовлення не передано в Protovar (причини) або покупець відмовився / повернув посилку.';
		$this->email_group  = 'orders';
		$this->placeholders = [ '{order_number}' => '' ];
		parent::__construct();
		$this->recipient = (string) $this->get_option( 'recipient', self::default_recipient() );
	}

	private static function default_recipient(): string {
		$new = get_option( 'woocommerce_new_order_settings', [] );
		$to  = is_array( $new ) ? trim( (string) ( $new['recipient'] ?? '' ) ) : '';
		return '' !== $to ? $to : (string) get_option( 'admin_email' );
	}

	public function init_form_fields() {
		parent::init_form_fields();
		$this->form_fields = [
			'enabled'    => $this->form_fields['enabled'] ?? [],
			'recipient'  => [
				'title'       => __( 'Recipient(s)', 'woocommerce' ), // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- Woo core string.
				'type'        => 'text',
				'placeholder' => self::default_recipient(),
				'default'     => '',
				'desc_tip'    => true,
				'description' => 'Через кому. Порожньо = отримувач листа «Нове замовлення».',
			],
			'email_type' => $this->form_fields['email_type'] ?? [],
		];
	}

	public function get_default_subject() {
		return 'refused' === $this->kind ? 'Protovar: відмова / повернення — замовлення №{order_number}' : 'Protovar: замовлення №{order_number} потребує уваги';
	}

	public function get_default_heading() {
		return 'refused' === $this->kind ? 'Відмова / повернення' : 'Замовлення потребує уваги';
	}

	public function get_subject() {
		return apply_filters( 'woocommerce_email_subject_' . $this->id, $this->format_string( $this->get_default_subject() ), $this->object, $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Woo hook.
	}

	public function get_heading() {
		return apply_filters( 'woocommerce_email_heading_' . $this->id, $this->format_string( $this->get_default_heading() ), $this->object, $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Woo hook.
	}

	/**
	 * Send.
	 *
	 * @param int               $order_id Order id.
	 * @param string            $kind     attention|refused.
	 * @param array<int,string> $reasons  Reasons (UA, already free of PII).
	 * @return bool Sent.
	 */
	public function trigger( $order_id, $kind = 'attention', $reasons = [] ): bool {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}
		$this->object  = $order;
		$this->kind    = 'refused' === $kind ? 'refused' : 'attention';
		$this->reasons = array_values( array_map( 'strval', (array) $reasons ) );

		$this->placeholders['{order_number}'] = $order->get_order_number();
		if ( method_exists( $this, 'send_notification' ) ) {
			return (bool) $this->send_notification();
		}
		return $this->is_enabled() && '' !== $this->get_recipient() && (bool) $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
	}

	private function order_link(): string {
		$order = $this->object;
		return $order instanceof \WC_Order ? (string) $order->get_edit_order_url() : '';
	}

	/**
	 * Body lines (plain text).
	 *
	 * @return array<int,string>
	 */
	private function body(): array {
		$order = $this->object;
		if ( ! $order instanceof \WC_Order ) {
			return [];
		}
		$lines   = [];
		$lines[] = 'Замовлення №' . $order->get_order_number() . ', сума ' . wp_strip_all_tags( wc_price( (float) $order->get_total(), [ 'currency' => $order->get_currency() ] ) ) . '.';
		if ( 'refused' === $this->kind ) {
			$lines[] = 'Protovar повідомив про відмову / повернення. Статус: «Відмова / повернення». Перевірте баланс Protovar (зворотна доставка).';
		} else {
			$lines[] = 'Замовлення НЕ передано в Protovar. Статус: «Потребує уваги».';
		}
		foreach ( $this->reasons as $reason ) {
			$lines[] = '— ' . $reason;
		}
		return $lines;
	}

	public function get_content_html() {
		ob_start();
		do_action( 'woocommerce_email_header', $this->get_heading(), $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Woo hook.
		foreach ( $this->body() as $line ) {
			echo '<p>' . esc_html( $line ) . '</p>';
		}
		$link = $this->order_link();
		if ( '' !== $link ) {
			echo '<p><a href="' . esc_url( $link ) . '">Відкрити замовлення</a></p>';
		}
		do_action( 'woocommerce_email_footer', $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Woo hook.
		return (string) ob_get_clean();
	}

	public function get_content_plain() {
		$lines   = $this->body();
		$lines[] = 'Відкрити замовлення: ' . $this->order_link();
		return implode( "\n", $lines ) . "\n";
	}
}
