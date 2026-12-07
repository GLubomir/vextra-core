<?php
/**
 * Admin AJAX: live price preview (`wp_ajax_vextra_pv_preview`). Capability first (403), then nonce (403).
 * The draft rules arrive in the payload, are validated by Rules::validate() and are NEVER persisted.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Admin;

use Vextra\Core\Pricing\Engine;
use Vextra\Core\Pricing\Rules;

final class PricingAjax {

	public const ACTION  = 'vextra_pv_preview';
	public const VECTORS = [ 100, 199, 200, 210, 266, 499, 510, 800, 1500, 1600, 5000, 6000, 10000 ];

	public function register(): void {
		add_action( 'wp_ajax_' . self::ACTION, [ $this, 'preview' ] );
	}

	public function preview(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			wp_send_json_error( [ 'message' => 'forbidden' ], 403 );
		}
		check_ajax_referer( self::ACTION, 'nonce' ); // Dies with 403 on failure.

		$drop_raw = isset( $_POST['drop'] ) ? str_replace( ',', '.', sanitize_text_field( wp_unslash( $_POST['drop'] ) ) ) : '';
		$rules_js = isset( $_POST['rules'] ) ? (string) wp_unslash( $_POST['rules'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, decoded and sanitised by Rules::sanitize_payload().
		$decoded  = '' !== $rules_js && strlen( $rules_js ) < 65536 ? json_decode( $rules_js, true ) : null;
		if ( ! is_array( $decoded ) ) {
			wp_send_json_error( [ 'message' => 'bad_rules' ], 400 );
		}
		$res = Rules::validate( Rules::sanitize_payload( $decoded ) );
		if ( null === $res['rules'] ) {
			wp_send_json_error(
				[
					'message' => 'invalid_rules',
					'errors'  => $res['errors'],
				],
				422
			);
		}
		$rules = $res['rules'];

		$out = [
			'vectors' => [],
			'result'  => null,
		];
		foreach ( self::VECTORS as $d ) {
			$r = Engine::price( (float) $d, null, $rules );
			if ( ! is_wp_error( $r ) ) {
				$out['vectors'][] = [
					'drop'   => $d,
					'price'  => $r['price'],
					'markup' => $r['markup'],
				];
			}
		}
		if ( '' !== $drop_raw ) {
			$term = isset( $_POST['term'] ) ? absint( wp_unslash( $_POST['term'] ) ) : 0;
			$r    = is_numeric( $drop_raw ) ? Engine::price( (float) $drop_raw, null, $rules, $term > 0 ? [ $term ] : [] ) : new \WP_Error( 'vx_price_invalid', 'Дроп-ціна має бути числом більшим за 0.' );
			if ( is_wp_error( $r ) ) {
				$out['result'] = [ 'error' => $r->get_error_message() ];
			} else {
				$out['result'] = $r;
			}
		}
		wp_send_json_success( $out );
	}
}
