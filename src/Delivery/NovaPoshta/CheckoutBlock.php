<?php
/**
 * Nova Poshta picker in the Checkout block (TASK-073b).
 *
 * Integration point: Woo `IntegrationInterface` (script + data) + SlotFill `ExperimentalOrderShippingPackages` (JS, assets/checkout/np-picker.js).
 * A forced inner block does not work without patching the saved Checkout page content (Woo renders only blocks present in the saved markup), so SlotFill is used.
 * Woo loads the registered script handle only on pages that render the Checkout block (never cart / other pages).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Delivery\NovaPoshta;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;

final class CheckoutBlock implements IntegrationInterface {

	private const HANDLE = 'vextra-np-picker';

	/**
	 * Hook the registration (the Woo interface only exists when the blocks library is loaded).
	 */
	public static function boot(): void {
		add_action(
			'woocommerce_blocks_checkout_block_registration',
			static function ( $registry ): void {
				if ( is_object( $registry ) && method_exists( $registry, 'register' ) && interface_exists( IntegrationInterface::class ) ) {
					$registry->register( new self() );
				}
			}
		);
	}

	public function get_name(): string {
		return 'vextra-np';
	}

	public function initialize(): void {
		$base = plugins_url( 'assets/checkout/', VEXTRA_CORE_FILE );
		$dir  = plugin_dir_path( VEXTRA_CORE_FILE ) . 'assets/checkout/';
		$ver  = (string) ( file_exists( $dir . 'np-picker.js' ) ? filemtime( $dir . 'np-picker.js' ) : VEXTRA_CORE_VERSION );
		wp_register_script(
			self::HANDLE,
			$base . 'np-picker.js',
			[ 'wc-blocks-checkout', 'wc-settings', 'wc-blocks-data-store', 'wp-element', 'wp-data', 'wp-plugins' ],
			$ver,
			[
				'in_footer' => true,
				'strategy'  => 'defer',
			]
		);
		wp_register_style( self::HANDLE, $base . 'np-picker.css', [], (string) ( file_exists( $dir . 'np-picker.css' ) ? filemtime( $dir . 'np-picker.css' ) : VEXTRA_CORE_VERSION ) );
	}

	/**
	 * Script handles (the picker; Woo enqueues them on the Checkout block only).
	 *
	 * @return string[]
	 */
	public function get_script_handles(): array {
		wp_enqueue_style( self::HANDLE );
		return [ self::HANDLE ];
	}

	/**
	 * No editor script (the picker is a SlotFill, not an editor block).
	 *
	 * @return string[]
	 */
	public function get_editor_script_handles(): array {
		return [];
	}

	/**
	 * Data for `wcSettings` (key `vextra-np_data`).
	 *
	 * @return array<string,mixed>
	 */
	public function get_script_data(): array {
		return [
			'enabled' => StoreApi::enabled(),
			'lang'    => str_starts_with( determine_locale(), 'ru' ) ? 'ru' : 'uk',
			'rest'    => esc_url_raw( rest_url( Rest::NAMESPACE_ . '/np/' ) ),
			// Store API messages of StoreApi.php (rejections shown inline when the notice text matches).
			'server'  => [
				__( 'Оберіть місто та відділення або поштомат Нової Пошти', 'vextra-core' ),
				__( 'Оберіть місто та відділення або поштомат Нової Пошти зі списку', 'vextra-core' ),
				__( 'Невідоме місто Нової Пошти. Оберіть місто зі списку', 'vextra-core' ),
				__( 'Відділення або поштомат недоступні. Оберіть інше зі списку', 'vextra-core' ),
				__( 'Відділення не належить обраному місту. Оберіть відділення зі списку', 'vextra-core' ),
			],
			'i18n'    => [
				'city'          => __( 'Місто', 'vextra-core' ),
				'cityHint'      => __( 'Почніть вводити назву міста', 'vextra-core' ),
				'warehouse'     => __( 'Відділення або поштомат', 'vextra-core' ),
				'warehouseHint' => __( 'Спочатку оберіть місто', 'vextra-core' ),
				'warehouseFind' => __( 'Номер або вулиця', 'vextra-core' ),
				'title'         => __( 'Нова Пошта', 'vextra-core' ),
				'typeBranch'    => __( 'Відділення', 'vextra-core' ),
				'typePostomat'  => __( 'Поштомат', 'vextra-core' ),
				'typeAll'       => __( 'Усі', 'vextra-core' ),
				'typeLabel'     => __( 'Тип пункту видачі', 'vextra-core' ),
				'clear'         => __( 'Очистити', 'vextra-core' ),
				'loading'       => __( 'Пошук…', 'vextra-core' ),
				'empty'         => __( 'Нічого не знайдено', 'vextra-core' ),
				'minChars'      => __( 'Введіть щонайменше 2 символи', 'vextra-core' ),
				'rate'          => __( 'Забагато запитів, спробуйте за хвилину', 'vextra-core' ),
				'error'         => __( 'Не вдалося завантажити список. Перевірте з’єднання', 'vextra-core' ),
				'retry'         => __( 'Повторити', 'vextra-core' ),
				/* translators: %d: number of results */
				'found'         => __( 'Знайдено %d', 'vextra-core' ),
				'reqCity'       => __( 'Оберіть місто зі списку', 'vextra-core' ),
				'reqWh'         => __( 'Оберіть відділення або поштомат зі списку', 'vextra-core' ),
				'selected'      => __( 'Обрано', 'vextra-core' ),
			],
		];
	}
}
