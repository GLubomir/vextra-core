<?php
/**
 * Public REST of the Leads module (TASK-080a). Contract (frozen, TASK-080c builds on it):
 *
 * - `GET  vextra/v1/leads/config`      -> 200 `{ token, turnstile: null | { site, lang } }`. No cookie, no session, no DB write.
 * - `POST vextra/v1/leads/quick-order` JSON `{ product_id, variation_id?, qty?, name, phone, token, turnstile?, vx_company_site, lang? }`
 * - `POST vextra/v1/leads/callback`    JSON `{ name, phone, token, turnstile?, vx_company_site, lang?, source, product_id? }`
 *
 * Success is `200 { ok: true }` and nothing else (also for honeypot / phone bucket / dedupe: nothing is created, the caller gets no signal).
 * Errors: `{ code, field }` with 422 (`invalid_name|invalid_phone|invalid_product|variation_required|invalid_variation|out_of_stock|invalid_qty|invalid_source`),
 * 403 (`bad_token|bad_turnstile`), 413 (`too_large`), 429 (`rate_limited` + Retry-After), 503 (`unavailable`). Messages are not localised here (the theme maps codes).
 * Every answer of these routes: `Cache-Control: private, no-store`, `X-Robots-Tag: noindex`. Response bodies never echo input.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads;

use Vextra\Core\Checkout\Phone;
use Vextra\Core\Guard\ClientIp;
use Vextra\Core\Guard\RateLimiter;
use Vextra\Core\Guard\Responder;
use Vextra\Core\Integrations\Turnstile\Turnstile;
use Vextra\Core\Plugin;
use Vextra\Core\Support\Log;

final class Rest {

	public const NAMESPACE = 'vextra/v1';
	public const CONFIG    = '/leads/config';
	public const QUICK     = '/leads/quick-order';
	public const CALLBACK  = '/leads/callback';
	public const SOURCES   = [ 'header', 'pdp', 'footer' ];

	public function register(): void {
		add_action( 'rest_api_init', [ $this, 'routes' ] );
		add_filter( 'rest_pre_dispatch', [ $this, 'pre_dispatch' ], 5, 3 );
		add_filter( 'rest_post_dispatch', [ $this, 'headers' ], 999, 3 );
		add_filter( 'rest_pre_serve_request', [ $this, 'no_cors' ], 99, 4 );
	}

	/**
	 * SEC-144: same-origin only. WP core reflects any `Origin` into `Access-Control-Allow-Origin` (priority 10); drop it on our routes.
	 *
	 * @param mixed $served  Served flag.
	 * @param mixed $result  Result.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function no_cors( $served, $result = null, $request = null ) {
		unset( $result );
		if ( $request instanceof \WP_REST_Request && in_array( $this->route( $request ), [ self::CONFIG, self::QUICK, self::CALLBACK ], true ) && ! headers_sent() ) {
			foreach ( [ 'Access-Control-Allow-Origin', 'Access-Control-Allow-Credentials', 'Access-Control-Allow-Methods', 'Access-Control-Allow-Headers' ] as $h ) {
				header_remove( $h );
			}
			header( 'Vary: Origin', false );
		}
		return $served;
	}

	public function routes(): void {
		register_rest_route(
			self::NAMESPACE,
			self::CONFIG,
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ $this, 'config' ],
				// Public by design: guests get a stateless time token; it grants nothing (limits + Turnstile + honeypot protect the writes).
				'permission_callback' => '__return_true',
			]
		);
		$args = [];
		foreach ( [ 'product_id', 'variation_id', 'qty', 'name', 'phone', 'token', 'turnstile', Config::HONEYPOT, 'lang', 'source' ] as $key ) {
			$args[ $key ] = [ 'sanitize_callback' => [ self::class, 'scalar' ] ];
		}
		foreach ( [
			self::QUICK    => 'quick',
			self::CALLBACK => 'callback',
		] as $route => $method ) {
			register_rest_route(
				self::NAMESPACE,
				$route,
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ $this, $method ],
					// Public by design (guest buyers); see Abuse for the layers that replace a capability check.
					'permission_callback' => '__return_true',
					'args'                => $args,
				]
			);
		}
	}

	/**
	 * Sanitize callback: scalars pass (strings capped), arrays / objects become an empty string.
	 *
	 * @param mixed $value Raw value.
	 * @return int|string
	 */
	public static function scalar( $value ) {
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			return substr( $value, 0, 2200 );
		}
		return '';
	}

	/**
	 * Body size cap (413) before anything is parsed further.
	 *
	 * @param mixed $result  Pre-dispatch result.
	 * @param mixed $server  Server.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function pre_dispatch( $result, $server = null, $request = null ) {
		unset( $server );
		if ( null !== $result || ! $request instanceof \WP_REST_Request || 'POST' !== strtoupper( $request->get_method() ) ) {
			return $result;
		}
		if ( ! in_array( $this->route( $request ), [ self::QUICK, self::CALLBACK ], true ) ) {
			return $result;
		}
		if ( strlen( (string) $request->get_body() ) > max( 256, Config::get( 'max_body' ) ) ) {
			return self::error( 413, 'too_large' );
		}
		return $result;
	}

	/**
	 * Headers of our routes on every status.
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
		if ( ! in_array( $this->route( $request ), [ self::CONFIG, self::QUICK, self::CALLBACK ], true ) ) {
			return $response;
		}
		$response->header( 'Cache-Control', 'private, no-store, max-age=0' );
		$response->header( 'X-Robots-Tag', 'noindex' );
		return $response;
	}

	/**
	 * Route without the namespace prefix, lower case.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	private function route( \WP_REST_Request $request ): string {
		$route  = '/' . ltrim( strtolower( (string) $request->get_route() ), '/' );
		$prefix = '/' . self::NAMESPACE;
		return str_starts_with( $route, $prefix ) ? substr( $route, strlen( $prefix ) ) : '';
	}

	/**
	 * `{ ok: true }`.
	 */
	public static function ok(): \WP_REST_Response {
		return new \WP_REST_Response( [ 'ok' => true ], 200 );
	}

	/**
	 * `{ code, field }` error.
	 *
	 * @param int         $status      HTTP status.
	 * @param string      $code        Machine code.
	 * @param string|null $field       Field name or null.
	 * @param int         $retry_after Seconds (429 only).
	 */
	public static function error( int $status, string $code, ?string $field = null, int $retry_after = 0 ): \WP_REST_Response {
		$response = new \WP_REST_Response(
			[
				'code'  => $code,
				'field' => $field,
			],
			$status
		);
		if ( $retry_after > 0 ) {
			$response->header( 'Retry-After', (string) max( 1, $retry_after ) );
		}
		return $response;
	}

	/**
	 * GET config.
	 */
	public function config(): \WP_REST_Response {
		if ( ! Module::active() || ! Config::switched_on() ) { // SEC-145: no token, no limiter row while off.
			return self::error( 503, 'unavailable' );
		}
		$hit = RateLimiter::hit( 'leads_cfg', ClientIp::get(), Config::get( 'cfg_limit' ), Config::get( 'cfg_window' ) );
		if ( ! $hit['allowed'] ) {
			return self::error( 429, 'rate_limited', null, $hit['retry_after'] );
		}
		$turnstile = null;
		$ts        = Plugin::instance()->integration( 'turnstile' );
		if ( $ts instanceof Turnstile && $ts->is_available() && '' !== $ts->site_key() ) {
			$turnstile = [
				'site' => $ts->site_key(),
				'lang' => $ts->widget_language(),
			];
		}
		return new \WP_REST_Response(
			[
				'token'     => Token::issue(),
				'turnstile' => $turnstile,
			],
			200
		);
	}

	/**
	 * Common input: JSON body (fallback form body), strings only.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string,mixed>
	 */
	private function input( \WP_REST_Request $request ): array {
		$json = $request->get_json_params();
		$in   = is_array( $json ) ? $json : $request->get_body_params();
		$out  = [];
		foreach ( [ 'product_id', 'variation_id', 'qty', 'name', 'phone', 'token', 'turnstile', Config::HONEYPOT, 'lang', 'source' ] as $key ) {
			if ( array_key_exists( $key, $in ) ) {
				$out[ $key ] = self::scalar( $in[ $key ] );
			}
		}
		return $out;
	}

	/**
	 * Name: Unicode letters + space + - ' ` ’ . (no digits, tags, URLs). One word is fine. Null = invalid.
	 *
	 * @param mixed $raw Raw name.
	 */
	public static function clean_name( $raw ): ?string {
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$name = trim( (string) preg_replace( '/\s+/u', ' ', $raw ) );
		$len  = mb_strlen( $name, 'UTF-8' );
		if ( $len < 2 || $len > 60 || 1 !== preg_match( '/^\p{L}[\p{L}\p{M} \-\'`’.]*$/u', $name ) ) {
			return null;
		}
		return sanitize_text_field( $name );
	}

	/**
	 * Shared front: kill switch, gate, name, phone.
	 *
	 * @param string           $kind    `quick` | `callback`.
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|array{name:string,phone:string,lang:string,in:array<string,mixed>}
	 */
	private function front( string $kind, \WP_REST_Request $request ) {
		if ( ! Module::active() || ! Config::switched_on() ) {
			return self::error( 503, 'unavailable' );
		}
		$in   = $this->input( $request );
		$gate = Abuse::gate( $kind, (string) ( $in[ Config::HONEYPOT ] ?? '' ), (string) ( $in['token'] ?? '' ), (string) ( $in['turnstile'] ?? '' ) );
		if ( null !== $gate ) {
			return $gate;
		}
		$name = self::clean_name( $in['name'] ?? null );
		if ( null === $name ) {
			return self::error( 422, 'invalid_name', 'name' );
		}
		$phone = is_string( $in['phone'] ?? null ) ? Phone::normalise( $in['phone'] ) : null;
		if ( null === $phone ) {
			return self::error( 422, 'invalid_phone', 'phone' );
		}
		$lang = isset( $in['lang'] ) && 'ru' === $in['lang'] ? 'ru' : 'uk';
		return [
			'name'  => $name,
			'phone' => $phone,
			'lang'  => $lang,
			'in'    => $in,
		];
	}

	/**
	 * POST quick-order.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function quick( \WP_REST_Request $request ): \WP_REST_Response {
		$front = $this->front( 'quick', $request );
		if ( $front instanceof \WP_REST_Response ) {
			return $front;
		}
		$in  = $front['in'];
		$pid = is_int( $in['product_id'] ?? null ) ? $in['product_id'] : ( is_string( $in['product_id'] ?? null ) && ctype_digit( $in['product_id'] ) ? (int) $in['product_id'] : 0 );
		$vid = is_int( $in['variation_id'] ?? null ) ? $in['variation_id'] : ( is_string( $in['variation_id'] ?? null ) && ctype_digit( $in['variation_id'] ) ? (int) $in['variation_id'] : 0 );

		$resolved = QuickOrder::resolve( max( 0, $pid ), max( 0, $vid ), $in['qty'] ?? 1 );
		if ( isset( $resolved['error'] ) ) {
			return self::error( 422, $resolved['error'], $resolved['field'] );
		}
		$stop = Abuse::throttle( 'quick', $front['phone'], $pid . '|' . max( 0, $vid ) . '|' . $resolved['qty'] );
		if ( null !== $stop ) {
			return $stop;
		}
		$id = QuickOrder::create( $resolved['line'], $resolved['parent'], $resolved['qty'], $front['name'], $front['phone'], $front['lang'] );
		if ( $id <= 0 ) {
			Responder::log( 'create-failed', 'leads-quick', 'leads' );
			return self::error( 503, 'unavailable' );
		}
		do_action( Notifier::ACTION, 'quick_order', $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- our own namespaced hook.
		return self::ok();
	}

	/**
	 * POST callback.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function callback( \WP_REST_Request $request ): \WP_REST_Response {
		$front = $this->front( 'callback', $request );
		if ( $front instanceof \WP_REST_Response ) {
			return $front;
		}
		$in     = $front['in'];
		$source = $in['source'] ?? '';
		if ( ! is_string( $source ) || ! in_array( $source, self::SOURCES, true ) ) {
			return self::error( 422, 'invalid_source', null );
		}
		$stop = Abuse::throttle( 'callback', $front['phone'] );
		if ( null !== $stop ) {
			return $stop;
		}

		$pid  = is_int( $in['product_id'] ?? null ) ? $in['product_id'] : ( is_string( $in['product_id'] ?? null ) && ctype_digit( $in['product_id'] ) ? (int) $in['product_id'] : 0 );
		$page = '';
		if ( $pid > 0 && 'product' === get_post_type( $pid ) && 'publish' === get_post_status( $pid ) ) {
			$page = (string) get_permalink( $pid );
		} else {
			$pid = 0; // Invalid / unpublished context is dropped silently.
		}
		$id = Callbacks::create(
			[
				'name'       => $front['name'],
				'phone'      => $front['phone'],
				'product_id' => $pid,
				'source'     => $source,
				'lang'       => $front['lang'],
				'page_url'   => $page,
			]
		);
		if ( $id <= 0 ) {
			Log::warning( 'Callback insert failed', [], 'leads' );
			return self::error( 503, 'unavailable' );
		}
		do_action( Notifier::ACTION, 'callback', $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- our own namespaced hook.
		return self::ok();
	}
}
