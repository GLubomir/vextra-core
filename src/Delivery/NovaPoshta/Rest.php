<?php
/**
 * Public search REST for the checkout picker (TASK-073a): `vextra/v1/np/cities`, `vextra/v1/np/warehouses`.
 *
 * Public by design (a guest has no account while choosing a branch): validated args, max 20 compact rows, per-IP rate limit (`np_search`),
 * `Cache-Control: public, max-age=300` on 200 and `no-store` on 400 / 429. Touches no Woo session / cart (ADR-007: no Set-Cookie).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Delivery\NovaPoshta;

use Vextra\Core\Guard\ClientIp;
use Vextra\Core\Guard\RateLimiter;

final class Rest {

	public const NAMESPACE_ = 'vextra/v1';
	public const BUCKET     = 'np_search';
	public const REF_REGEX  = '/^[0-9a-fA-F\-]{36}$/';

	/**
	 * Directory.
	 *
	 * @var Directory
	 */
	private Directory $directory;

	public function __construct( Directory $directory ) {
		$this->directory = $directory;
	}

	public function register(): void {
		add_action( 'rest_api_init', [ $this, 'routes' ] );
		add_filter( 'rest_post_dispatch', [ $this, 'headers' ], 20, 3 );
	}

	public function routes(): void {
		$lang = [
			'type'    => 'string',
			'default' => 'uk',
			'enum'    => [ 'uk', 'ru' ],
		];
		register_rest_route(
			self::NAMESPACE_,
			'/np/cities',
			[
				'methods'             => 'GET',
				// Public read of reference data (no user data, no writes); abuse is bounded by the per-IP bucket in the callback.
				'permission_callback' => '__return_true',
				'callback'            => [ $this, 'cities' ],
				'args'                => [
					'q'    => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => [ __CLASS__, 'clean_q' ],
						'validate_callback' => [ __CLASS__, 'validate_q_required' ],
					],
					'lang' => $lang,
				],
			]
		);
		register_rest_route(
			self::NAMESPACE_,
			'/np/warehouses',
			[
				'methods'             => 'GET',
				// Public read of reference data (see above).
				'permission_callback' => '__return_true',
				'callback'            => [ $this, 'warehouses' ],
				'args'                => [
					'city' => [
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => static fn( $v ): bool => is_string( $v ) && 1 === preg_match( self::REF_REGEX, $v ),
						'sanitize_callback' => static fn( $v ): string => strtolower( sanitize_text_field( (string) $v ) ),
					],
					'q'    => [
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => [ __CLASS__, 'clean_q' ],
						'validate_callback' => [ __CLASS__, 'validate_q_optional' ],
					],
					'type' => [
						'type'    => 'string',
						'default' => 'all',
						'enum'    => [ 'branch', 'postomat', 'all' ],
					],
					'lang' => $lang,
				],
			]
		);
	}

	/**
	 * Callback.
	 *
	 * @param mixed $value Raw q.
	 */
	public static function clean_q( $value ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( (string) $value ) ) );
	}

	/**
	 * Callback.
	 *
	 * @param mixed $value Raw q.
	 * @return bool|\WP_Error
	 */
	public static function validate_q_required( $value ) {
		$len = is_string( $value ) ? mb_strlen( trim( $value ) ) : 0;
		return ( $len >= 2 && $len <= 64 ) ? true : new \WP_Error( 'rest_invalid_param', 'q must be 2-64 characters', [ 'status' => 400 ] );
	}

	/**
	 * Callback.
	 *
	 * @param mixed $value Raw q.
	 * @return bool|\WP_Error
	 */
	public static function validate_q_optional( $value ) {
		$len = is_string( $value ) ? mb_strlen( trim( $value ) ) : 0;
		return $len <= 64 ? true : new \WP_Error( 'rest_invalid_param', 'q must be at most 64 characters', [ 'status' => 400 ] );
	}

	public function cities( \WP_REST_Request $request ): \WP_REST_Response {
		$limited = $this->limit();
		if ( null !== $limited ) {
			return $limited;
		}
		return new \WP_REST_Response( [ 'items' => $this->directory->search_cities( (string) $request['q'], (string) $request['lang'] ) ] );
	}

	public function warehouses( \WP_REST_Request $request ): \WP_REST_Response {
		$limited = $this->limit();
		if ( null !== $limited ) {
			return $limited;
		}
		return new \WP_REST_Response(
			[
				'items' => $this->directory->search_warehouses( (string) $request['city'], (string) $request['q'], (string) $request['type'], (string) $request['lang'] ),
			]
		);
	}

	/**
	 * 429 response when the per-IP bucket is exhausted.
	 */
	private function limit(): ?\WP_REST_Response {
		/**
		 * Requests per minute per IP for the NP search endpoints (0 disables).
		 *
		 * @param int $limit Default 60.
		 */
		$limit = (int) apply_filters( 'vextra/np/rate_limit', 60 );
		$res   = RateLimiter::hit( self::BUCKET, ClientIp::get(), $limit, 60 );
		if ( $res['allowed'] ) {
			return null;
		}
		$response = new \WP_REST_Response(
			[
				'code'    => 'vx_np_rate_limited',
				'message' => 'Too many requests',
			],
			429
		);
		$response->header( 'Retry-After', (string) max( 1, (int) $res['retry_after'] ) );
		return $response;
	}

	/**
	 * Cache headers of our routes only.
	 *
	 * @param mixed $response Response.
	 * @param mixed $server   Server.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function headers( $response, $server = null, $request = null ) {
		if ( ! $response instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request ) {
			return $response;
		}
		$route = $request->get_route();
		if ( 0 !== strpos( $route, '/' . self::NAMESPACE_ . '/np/' ) ) {
			return $response;
		}
		if ( 200 === $response->get_status() ) {
			$response->header( 'Cache-Control', 'public, max-age=300' );
		} else {
			$response->header( 'Cache-Control', 'no-store' );
		}
		return $response;
	}
}
