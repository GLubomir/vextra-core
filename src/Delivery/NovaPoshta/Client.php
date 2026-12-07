<?php
/**
 * Nova Poshta public API v2.0 client (TASK-073a): JSON POST through `wp_safe_remote_post`, optional key from `VX_NOVAPOSHTA_API_KEY`
 * (an empty key is valid for the directory methods), User-Agent `Vextra/<version>`, exponential backoff on 5xx / 429 / transport errors.
 * The key is never logged or returned in errors.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Delivery\NovaPoshta;

final class Client {

	public const ENDPOINT = 'https://api.novaposhta.ua/v2.0/json/';

	private const WAITS    = [ 2, 6, 20 ];
	private const MAX_WAIT = 60;
	private const TIMEOUT  = 30;

	/**
	 * Receives float seconds.
	 *
	 * @var callable
	 */
	private $sleeper;

	public function __construct( ?callable $sleeper = null ) {
		$this->sleeper = $sleeper ?? static function ( float $seconds ): void {
			usleep( (int) round( $seconds * 1000000 ) );
		};
	}

	/**
	 * One API call.
	 *
	 * @param string              $model      Model name (`Address`, `AddressGeneral`).
	 * @param string              $method     Called method.
	 * @param array<string,mixed> $properties Method properties.
	 * @return array<int,array<string,mixed>>|\WP_Error `data` list on success.
	 */
	public function call( string $model, string $method, array $properties ): array|\WP_Error {
		/**
		 * Filters the API endpoint (tests, failure simulation).
		 *
		 * @param string $url Endpoint.
		 */
		$url  = 'local' === wp_get_environment_type() ? (string) apply_filters( 'vextra/np/api_url', self::ENDPOINT ) : self::ENDPOINT; // SEC-127: override is local-only.
		$body = wp_json_encode(
			[
				'apiKey'           => defined( 'VX_NOVAPOSHTA_API_KEY' ) ? (string) VX_NOVAPOSHTA_API_KEY : '',
				'modelName'        => $model,
				'calledMethod'     => $method,
				'methodProperties' => $properties,
			]
		);
		$last = new \WP_Error( 'vx_np_unknown', 'Nova Poshta: unknown error' );

		foreach ( range( 0, count( self::WAITS ) ) as $attempt ) {
			$res         = wp_safe_remote_post(
				$url,
				[
					'timeout'    => self::TIMEOUT,
					'user-agent' => 'Vextra/' . ( defined( 'VEXTRA_CORE_VERSION' ) ? VEXTRA_CORE_VERSION : '0' ),
					'headers'    => [ 'Content-Type' => 'application/json' ],
					'body'       => $body,
				]
			);
			$retry_after = 0.0;
			if ( is_wp_error( $res ) ) {
				$last  = new \WP_Error( 'vx_np_transport', 'Nova Poshta transport error: ' . $res->get_error_message() );
				$retry = true;
			} else {
				$status = (int) wp_remote_retrieve_response_code( $res );
				if ( 429 === $status || $status >= 500 ) {
					$last        = new \WP_Error( 'vx_np_http', 'Nova Poshta HTTP ' . $status );
					$retry_after = (float) wp_remote_retrieve_header( $res, 'retry-after' );
					$retry       = true;
				} elseif ( 200 !== $status ) {
					return new \WP_Error( 'vx_np_http', 'Nova Poshta HTTP ' . $status );
				} else {
					$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
					if ( ! is_array( $data ) ) {
						return new \WP_Error( 'vx_np_json', 'Nova Poshta: invalid JSON' );
					}
					if ( empty( $data['success'] ) ) {
						$errors = isset( $data['errors'] ) && is_array( $data['errors'] ) ? implode( '; ', array_map( 'strval', array_slice( $data['errors'], 0, 3 ) ) ) : '';
						return new \WP_Error( 'vx_np_api', 'Nova Poshta API error: ' . mb_substr( $errors, 0, 200 ) );
					}
					return isset( $data['data'] ) && is_array( $data['data'] ) ? $data['data'] : [];
				}
			}
			if ( $retry && isset( self::WAITS[ $attempt ] ) ) {
				( $this->sleeper )( (float) min( self::MAX_WAIT, max( $retry_after, self::WAITS[ $attempt ] ) ) );
			}
		}
		return $last;
	}

	/**
	 * One page of cities.
	 *
	 * @param int $page  Page (1-based).
	 * @param int $limit Page size.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	public function cities( int $page, int $limit = 500 ): array|\WP_Error {
		return $this->call(
			'Address',
			'getCities',
			[
				'Page'  => (string) $page,
				'Limit' => (string) $limit,
			]
		);
	}

	/**
	 * One page of warehouses / postomats.
	 *
	 * @param int $page  Page (1-based).
	 * @param int $limit Page size.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	public function warehouses( int $page, int $limit = 500 ): array|\WP_Error {
		return $this->call(
			'AddressGeneral',
			'getWarehouses',
			[
				'Page'     => (string) $page,
				'Limit'    => (string) $limit,
				'Language' => 'UA',
			]
		);
	}
}
