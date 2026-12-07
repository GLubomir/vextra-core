<?php
/**
 * Protovar HTTP client (ADR-009 section 2): Bearer key from the wp-config constant, runtime User-Agent, 20 s timeout,
 * min 1 s between requests, retry 429 / 5xx / transport errors (2 s, 8 s, 30 s, Retry-After honoured, capped 60 s),
 * circuit breaker (Breaker), every attempt logged (EventLog, no bodies), every error text redacted.
 *
 * `POST /orders` without dry_run is impossible in this class until TASK-074 (`create_order( ..., false )` = vx_pv_live_disabled).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;

final class Client {

	public const BASE               = 'https://drop.protovar.com.ua/api/v1/';
	public const PRODUCTS_TRANSIENT = 'vx_core_pv_products';
	public const PRODUCTS_TTL       = 600;

	private const LAST_REQUEST = 'vx_core_pv_last_req';
	private const WAITS        = [ 2, 8, 30 ];
	private const MAX_WAIT     = 60;
	private const TIMEOUT      = 20;

	/**
	 * Sleeper (float seconds).
	 *
	 * @var callable
	 */
	private $sleeper;

	/**
	 * Clock (float seconds).
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Breaker.
	 *
	 * @var Breaker
	 */
	private Breaker $breaker;

	/**
	 * Constructor.
	 *
	 * @param callable|null $sleeper Receives float seconds (default usleep). Injected by the check scripts.
	 * @param callable|null $clock   Returns float seconds (default microtime(true)).
	 * @param Breaker|null  $breaker Breaker.
	 */
	public function __construct( ?callable $sleeper = null, ?callable $clock = null, ?Breaker $breaker = null ) {
		$this->sleeper = $sleeper ?? static function ( float $seconds ): void {
			usleep( (int) round( $seconds * 1000000 ) );
		};
		$this->clock   = $clock ?? static fn(): float => microtime( true );
		$this->breaker = $breaker ?? new Breaker();
	}

	public function breaker(): Breaker {
		return $this->breaker;
	}

	public function is_configured(): bool {
		return '' !== Protovar::setting( 'API_KEY' );
	}

	/**
	 * `Vextra/<version> (+<host>)`, built at runtime.
	 */
	public static function user_agent(): string {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		return 'Vextra/' . ( defined( 'VEXTRA_CORE_VERSION' ) ? VEXTRA_CORE_VERSION : '0' ) . ' (+' . $host . ')';
	}

	/**
	 * GET /me.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function me(): array|\WP_Error {
		return $this->request( 'GET', 'me' );
	}

	/**
	 * GET /balance.
	 *
	 * @return array<string,mixed>|\WP_Error
	 */
	public function balance(): array|\WP_Error {
		return $this->request( 'GET', 'balance' );
	}

	/**
	 * GET /products?compact=1, cached 10 minutes (a failure is never cached).
	 *
	 * @param bool $force Skip the cache.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	public function products_compact( bool $force = false ): array|\WP_Error {
		if ( ! $force ) {
			$cached = get_transient( self::PRODUCTS_TRANSIENT );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$res = $this->request( 'GET', 'products?compact=1' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$items = $res['items'] ?? null;
		if ( ! is_array( $items ) ) {
			return new \WP_Error( 'vx_pv_bad_response', 'Відповідь Protovar без списку товарів.' );
		}
		$items = array_values( $items );
		set_transient( self::PRODUCTS_TRANSIENT, $items, self::PRODUCTS_TTL );
		return $items;
	}

	/**
	 * POST /orders. Live sending is disabled until TASK-074: only `$dry_run = true` reaches the network.
	 *
	 * @param array<string,mixed> $payload Order payload.
	 * @param bool                $dry_run Must be true.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function create_order( array $payload, bool $dry_run ): array|\WP_Error {
		if ( ! $dry_run ) {
			return new \WP_Error( 'vx_pv_live_disabled', 'Реальне відправлення замовлень вимкнене (TASK-074).' );
		}
		return $this->request( 'POST', 'orders?dry_run=1', $payload );
	}

	/**
	 * Stub (TASK-074).
	 *
	 * @param string $id Partner order id.
	 * @return \WP_Error
	 */
	public function cancel_order( string $id ): \WP_Error {
		unset( $id );
		return new \WP_Error( 'vx_pv_not_implemented', 'З\'явиться в TASK-074.' );
	}

	/**
	 * Stub (TASK-074).
	 *
	 * @param string $id Partner order id.
	 * @return \WP_Error
	 */
	public function get_order( string $id ): \WP_Error {
		unset( $id );
		return new \WP_Error( 'vx_pv_not_implemented', 'З\'явиться в TASK-074.' );
	}

	/**
	 * One API call with throttle, retry, breaker and logging.
	 *
	 * @param string                   $method GET|POST.
	 * @param string                   $path   Path relative to BASE (may carry a query).
	 * @param array<string,mixed>|null $body   JSON body.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function request( string $method, string $path, ?array $body = null ): array|\WP_Error {
		$key = Protovar::setting( 'API_KEY' );
		if ( '' === $key ) {
			return new \WP_Error( 'vx_pv_not_configured', 'Ключ API Protovar не задано.' );
		}
		if ( $this->breaker->is_open() ) {
			return new \WP_Error( 'vx_pv_circuit_open', 'Виклики до Protovar призупинено (circuit breaker).' );
		}

		$endpoint = '/' . ltrim( (string) strtok( $path, '?' ), '/' );
		$is_order = 0 === strpos( $endpoint, '/orders' );
		$args     = [
			'method'      => $method,
			'timeout'     => self::TIMEOUT,
			'redirection' => 0,
			'user-agent'  => self::user_agent(),
			'headers'     => [
				'Authorization' => 'Bearer ' . $key,
				'Accept'        => 'application/json',
			],
		];
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$url = self::BASE . ltrim( $path, '/' );

		$attempt = 0;
		while ( true ) {
			++$attempt;
			$this->throttle();
			$t0  = (float) ( $this->clock )();
			$res = wp_remote_request( $url, $args );
			$this->mark_request();
			$ms = (int) round( ( (float) ( $this->clock )() - $t0 ) * 1000 );

			$retry_after = 0;
			$text        = '';
			if ( is_wp_error( $res ) ) {
				$status = 0;
				$text   = $res->get_error_message();
				$data   = null;
			} else {
				$status      = (int) wp_remote_retrieve_response_code( $res );
				$raw         = (string) wp_remote_retrieve_body( $res );
				$data        = json_decode( $raw, true );
				$retry_after = $this->retry_after( (string) wp_remote_retrieve_header( $res, 'retry-after' ) );
				if ( $status >= 400 || ( is_array( $data ) && false === ( $data['ok'] ?? true ) ) ) {
					$text = $this->error_text( $data, $raw, $status );
				}
			}

			$retryable = 0 === $status || 429 === $status || $status >= 500;
			$will      = $retryable && $attempt <= count( self::WAITS );
			$success   = $status >= 200 && $status < 300;
			$level     = $success && '' === $text ? 'info' : ( $will ? 'warning' : ( $success || ( $status >= 400 && $status < 500 && ! in_array( $status, [ 401, 403, 429 ], true ) ) ? 'warning' : 'error' ) );

			$ctx = [
				'endpoint' => $endpoint,
				'method'   => $method,
				'attempt'  => $attempt,
			];
			if ( $is_order && false !== strpos( $path, 'dry_run' ) ) {
				$ctx['dry_run'] = true;
			}
			$msg = $method . ' ' . $endpoint . ' → ' . ( 0 === $status ? 'transport' : $status );
			if ( '' !== $text ) {
				$msg .= ': ' . mb_substr( (string) Redactor::clean( $text ), 0, 200 );
			}
			if ( 403 === $status ) {
				$msg .= ' | перевірте User-Agent / ключ';
			}
			EventLog::add( $level, 'api', $msg, $ctx, $status > 0 ? $status : null, $ms );

			if ( ! $will ) {
				break;
			}
			$wait = (float) min( self::MAX_WAIT, max( $retry_after, self::WAITS[ $attempt - 1 ] ) );
			( $this->sleeper )( $wait );
		}

		return $this->finish( $res, $status, $data, $text );
	}

	/**
	 * Map the final attempt to a result + breaker bookkeeping.
	 *
	 * @param mixed  $res    Raw response / WP_Error.
	 * @param int    $status HTTP status (0 = transport).
	 * @param mixed  $data   Decoded JSON.
	 * @param string $text  Error text (already raw, redacted below).
	 * @return array<string,mixed>|\WP_Error
	 */
	private function finish( mixed $res, int $status, mixed $data, string $text ): array|\WP_Error {
		$clean = (string) Redactor::clean( $text );

		if ( 403 === $status ) {
			$this->breaker->failure();
			return new \WP_Error( 'vx_pv_forbidden', 'Protovar відхилив запит (403): перевірте User-Agent / ключ.', [ 'status' => 403 ] );
		}
		if ( 401 === $status ) {
			$this->breaker->failure();
			return new \WP_Error( 'vx_pv_unauthorized', 'Protovar: невірний ключ API (401).', [ 'status' => 401 ] );
		}
		if ( 0 === $status || 429 === $status || $status >= 500 ) {
			$this->breaker->failure();
			return new \WP_Error( 'vx_pv_http', 'Protovar недоступний' . ( '' !== $clean ? ': ' . mb_substr( $clean, 0, 200 ) : '.' ), [ 'status' => $status ] );
		}
		if ( $status >= 400 ) {
			$this->breaker->success(); // The host answered: not an outage.
			return new \WP_Error( 'vx_pv_api', '' !== $clean ? mb_substr( $clean, 0, 200 ) : 'Помилка API (' . $status . ').', [ 'status' => $status ] );
		}
		unset( $res );
		if ( ! is_array( $data ) ) {
			$this->breaker->failure();
			return new \WP_Error( 'vx_pv_bad_response', 'Protovar повернув не JSON.', [ 'status' => $status ] );
		}
		$this->breaker->success();
		if ( false === ( $data['ok'] ?? true ) ) {
			return new \WP_Error( 'vx_pv_api', '' !== $clean ? mb_substr( $clean, 0, 200 ) : 'Помилка API.', [ 'status' => $status ] );
		}
		return $data;
	}

	/**
	 * Error text from `{"ok":false,"error":..}` or the status line.
	 *
	 * @param mixed  $data   Decoded body.
	 * @param string $raw    Raw body.
	 * @param int    $status HTTP status.
	 */
	private function error_text( mixed $data, string $raw, int $status ): string {
		if ( is_array( $data ) && isset( $data['error'] ) ) {
			return is_string( $data['error'] ) ? $data['error'] : (string) wp_json_encode( $data['error'], JSON_UNESCAPED_UNICODE );
		}
		$plain = trim( wp_strip_all_tags( $raw ) );
		return $status >= 400 ? 'HTTP ' . $status . ( '' !== $plain ? ' ' . mb_substr( $plain, 0, 120 ) : '' ) : 'bad response';
	}

	/**
	 * Retry-After header: seconds or HTTP-date. 0 when absent / invalid.
	 *
	 * @param string $header Raw header.
	 */
	private function retry_after( string $header ): int {
		$header = trim( $header );
		if ( '' === $header ) {
			return 0;
		}
		if ( ctype_digit( $header ) ) {
			return (int) $header;
		}
		$ts = strtotime( $header );
		return false === $ts ? 0 : max( 0, $ts - time() );
	}

	/**
	 * Keep >= 1 s between two requests (last timestamp in a transient: best effort across requests).
	 */
	private function throttle(): void {
		$last = (float) get_transient( self::LAST_REQUEST );
		if ( $last <= 0 ) {
			return;
		}
		$gap = min( 1.0, 1.0 - ( (float) ( $this->clock )() - $last ) );
		if ( $gap > 0 ) {
			( $this->sleeper )( $gap );
		}
	}

	private function mark_request(): void {
		set_transient( self::LAST_REQUEST, (float) ( $this->clock )(), 10 );
	}
}
