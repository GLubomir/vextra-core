<?php
/**
 * Admin page "WooCommerce > Інфо-рядки товару" (TASK-044a): edits the option `vx_pdp_info` (see Product\InfoRows) per language.
 *
 * Settings API: `options.php` verifies the nonce (`settings_fields`) and the capability (`option_page_capability_*` = `manage_woocommerce`).
 * The sanitize callback keeps only known languages and keys, `sanitize_textarea_field` texts, `absint` page ids of REAL pages,
 * threshold 0..1_000_000. Saving flushes the read cache (InfoRows::flush on the option hooks).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Admin;

use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Plugin;
use Vextra\Core\Product\InfoRows;

final class PdpInfoPage {

	public const SLUG = 'vx-pdp-info';

	private const NAMES = [
		'uk' => 'Українська',
		'ru' => 'Русский',
	];

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_init', [ $this, 'settings' ] );
		add_filter( 'option_page_capability_' . self::SLUG, static fn(): string => 'manage_woocommerce' );
	}

	public function menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Інфо-рядки товару', 'vextra-core' ),
			__( 'Інфо-рядки товару', 'vextra-core' ),
			'manage_woocommerce', // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			self::SLUG,
			[ $this, 'render' ]
		);
	}

	public function settings(): void {
		register_setting(
			self::SLUG,
			InfoRows::OPTION,
			[
				'type'              => 'array',
				'sanitize_callback' => [ $this, 'sanitize' ],
				'default'           => [],
			]
		);
	}

	/**
	 * Active language slugs ('' slot = no Polylang).
	 *
	 * @return string[]
	 */
	private function slots(): array {
		$pll = Plugin::instance()->integration( 'polylang' );
		$all = $pll instanceof Polylang && $pll->is_ready() ? $pll->languages() : [];
		return array() === $all ? [ 'default' ] : array_values( $all );
	}

	/**
	 * Sanitize the whole option.
	 *
	 * @param mixed $input Posted value.
	 * @return array<string,mixed>
	 */
	public function sanitize( $input ): array {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			$old = get_option( InfoRows::OPTION, [] );
			return is_array( $old ) ? $old : [];
		}
		$input = is_array( $input ) ? wp_unslash( $input ) : [];
		$out   = [];
		foreach ( $this->slots() as $slot ) {
			$entry = is_array( $input[ $slot ] ?? null ) ? $input[ $slot ] : [];
			$rows  = [];
			foreach ( InfoRows::KEYS as $key ) {
				$row     = is_array( $entry['rows'][ $key ] ?? null ) ? $entry['rows'][ $key ] : [];
				$page_id = absint( $row['page_id'] ?? 0 );
				if ( $page_id > 0 && 'page' !== get_post_type( $page_id ) ) {
					$page_id = 0;
				}
				$rows[ $key ] = [
					'text'    => sanitize_textarea_field( (string) ( $row['text'] ?? '' ) ),
					'page_id' => $page_id,
				];
			}
			// TASK-048: the field is hidden while free shipping is OFF; a missing field keeps the stored (dormant) threshold.
			if ( isset( $entry['free_shipping_threshold'] ) ) {
				$threshold = min( 1000000, absint( $entry['free_shipping_threshold'] ) );
			} else {
				$old       = get_option( InfoRows::OPTION, [] );
				$threshold = is_array( $old ) && is_array( $old[ $slot ] ?? null ) ? absint( $old[ $slot ]['free_shipping_threshold'] ?? 0 ) : 0;
			}
			$out[ $slot ] = [
				'rows'                    => $rows,
				'free_shipping_threshold' => $threshold,
			];
		}
		return $out;
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
			wp_die( esc_html__( 'Недостатньо прав.', 'vextra-core' ), '', [ 'response' => 403 ] );
		}
		$saved  = get_option( InfoRows::OPTION, [] );
		$saved  = is_array( $saved ) ? $saved : [];
		$labels = [
			'delivery' => __( 'Доставка', 'vextra-core' ),
			'payment'  => __( 'Оплата', 'vextra-core' ),
			'warranty' => __( 'Гарантія / повернення', 'vextra-core' ),
		];
		$tips   = [
			'delivery' => __( 'Короткий рядок про доставку під кнопкою «Купити». Порожній — рядок не показується.', 'vextra-core' ),
			'payment'  => __( 'Короткий рядок про оплату під кнопкою «Купити». Порожній — рядок не показується.', 'vextra-core' ),
			'warranty' => __( 'Короткий рядок про гарантію чи повернення під кнопкою «Купити». Порожній — рядок не показується.', 'vextra-core' ),
		];
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui helpers and local builders return escaped HTML.
		echo '<div class="wrap"><div class="vx-wrap"><hr class="wp-header-end"><main class="vx-page">';
		echo Ui::header(
			__( 'Інфо-рядки товару', 'vextra-core' ),
			__( 'Короткі рядки під кнопкою «Купити». Поки мова не збережена, показується нейтральний текст за замовчуванням; збережена мова його більше не використовує, а порожній рядок ховається. Посилання з’являється лише на опубліковану й індексовану сторінку.', 'vextra-core' )
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( isset( $_GET['settings-updated'] ) ) {
			echo Ui::notice( 'success', __( 'Зміни збережено.', 'vextra-core' ) );
		}
		echo '<form method="post" action="options.php" class="vx-stack">';
		settings_fields( self::SLUG );
		foreach ( $this->slots() as $slot ) {
			$entry = is_array( $saved[ $slot ] ?? null ) ? $saved[ $slot ] : [];
			$body  = '';
			foreach ( InfoRows::KEYS as $key ) {
				$row      = is_array( $entry['rows'][ $key ] ?? null ) ? $entry['rows'][ $key ] : [];
				$base     = InfoRows::OPTION . '[' . $slot . '][rows][' . $key . ']';
				$tid      = 'vx-ir-' . $slot . '-' . $key;
				$body    .= '<div class="vx-group"><div class="vx-field"><span class="vx-label"><label for="' . esc_attr( $tid ) . '">' . esc_html( $labels[ $key ] ) . '</label>' . Ui::tooltip( $labels[ $key ], $tips[ $key ] ) . '</span>';
				$body    .= '<textarea class="vx-input vx-textarea" id="' . esc_attr( $tid ) . '" rows="2" name="' . esc_attr( $base . '[text]' ) . '">' . esc_textarea( (string) ( $row['text'] ?? '' ) ) . '</textarea></div>';
				$body    .= '<div class="vx-field"><label class="vx-label" for="' . esc_attr( $tid . '-page' ) . '">' . esc_html__( 'Сторінка з деталями', 'vextra-core' ) . '</label>';
				$dropdown = wp_dropdown_pages(
					[
						'name'              => $base . '[page_id]',
						'id'                => $tid . '-page',
						'class'             => 'vx-input',
						'selected'          => absint( $row['page_id'] ?? 0 ),
						'show_option_none'  => __( '— без посилання —', 'vextra-core' ),
						'option_none_value' => '0',
						'post_status'       => 'publish',
						'echo'              => 0,
					]
				);
				$body    .= wp_kses(
					(string) $dropdown,
					[
						'select' => [
							'name'  => true,
							'id'    => true,
							'class' => true,
						],
						'option' => [
							'value'    => true,
							'selected' => true,
							'class'    => true,
						],
					]
				) . '</div></div>';
			}
			if ( InfoRows::free_shipping_enabled() ) {
				$fid   = 'vx-ir-' . $slot . '-free';
				$body .= '<div class="vx-field"><label class="vx-label" for="' . esc_attr( $fid ) . '">' . esc_html__( 'Безкоштовна доставка від, ₴', 'vextra-core' ) . '</label>';
				$body .= '<input class="vx-input vx-input--sm" id="' . esc_attr( $fid ) . '" type="number" min="0" max="1000000" step="1" name="' . esc_attr( InfoRows::OPTION . '[' . $slot . '][free_shipping_threshold]' ) . '" value="' . esc_attr( (string) absint( $entry['free_shipping_threshold'] ?? 0 ) ) . '">';
				$body .= Ui::field_hint( __( '0 = рядок не показується', 'vextra-core' ) ) . '</div>';
			}
			echo Ui::card( self::NAMES[ $slot ] ?? strtoupper( $slot ), $body );
		}
		echo '<div class="vx-actionbar">';
		submit_button( __( 'Зберегти зміни', 'vextra-core' ), 'vx-btn vx-btn--primary', 'submit', false );
		echo '</div></form></main></div></div>';
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}
