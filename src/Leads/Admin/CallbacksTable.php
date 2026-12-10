<?php
/**
 * «Дзвінки» list (TASK-080b): WP_List_Table over `Callbacks::list()`. Views (new / done / all) + search + bulk actions are driven by GET
 * params, all allow-listed. Row actions are nonce links to admin-post (see CallbacksPage); output escaped at build time.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads\Admin;

use Vextra\Core\Admin\Ui;
use Vextra\Core\Leads\Callbacks;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

final class CallbacksTable extends \WP_List_Table {

	private const PER_PAGE = 20;

	private string $view = '';

	public function __construct() {
		parent::__construct(
			[
				'singular' => 'callback',
				'plural'   => 'callbacks',
				'ajax'     => false,
			]
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view filter, allow-listed.
		$view       = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'new';
		$this->view = in_array( $view, [ 'new', 'done', 'all' ], true ) ? $view : 'new';
	}

	public function view(): string {
		return $this->view;
	}

	/**
	 * Callback.
	 *
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return [
			'cb'      => '<input type="checkbox" />',
			'created' => __( 'Дата', 'vextra-core' ),
			'name'    => __( 'Ім\'я', 'vextra-core' ),
			'phone'   => __( 'Телефон', 'vextra-core' ),
			'product' => __( 'Товар', 'vextra-core' ),
			'source'  => __( 'Звідки', 'vextra-core' ),
			'lang'    => __( 'Мова', 'vextra-core' ),
			'state'   => __( 'Статус', 'vextra-core' ),
		];
	}

	/**
	 * Callback.
	 *
	 * @return array<string,string>
	 */
	protected function get_bulk_actions(): array {
		$actions = [ 'vx_done' => __( 'Виконано', 'vextra-core' ) ];
		if ( 'new' !== $this->view ) {
			$actions['vx_new']    = __( 'Повернути в нові', 'vextra-core' );
			$actions['vx_delete'] = __( 'Видалити (лише виконані)', 'vextra-core' );
		}
		return $actions;
	}

	/**
	 * Views links with counts (one grouped query).
	 *
	 * @return array<string,string>
	 */
	protected function get_views(): array {
		$c      = Callbacks::count_by_state();
		$labels = [
			'new'  => [ __( 'Нові', 'vextra-core' ), $c['new'] ],
			'done' => [ __( 'Виконані', 'vextra-core' ), $c['done'] ],
			'all'  => [ __( 'Усі', 'vextra-core' ), $c['new'] + $c['done'] ],
		];
		$out    = [];
		foreach ( $labels as $key => [ $label, $n ] ) {
			$url         = add_query_arg(
				[
					'page' => Callbacks::ADMIN_SLUG,
					'view' => $key,
				],
				admin_url( 'admin.php' )
			);
			$out[ $key ] = '<a href="' . esc_url( $url ) . '"' . ( $key === $this->view ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . ' <span class="count">(' . (int) $n . ')</span></a>';
		}
		return $out;
	}

	public function prepare_items(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only search / paging.
		$search                = isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) : '';
		$paged                 = $this->get_pagenum();
		$data                  = Callbacks::list(
			[
				'state'    => 'all' === $this->view ? '' : $this->view,
				'search'   => $search,
				'per_page' => self::PER_PAGE,
				'page'     => $paged,
			]
		);
		$this->_column_headers = [ $this->get_columns(), [], [], 'name' ];
		$this->items           = $data['rows'];
		$this->set_pagination_args(
			[
				'total_items' => $data['total'],
				'per_page'    => self::PER_PAGE,
			]
		);
	}

	public function no_items(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only.
		$searching = isset( $_GET['s'] ) && '' !== trim( (string) wp_unslash( $_GET['s'] ) );
		if ( $searching ) {
			esc_html_e( 'За цим пошуком заявок немає.', 'vextra-core' );
		} elseif ( 'done' === $this->view ) {
			esc_html_e( 'Виконаних заявок ще немає.', 'vextra-core' );
		} else {
			esc_html_e( 'Нових запитів на дзвінок немає. Коли покупець натисне «Передзвоніть мені», заявка з\'явиться тут.', 'vextra-core' );
		}
	}

	/**
	 * Callback.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_cb( $item ): string {
		return '<input type="checkbox" name="ids[]" value="' . (int) $item['id'] . '" />';
	}

	/**
	 * Name is the primary column (stays visible on narrow screens) and carries the row actions.
	 */
	protected function get_primary_column_name(): string {
		return 'name';
	}

	/**
	 * Callback.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_created( $item ): string {
		$ts = strtotime( (string) $item['created_at'] . ' UTC' );
		return esc_html( false === $ts ? '' : wp_date( 'd.m.Y H:i', $ts ) );
	}

	/**
	 * Callback.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_name( $item ): string {
		$acts = [];
		if ( 'done' === $item['state'] ) {
			$acts['new']    = '<a href="' . esc_url( CallbacksPage::action_url( 'vx_leads_cb_new', (int) $item['id'] ) ) . '">' . esc_html__( 'Повернути в нові', 'vextra-core' ) . '</a>';
			$acts['delete'] = '<a class="submitdelete" href="' . esc_url( CallbacksPage::action_url( 'vx_leads_cb_delete', (int) $item['id'] ) ) . '">' . esc_html__( 'Видалити', 'vextra-core' ) . '</a>';
		} else {
			$acts['done'] = '<a href="' . esc_url( CallbacksPage::action_url( 'vx_leads_cb_done', (int) $item['id'] ) ) . '">' . esc_html__( 'Виконано', 'vextra-core' ) . '</a>';
		}
		$ts = strtotime( (string) $item['created_at'] . ' UTC' );
		return '<strong>' . esc_html( (string) $item['name'] ) . '</strong><span class="vx-leads-when">' . esc_html( false === $ts ? '' : wp_date( 'd.m.Y H:i', $ts ) ) . '</span>' . $this->row_actions( $acts );
	}

	/**
	 * Callback.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_phone( $item ): string {
		$phone = (string) $item['phone'];
		return '' === $phone ? '–' : '<a class="vx-link" href="' . esc_url( 'tel:' . $phone ) . '">' . esc_html( $phone ) . '</a>';
	}

	/**
	 * Product name linked to its edit screen; deleted / none = «-».
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_product( $item ): string {
		$id = (int) $item['product_id'];
		if ( $id <= 0 ) {
			return '–';
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
		if ( ! $product instanceof \WC_Product ) {
			return '–';
		}
		$edit = get_edit_post_link( $id, 'raw' );
		return $edit ? '<a href="' . esc_url( (string) $edit ) . '">' . esc_html( $product->get_name() ) . '</a>' : esc_html( $product->get_name() );
	}

	/**
	 * Callback.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_source( $item ): string {
		$map = [
			'header' => __( 'Шапка', 'vextra-core' ),
			'pdp'    => __( 'Товар', 'vextra-core' ),
			'footer' => __( 'Підвал', 'vextra-core' ),
		];
		return esc_html( $map[ (string) $item['source'] ] ?? '–' );
	}

	/**
	 * Callback.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_lang( $item ): string {
		return esc_html( strtoupper( (string) $item['lang'] ) );
	}

	/**
	 * Callback.
	 *
	 * @param array<string,mixed> $item Row.
	 */
	protected function column_state( $item ): string {
		return 'done' === $item['state'] ? Ui::badge( __( 'Виконано', 'vextra-core' ), 'success' ) : Ui::badge( __( 'Новий', 'vextra-core' ), 'warning', '●' );
	}
}
