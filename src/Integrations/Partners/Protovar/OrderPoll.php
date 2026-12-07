<?php
/**
 * Poll Protovar order statuses every 30 min (TASK-074, ADR-009 section 9; the primary channel while the webhook URL is not set).
 *
 * AS recurring `protovar_poll_orders` (group `vextra-protovar`, ensured once like the log prune). Skipped in mode `off` and when no
 * forwarded order is open (dry_run never stores partner ids). Candidates = orders with `_vx_partner_order_id`, not in a final status, max
 * 200, oldest first. `GET /orders?since=` (option `vx_pv_orders_polled_at`; first run = creation of the oldest candidate) -> each item
 * through the same `StatusMapper` as the webhook (replay guard by ts / content). The option advances only after a successful call.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;

final class OrderPoll {

	public const HOOK     = 'protovar_poll_orders';
	public const GROUP    = EventLog::GROUP;
	public const INTERVAL = 1800;
	public const OPTION   = 'vx_pv_orders_polled_at';
	public const CAP      = 200;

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
		add_action( self::HOOK, [ $this, 'run' ] );
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) { // Never on front-end GET (ADR-004).
			add_action( 'action_scheduler_init', [ self::class, 'ensure_scheduled' ] );
		}
	}

	/**
	 * Schedule the 30-minute poll once (idempotent).
	 */
	public static function ensure_scheduled(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) || ! did_action( 'action_scheduler_init' ) ) {
			return;
		}
		if ( ! as_has_scheduled_action( self::HOOK, [], self::GROUP ) ) {
			as_schedule_recurring_action( time() + 600, self::INTERVAL, self::HOOK, [], self::GROUP, true );
		}
	}

	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, [], self::GROUP );
		}
	}

	/**
	 * Open forwarded orders (oldest first, max 200).
	 *
	 * @return array<int,\WC_Order>
	 */
	public static function candidates(): array {
		$statuses = array_diff( array_keys( wc_get_order_statuses() ), array_map( static fn( string $s ): string => 'wc-' . $s, OrderStatuses::FINAL ), [ 'wc-checkout-draft' ] );
		$orders   = wc_get_orders(
			[
				'type'       => 'shop_order',
				'status'     => array_values( $statuses ),
				'limit'      => self::CAP,
				'orderby'    => 'date',
				'order'      => 'ASC',
				'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- small, capped.
					[
						'key'     => StatusMapper::META_ORDER_ID,
						'compare' => '!=',
						'value'   => '',
					],
				],
			]
		);
		return array_values( array_filter( (array) $orders, static fn( $o ): bool => $o instanceof \WC_Order ) );
	}

	/**
	 * One poll run.
	 *
	 * @return array{status:string,items:int,applied:int,skipped:int}
	 */
	public function run(): array {
		$stats = [
			'status'  => 'skipped',
			'items'   => 0,
			'applied' => 0,
			'skipped' => 0,
		];
		if ( 'off' === Mode::get() ) {
			return $stats;
		}
		$orders = self::candidates();
		if ( array() === $orders ) {
			return $stats;
		}
		$by_pid = [];
		foreach ( $orders as $o ) {
			$by_pid[ (string) $o->get_meta( StatusMapper::META_ORDER_ID, true ) ] = $o->get_id();
		}

		$since = (string) get_option( self::OPTION, '' );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', $since ) ) {
			$created = $orders[0]->get_date_created();
			$since   = $created ? wp_date( 'Y-m-d\TH:i:s', $created->getTimestamp() - 60 ) : wp_date( 'Y-m-d\TH:i:s', time() - DAY_IN_SECONDS );
		}
		$started = time();
		$items   = $this->client->list_orders( (string) $since );
		if ( is_wp_error( $items ) ) {
			EventLog::add(
				'warning',
				'order',
				'Опитування статусів не вдалося',
				[ 'code' => $items->get_error_code() ]
			);
			$stats['status'] = 'error';
			return $stats;
		}

		$mapper = new StatusMapper();
		foreach ( $items as $item ) {
			++$stats['items'];
			$ev = StatusMapper::normalize( $item );
			$id = $by_pid[ $ev['pid'] ] ?? 0;
			if ( 0 === $id && $ev['external'] > 0 ) {
				$order = Webhook::find_order( $ev['pid'], $ev['external'] );
				$id    = $order instanceof \WC_Order && in_array( $order->get_id(), $by_pid, true ) ? $order->get_id() : 0;
			}
			if ( 0 === $id ) {
				++$stats['skipped'];
				continue; // Not ours / final / unknown.
			}
			$res = $this->apply_one( $mapper, $id, $ev );
			'applied' === $res ? ++$stats['applied'] : ++$stats['skipped'];
		}

		update_option( self::OPTION, wp_date( 'Y-m-d\TH:i:s', $started - 60 ), false );
		$stats['status'] = 'ok';
		EventLog::add( 'info', 'order', 'Опитування статусів: ' . $stats['items'] . ' отримано, ' . $stats['applied'] . ' застосовано', $stats );
		return $stats;
	}

	/**
	 * Apply under the per-order lock with the replay guard.
	 *
	 * @param StatusMapper                                                                                                                $mapper Mapper.
	 * @param int                                                                                                                         $id     Order id.
	 * @param array{event:string,status:string,raw_status:string,pid:string,external:int,ttn:string,ttn_status:string,ts:int,hash:string} $ev Event.
	 */
	private function apply_one( StatusMapper $mapper, int $id, array $ev ): string {
		global $wpdb;
		$lock = OrderForwarder::lock_name( $id );
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 5 )', $lock ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- named lock.
			return 'locked';
		}
		try {
			$order = wc_get_order( $id );
			if ( ! $order instanceof \WC_Order ) {
				return 'missing';
			}
			if ( $ev['ts'] <= 0 ) {
				if ( (string) $order->get_meta( StatusMapper::META_LAST_HASH, true ) === $ev['hash'] ) {
					return 'same';
				}
				$ev['ts'] = max( time(), (int) $order->get_meta( StatusMapper::META_LAST_TS, true ) + 1 );
			} elseif ( StatusMapper::is_stale( $order, $ev ) ) {
				return 'stale';
			}
			return $mapper->apply( $order, $ev, 'poll' );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- named lock.
		}
	}
}
