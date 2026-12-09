<?php
/**
 * Store e-mail «Передзвоніть: {name}» (TASK-080a): a callback request was left.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads\Emails;

use Vextra\Core\Leads\Callbacks;

final class CallbackEmail extends AbstractLeadEmail {

	public const ID = 'vx_lead_callback';

	/**
	 * Current row.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $row = null;

	public function __construct() {
		$this->id           = self::ID;
		$this->title        = 'Передзвоніть мені (заявка)';
		$this->description  = 'Лист магазину: покупець залишив заявку «Передзвоніть мені».';
		$this->email_group  = 'orders';
		$this->placeholders = [ '{name}' => '' ];
		parent::__construct();
		$this->recipient = (string) $this->get_option( 'recipient', self::default_recipient() );
	}

	public function get_default_subject() {
		return 'Передзвоніть: {name}';
	}

	public function get_default_heading() {
		return 'Заявка «Передзвоніть мені»';
	}

	/**
	 * Send.
	 *
	 * @param int $row_id Callback row id.
	 * @return bool Sent.
	 */
	public function trigger( $row_id ): bool {
		$row = Callbacks::find( absint( $row_id ) );
		if ( null === $row ) {
			return false;
		}
		$this->row                    = $row;
		$this->object                 = null;
		$this->placeholders['{name}'] = trim( (string) preg_replace( '/[\r\n]+/', ' ', (string) $row['name'] ) );
		return $this->dispatch();
	}

	protected function lines(): array {
		$row = $this->row;
		if ( null === $row ) {
			return [];
		}
		$sources = [
			'header' => 'шапка сайту',
			'pdp'    => 'сторінка товару',
			'footer' => 'підвал сайту',
		];
		$lines   = [];
		$lines[] = 'Ім’я: ' . (string) $row['name'];
		$lines[] = 'Телефон: ' . (string) $row['phone'];
		$lines[] = 'Звідки: ' . ( $sources[ (string) $row['source'] ] ?? (string) $row['source'] );
		$pid     = (int) $row['product_id'];
		if ( $pid > 0 ) {
			$lines[] = 'Товар: ' . wp_strip_all_tags( html_entity_decode( (string) get_the_title( $pid ), ENT_QUOTES, 'UTF-8' ) );
		}
		$lines[] = 'Мова сторінки: ' . ( 'ru' === $row['lang'] ? 'RU' : 'UA' );
		return $lines;
	}

	protected function links(): array {
		$row = $this->row;
		if ( null === $row ) {
			return [];
		}
		$links   = [];
		$pid     = (int) $row['product_id'];
		$product = $pid > 0 ? (string) get_permalink( $pid ) : '';
		if ( '' !== $product ) {
			$links['Сторінка товару'] = $product;
		}
		$links['Подзвонити']       = 'tel:' . preg_replace( '/[^\d+]/', '', (string) $row['phone'] );
		$links['Заявки «Дзвінки»'] = admin_url( 'admin.php?page=' . Callbacks::ADMIN_SLUG );
		return $links;
	}
}
