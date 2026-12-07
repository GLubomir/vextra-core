<?php
/**
 * Protovar webhook `POST /wp-json/vextra/v1/protovar/webhook` (TASK-074, ADR-009 section 9, ADR-007/008).
 *
 * Auth = the signature (`X-Protovar-Signature` = hex HMAC-SHA256 of the raw body with the API key, `hash_equals`). Order of checks:
 * per-IP rate limit (429) and size <= 64 KB (413) in `rest_pre_dispatch` (before WP parses the JSON) -> JSON content type (415) ->
 * signature (401, one identical body for every failure, logged without body / signature / key) -> strict JSON (400) -> order lookup
 * only by partner order id / `VX-<id>` external id (unknown = 200 ignored, no existence leak) -> replay guard by `ts` -> per-order
 * lock -> `StatusMapper`. Every response: `Cache-Control: no-store`; no session, no cookie.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Guard\ClientIp;
use Vextra\Core\Guard\RateLimiter;
use Vextra\Core\Integrations\Partners\EventLog;

final class Webhook {

	public const NAMESPACE_ = 'vextra/v1';
	public const ROUTE      = '/protovar/webhook';
	public const MAX_BODY   = 65536;
	public const HEADER     = 'x_protovar_signature';
	private const BUCKET    = 'pv_webhook';

	public function register(): void {
		add_action( 'rest_api_init', [ $this, 'routes' ] );
		add_filter( 'rest_pre_dispatch', [ $this, 'pre_dispatch' ], 5, 3 );
		add_filter( 'rest_post_dispatch', [ $this, 'no_store' ], 99, 3 );
	}

	/**
	 * `Cache-Control: no-store` on every response of the route (also WP's own 400 for invalid JSON).
	 *
	 * @param mixed $response Response.
	 * @param mixed $server   Server.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function no_store( $response, $server = null, $request = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( $response instanceof \WP_HTTP_Response && self::is_ours( $request ) ) {
			$response->header( 'Cache-Control', 'no-store' );
		}
		return $response;
	}

	public function routes(): void {
		register_rest_route(
			self::NAMESPACE_,
			self::ROUTE,
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'handle' ],
				'permission_callback' => '__return_true', // Auth = HMAC signature, checked in handle().
			]
		);
	}

	private static function is_ours( mixed $request ): bool {
		return $request instanceof \WP_REST_Request && '/' . self::NAMESPACE_ . self::ROUTE === untrailingslashit( $request->get_route() );
	}

	/**
	 * Rate limit + size limit before WordPress parses / validates the body.
	 *
	 * @param mixed $result  Pre-dispatch result.
	 * @param mixed $server  Server.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function pre_dispatch( $result, $server = null, $request = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( null !== $result || ! self::is_ours( $request ) || 'POST' !== $request->get_method() ) {
			return $result;
		}
		/**
		 * Webhook requests per minute per IP (0 disables).
		 *
		 * @param int $limit Default 60.
		 */
		$limit = (int) apply_filters( 'vextra/protovar/webhook_rate_limit', 60 );
		$hit   = RateLimiter::hit( self::BUCKET, ClientIp::get(), $limit, 60 );
		if ( ! $hit['allowed'] ) {
			$res = self::error( 'vx_pv_rate_limited', 'Too many requests', 429 );
			$res->header( 'Retry-After', (string) max( 1, (int) $hit['retry_after'] ) );
			return $res;
		}
		$declared = (int) $request->get_header( 'content_length' );
		if ( $declared > self::MAX_BODY || strlen( (string) $request->get_body() ) > self::MAX_BODY ) {
			EventLog::add( 'warning', 'webhook', 'Webhook відхилено: тіло > 64 KB', [ 'reason' => 'too_large' ] );
			return self::error( 'vx_pv_too_large', 'Payload too large', 413 );
		}
		$type = $request->get_content_type();
		if ( ! is_array( $type ) || 'application/json' !== strtolower( (string) ( $type['value'] ?? '' ) ) ) {
			return self::error( 'vx_pv_content_type', 'Unsupported media type', 415 );
		}
		// Signature before WP's own JSON parse error (so a bad body without a valid signature always gets the same 401).
		if ( ! self::signature_ok( (string) $request->get_body(), (string) $request->get_header( self::HEADER ) ) ) {
			EventLog::add( 'warning', 'webhook', 'Webhook відхилено: підпис', [ 'reason' => 'signature' ] );
			return self::unauthorized();
		}
		return $result;
	}

	/**
	 * Constant-time signature check. Missing key / header / bad format = false.
	 *
	 * @param string $raw Raw body.
	 * @param string $sig Header value (hex, optional `sha256=` prefix, case-insensitive).
	 */
	public static function signature_ok( string $raw, string $sig ): bool {
		$key = Protovar::setting( 'API_KEY' );
		$sig = strtolower( trim( $sig ) );
		if ( str_starts_with( $sig, 'sha256=' ) ) {
			$sig = substr( $sig, 7 );
		}
		if ( '' === $key || 1 !== preg_match( '/^[0-9a-f]{64}$/', $sig ) ) {
			hash_equals( str_repeat( '0', 64 ), str_pad( substr( $sig, 0, 64 ), 64, '0' ) ); // Same work on every path.
			return false;
		}
		return hash_equals( hash_hmac( 'sha256', $raw, $key ), $sig );
	}

	/**
	 * Route callback (rate limit, size, type, signature already passed in `pre_dispatch`).
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$raw = (string) $request->get_body();
		// Defence in depth: re-check the signature here too (pre_dispatch may be bypassed by an internal dispatch).
		if ( strlen( $raw ) > self::MAX_BODY || ! self::signature_ok( $raw, (string) $request->get_header( self::HEADER ) ) ) {
			return self::unauthorized();
		}
		$data = json_decode( $raw, true, 5 );
		if ( ! is_array( $data ) || JSON_ERROR_NONE !== json_last_error() ) {
			EventLog::add( 'warning', 'webhook', 'Webhook: невалідний JSON', [ 'reason' => 'json' ] );
			return self::error( 'vx_pv_bad_json', 'Bad request', 400 );
		}

		$ev    = StatusMapper::normalize( $data );
		$ctx   = [
			'event'         => $ev['event'],
			'status'        => $ev['status'],
			'partner_order' => $ev['pid'],
		];
		$order = self::find_order( $ev['pid'], $ev['external'] );
		if ( null === $order ) {
			EventLog::add( 'info', 'webhook', 'Webhook: замовлення не знайдено — проігноровано', $ctx + [ 'reason' => '' === $ev['pid'] && 0 === $ev['external'] ? 'no_identity' : 'unknown_order' ] );
			return self::ok( true );
		}
		$ctx['order'] = $order->get_id();
		if ( $ev['ts'] <= 0 ) {
			$ev['ts'] = time();
			EventLog::add( 'debug', 'webhook', 'Webhook без ts — використано час отримання', $ctx );
		}

		global $wpdb;
		$lock = OrderForwarder::lock_name( $order->get_id() );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- named lock.
			return self::error( 'vx_pv_busy', 'Busy', 503 );
		}
		try {
			$order = wc_get_order( $order->get_id() ); // Fresh after the lock.
			if ( ! $order instanceof \WC_Order ) {
				return self::ok( true );
			}
			if ( StatusMapper::is_stale( $order, $ev ) ) {
				EventLog::add( 'info', 'webhook', 'Webhook: повтор / застаріла подія — проігноровано', $ctx + [ 'reason' => 'replay' ] );
				return self::ok( true );
			}
			$result = ( new StatusMapper() )->apply( $order, $ev, 'webhook' );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- named lock.
		}
		EventLog::add( 'info', 'webhook', 'Webhook прийнято: ' . $result, $ctx );
		return self::ok( 'applied' !== $result );
	}

	/**
	 * Order by partner order id, or by `VX-<id>` external id that carries a partner order id (matching when both are known).
	 *
	 * @param string $pid      Partner order id.
	 * @param int    $external Our order id from `external_id`.
	 */
	public static function find_order( string $pid, int $external ): ?\WC_Order {
		if ( $external > 0 ) {
			$order = wc_get_order( $external );
			if ( $order instanceof \WC_Order && ! $order instanceof \WC_Order_Refund ) {
				$stored = (string) $order->get_meta( StatusMapper::META_ORDER_ID, true );
				if ( '' !== $stored && ( '' === $pid || hash_equals( $stored, $pid ) ) ) {
					return $order;
				}
			}
			if ( '' === $pid ) {
				return null;
			}
		}
		if ( '' === $pid ) {
			return null;
		}
		$ids   = wc_get_orders(
			[
				'type'       => 'shop_order',
				'limit'      => 1,
				'return'     => 'ids',
				'status'     => 'any',
				'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one indexed lookup.
					[
						'key'   => StatusMapper::META_ORDER_ID,
						'value' => $pid,
					],
				],
			]
		);
		$order = is_array( $ids ) && isset( $ids[0] ) ? wc_get_order( (int) $ids[0] ) : null;
		return $order instanceof \WC_Order ? $order : null;
	}

	private static function ok( bool $ignored ): \WP_REST_Response {
		$res = new \WP_REST_Response(
			$ignored ? [
				'ok'      => true,
				'ignored' => true,
			] : [ 'ok' => true ],
			200
		);
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	private static function unauthorized(): \WP_REST_Response {
		return self::error( 'vx_pv_unauthorized', 'Unauthorized', 401 );
	}

	private static function error( string $code, string $message, int $status ): \WP_REST_Response {
		$res = new \WP_REST_Response(
			[
				'code'    => $code,
				'message' => $message,
			],
			$status
		);
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}
}
