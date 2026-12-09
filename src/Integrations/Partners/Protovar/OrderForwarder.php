<?php
/**
 * Forward a Woo order to Protovar (TASK-074, ADR-009 section 8).
 *
 * `woocommerce_order_status_processing` -> Action Scheduler `protovar_forward_order` (group `vextra-protovar`, args `[order_id]`, unique);
 * never in the checkout request. Handler: mode gate (off = nothing) -> per-order MySQL lock -> idempotency (partner id / dry_run already
 * stored = skip) -> COD + Protovar-only check (non-partner orders ignored silently, mixed = attention) -> payload + pre-flight on the
 * cached compact list -> `Client::create_order( $payload, mode !== live )`. Transient API errors retry via AS (5, 15, 45 min) then
 * attention; validation errors -> attention at once. Nothing is sent on any failure.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Partners\Protovar\Emails\AttentionEmail;

final class OrderForwarder {

	public const HOOK  = 'protovar_forward_order';
	public const GROUP = EventLog::GROUP;

	/**
	 * Retry delays (seconds) after attempt 1, 2, 3.
	 */
	private const BACKOFF   = [ 300, 900, 2700 ];
	private const RETRYABLE = [ 'vx_pv_http', 'vx_pv_circuit_open', 'vx_pv_bad_response' ];

	/**
	 * Client.
	 *
	 * @var Client
	 */
	private Client $client;

	public function __construct( ?Client $client = null ) {
		$this->client = $client ?? new Client();
	}

	public function register(): void {
		add_action( 'woocommerce_order_status_processing', [ $this, 'on_processing' ], 20, 1 );
		add_action( self::HOOK, [ $this, 'handle' ], 10, 2 );
	}

	/**
	 * Status -> processing: queue the job (cheap; no HTTP here).
	 *
	 * @param mixed $order_id Order id.
	 */
	public function on_processing( $order_id ): void {
		$order_id = absint( $order_id );
		if ( $order_id <= 0 || 'off' === Mode::get() ) {
			return;
		}
		self::enqueue( $order_id );
	}

	/**
	 * Queue the forward job once per order (AS `unique` = same hook + args + group not pending).
	 *
	 * @param int $order_id Order id.
	 */
	public static function enqueue( int $order_id ): bool {
		if ( ! function_exists( 'as_enqueue_async_action' ) || $order_id <= 0 ) {
			return false;
		}
		return (int) as_enqueue_async_action( self::HOOK, [ $order_id ], self::GROUP, true ) > 0;
	}

	/**
	 * AS handler.
	 *
	 * @param mixed $order_id Order id.
	 * @param mixed $attempt  1 = first run; 2..4 = retries.
	 * @return string Result code (for CLI / checks).
	 */
	public function handle( $order_id, $attempt = 1 ): string {
		$order_id = absint( $order_id );
		$attempt  = max( 1, absint( $attempt ) );
		$mode     = Mode::get();
		if ( 'off' === $mode ) {
			return 'off';
		}
		if ( ! $this->lock( $order_id ) ) {
			EventLog::add( 'info', 'order', 'Пересилання вже виконується (lock).', [ 'order' => $order_id ] );
			return 'locked';
		}
		try {
			return $this->run( $order_id, $attempt, $mode );
		} finally {
			$this->unlock( $order_id );
		}
	}

	/**
	 * Body of the handler (lock held).
	 *
	 * @param int    $order_id Order id.
	 * @param int    $attempt  Attempt.
	 * @param string $mode     dry_run|live.
	 */
	private function run( int $order_id, int $attempt, string $mode ): string {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || $order instanceof \WC_Order_Refund ) {
			return 'not_found';
		}
		if ( '' !== (string) $order->get_meta( StatusMapper::META_ORDER_ID, true ) || '' !== (string) $order->get_meta( StatusMapper::META_DRY_RUN_AT, true ) ) {
			EventLog::add( 'info', 'order', 'Замовлення вже передано — пропущено.', [ 'order' => $order_id ] );
			return 'already';
		}
		if ( 'cod' !== $order->get_payment_method() ) {
			return 'ignored';
		}

		$lines = OrderPayload::lines( $order );
		$pv    = array_values( array_filter( $lines, static fn( array $l ): bool => $l['partner_id'] > 0 && ! $l['missing'] ) );
		if ( array() === $pv && array() === array_filter( $lines, static fn( array $l ): bool => -1 === $l['partner_id'] ) ) {
			return 'ignored'; // Not a partner order: silently out of scope (a Protovar variation without offer id is NOT ignored, TASK-077).
		}

		$built   = OrderPayload::build( $order, $pv );
		$payload = $built['payload'];
		$reasons = $built['errors'];
		foreach ( $lines as $l ) {
			if ( $l['missing'] || $l['partner_id'] <= 0 ) {
				$reasons = array_merge( $reasons, PreFlight::check( [ $l ], [], 0 ) );
			}
		}
		$code = array() !== $reasons ? 'preflight' : '';
		// SEC-132: COD amount must equal the order total (net of refunds): any shipping / fee / rounding drift = attention, nothing sent.
		$total = (int) round( (float) $order->get_total() - (float) $order->get_total_refunded(), 0, PHP_ROUND_HALF_UP );
		if ( array() === $reasons && (int) $payload['cod_sum'] !== $total ) {
			$reasons[] = sprintf( 'сума накладеного платежу %d ₴ не дорівнює сумі замовлення %d ₴ (доставка / збори / округлення) [cod_total_mismatch]', (int) $payload['cod_sum'], $total );
			$code      = 'cod_total_mismatch';
		}
		if ( array() !== $reasons ) {
			delete_transient( Client::PRODUCTS_TRANSIENT );
			self::attention( $order, $reasons, 'preflight', $code );
			return 'attention';
		}

		$compact = $this->client->products_compact();
		if ( is_wp_error( $compact ) ) {
			return $this->retry_or_attention( $order, $attempt, 'каталог Protovar недоступний: ' . self::safe_text( $compact->get_error_message() ) );
		}
		$pv      = PreFlight::reelect( $pv, $compact ); // TASK-077: current winner of a variation's collapsed offers.
		$payload = OrderPayload::build( $order, $pv )['payload'];
		$reasons = PreFlight::check( $pv, $compact, (int) $payload['cod_sum'] );
		if ( array() !== $reasons ) {
			delete_transient( Client::PRODUCTS_TRANSIENT );
			self::attention( $order, $reasons, 'preflight' );
			return 'attention';
		}

		$dry = 'live' !== $mode;
		$res = $this->client->create_order( $payload, $dry );
		if ( is_wp_error( $res ) ) {
			if ( in_array( $res->get_error_code(), self::RETRYABLE, true ) ) {
				return $this->retry_or_attention( $order, $attempt, 'Protovar недоступний: ' . self::safe_text( $res->get_error_message() ) );
			}
			EventLog::add(
				'error',
				'order',
				'Protovar відхилив замовлення',
				[
					'order' => $order_id,
					'code'  => $res->get_error_code(),
				]
			);
			self::attention( $order, [ 'Protovar відхилив' . ( $dry ? ' (dry_run)' : '' ) . ': ' . self::safe_text( $res->get_error_message() ) ], 'send' );
			return 'attention';
		}

		return $dry ? $this->store_dry_run( $order, $payload, $res ) : $this->store_live_result( $order, $res );
	}

	/**
	 * Dry-run success: summary only (never a partner order id), status stays processing.
	 *
	 * @param \WC_Order           $order   Order.
	 * @param array<string,mixed> $payload Sent payload.
	 * @param array<string,mixed> $res     Response.
	 */
	public function store_dry_run( \WC_Order $order, array $payload, array $res ): string {
		$warn = [];
		foreach ( [ 'warnings', 'warning', 'check_note', 'message' ] as $k ) {
			if ( isset( $res[ $k ] ) ) {
				foreach ( (array) $res[ $k ] as $w ) {
					if ( is_scalar( $w ) && '' !== trim( (string) $w ) ) {
						$warn[] = mb_substr( self::safe_text( (string) $w ), 0, 200 );
					}
				}
			}
		}
		$summary = [
			'ok'               => true,
			'items'            => count( (array) $payload['items'] ),
			'cod_sum'          => (int) $payload['cod_sum'],
			'cod_sum_echo'     => isset( $res['cod_sum'] ) && is_numeric( $res['cod_sum'] ) ? (int) $res['cod_sum'] : null,
			'first_check'      => isset( $res['first_orders_check'] ) ? (bool) $res['first_orders_check'] : null,
			'partner_verified' => isset( $res['partner_verified'] ) ? (bool) $res['partner_verified'] : null,
			'warnings'         => array_slice( $warn, 0, 10 ),
			'response_keys'    => array_slice( array_map( 'sanitize_key', array_map( 'strval', array_keys( $res ) ) ), 0, 30 ),
		];
		$order->update_meta_data( StatusMapper::META_DRY_RUN, $summary );
		$order->update_meta_data( StatusMapper::META_STATUS, 'dry_run' );
		$order->update_meta_data( StatusMapper::META_DRY_RUN_AT, time() );
		$order->delete_meta_data( StatusMapper::META_ERROR );
		$order->add_order_note( esc_html( sprintf( 'Protovar dry_run OK: позицій %d, накладений платіж %d ₴. Реальне замовлення не створено.', $summary['items'], $summary['cod_sum'] ) ) );
		$order->save();
		EventLog::add(
			'info',
			'order',
			'dry_run OK',
			[
				'order'         => $order->get_id(),
				'items'         => $summary['items'],
				'cod_sum'       => $summary['cod_sum'],
				'response_keys' => $summary['response_keys'],
			]
		);
		return 'dry_run';
	}

	/**
	 * Live success: partner order id + status + first-check timestamp.
	 *
	 * @param \WC_Order           $order Order.
	 * @param array<string,mixed> $res   Response of `POST /orders`.
	 */
	public function store_live_result( \WC_Order $order, array $res ): string {
		$nested = isset( $res['order'] ) && is_array( $res['order'] ) ? $res['order'] : [];
		$pid    = '';
		foreach ( [ $res['order_id'] ?? null, $res['id'] ?? null, $nested['id'] ?? null, $nested['order_id'] ?? null ] as $cand ) {
			if ( is_scalar( $cand ) && '' !== Client::clean_id( (string) $cand ) ) {
				$pid = Client::clean_id( (string) $cand );
				break;
			}
		}
		$keys = array_slice( array_map( 'sanitize_key', array_map( 'strval', array_keys( $res ) ) ), 0, 30 );
		if ( '' === $pid ) {
			EventLog::add(
				'error',
				'order',
				'Protovar прийняв замовлення без id у відповіді',
				[
					'order'         => $order->get_id(),
					'response_keys' => $keys,
				]
			);
			self::attention( $order, [ 'Protovar не повернув номер замовлення — перевірте кабінет Protovar перед повторним відправленням.' ], 'send' );
			return 'attention';
		}
		$status = sanitize_key( (string) ( is_scalar( $res['status'] ?? null ) ? $res['status'] : ( is_scalar( $nested['status'] ?? null ) ? $nested['status'] : 'new' ) ) );
		$order->update_meta_data( StatusMapper::META_ORDER_ID, $pid );
		$order->update_meta_data( StatusMapper::META_STATUS, '' !== $status ? $status : 'new' );
		$order->update_meta_data( StatusMapper::META_FIRST_CHECK, time() );
		$order->delete_meta_data( StatusMapper::META_ERROR );
		$note = 'Protovar: замовлення створено, № ' . $pid . '.';
		if ( ! empty( $res['first_orders_check'] ) ) {
			$note .= ' Перевірка перших замовлень' . ( isset( $res['check_note'] ) && is_scalar( $res['check_note'] ) ? ': ' . mb_substr( self::safe_text( (string) $res['check_note'] ), 0, 200 ) : '' ) . '.';
		}
		$order->add_order_note( esc_html( $note ) );
		$order->save();
		EventLog::add(
			'info',
			'order',
			'Замовлення передано (live)',
			[
				'order'         => $order->get_id(),
				'partner_order' => $pid,
				'response_keys' => $keys,
			]
		);
		return 'live';
	}

	/**
	 * Schedule a retry (attempts 1..3) or give up with attention.
	 *
	 * @param \WC_Order $order   Order.
	 * @param int       $attempt Current attempt.
	 * @param string    $reason  UA reason.
	 */
	private function retry_or_attention( \WC_Order $order, int $attempt, string $reason ): string {
		if ( $attempt <= count( self::BACKOFF ) && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + self::BACKOFF[ $attempt - 1 ], self::HOOK, [ $order->get_id(), $attempt + 1 ], self::GROUP, true );
			EventLog::add(
				'warning',
				'order',
				'Protovar недоступний — повтор через ' . (int) ( self::BACKOFF[ $attempt - 1 ] / 60 ) . ' хв',
				[
					'order'   => $order->get_id(),
					'attempt' => $attempt,
				]
			);
			return 'retry';
		}
		self::attention( $order, [ $reason . ' (після ' . $attempt . ' спроб)' ], 'send' );
		return 'attention';
	}

	/**
	 * Move to `wc-vx-attention`: error meta, UA note, admin mail once per transition, EventLog.
	 *
	 * @param \WC_Order         $order   Order.
	 * @param array<int,string> $reasons UA reasons (no PII).
	 * @param string            $stage   preflight|send.
	 * @param string            $code    Reason code for the log (optional).
	 */
	public static function attention( \WC_Order $order, array $reasons, string $stage, string $code = '' ): void {
		$reasons = array_values( array_unique( array_map( static fn( $r ): string => self::safe_text( (string) $r ), $reasons ) ) );
		$was     = OrderStatuses::ATTENTION === $order->get_status();
		$note    = 'Protovar: замовлення НЕ передано. ' . implode( '; ', $reasons );
		$order->update_meta_data( StatusMapper::META_ERROR, mb_substr( implode( '; ', $reasons ), 0, 500 ) );
		if ( $was ) {
			$order->add_order_note( esc_html( $note ) );
			$order->save();
		} else {
			$order->update_status( OrderStatuses::ATTENTION, esc_html( $note ) );
			StatusMapper::send( AttentionEmail::ID, [ $order->get_id(), 'attention', $reasons ] );
		}
		EventLog::add(
			'preflight' === $stage ? 'warning' : 'error',
			'order',
			'preflight' === $stage ? 'Pre-flight не пройдено' : 'Помилка відправлення',
			[
				'order'   => $order->get_id(),
				'code'    => '' !== $code ? $code : $stage,
				'reasons' => array_slice( $reasons, 0, 10 ),
			]
		);
	}

	/**
	 * Redacted + PII-stripped short text (phones, e-mails removed).
	 *
	 * @param string $text Raw text.
	 */
	public static function safe_text( string $text ): string {
		$text = (string) Redactor::clean( wp_strip_all_tags( $text ) );
		$text = (string) preg_replace( '/[^\s@]+@[^\s@]+\.[^\s@]+/u', '[e-mail]', $text );
		$text = (string) preg_replace( '/\+?\d[\d\s\-()]{8,}\d/', '[номер]', $text );
		return mb_substr( trim( $text ), 0, 300 );
	}

	private function lock( int $order_id ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 0 )', self::lock_name( $order_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- named lock, no table.
	}

	private function unlock( int $order_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::lock_name( $order_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- named lock.
	}

	public static function lock_name( int $order_id ): string {
		return 'vx_pv_order_' . $order_id;
	}
}
