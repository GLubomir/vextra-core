<?php
/**
 * Partner order event / status -> Woo status + meta + notifications (TASK-074, ADR-009 section 8). ONE mapper for the webhook and the poll.
 *
 * Accepts the webhook shape `{event, ts, order:{id|order_id, external_id, status, ttn, ttn_status, received_at}}` and the bare order object
 * of `GET /orders` (identity keys + ts parsed defensively). Map: confirmed -> note; shipped / `order.ttn` -> `wc-vx-shipped` + customer mail
 * once per TTN; received -> completed; refused / returned -> `wc-vx-refused` + admin mail (also after completed); cancelled -> cancelled
 * (ignored once shipped). Final states never regress. Unknown status -> note + log, no change. Every value is sanitized before use.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Partners\Protovar\Emails\AttentionEmail;
use Vextra\Core\Integrations\Partners\Protovar\Emails\ShippedEmail;

final class StatusMapper {

	public const META_ORDER_ID    = '_vx_partner_order_id';
	public const META_STATUS      = '_vx_partner_status';
	public const META_TTN         = '_vx_ttn';
	public const META_TTN_STATUS  = '_vx_ttn_status';
	public const META_TTN_MAILED  = '_vx_ttn_mailed';
	public const META_FIRST_CHECK = '_vx_partner_first_check';
	public const META_ERROR       = '_vx_partner_error';
	public const META_LAST_TS     = '_vx_partner_last_ts';
	public const META_LAST_HASH   = '_vx_partner_last_hash';
	public const META_DRY_RUN     = '_vx_partner_dry_run';
	public const META_DRY_RUN_AT  = '_vx_partner_dry_run_at';

	public const KNOWN = [ 'new', 'confirmed', 'shipped', 'received', 'refused', 'returned', 'cancelled' ];

	private const EVENT_STATUS = [
		'order.received'  => 'received',
		'order.refused'   => 'refused',
		'order.returned'  => 'returned',
		'order.cancelled' => 'cancelled',
	];

	/**
	 * Normalise a webhook body or a poll item.
	 *
	 * @param array<string,mixed> $data Raw decoded data.
	 * @return array{event:string,status:string,raw_status:string,pid:string,external:int,ttn:string,ttn_status:string,ts:int,hash:string}
	 */
	public static function normalize( array $data ): array {
		$is_event = isset( $data['order'] ) && is_array( $data['order'] );
		$o        = $is_event ? $data['order'] : $data;
		$event    = $is_event ? strtolower( (string) preg_replace( '/[^a-z0-9._]/i', '', (string) ( is_scalar( $data['event'] ?? null ) ? $data['event'] : '' ) ) ) : 'poll';
		$event    = substr( $event, 0, 40 );

		$raw_status = is_scalar( $o['status'] ?? null ) ? substr( sanitize_key( (string) $o['status'] ), 0, 40 ) : '';
		$ttn        = is_scalar( $o['ttn'] ?? null ) ? substr( (string) preg_replace( '/\D+/', '', (string) $o['ttn'] ), 0, 20 ) : '';
		$ttn_status = is_scalar( $o['ttn_status'] ?? null ) ? mb_substr( sanitize_text_field( (string) $o['ttn_status'] ), 0, 100 ) : '';

		$status = $raw_status;
		if ( isset( self::EVENT_STATUS[ $event ] ) ) {
			$status = self::EVENT_STATUS[ $event ];
		} elseif ( 'order.ttn' === $event && '' !== $ttn && ! in_array( $status, [ 'received', 'refused', 'returned', 'cancelled' ], true ) ) {
			$status = 'shipped';
		}

		$pid = '';
		foreach ( [ 'id', 'order_id' ] as $k ) {
			if ( isset( $o[ $k ] ) && is_scalar( $o[ $k ] ) && '' !== Client::clean_id( (string) $o[ $k ] ) ) {
				$pid = Client::clean_id( (string) $o[ $k ] );
				break;
			}
		}
		$external = 0;
		if ( isset( $o['external_id'] ) && is_scalar( $o['external_id'] ) && 1 === preg_match( '/^VX-([1-9][0-9]{0,11})$/', trim( (string) $o['external_id'] ), $m ) ) {
			$external = (int) $m[1];
		}

		$ts_raw = $is_event ? ( $data['ts'] ?? null ) : ( $o['updated_at'] ?? $o['ts'] ?? null );
		$ts     = self::parse_ts( $ts_raw );

		return [
			'event'      => $event,
			'status'     => $status,
			'raw_status' => $raw_status,
			'pid'        => $pid,
			'external'   => $external,
			'ttn'        => $ttn,
			'ttn_status' => $ttn_status,
			'ts'         => $ts,
			'hash'       => md5( $event . '|' . $status . '|' . $ttn . '|' . $ttn_status ),
		];
	}

	/**
	 * Unix seconds from a number (seconds or ms) or a date string; 0 when unknown.
	 *
	 * @param mixed $raw Raw ts.
	 */
	public static function parse_ts( mixed $raw ): int {
		if ( is_int( $raw ) || is_float( $raw ) || ( is_string( $raw ) && ctype_digit( $raw ) ) ) {
			$n = (int) $raw;
			return $n > 100000000000 ? intdiv( $n, 1000 ) : max( 0, $n );
		}
		if ( is_string( $raw ) && '' !== trim( $raw ) && strlen( $raw ) <= 40 ) {
			$t = strtotime( $raw );
			return false === $t ? 0 : max( 0, $t );
		}
		return 0;
	}

	/**
	 * Already applied (replay / older event)? Same ts + same content, or an older ts.
	 *
	 * @param \WC_Order                 $order Order.
	 * @param array{ts:int,hash:string} $ev    Normalised event (ts > 0).
	 */
	public static function is_stale( \WC_Order $order, array $ev ): bool {
		$last = (int) $order->get_meta( self::META_LAST_TS, true );
		if ( $ev['ts'] < $last ) {
			return true;
		}
		return $ev['ts'] === $last && (string) $order->get_meta( self::META_LAST_HASH, true ) === $ev['hash'];
	}

	/**
	 * Apply one normalised event to the order (caller holds the per-order lock).
	 *
	 * @param \WC_Order                                                                                           $order  Order.
	 * @param array{event:string,status:string,raw_status:string,ttn:string,ttn_status:string,ts:int,hash:string} $ev     Normalised event.
	 * @param string                                                                                              $source webhook|poll.
	 * @return string applied|noop|ignored|unknown
	 */
	public function apply( \WC_Order $order, array $ev, string $source ): string {
		$status = $ev['status'];
		$cur    = $order->get_status();
		$ctx    = [
			'order'   => $order->get_id(),
			'status'  => $status,
			'current' => $cur,
			'source'  => $source,
		];

		if ( $ev['ts'] > 0 ) {
			$order->update_meta_data( self::META_LAST_TS, $ev['ts'] );
			$order->update_meta_data( self::META_LAST_HASH, $ev['hash'] );
		}

		if ( ! in_array( $status, self::KNOWN, true ) ) {
			$word = '' !== $status ? $status : ( '' !== $ev['event'] ? $ev['event'] : '—' );
			$order->add_order_note( esc_html( 'Protovar: невідомий статус / подія «' . $word . '» — статус не змінено.' ) );
			$order->save();
			EventLog::add( 'warning', 'order', 'Невідомий статус Protovar', $ctx );
			return 'unknown';
		}

		// TTN bookkeeping first (any status).
		if ( '' !== $ev['ttn'] ) {
			$order->update_meta_data( self::META_TTN, $ev['ttn'] );
		}
		if ( '' !== $ev['ttn_status'] ) {
			$order->update_meta_data( self::META_TTN_STATUS, $ev['ttn_status'] );
		}
		$prev_partner = (string) $order->get_meta( self::META_STATUS, true );
		$order->update_meta_data( self::META_STATUS, $status );
		$ttn = (string) $order->get_meta( self::META_TTN, true );

		$result = 'noop';
		switch ( $status ) {
			case 'confirmed':
				if ( 'confirmed' !== $prev_partner ) {
					$order->add_order_note( 'Protovar: замовлення підтверджено.' );
					$result = 'applied';
				}
				$order->save();
				break;

			case 'shipped':
				if ( in_array( $cur, OrderStatuses::FINAL, true ) ) {
					$order->save();
					$result = 'ignored';
					break;
				}
				$note = 'Protovar: відправлено' . ( '' !== $ttn ? ', ТТН ' . $ttn : '' ) . ( '' !== $ev['ttn_status'] ? ' (' . $ev['ttn_status'] . ')' : '' ) . '.';
				if ( OrderStatuses::SHIPPED !== $cur ) {
					$order->update_status( OrderStatuses::SHIPPED, esc_html( $note ) );
					$result = 'applied';
				} else {
					$order->save();
				}
				if ( '' !== $ttn && (string) $order->get_meta( self::META_TTN_MAILED, true ) !== $ttn ) {
					if ( self::send( ShippedEmail::ID, [ $order->get_id(), $ttn ] ) ) {
						$order->update_meta_data( self::META_TTN_MAILED, $ttn );
						$order->save();
					} else {
						EventLog::add( 'warning', 'order', 'Лист «Відправлено» не надіслано (вимкнено / немає e-mail).', $ctx );
					}
					$result = 'applied';
				}
				break;

			case 'received':
				if ( in_array( $cur, OrderStatuses::FINAL, true ) ) {
					$order->save();
					$result = 'completed' === $cur ? 'noop' : 'ignored';
					break;
				}
				$order->update_status( 'completed', 'Protovar: посилку отримано покупцем.' );
				$result = 'applied';
				break;

			case 'refused':
			case 'returned':
				if ( OrderStatuses::REFUSED === $cur ) {
					$order->save();
					break;
				}
				if ( in_array( $cur, [ 'cancelled', 'refunded' ], true ) ) {
					$order->save();
					$result = 'ignored';
					break;
				}
				$order->update_status( OrderStatuses::REFUSED, 'returned' === $status ? 'Protovar: посилку повернуто.' : 'Protovar: покупець відмовився від посилки.' );
				self::send( AttentionEmail::ID, [ $order->get_id(), 'refused', [ 'returned' === $status ? 'Посилку повернуто (після отримання).' : 'Відмова від посилки / не забрано.' ] ] );
				$result = 'applied';
				break;

			case 'cancelled':
				if ( 'cancelled' === $cur ) {
					$order->save();
					break;
				}
				if ( in_array( $cur, [ OrderStatuses::SHIPPED, 'completed', OrderStatuses::REFUSED, 'refunded' ], true ) || '' !== $ttn ) {
					$order->save();
					EventLog::add( 'warning', 'order', 'Скасування від Protovar проігноровано: замовлення вже відправлене / завершене.', $ctx );
					$result = 'ignored';
					break;
				}
				$order->update_status( 'cancelled', 'Protovar: замовлення скасовано.' );
				$result = 'applied';
				break;

			default: // new.
				$order->save();
		}

		if ( 'ignored' === $result && 'cancelled' !== $status ) {
			EventLog::add( 'info', 'order', 'Подію Protovar проігноровано (фінальний статус).', $ctx );
		}
		return $result;
	}

	/**
	 * Trigger one of our e-mails.
	 *
	 * @param string           $id   E-mail id.
	 * @param array<int,mixed> $args Trigger args.
	 */
	public static function send( string $id, array $args ): bool {
		if ( ! function_exists( 'WC' ) || ! WC() ) {
			return false;
		}
		foreach ( (array) WC()->mailer()->get_emails() as $email ) {
			if ( $email instanceof \WC_Email && $email->id === $id && method_exists( $email, 'trigger' ) ) {
				return (bool) $email->trigger( ...$args );
			}
		}
		return false;
	}
}
