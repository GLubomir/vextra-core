<?php
/**
 * Admin price floor for partner products (ADR-009 section 5): a product with meta `_vx_drop_price` > 0 cannot be saved in the
 * product edit screen / quick edit with a regular or sale price below drop + 1. The offending field is reverted to the stored
 * value and a notice is shown. Programmatic writes (importer through Engine), REST and CLI are NOT blocked here.
 *
 * Quick edit fires its hook AFTER the save, so the previous values are snapshotted on `wp_ajax_inline-save` (priority 1)
 * and written back. The notice is stored per user and shown on the next admin page load (the quick-edit AJAX row cannot carry it).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Pricing;

final class PriceGuard {

	private const NOTICE_KEY = 'vx_pg_notice_';

	/**
	 * Snapshot of stored prices taken before a quick edit.
	 *
	 * @var array<int,array{regular:string,sale:string}>
	 */
	private array $snapshot = [];

	public function register(): void {
		add_action( 'woocommerce_admin_process_product_object', [ $this, 'guard_edit' ], 20 );
		add_action( 'wp_ajax_inline-save', [ $this, 'snapshot' ], 1 );
		add_action( 'woocommerce_product_quick_edit_save', [ $this, 'guard_quick_edit' ], 20 );
		add_action( 'admin_notices', [ $this, 'notices' ] );
	}

	/**
	 * Product edit screen: runs before `$product->save()`.
	 *
	 * @param \WC_Product $product Product with the submitted values applied.
	 */
	public function guard_edit( $product ): void {
		if ( ! $product instanceof \WC_Product || ! current_user_can( 'edit_product', $product->get_id() ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			return;
		}
		$drop = $this->drop( $product );
		if ( $drop <= 0 || $product->get_id() <= 0 ) {
			return;
		}
		$stored = wc_get_product( $product->get_id() ); // Fresh object: DB state before this save.
		if ( ! $stored instanceof \WC_Product ) {
			return;
		}
		$msgs = [];
		foreach ( [ 'regular', 'sale' ] as $field ) {
			$new = (string) $product->{"get_{$field}_price"}( 'edit' );
			if ( $this->below( $new, $drop ) ) {
				$product->{"set_{$field}_price"}( (string) $stored->{"get_{$field}_price"}( 'edit' ) );
				$msgs[] = $this->message( $new, $drop );
			}
		}
		$this->queue( $msgs );
	}

	/**
	 * Take the stored prices of the product being quick-edited.
	 */
	public function snapshot(): void {
		if ( ! current_user_can( 'edit_products' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			return;
		}
		$id = isset( $_POST['post_ID'] ) ? absint( wp_unslash( $_POST['post_ID'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read-only snapshot; core verifies the nonce in the handler.
		if ( $id <= 0 || ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		$product = wc_get_product( $id );
		if ( $product instanceof \WC_Product && $this->drop( $product ) > 0 ) {
			$this->snapshot[ $id ] = [
				'regular' => (string) $product->get_regular_price( 'edit' ),
				'sale'    => (string) $product->get_sale_price( 'edit' ),
			];
		}
	}

	/**
	 * Quick edit: the product is already saved; revert the prices that broke the floor.
	 *
	 * @param \WC_Product $product Saved product.
	 */
	public function guard_quick_edit( $product ): void {
		if ( ! $product instanceof \WC_Product || ! isset( $this->snapshot[ $product->get_id() ] ) ) {
			return;
		}
		$drop = $this->drop( $product );
		$prev = $this->snapshot[ $product->get_id() ];
		$msgs = [];
		foreach ( [ 'regular', 'sale' ] as $field ) {
			$new = (string) $product->{"get_{$field}_price"}( 'edit' );
			if ( $this->below( $new, $drop ) ) {
				$product->{"set_{$field}_price"}( $prev[ $field ] );
				$msgs[] = $this->message( $new, $drop );
			}
		}
		if ( array() !== $msgs ) {
			$product->save();
			$this->queue( $msgs );
		}
	}

	public function notices(): void {
		$uid = get_current_user_id();
		if ( $uid <= 0 ) {
			return;
		}
		$msgs = get_transient( self::NOTICE_KEY . $uid );
		if ( ! is_array( $msgs ) || array() === $msgs ) {
			return;
		}
		delete_transient( self::NOTICE_KEY . $uid );
		foreach ( array_unique( $msgs ) as $msg ) {
			printf( '<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html( (string) $msg ) );
		}
	}

	private function drop( \WC_Product $product ): float {
		$v = $product->get_meta( '_vx_drop_price', true );
		return is_numeric( $v ) ? (float) $v : 0.0;
	}

	/**
	 * A non-empty price below the floor.
	 *
	 * @param string $price Submitted price.
	 * @param float  $drop  Drop price.
	 */
	private function below( string $price, float $drop ): bool {
		return '' !== $price && is_numeric( $price ) && (float) $price < $drop + 1 - 0.00001;
	}

	private function message( string $submitted, float $drop ): string {
		/* translators: 1: submitted price, 2: minimum price */
		return sprintf( __( 'Ціна %1$s ₴ нижча за мінімально допустиму %2$s ₴ (дроп-ціна + 1). Значення не збережено.', 'vextra-core' ), wc_format_decimal( $submitted ), wc_format_decimal( $drop + 1 ) );
	}

	/**
	 * Queue.
	 *
	 * @param array<int,string> $msgs Messages.
	 */
	private function queue( array $msgs ): void {
		$uid = get_current_user_id();
		if ( array() === $msgs || $uid <= 0 ) {
			return;
		}
		$old = get_transient( self::NOTICE_KEY . $uid );
		set_transient( self::NOTICE_KEY . $uid, array_merge( is_array( $old ) ? $old : [], $msgs ), 300 );
	}
}
