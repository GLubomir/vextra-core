<?php
/**
 * REST routes of the Account module (TASK-052a).
 *
 * - `POST vextra/v1/account/offer` (`order`, `key`, `nonce`, optional `lang` = page language of the answer text): the thank-you offer. 200 `{ ok, message }` = the neutral text for EVERY outcome
 *   (wrong order / key, non-guest, logged-in, over a bucket, existing account); 403 only for a missing / forged form token (CSRF, decided
 *   before any lookup). The key is never echoed.
 * - `GET|PATCH vextra/v1/lists/wishlist` (registered by `Lists\Lists`, needs this module): the session user's wishlist. Cookie session +
 *   `X-WP-Nonce` (`wp_rest`); anonymous = 401 `rest_forbidden`; the owner bot = 403; NO user / id parameter exists (the user is the session
 *   user, so no IDOR). PATCH body `{ add: [ {i,p,s,t} ], remove: [ i ] }` (each <= 60, unknown keys ignored, body <= 8 KB else 413) ->
 *   `{ items, count, dropped }`. Per-user bucket `acct_wl_user` 60 writes / 10 min (429 + Retry-After); anonymous calls are already counted by
 *   the Guard `rest` bucket. Every answer of both routes: `Cache-Control: private, no-store`, `X-Robots-Tag: noindex`; errors are generic.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

use Vextra\Core\Guard\RateLimiter;
use Vextra\Core\Security\OwnerBotRole;
use Vextra\Core\Security\Store;

final class Rest {

	public const NAMESPACE = 'vextra/v1';
	public const OFFER     = '/account/offer';
	public const WISHLIST  = '/lists/wishlist';
	public const MAX_BODY  = 8192;
	public const MAX_OPS   = 60;

	/**
	 * Offer route (Account module).
	 */
	public function register_offer(): void {
		add_action( 'rest_api_init', [ $this, 'route_offer' ] );
		add_filter( 'rest_post_dispatch', [ $this, 'headers' ], 999, 3 );
	}

	/**
	 * Wishlist route (registered from the Lists module; exists only while the Account module runs).
	 */
	public function register_wishlist(): void {
		add_action( 'rest_api_init', [ $this, 'route_wishlist' ] );
		add_filter( 'rest_post_dispatch', [ $this, 'headers' ], 999, 3 );
	}

	public function route_offer(): void {
		register_rest_route(
			self::NAMESPACE,
			self::OFFER,
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'offer' ],
				// Public by design (guest buyers): the stateless form token bound to order id + key is the CSRF check.
				'permission_callback' => [ $this, 'offer_permission' ],
				'args'                => [
					'order' => [
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					],
					'key'   => [
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => static fn( $v ): bool => is_string( $v ) && strlen( $v ) <= 64,
					],
					'nonce' => [
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => static fn( $v ): bool => is_string( $v ) && strlen( $v ) <= 64,
					],
					'lang'  => [
						'type'              => 'string',
						'validate_callback' => static fn( $v ): bool => is_string( $v ) && 1 === preg_match( '/^[a-z]{2,3}$/', $v ),
					],
				],
			]
		);
	}

	public function route_wishlist(): void {
		if ( ! Module::active() ) {
			return;
		}
		register_rest_route(
			self::NAMESPACE,
			self::WISHLIST,
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'wishlist_get' ],
					'permission_callback' => [ $this, 'wishlist_permission' ],
				],
				[
					'methods'             => 'PATCH',
					'callback'            => [ $this, 'wishlist_patch' ],
					'permission_callback' => [ $this, 'wishlist_permission' ],
				],
			]
		);
	}

	/**
	 * Offer: form token check (403 when missing / forged; decided on the posted values only).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function offer_permission( \WP_REST_Request $request ) {
		$id    = absint( $request->get_param( 'order' ) );
		$key   = (string) $request->get_param( 'key' );
		$nonce = $request->get_param( 'nonce' );
		if ( Config::check_token( 'offer|' . $id . '|' . substr( hash( 'sha256', sanitize_text_field( $key ) ), 0, 16 ), $nonce ) ) {
			return true;
		}
		return new \WP_Error( 'rest_forbidden', 'Forbidden.', [ 'status' => 403 ] );
	}

	/**
	 * Offer submit.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function offer( \WP_REST_Request $request ): \WP_REST_Response {
		Offer::submit( $request->get_param( 'order' ), (string) $request->get_param( 'key' ), $request->get_param( 'nonce' ) );
		$switched = Lang::switch_to( Lang::valid( $request->get_param( 'lang' ) ) ); // Page language sent by the client (whitelisted).
		$text     = ClaimRequest::text();
		if ( $switched ) {
			restore_previous_locale();
		}
		return new \WP_REST_Response(
			[
				'ok'      => true,
				'message' => $text,
			],
			200
		);
	}

	/**
	 * Wishlist: signed-in user other than the owner bot (`rest_forbidden` generic otherwise).
	 *
	 * @return true|\WP_Error
	 */
	public function wishlist_permission() {
		$user = wp_get_current_user();
		if ( ! $user instanceof \WP_User || (int) $user->ID <= 0 ) {
			return new \WP_Error( 'rest_forbidden', 'Forbidden.', [ 'status' => 401 ] );
		}
		if ( OwnerBotRole::is_bot( $user ) || ! user_can( $user, 'read' ) ) {
			return new \WP_Error( 'rest_forbidden', 'Forbidden.', [ 'status' => 403 ] );
		}
		return true;
	}

	/**
	 * GET: the session user's list.
	 */
	public function wishlist_get(): \WP_REST_Response {
		$items = Wishlist::get( get_current_user_id() );
		return new \WP_REST_Response(
			[
				'items' => $items,
				'count' => count( $items ),
			]
		);
	}

	/**
	 * PATCH: add / remove for the session user.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function wishlist_patch( \WP_REST_Request $request ) {
		if ( strlen( (string) $request->get_body() ) > self::MAX_BODY ) {
			return new \WP_Error( 'vx_too_large', 'Request too large.', [ 'status' => 413 ] );
		}
		$user_id = get_current_user_id();
		$hit     = RateLimiter::hit( 'acct_wl_user', Store::subject( 'u:' . $user_id ), Config::get( 'wishlist_limit' ), Config::get( 'wishlist_window' ) );
		if ( ! $hit['allowed'] ) {
			$response = new \WP_REST_Response(
				[
					'code'    => 'vx_rate_limited',
					'message' => 'Too many requests.',
					'data'    => [ 'status' => 429 ],
				],
				429
			);
			$response->header( 'Retry-After', (string) max( 1, (int) $hit['retry_after'] ) );
			return $response;
		}
		$json   = $request->get_json_params();
		$params = is_array( $json ) ? $json : $request->get_body_params();
		$add    = $params['add'] ?? [];
		$remove = $params['remove'] ?? [];
		if ( ! is_array( $add ) || ! is_array( $remove ) || count( $add ) > self::MAX_OPS || count( $remove ) > self::MAX_OPS ) {
			return new \WP_Error( 'vx_bad_request', 'Invalid request.', [ 'status' => 400 ] );
		}
		$ids = [];
		foreach ( $remove as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$ids[] = (int) $id;
			}
		}
		$result = Wishlist::patch( $user_id, $ids, array_values( $add ) );
		if ( null === $result ) {
			return new \WP_Error( 'vx_busy', 'Try again.', [ 'status' => 409 ] );
		}
		return new \WP_REST_Response( $result );
	}

	/**
	 * Headers of both routes on every status.
	 *
	 * @param mixed $response Response.
	 * @param mixed $server   Server.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function headers( $response, $server = null, $request = null ) {
		unset( $server );
		if ( ! $response instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request ) {
			return $response;
		}
		$route = '/' . ltrim( strtolower( (string) $request->get_route() ), '/' );
		if ( ! in_array( $route, [ '/' . self::NAMESPACE . self::OFFER, '/' . self::NAMESPACE . self::WISHLIST ], true ) ) {
			return $response;
		}
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		$response->header( 'X-Robots-Tag', 'noindex' );
		return $response;
	}
}
