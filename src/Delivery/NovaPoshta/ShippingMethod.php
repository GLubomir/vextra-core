<?php
/**
 * Nova Poshta shipping method (TASK-073a, ADR-009 section 7): the buyer pays the carrier on delivery, so the Woo shipping cost is ALWAYS 0 and the
 * rate label says "за тарифами перевізника". No cost setting exists; `CostGuard` re-asserts 0 / label on every package-rates pass. UA only.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Delivery\NovaPoshta;

if ( ! class_exists( '\WC_Shipping_Method' ) ) {
	return;
}

final class ShippingMethod extends \WC_Shipping_Method {

	public const ID = 'vx_novaposhta';

	/**
	 * Callback.
	 *
	 * @param int $instance_id Zone instance id.
	 */
	public function __construct( $instance_id = 0 ) {
		parent::__construct( (int) $instance_id );
		$this->id                 = self::ID;
		$this->instance_id        = (int) $instance_id;
		$this->method_title       = self::method_title_text();
		$this->method_description = __( 'Доставка Новою поштою: відділення або поштомат. Вартість сплачує отримувач перевізнику; у замовленні доставка = 0.', 'vextra-core' );
		$this->title              = self::method_title_text();
		$this->supports           = [ 'shipping-zones' ];
		$this->enabled            = 'yes';
	}

	public static function method_title_text(): string {
		return __( 'Нова Пошта — відділення / поштомат', 'vextra-core' );
	}

	public static function rate_label(): string {
		return __( 'за тарифами перевізника', 'vextra-core' );
	}

	/**
	 * Country UA only.
	 *
	 * @param mixed $package Package.
	 */
	public function is_available( $package ): bool {
		$country = is_array( $package ) ? (string) ( $package['destination']['country'] ?? '' ) : '';
		return 'UA' === $country;
	}

	/**
	 * One rate, cost 0.
	 *
	 * @param mixed $package Package.
	 */
	public function calculate_shipping( $package = [] ): void {
		unset( $package );
		$this->add_rate(
			[
				'id'      => $this->get_rate_id(),
				'label'   => self::rate_label(),
				'cost'    => 0,
				'taxes'   => false,
				'package' => $package ?? [],
			]
		);
	}
}
