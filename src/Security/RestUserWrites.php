<?php
/**
 * Core REST user writes cannot change credentials for non-staff (SEC-104).
 *
 * The verified my-account flows (Account\Passwords, Account\EmailChange) are the only way a customer changes e-mail or password.
 * Core's `POST|PUT|PATCH /wp/v2/users/me` (and `/users/<own id>`) would bypass them: the controller allows a user holding only
 * `read` to set `email` and `password` for themselves. This service closes that path for everybody without `edit_users`
 * (admin and shop manager keep full behaviour; the owner bot has its own rule in OwnerBotRole and is skipped here, so its text stays).
 *
 * - `rest_request_before_callbacks` (priority 9, before the bot rule): users controller + write method + a credential param
 *   (`email`, `password`, `username`, `slug`, `roles`) = 403 `rest_cannot_edit`, generic text (no field named, so no e-mail oracle).
 *   `/batch/v1` sub-requests are dispatched individually and pass the same filter. Other fields (name, meta, description) stay open.
 * - `wp_pre_insert_user_data` (priority 98): during a REST request, a non-staff user updating their own row keeps the stored
 *   `user_pass` / `user_email` whatever code path got there. Web flows (my-account form, e-mail confirmation, reset, claim), WP-CLI
 *   and wp-admin are not REST requests and are unaffected.
 * Lives in Security (not Account) so the rule holds when the Account module is off (`VX_ACCOUNT_DISABLED`).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Security;

use Vextra\Core\Guard\Failsafe;

final class RestUserWrites {

	/**
	 * Request params a non-staff user may never send to the users controller.
	 */
	private const PARAMS = [ 'email', 'password', 'username', 'slug', 'roles' ];

	public function register(): void {
		add_filter( 'rest_request_before_callbacks', [ $this, 'refuse' ], 9, 3 );
		add_filter( 'wp_pre_insert_user_data', [ $this, 'keep_credentials' ], 98, 3 );
	}

	/**
	 * `rest_request_before_callbacks`: refuse a credential-bearing user write from a non-staff user.
	 *
	 * @param mixed $response Response so far (null before the callback).
	 * @param mixed $handler  Matched route handler.
	 * @param mixed $request  WP_REST_Request.
	 * @return mixed
	 */
	public function refuse( $response, $handler = null, $request = null ) {
		if ( null !== $response || ! $request instanceof \WP_REST_Request || ! in_array( $request->get_method(), [ 'POST', 'PUT', 'PATCH' ], true ) ) {
			return $response;
		}
		return Failsafe::run(
			'rest-user-writes',
			function () use ( $response, $handler, $request ) {
				if ( ! $this->restricted( wp_get_current_user() ) ) {
					return $response;
				}
				// REST routing is case-insensitive (SEC-050): decide on the resolved handler and on the normalised route.
				$callback = is_array( $handler ) && isset( $handler['callback'] ) ? $handler['callback'] : null;
				$route    = strtolower( (string) preg_replace( '#/+#', '/', rawurldecode( $request->get_route() ) ) );
				$users    = ( is_array( $callback ) && isset( $callback[0] ) && $callback[0] instanceof \WP_REST_Users_Controller ) || 1 === preg_match( '#^/wp/v2/users(?:/|$)#', $route );
				if ( ! $users ) {
					return $response;
				}
				foreach ( self::PARAMS as $param ) {
					if ( $request->has_param( $param ) ) {
						return new \WP_Error( 'rest_cannot_edit', __( 'Ця дія недоступна.', 'vextra-core' ), [ 'status' => 403 ] );
					}
				}
				return $response;
			},
			$response
		);
	}

	/**
	 * `wp_pre_insert_user_data`: REST self-update by a non-staff user keeps the stored hash and address.
	 *
	 * @param mixed $data    Row about to be written.
	 * @param mixed $update  True for an update.
	 * @param mixed $user_id User id (null for an insert).
	 * @return mixed
	 */
	public function keep_credentials( $data, $update = false, $user_id = null ) {
		if ( ! is_array( $data ) || ! $update || ! is_numeric( $user_id ) || ! is_user_logged_in() || get_current_user_id() !== (int) $user_id || ! wp_is_rest_endpoint() ) {
			return $data;
		}
		return Failsafe::run(
			'rest-user-writes-data',
			function () use ( $data, $user_id ) {
				if ( ! $this->restricted( wp_get_current_user() ) ) {
					return $data;
				}
				$stored = get_userdata( (int) $user_id );
				if ( $stored instanceof \WP_User ) {
					$data['user_pass']  = $stored->user_pass;
					$data['user_email'] = $stored->user_email;
				}
				return $data;
			},
			$data
		);
	}

	/**
	 * Signed in, not staff (`edit_users`), not the owner bot (own rule, own message).
	 *
	 * @param \WP_User $user Current user.
	 */
	private function restricted( \WP_User $user ): bool {
		return $user->exists() && ! user_can( $user, 'edit_users' ) && ! OwnerBotRole::is_bot( $user );
	}
}
