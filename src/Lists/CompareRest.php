<?php
/**
 * Read-only REST route `GET /wp-json/vextra/v1/compare?ids=1,2,3[&lang=ru]` (TASK-051a): the comparison tables of the given products, one per
 * category, server-rendered by `Support\CompareMarkup`.
 *
 * - `ids`: 1 to 12 positive integers (regex), de-duplicated, order KEPT (the columns follow the visitor's list order). 13 ids or malformed input
 *   answer a generic 400 (no id is echoed). Every id is mapped to the twin of the REQUEST language (`lang`, whitelisted against Polylang).
 * - Unknown, trashed, draft, password-protected, hidden and unlisted products are dropped silently and reported only as ids in `missing`
 *   (`gone` / `untranslated`, same contract as the cards route).
 * - Response `{ groups: [ { cat, name, url, count, html, accessories } ], missing, lang }`.
 * - `Cache-Control: public, max-age=60` on 200 (late on `rest_post_dispatch`, after core's nocache headers), `no-store` on errors. Core adds
 *   `X-Robots-Tag: noindex`. Rate limit: the Guard `rest` bucket already counts every anonymous REST route (429 + `Retry-After`).
 * - The route string appears in no HTML, sitemap or robots.txt line; the answer holds no per-user data and no `add-to-cart=` URL.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Lists;

use Vextra\Core\Support\CompareMarkup;

final class CompareRest {

	public const NAMESPACE = 'vextra/v1';
	public const ROUTE     = '/compare';
	public const MAX_IDS   = 12;

	public function register(): void {
		add_action( 'rest_api_init', [ $this, 'register_route' ] );
		add_filter( 'rest_post_dispatch', [ $this, 'headers' ], 999, 3 );
	}

	public function register_route(): void {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'handle' ],
				'permission_callback' => '__return_true', // Public read: markup of published, listable products, nothing personal.
				'args'                => [
					'ids'  => [
						'required'          => true,
						'type'              => 'string',
						'validate_callback' => static fn( $value ): bool => is_string( $value ) && 1 === preg_match( '/^[1-9][0-9]{0,9}(,[1-9][0-9]{0,9}){0,11}$/', $value ),
					],
					'lang' => [
						'type'              => 'string',
						'validate_callback' => static fn( $value ): bool => is_string( $value ) && 1 === preg_match( '/^[a-z]{2,3}(-[a-z]{2,4})?$/', $value ),
					],
				],
			]
		);
	}

	/**
	 * Cache headers of this route: public on 200, never cached on errors.
	 *
	 * @param mixed $response Response.
	 * @param mixed $server   Server.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function headers( $response, $server = null, $request = null ) {
		if ( ! $response instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request || self::NAMESPACE . self::ROUTE !== ltrim( $request->get_route(), '/' ) ) {
			return $response;
		}
		$response->header( 'Cache-Control', 200 === $response->get_status() ? 'public, max-age=60' : 'no-store' );
		return $response;
	}

	/**
	 * Handle a request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle( \WP_REST_Request $request ) {
		$lang = Resolver::language( $request->get_param( 'lang' ) );
		$ids  = Resolver::parse_ids( $request->get_param( 'ids' ) );
		if ( null === $lang || array() === $ids || count( $ids ) > self::MAX_IDS ) {
			return new \WP_Error( 'vx_compare_bad_request', 'Invalid request.', [ 'status' => 400 ] );
		}

		$resolved = Resolver::resolve( $ids, $lang );
		return new \WP_REST_Response(
			[
				'groups'  => CompareMarkup::build( $resolved['keep'], $lang ),
				'missing' => [
					'gone'         => $resolved['gone'],
					'untranslated' => $resolved['untranslated'],
				],
				'lang'    => $lang,
			]
		);
	}
}
