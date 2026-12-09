<?php
/**
 * Shared base of the two store e-mails of the Leads module (TASK-080a). Recipient default = the Woo "new order" recipient, else `admin_email`.
 * Always in the site language (UA); no buyer e-mail exists. Every value is escaped at output; the subject carries no line breaks.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads\Emails;

abstract class AbstractLeadEmail extends \WC_Email {

	/**
	 * Body lines (plain text, UA), without the links.
	 *
	 * @return array<int,string>
	 */
	abstract protected function lines(): array;

	/**
	 * Link label => URL pairs.
	 *
	 * @return array<string,string>
	 */
	abstract protected function links(): array;

	protected static function default_recipient(): string {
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

	public function get_subject() {
		$subject = apply_filters( 'woocommerce_email_subject_' . $this->id, $this->format_string( $this->get_default_subject() ), $this->object, $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Woo hook.
		return trim( (string) preg_replace( '/[\r\n]+/', ' ', wp_strip_all_tags( (string) $subject ) ) );
	}

	public function get_heading() {
		return apply_filters( 'woocommerce_email_heading_' . $this->id, $this->format_string( $this->get_default_heading() ), $this->object, $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Woo hook.
	}

	/**
	 * Send through Woo's pipeline.
	 *
	 * @return bool Sent.
	 */
	protected function dispatch(): bool {
		if ( method_exists( $this, 'send_notification' ) ) {
			return (bool) $this->send_notification();
		}
		return $this->is_enabled() && '' !== $this->get_recipient() && (bool) $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
	}

	/**
	 * Price as plain text (entities decoded; escaped later at output).
	 *
	 * @param float  $amount   Amount.
	 * @param string $currency Currency code.
	 */
	protected static function price( float $amount, string $currency ): string {
		return trim( html_entity_decode( wp_strip_all_tags( wc_price( $amount, [ 'currency' => $currency ] ) ), ENT_QUOTES, 'UTF-8' ) );
	}

	public function get_content_html() {
		ob_start();
		do_action( 'woocommerce_email_header', $this->get_heading(), $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Woo hook.
		foreach ( $this->lines() as $line ) {
			echo '<p>' . esc_html( $line ) . '</p>';
		}
		foreach ( $this->links() as $label => $url ) {
			if ( '' !== $url ) {
				echo '<p><a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a></p>';
			}
		}
		do_action( 'woocommerce_email_footer', $this ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Woo hook.
		return (string) ob_get_clean();
	}

	public function get_content_plain() {
		$out = $this->lines();
		foreach ( $this->links() as $label => $url ) {
			if ( '' !== $url ) {
				$out[] = $label . ': ' . esc_url_raw( $url );
			}
		}
		return implode( "\n", $out ) . "\n";
	}
}
