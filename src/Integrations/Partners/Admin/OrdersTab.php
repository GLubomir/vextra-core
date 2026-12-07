<?php
/**
 * "Замовлення" tab of Vextra > Protovar (TASK-074): forwarding mode + live gate state, poll times, mode form, then the table of
 * forwarded orders (`_vx_partner_status` or `_vx_partner_error` set), "Потребує уваги" filter first with its count, 20 per page.
 * One `wc_get_orders()` (objects = meta primed in one query, no N+1). UA only, all output escaped. Read-only except the mode form
 * (`ProtovarPage::handle_save_mode`) and the per-order action links (`OrderActions`).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Admin;

use Vextra\Core\Delivery\NovaPoshta\StoreApi;
use Vextra\Core\Integrations\Partners\Protovar\Emails\ShippedEmail;
use Vextra\Core\Integrations\Partners\Protovar\Mode;
use Vextra\Core\Integrations\Partners\Protovar\OrderActions;
use Vextra\Core\Integrations\Partners\Protovar\OrderPoll;
use Vextra\Core\Integrations\Partners\Protovar\OrderStatuses;
use Vextra\Core\Integrations\Partners\Protovar\StatusMapper;
use Vextra\Core\Multilang\OrderLanguage;

final class OrdersTab {

	public const PER_PAGE     = 20;
	public const CONFIRM_WORD = 'LIVE';

	public function render( string $base_url ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters, allow-listed.
		$view = isset( $_GET['view'] ) && 'attention' === sanitize_key( wp_unslash( $_GET['view'] ) ) ? 'attention' : 'all';
		$page = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable

		$this->mode_panel();

		$attention = $this->query( 'attention', 1, 1 );
		$data      = $this->query( $view, $page, self::PER_PAGE );
		$pages     = max( 1, (int) $data->max_num_pages );

		echo '<ul class="subsubsub">';
		printf(
			'<li><a href="%1$s"%2$s>%3$s <span class="count">(%4$d)</span></a> | </li>',
			esc_url( add_query_arg( 'view', 'attention', $base_url ) ),
			'attention' === $view ? ' class="current"' : '',
			esc_html__( 'Потребує уваги', 'vextra-core' ),
			(int) $attention->total
		);
		printf(
			'<li><a href="%1$s"%2$s>%3$s</a></li>',
			esc_url( $base_url ),
			'all' === $view ? ' class="current"' : '',
			esc_html__( 'Усі передані', 'vextra-core' )
		);
		echo '</ul><br class="clear">';

		echo '<div class="vx-pv-scroll"><table class="widefat striped vx-pv-orders"><thead><tr>';
		foreach ( [ 'Замовлення', 'Дата', 'Мова', 'Покупець', 'Накладений платіж', 'Статус', 'Protovar', 'ТТН', 'Помилка', 'Дії' ] as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( array() === $data->orders ) {
			echo '<tr><td colspan="10">' . esc_html__( 'Переданих замовлень немає.', 'vextra-core' ) . '</td></tr>';
		}
		$labels = wc_get_order_statuses();
		foreach ( $data->orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$created = $order->get_date_created();
			$ttn     = (string) $order->get_meta( StatusMapper::META_TTN, true );
			$pid     = (string) $order->get_meta( StatusMapper::META_ORDER_ID, true );
			$pstat   = (string) $order->get_meta( StatusMapper::META_STATUS, true );
			$dry     = $order->get_meta( StatusMapper::META_DRY_RUN, true );
			$cod     = is_array( $dry ) && isset( $dry['cod_sum'] ) ? (int) $dry['cod_sum'] : (int) round( (float) $order->get_total() - (float) $order->get_shipping_total() - (float) $order->get_shipping_tax() ); // No item / product loads per row.
			$name    = trim( $order->get_shipping_last_name() . ' ' . $order->get_shipping_first_name() );
			$name    = '' !== $name ? $name : trim( $order->get_billing_last_name() . ' ' . $order->get_billing_first_name() );

			echo '<tr><td><a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a></td>';
			echo '<td>' . esc_html( $created ? wp_date( 'Y-m-d H:i', $created->getTimestamp() ) : '' ) . '</td>';
			echo '<td>' . esc_html( strtoupper( (string) $order->get_meta( OrderLanguage::META, true ) ) ) . '</td>';
			echo '<td>' . esc_html( $name ) . '<br><span class="description">' . esc_html( (string) $order->get_meta( StoreApi::META_CITY, true ) ) . '</span></td>';
			echo '<td>' . esc_html( number_format_i18n( $cod ) ) . ' ₴</td>';
			echo '<td>' . esc_html( (string) ( $labels[ 'wc-' . $order->get_status() ] ?? $order->get_status() ) ) . '</td>';
			echo '<td>' . esc_html( '' !== $pstat ? $pstat : '—' ) . ( '' !== $pid ? '<br><span class="description">№ ' . esc_html( $pid ) . '</span>' : '' ) . '</td>';
			echo '<td>';
			if ( '' !== $ttn ) {
				echo '<a href="' . esc_url( ShippedEmail::tracking_url( $ttn ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( (string) preg_replace( '/\D+/', '', $ttn ) ) . '</a>';
			} else {
				echo '—';
			}
			echo '</td><td>' . esc_html( (string) $order->get_meta( StatusMapper::META_ERROR, true ) ) . '</td><td>';
			OrderActions::render_state( $order, 'tab' );
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';

		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				(string) paginate_links(
					[
						'base'    => esc_url_raw( add_query_arg( 'paged', '%#%', 'attention' === $view ? add_query_arg( 'view', 'attention', $base_url ) : $base_url ) ),
						'format'  => '',
						'current' => $page,
						'total'   => $pages,
					]
				)
			);
			echo '</div></div>';
		}
	}

	/**
	 * Forwarded orders (or only attention ones), newest first.
	 *
	 * @param string $view     all|attention.
	 * @param int    $page     Page.
	 * @param int    $per_page Per page.
	 * @return object{orders:array<int,mixed>,total:int,max_num_pages:int}
	 */
	private function query( string $view, int $page, int $per_page ): object {
		$args = [
			'type'     => 'shop_order',
			'limit'    => $per_page,
			'paged'    => $page,
			'paginate' => true,
			'orderby'  => 'date',
			'order'    => 'DESC',
		];
		if ( 'attention' === $view ) {
			$args['status'] = [ 'wc-' . OrderStatuses::ATTENTION ];
		} else {
			$args['status']     = array_keys( wc_get_order_statuses() );
			$args['meta_query'] = [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- paginated admin list.
				'relation' => 'OR',
				[
					'key'     => StatusMapper::META_STATUS,
					'compare' => 'EXISTS',
				],
				[
					'key'     => StatusMapper::META_ERROR,
					'compare' => 'EXISTS',
				],
			];
		}
		$res = wc_get_orders( $args );
		return (object) [
			'orders'        => is_object( $res ) && isset( $res->orders ) ? (array) $res->orders : [],
			'total'         => is_object( $res ) && isset( $res->total ) ? (int) $res->total : 0,
			'max_num_pages' => is_object( $res ) && isset( $res->max_num_pages ) ? (int) $res->max_num_pages : 0,
		];
	}

	private function mode_panel(): void {
		$stored = Mode::stored();
		$eff    = Mode::get();
		$next   = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( OrderPoll::HOOK, [], OrderPoll::GROUP ) : false;
		$polled = (string) get_option( OrderPoll::OPTION, '' );

		echo '<table class="form-table vx-pv-mode"><tbody>';
		echo '<tr><th>' . esc_html__( 'Режим пересилання', 'vextra-core' ) . '</th><td><strong>' . esc_html( $eff ) . '</strong>';
		if ( $eff !== $stored ) {
			/* translators: %s: stored mode */
			echo ' <span class="description">' . esc_html( sprintf( __( '(збережено: %s)', 'vextra-core' ), $stored ) ) . '</span>';
		}
		echo '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Live', 'vextra-core' ) . '</th><td>';
		if ( ! Mode::constant_on() ) {
			echo '<span class="vx-pv-badge vx-pv-badge--warning">' . esc_html__( 'live заблоковано: константа не задана', 'vextra-core' ) . '</span>';
		} elseif ( ! Mode::confirmed() ) {
			echo '<span class="vx-pv-badge vx-pv-badge--warning">' . esc_html__( 'константа задана, підтвердження немає', 'vextra-core' ) . '</span>';
		} else {
			echo '<span class="vx-pv-badge vx-pv-badge--error">' . esc_html__( 'live дозволено', 'vextra-core' ) . '</span>';
		}
		echo '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Опитування статусів', 'vextra-core' ) . '</th><td>';
		echo esc_html__( 'останнє:', 'vextra-core' ) . ' ' . esc_html( '' !== $polled ? str_replace( 'T', ' ', $polled ) : '—' ) . ' · ';
		echo esc_html__( 'наступне:', 'vextra-core' ) . ' ' . esc_html( is_int( $next ) ? wp_date( 'Y-m-d H:i', $next ) : ( true === $next ? __( 'виконується', 'vextra-core' ) : '—' ) );
		echo '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Змінити режим', 'vextra-core' ) . '</th><td>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="vextra_pv_save_mode">';
		wp_nonce_field( 'vextra_pv_save_mode' );
		echo '<select name="mode">';
		foreach ( Mode::MODES as $m ) {
			$disabled = 'live' === $m && ! Mode::constant_on();
			echo '<option value="' . esc_attr( $m ) . '"' . selected( $stored, $m, false ) . ( $disabled ? ' disabled' : '' ) . '>' . esc_html( $m ) . '</option>';
		}
		echo '</select> ';
		echo '<label><input type="checkbox" name="live_ack" value="1"> ' . esc_html__( 'Розумію: live створює реальні замовлення в Protovar', 'vextra-core' ) . '</label> ';
		/* translators: %s: confirmation word */
		echo '<label>' . esc_html( sprintf( __( 'Введіть %s:', 'vextra-core' ), self::CONFIRM_WORD ) ) . ' <input type="text" name="live_word" value="" size="6" autocomplete="off"></label> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Зберегти', 'vextra-core' ) . '</button>';
		echo '<p class="description">' . esc_html__( 'off — нічого не пересилається; dry_run — лише перевірка в Protovar (реальних замовлень немає); live — потрібні константа VX_PROTOVAR_LIVE_ORDERS у wp-config.php і підтвердження.', 'vextra-core' ) . '</p>';
		echo '</form></td></tr>';
		echo '</tbody></table>';
	}
}
