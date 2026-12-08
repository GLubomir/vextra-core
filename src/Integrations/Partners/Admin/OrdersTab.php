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

use Vextra\Core\Admin\Ui;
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

		$attention = $this->query( 'attention', 1, 1 );
		$data      = $this->query( $view, $page, self::PER_PAGE );
		$pages     = max( 1, (int) $data->max_num_pages );
		$view_url  = 'attention' === $view ? add_query_arg( 'view', 'attention', $base_url ) : $base_url;

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui helpers and local builders return escaped HTML.
		echo $this->mode_panel();

		$body = Ui::seg(
			[
				[
					'label'   => __( 'Потребує уваги', 'vextra-core' ),
					'url'     => add_query_arg( 'view', 'attention', $base_url ),
					'current' => 'attention' === $view,
					'count'   => (int) $attention->total,
				],
				[
					'label'   => __( 'Усі передані', 'vextra-core' ),
					'url'     => $base_url,
					'current' => 'all' === $view,
				],
			],
			__( 'Фільтр замовлень', 'vextra-core' )
		);

		if ( array() === $data->orders ) {
			$body .= 'attention' === $view
				? Ui::empty_state( __( 'Замовлень, що потребують уваги, немає', 'vextra-core' ), __( 'Усі передані замовлення оброблено без помилок. Якщо замовлення не передалось автоматично, воно з\'явиться тут із поясненням помилки.', 'vextra-core' ), '<a class="vx-btn vx-btn--secondary vx-btn--sm" href="' . esc_url( $base_url ) . '">' . esc_html__( 'Показати всі передані', 'vextra-core' ) . '</a>' )
				: Ui::empty_state( __( 'Переданих замовлень ще немає', 'vextra-core' ), __( 'Тут з\'являться замовлення з товарами Protovar після оформлення (оплата накладеним платежем). У режимі dry_run вони лише перевіряються в Protovar.', 'vextra-core' ) );
			echo Ui::card( __( 'Передані замовлення', 'vextra-core' ), $body );
			return;
		}

		$t = '<table class="vx-table vx-table--orders"><thead><tr>';
		foreach ( [
			[ 'Замовлення', '' ],
			[ 'Дата', '' ],
			[ 'Мова', '' ],
			[ 'Покупець', 'vx-hide-md' ],
			[ 'Накладений платіж', 'vx-num' ],
			[ 'Статус магазину', '' ],
			[ 'Protovar', '' ],
			[ 'ТТН', 'vx-hide-md' ],
			[ 'Помилка', 'vx-hide-md' ],
		] as $h ) {
			$t .= '<th scope="col"' . ( '' !== $h[1] ? ' class="' . esc_attr( $h[1] ) . '"' : '' ) . '>' . esc_html( $h[0] ) . '</th>';
		}
		$t     .= '<th scope="col"><span class="vx-sr">' . esc_html__( 'Дії', 'vextra-core' ) . '</span></th></tr></thead><tbody>';
		$labels = wc_get_order_statuses();
		foreach ( $data->orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$created = $order->get_date_created();
			$ttn     = (string) $order->get_meta( StatusMapper::META_TTN, true );
			$pid     = (string) $order->get_meta( StatusMapper::META_ORDER_ID, true );
			$pstat   = (string) $order->get_meta( StatusMapper::META_STATUS, true );
			$err     = (string) $order->get_meta( StatusMapper::META_ERROR, true );
			$dry     = $order->get_meta( StatusMapper::META_DRY_RUN, true );
			$cod     = is_array( $dry ) && isset( $dry['cod_sum'] ) ? (int) $dry['cod_sum'] : (int) round( (float) $order->get_total() - (float) $order->get_shipping_total() - (float) $order->get_shipping_tax() ); // No item / product loads per row.
			$name    = trim( $order->get_shipping_last_name() . ' ' . $order->get_shipping_first_name() );
			$name    = '' !== $name ? $name : trim( $order->get_billing_last_name() . ' ' . $order->get_billing_first_name() );
			$status  = $order->get_status();

			$t .= '<tr><td><a class="vx-link" href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a></td>';
			$t .= '<td class="vx-mono">' . esc_html( $created ? wp_date( 'd.m.Y H:i', $created->getTimestamp() ) : '' ) . '</td>';
			$t .= '<td>' . esc_html( strtoupper( (string) $order->get_meta( OrderLanguage::META, true ) ) ) . '</td>';
			$t .= '<td class="vx-hide-md">' . esc_html( $name ) . '<br><span class="vx-hint">' . esc_html( (string) $order->get_meta( StoreApi::META_CITY, true ) ) . '</span></td>';
			$t .= '<td class="vx-num">' . esc_html( number_format_i18n( $cod ) ) . ' ₴</td>';
			$t .= '<td>' . Ui::order_status_badge( $status, (string) ( $labels[ 'wc-' . $status ] ?? $status ) );
			if ( '' !== $err ) {
				$t .= '<span class="vx-show-md vx-errtext">' . esc_html( $err ) . '</span>';
			}
			$t .= '</td><td>' . Ui::partner_status_badge( $pstat ) . ( '' !== $pid ? '<br><span class="vx-hint">№ ' . esc_html( $pid ) . '</span>' : '' ) . '</td>';
			$t .= '<td class="vx-hide-md">';
			if ( '' !== $ttn ) {
				$t .= '<a class="vx-link" href="' . esc_url( ShippedEmail::tracking_url( $ttn ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( (string) preg_replace( '/\D+/', '', $ttn ) ) . '</a>';
			} else {
				$t .= '—';
			}
			$t .= '</td><td class="vx-hide-md vx-errtext">' . ( '' !== $err ? esc_html( $err ) : '—' ) . '</td><td class="vx-td-act">';
			ob_start();
			OrderActions::render_state( $order, 'tab' );
			$t .= (string) ob_get_clean();
			$t .= '</td></tr>';
		}
		$t .= '</tbody></table>';

		$total = (int) $data->total;
		$from  = ( $page - 1 ) * self::PER_PAGE + 1;
		$to    = min( $total, $from + count( $data->orders ) - 1 );
		$prev  = $page > 1 ? add_query_arg( 'paged', $page - 1, $view_url ) : '';
		$next  = $page < $pages ? add_query_arg( 'paged', $page + 1, $view_url ) : '';
		$body .= Ui::tablewrap( __( 'Передані замовлення', 'vextra-core' ), $t ) . Ui::pager( $from, $to, $total, $prev, $next );
		echo Ui::card( __( 'Передані замовлення', 'vextra-core' ), $body, __( 'Статус магазину — статус замовлення в WooCommerce; Protovar — статус у системі партнера.', 'vextra-core' ) );
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Forwarded orders (or only attention ones), newest first.
	 *
	 * @param string $view     all|attention.
	 * @param int    $page     Page.
	 * @param int    $per_page Per page.
	 * @return object{orders:array<int,mixed>,total:int,max_num_pages:int}
	 */
	public function query( string $view, int $page, int $per_page ): object {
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

	private function mode_panel(): string {
		$stored = Mode::stored();
		$eff    = Mode::get();
		$next   = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( OrderPoll::HOOK, [], OrderPoll::GROUP ) : false;
		$polled = (string) get_option( OrderPoll::OPTION, '' );

		$mode = '<code class="vx-code">' . esc_html( $eff ) . '</code> ' . esc_html( Ui::mode_label( $eff ) );
		if ( $eff !== $stored ) {
			/* translators: %s: stored mode */
			$mode .= ' <span class="vx-hint">' . esc_html( sprintf( __( '(збережено: %s)', 'vextra-core' ), $stored ) ) . '</span>';
		}
		if ( ! Mode::constant_on() ) {
			$live = Ui::badge( __( 'заблоковано: константа не задана', 'vextra-core' ), 'warning' );
		} elseif ( ! Mode::confirmed() ) {
			$live = Ui::badge( __( 'константа задана, підтвердження немає', 'vextra-core' ), 'warning' );
		} else {
			$live = Ui::badge( __( 'live дозволено', 'vextra-core' ), 'danger' );
		}
		$poll = esc_html__( 'останнє:', 'vextra-core' ) . ' ' . esc_html( '' !== $polled ? str_replace( 'T', ' ', $polled ) : '—' ) . ' · '
			. esc_html__( 'наступне:', 'vextra-core' ) . ' ' . esc_html( is_int( $next ) ? wp_date( 'd.m.Y H:i', $next ) : ( true === $next ? __( 'виконується', 'vextra-core' ) : '—' ) );
		$dl   = Ui::dl(
			[
				[ __( 'Режим', 'vextra-core' ), $mode, __( 'off — нічого не передається; dry_run — перевірка в Protovar без реального замовлення; live — реальні замовлення.', 'vextra-core' ) ],
				[ __( 'Live', 'vextra-core' ), $live ],
				[ __( 'Опитування статусів', 'vextra-core' ), $poll ],
			]
		);

		$form  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="vx-form vx-form--col">';
		$form .= '<input type="hidden" name="action" value="vextra_pv_save_mode">' . wp_nonce_field( 'vextra_pv_save_mode', '_wpnonce', true, false );
		$form .= '<div class="vx-field"><label class="vx-label" for="vx-pv-mode">' . esc_html__( 'Змінити режим', 'vextra-core' ) . '</label><select class="vx-input" id="vx-pv-mode" name="mode">';
		foreach ( Mode::MODES as $m ) {
			$disabled = 'live' === $m && ! Mode::constant_on();
			$form    .= '<option value="' . esc_attr( $m ) . '"' . selected( $stored, $m, false ) . ( $disabled ? ' disabled' : '' ) . '>' . esc_html( $m . ' — ' . Ui::mode_label( $m ) ) . '</option>';
		}
		$form .= '</select></div>';
		$form .= '<label class="vx-check"><input type="checkbox" name="live_ack" value="1"> <span>' . esc_html__( 'Розумію: live створює реальні замовлення в Protovar', 'vextra-core' ) . '</span></label>';
		/* translators: %s: confirmation word */
		$form .= '<div class="vx-field"><span class="vx-label"><label for="vx-pv-word">' . esc_html( sprintf( __( 'Введіть %s:', 'vextra-core' ), self::CONFIRM_WORD ) ) . '</label>' . Ui::tooltip( __( 'Підтвердження', 'vextra-core' ), __( 'Додатковий захист: слово LIVE, позначка і константа VX_PROTOVAR_LIVE_ORDERS у wp-config.php.', 'vextra-core' ) ) . '</span>';
		$form .= '<input class="vx-input vx-input--sm" id="vx-pv-word" type="text" name="live_word" value="" size="6" autocomplete="off"></div>';
		$form .= '<div><button type="submit" class="vx-btn vx-btn--primary">' . esc_html__( 'Зберегти режим', 'vextra-core' ) . '</button></div></form>';

		return Ui::card( __( 'Режим передачі', 'vextra-core' ), '<div class="vx-cols">' . $dl . $form . '</div>', __( 'Реальна передача вмикається лише свідомо — три незалежні перемикачі.', 'vextra-core' ) );
	}
}
