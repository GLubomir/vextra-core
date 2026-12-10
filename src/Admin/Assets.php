<?php
/**
 * Single loader of the Vextra admin UI (TASK-076a): CSS + JS + Onest, `vx-admin` body class. Allow-list only: Protovar page,
 * «Інфо-рядки товару» and the order screen (meta box). Any other screen returns before enqueueing / adding the class.
 * Nothing runs on the front end (`is_admin()` only).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Admin;

use Vextra\Core\Integrations\Partners\Admin\PricingAjax;

final class Assets {

	public const SCREEN_PROTOVAR = 'vextra-protovar';
	public const SCREEN_PDP      = 'woocommerce_page_vx-pdp-info';
	public const SCREEN_LEADS    = 'toplevel_page_vx-callbacks'; // TASK-080b «Заявки > Дзвінки» (slug = Leads\Callbacks::ADMIN_SLUG).
	private const ORDER_SCREENS  = [ 'woocommerce_page_wc-orders', 'shop_order' ];
	private const TERM_SCREENS   = [ 'edit-product_cat', 'product_cat' ];

	public function register(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
		add_filter( 'admin_body_class', [ $this, 'body_class' ] );
	}

	/**
	 * Screen kind: protovar | pdp | leads | order | product (edit screen, CSS only) | term (product_cat forms, CSS only) | '' (not ours).
	 */
	public static function kind(): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen ) {
			return '';
		}
		$id = (string) $screen->id;
		if ( str_ends_with( $id, self::SCREEN_PROTOVAR ) ) {
			return 'protovar';
		}
		if ( self::SCREEN_PDP === $id ) {
			return 'pdp';
		}
		if ( self::SCREEN_LEADS === $id ) {
			return 'leads';
		}
		if ( 'product' === $id ) {
			return 'product'; // TASK-081: stylesheet for the text meta box on the product edit screen (no body class).
		}
		if ( in_array( $id, self::TERM_SCREENS, true ) ) {
			return 'term'; // TASK-086: product category add / edit form (CSS only, no body class).
		}
		return in_array( $id, self::ORDER_SCREENS, true ) ? 'order' : '';
	}

	/**
	 * Screens whose page header carries the compact 2FA badge (their full 2FA notices are skipped).
	 */
	public static function has_header_badge(): bool {
		return in_array( self::kind(), [ 'protovar', 'pdp' ], true );
	}

	/**
	 * Enqueue the admin UI.
	 */
	public function enqueue(): void {
		$kind = self::kind();
		if ( '' === $kind ) {
			return;
		}
		$dir = VEXTRA_CORE_DIR . 'assets/admin/';
		$url = plugins_url( 'assets/admin/', VEXTRA_CORE_FILE );
		wp_enqueue_style( 'vextra-admin', $url . 'vx-admin.css', [], self::ver( $dir . 'vx-admin.css' ) );
		if ( 'term' === $kind ) {
			return; // CSS only.
		}
		wp_enqueue_script(
			'vextra-admin',
			$url . 'vx-admin.js',
			[],
			self::ver( $dir . 'vx-admin.js' ),
			[
				'in_footer' => true,
				'strategy'  => 'defer',
			]
		);
		if ( 'protovar' === $kind ) {
			wp_enqueue_script(
				'vextra-protovar',
				$url . 'protovar.js',
				[ 'vextra-admin' ],
				self::ver( $dir . 'protovar.js' ),
				[
					'in_footer' => true,
					'strategy'  => 'defer',
				]
			);
			wp_add_inline_script(
				'vextra-protovar',
				'window.vxPv = ' . wp_json_encode(
					[
						'ajax'   => admin_url( 'admin-ajax.php' ),
						'action' => PricingAjax::ACTION,
						'nonce'  => wp_create_nonce( PricingAjax::ACTION ),
					]
				) . ';',
				'before'
			);
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, compared to one literal.
			if ( isset( $_GET['tab'] ) && 'duplicates' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ) { // TASK-085: Дублікати tab only.
				wp_enqueue_style( 'vextra-protovar-dups', $url . 'protovar-dups.css', [ 'vextra-admin' ], self::ver( $dir . 'protovar-dups.css' ) );
				wp_enqueue_script(
					'vextra-protovar-dups',
					$url . 'protovar-dups.js',
					[ 'vextra-admin' ],
					self::ver( $dir . 'protovar-dups.js' ),
					[
						'in_footer' => true,
						'strategy'  => 'defer',
					]
				);
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, compared to one literal.
			if ( isset( $_GET['tab'] ) && 'categories' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ) { // TASK-078: Категорії tab only.
				wp_enqueue_style( 'vextra-protovar-categories', $url . 'protovar-categories.css', [ 'vextra-admin' ], self::ver( $dir . 'protovar-categories.css' ) );
				wp_enqueue_script(
					'vextra-protovar-categories',
					$url . 'protovar-categories.js',
					[ 'vextra-admin' ],
					self::ver( $dir . 'protovar-categories.js' ),
					[
						'in_footer' => true,
						'strategy'  => 'defer',
					]
				);
			}
		}
	}

	/**
	 * `admin_body_class`: `vx-admin` (+ `vx-admin--page` on the redesigned Protovar page: content background).
	 *
	 * @param mixed $classes Space separated classes.
	 * @return mixed
	 */
	public function body_class( $classes ) {
		$kind = self::kind();
		if ( '' === $kind || 'order' === $kind || 'product' === $kind || 'term' === $kind || ! is_string( $classes ) ) { // Order screens: no body class (the meta box scopes itself with .vx-protovar-box).
			return $classes;
		}
		return $classes . ' vx-admin vx-admin--page';
	}

	/**
	 * Cache-busting version = file mtime.
	 *
	 * @param string $file Absolute path.
	 */
	public static function ver( string $file ): string {
		return is_file( $file ) ? (string) filemtime( $file ) : VEXTRA_CORE_VERSION;
	}
}
