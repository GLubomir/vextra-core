<?php
/**
 * Woo REST must not write Vextra state meta (SEC-151).
 *
 * A shop_manager (or any key with product write access) could set `meta_data` entries such as `_vx_text_reviewer`, `_vx_desc_source`,
 * `_vx_lock_*`, `_vx_idx`, `_vx_partner*` through `wc/v3/products` and `.../variations` and so fake an approved text, flip the indexing gate
 * or take over partner ownership. Decision (TASK-087): every key starting `_vx_` is silently dropped from the REST write (HTTP 200, the
 * other fields and non-`_vx_` meta are saved, one «system» warning per request in the Журнал). Our own writers (product box, CSV import,
 * `wp vextra ...`, sync) never go through these REST controllers, so they are not affected.
 *
 * Two layers: (1) `woocommerce_rest_pre_insert_{product,product_variation}_object` puts every `_vx_` meta of the object back to its stored
 * value (also covers a meta `id` that renames a protected row); (2) `rest_request_before_callbacks` removes `_vx_` entries from the
 * request on Woo product routes (covers `variations/generate`, whose meta bypasses the pre-insert filter). Hooks go through the
 * WooCommerce adapter; names registered in docs/compat/integrations.md. Filter `vextra/rest_meta_guard/allow` ( bool, key, request )
 * lets a future trusted writer through.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\WooCommerce;

use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Plugin;

final class RestMetaGuard {

	public const PREFIX = '_vx_';

	/**
	 * Keys already reported in this request.
	 *
	 * @var bool
	 */
	private static bool $logged = false;

	public function register(): void {
		$woo = Plugin::instance()->integration( 'woocommerce' );
		if ( $woo instanceof WooCommerce ) {
			$woo->on_rest_product_write( [ $this, 'revert_object' ], [ $this, 'strip_request' ] );
		}
	}

	/**
	 * Is this meta key ours (and so protected from REST writes)?
	 *
	 * @param string $key Meta key.
	 */
	public static function protected_key( string $key ): bool {
		return 0 === stripos( $key, self::PREFIX ); // Case-insensitive: MySQL meta_key matching is.
	}

	/**
	 * `woocommerce_rest_pre_insert_*_object`: restore the stored value of every `_vx_` meta.
	 *
	 * @param mixed $obj      Product / variation (unsaved).
	 * @param mixed $request  Request.
	 * @param mixed $creating Creating (bool).
	 * @return mixed
	 */
	public function revert_object( $obj, $request = null, $creating = false ) {
		if ( ! $obj instanceof \WC_Data || ! $request instanceof \WP_REST_Request ) {
			return $obj;
		}
		$sent = $this->sent_keys( $request );
		$base = []; // meta id => [ key, value ] as stored.
		$id   = (int) $obj->get_id();
		if ( $id > 0 && ! $creating ) {
			$fresh = wc_get_product( $id );
			if ( $fresh instanceof \WC_Product ) {
				foreach ( $fresh->get_meta_data() as $m ) {
					$d = $m->get_data(); // Freshly read: the original values.
					if ( self::protected_key( (string) $d['key'] ) && (int) ( $d['id'] ?? 0 ) > 0 ) {
						$base[ (int) $d['id'] ] = [ (string) $d['key'], $d['value'] ];
					}
				}
			}
		}
		$changed = false;
		$seen    = [];
		// WC_Meta_Data::get_data() is the ORIGINAL; the request's changes live in the magic properties (key / value / id).
		foreach ( $obj->get_meta_data() as $m ) {
			$mid = isset( $m->id ) ? (int) $m->id : 0;
			$key = (string) $m->key;
			if ( $mid > 0 && isset( $base[ $mid ] ) ) {
				$seen[ $mid ] = true;
				if ( $key !== $base[ $mid ][0] || $m->value !== $base[ $mid ][1] ) {
					if ( ! $this->allowed( $base[ $mid ][0], $request ) ) {
						$m->key   = $base[ $mid ][0]; // Renamed / changed through the meta id: put it back.
						$m->value = $base[ $mid ][1];
						$changed  = true;
					}
				}
			} elseif ( self::protected_key( $key ) && ! $this->allowed( $key, $request ) ) {
				$m->value = null; // A protected key added by the request (any letter case): drop (null = not saved, as core does).
				$changed  = true;
			}
		}
		// Protected rows the request deleted (null value) or whose key was changed away: restore them.
		foreach ( $base as $mid => $row ) {
			if ( ! isset( $seen[ $mid ] ) && ! $this->allowed( $row[0], $request ) ) {
				$obj->update_meta_data( $row[0], $row[1], $mid );
				$changed = true;
			}
		}
		if ( $changed || array() !== $sent ) {
			$this->report( $sent, $id );
		}
		return $obj;
	}

	/**
	 * `rest_request_before_callbacks`: remove `_vx_` entries from `meta_data` on Woo product routes.
	 *
	 * @param mixed $response Response so far.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function strip_request( $response, $handler = null, $request = null ) {
		if ( ! $request instanceof \WP_REST_Request || ! preg_match( '#^/wc/v\d+/products(/|$)#', $request->get_route() ) ) {
			return $response;
		}
		$meta = $request->get_param( 'meta_data' );
		if ( is_array( $meta ) ) {
			$keep = [];
			foreach ( $meta as $row ) {
				$key = is_array( $row ) ? (string) ( $row['key'] ?? '' ) : '';
				if ( '' !== $key && self::protected_key( $key ) && ! $this->allowed( $key, $request ) ) {
					continue;
				}
				$mid = is_array( $row ) ? absint( $row['id'] ?? 0 ) : 0;
				if ( $mid > 0 ) {
					$stored = get_metadata_by_mid( 'post', $mid );
					if ( $stored && self::protected_key( (string) $stored->meta_key ) && ! $this->allowed( (string) $stored->meta_key, $request ) ) {
						continue; // Meta id of a protected row (rename trick).
					}
				}
				$keep[] = $row;
			}
			if ( count( $keep ) !== count( $meta ) ) {
				$request->set_param( 'meta_data', $keep );
				$this->report( [ '_vx_*' ], 0 );
			}
		}
		return $response;
	}

	/**
	 * Protected keys named in the request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return string[]
	 */
	private function sent_keys( \WP_REST_Request $request ): array {
		$out  = [];
		$meta = $request->get_param( 'meta_data' );
		foreach ( is_array( $meta ) ? $meta : [] as $row ) {
			$key = is_array( $row ) ? (string) ( $row['key'] ?? '' ) : '';
			if ( self::protected_key( $key ) && ! $this->allowed( $key, $request ) ) {
				$out[] = sanitize_key( $key );
			}
		}
		return $out;
	}

	/**
	 * Filter hook for a future trusted writer.
	 *
	 * @param string           $key     Meta key.
	 * @param \WP_REST_Request $request Request.
	 */
	private function allowed( string $key, \WP_REST_Request $request ): bool {
		return (bool) apply_filters( 'vextra/rest_meta_guard/allow', false, $key, $request );
	}

	/**
	 * One Журнал warning per request.
	 *
	 * @param string[] $keys Keys that were ignored.
	 * @param int      $id   Product id (0 = unknown).
	 */
	private function report( array $keys, int $id ): void {
		if ( self::$logged ) {
			return;
		}
		self::$logged = true;
		EventLog::add(
			'warning',
			'system',
			'REST: службові мета-поля _vx_* проігноровано (захист SEC-151).',
			[
				'user'    => get_current_user_id(),
				'product' => $id,
				'keys'    => array_slice( array_values( array_unique( $keys ) ), 0, 10 ),
			]
		);
	}
}
