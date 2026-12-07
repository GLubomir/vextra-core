<?php
/**
 * Delivery module (TASK-073a, ADR-009 section 7): Nova Poshta directory (own tables, weekly sync), public search REST for the checkout picker,
 * a zero-cost shipping method "за тарифами перевізника", COD gateway, Store API extension (city / warehouse refs validated against the directory),
 * buyer-name rule, cost guard (nothing but the carrier tariff can charge delivery), order meta + e-mail lines, `wp vextra np ...`.
 * Kill switch: constant `VX_DELIVERY_DISABLED` or filter `vextra/core/delivery/enabled`. Docs: docs/system/modules/delivery-novaposhta.md (theme repo).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Delivery;

use Vextra\Core\Contracts\ModuleInterface;
use Vextra\Core\Delivery\NovaPoshta\CheckoutBlock;
use Vextra\Core\Delivery\NovaPoshta\Config;
use Vextra\Core\Delivery\NovaPoshta\CostGuard;
use Vextra\Core\Delivery\NovaPoshta\Directory;
use Vextra\Core\Delivery\NovaPoshta\Gateways;
use Vextra\Core\Delivery\NovaPoshta\OrderMeta;
use Vextra\Core\Delivery\NovaPoshta\Rest;
use Vextra\Core\Delivery\NovaPoshta\Schema;
use Vextra\Core\Delivery\NovaPoshta\ShippingMethod;
use Vextra\Core\Delivery\NovaPoshta\StoreApi;
use Vextra\Core\Delivery\NovaPoshta\Sync;
use Vextra\Core\Plugin;

final class Module implements ModuleInterface {

	public function id(): string {
		return 'delivery';
	}

	public function is_enabled(): bool {
		$woo     = Plugin::instance()->integration( 'woocommerce' );
		$enabled = null !== $woo && $woo->is_available() && ! ( defined( 'VX_DELIVERY_DISABLED' ) && VX_DELIVERY_DISABLED );

		/**
		 * Feature flag of the Delivery module.
		 *
		 * @param bool $enabled Default: WooCommerce available and VX_DELIVERY_DISABLED not set.
		 */
		return (bool) apply_filters( 'vextra/core/delivery/enabled', $enabled );
	}

	public function register(): void {
		$directory = new Directory();
		$sync      = new Sync();

		add_action( 'init', [ Schema::class, 'maybe_install' ], 5 );
		$sync->register();
		( new Rest( $directory ) )->register();
		add_filter( 'woocommerce_shipping_methods', [ $this, 'shipping_methods' ] );
		( new CostGuard() )->register();
		( new Gateways() )->register();
		( new StoreApi( $directory ) )->register();
		( new OrderMeta() )->register();
		CheckoutBlock::boot();

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			( new NovaPoshta\Cli( $sync, $directory, new Config() ) )->register();
		}
	}

	/**
	 * Register the shipping method class.
	 *
	 * @param mixed $methods id => class.
	 * @return mixed
	 */
	public function shipping_methods( $methods ) {
		if ( is_array( $methods ) ) {
			$methods[ ShippingMethod::ID ] = ShippingMethod::class;
		}
		return $methods;
	}
}
