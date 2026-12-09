<?php
/**
 * Store e-mail «Швидке замовлення №{order_number}» (TASK-080a): a one-click order is waiting for a call.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads\Emails;

final class QuickOrderEmail extends AbstractLeadEmail {

	public const ID = 'vx_lead_quick';

	public function __construct() {
		$this->id           = self::ID;
		$this->title        = 'Швидке замовлення (в один клік)';
		$this->description  = 'Лист магазину: покупець залишив ім’я й телефон у «Купити в один клік». Зателефонуйте, внесіть доставку, переведіть у «В обробці».';
		$this->email_group  = 'orders';
		$this->placeholders = [ '{order_number}' => '' ];
		parent::__construct();
		$this->recipient = (string) $this->get_option( 'recipient', self::default_recipient() );
	}

	public function get_default_subject() {
		return 'Швидке замовлення №{order_number}';
	}

	public function get_default_heading() {
		return 'Швидке замовлення №{order_number}';
	}

	/**
	 * Send.
	 *
	 * @param int $order_id Order id.
	 * @return bool Sent.
	 */
	public function trigger( $order_id ): bool {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}
		$this->object                         = $order;
		$this->placeholders['{order_number}'] = $order->get_order_number();
		return $this->dispatch();
	}

	protected function lines(): array {
		$order = $this->object;
		if ( ! $order instanceof \WC_Order ) {
			return [];
		}
		$lines   = [];
		$lines[] = 'Покупець: ' . $order->get_billing_first_name();
		$lines[] = 'Телефон: ' . $order->get_billing_phone();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$text = $item->get_name();
			$meta = [];
			foreach ( $item->get_formatted_meta_data( '_', true ) as $m ) {
				$meta[] = wp_strip_all_tags( (string) $m->display_key ) . ': ' . wp_strip_all_tags( (string) $m->display_value );
			}
			if ( array() !== $meta ) {
				$text .= ' (' . implode( ', ', $meta ) . ')';
			}
			$lines[] = 'Товар: ' . wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) ) . ' × ' . (int) $item->get_quantity();
		}
		$lines[] = 'Сума: ' . self::price( (float) $order->get_total(), $order->get_currency() );
		$lines[] = 'Мова сторінки: ' . ( 'ru' === $order->get_meta( '_vx_lead_lang' ) ? 'RU' : 'UA' );
		$lines[] = 'Зателефонуйте покупцю, внесіть доставку Нової Пошти і переведіть замовлення в «В обробці».';
		return $lines;
	}

	protected function links(): array {
		$order = $this->object;
		if ( ! $order instanceof \WC_Order ) {
			return [];
		}
		return [
			'Відкрити замовлення' => (string) $order->get_edit_order_url(),
			'Подзвонити'          => 'tel:' . preg_replace( '/[^\d+]/', '', $order->get_billing_phone() ),
		];
	}
}
