<?php
/**
 * "Журнал" tab: filters (GET, allow-listed), 50 per page, newest first, redacted context in <details>. Read-only: no delete action.
 * Markup uses the shared admin UI layer (`Admin\Ui`, TASK-076b); query, filter params and pagination args are unchanged.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Admin;

use Vextra\Core\Admin\Ui;
use Vextra\Core\Integrations\Partners\EventLog;

final class LogTable {

	private const PER_PAGE = 50;

	public function render( string $base_url ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters, allow-listed below.
		$level = isset( $_GET['level'] ) ? sanitize_key( wp_unslash( $_GET['level'] ) ) : '';
		$type  = isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : '';
		$page  = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable
		$level = in_array( $level, EventLog::LEVELS, true ) ? $level : '';
		$type  = in_array( $type, EventLog::TYPES, true ) ? $type : '';

		$data  = EventLog::query(
			[
				'level' => $level,
				'type'  => $type,
			],
			$page,
			self::PER_PAGE
		);
		$total = (int) $data['total'];
		$pages = max( 1, (int) ceil( $total / self::PER_PAGE ) );

		// Filters card.
		$f  = '<form method="get" class="vx-filters"><input type="hidden" name="page" value="' . esc_attr( ProtovarPage::SLUG ) . '"><input type="hidden" name="tab" value="log">';
		$f .= $this->select( 'level', __( 'Рівень', 'vextra-core' ), EventLog::LEVELS, $level, __( 'Від найменш до найбільш важливого: налагодження, інформація, попередження, помилка. «Помилка» — збій, який треба розібрати.', 'vextra-core' ) );
		$f .= $this->select( 'type', __( 'Тип', 'vextra-core' ), EventLog::TYPES, $type, __( 'Джерело події: API, фід, імпорт, ціни, синхронізація, замовлення, вебхук, система.', 'vextra-core' ) );
		$f .= '<div class="vx-filters__btns"><button class="vx-btn vx-btn--primary" type="submit">' . esc_html__( 'Фільтрувати', 'vextra-core' ) . '</button>';
		$f .= '' !== $level || '' !== $type ? '<a class="vx-btn vx-btn--ghost" href="' . esc_url( $base_url ) . '">' . esc_html__( 'Скинути', 'vextra-core' ) . '</a>' : '';
		$f .= '</div></form>';
		echo Ui::card( __( 'Фільтри', 'vextra-core' ), $f, '', '', 'vx-card--filters' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped helpers.

		// Table.
		if ( array() === $data['rows'] ) {
			$reset = '' !== $level || '' !== $type ? '<a class="vx-btn vx-btn--secondary" href="' . esc_url( $base_url ) . '">' . esc_html__( 'Скинути фільтри', 'vextra-core' ) . '</a>' : '';
			$body  = '<div class="vx-empty"><span class="vx-empty__icon" aria-hidden="true">⌕</span><strong>' . esc_html( '' !== $reset ? __( 'Записів за цими фільтрами немає', 'vextra-core' ) : __( 'Записів ще немає', 'vextra-core' ) ) . '</strong><p>' . esc_html__( 'Журнал зберігається 30 днів. Події з\'являються після звернень до API, імпорту, синхронізації та передачі замовлень.', 'vextra-core' ) . '</p>' . $reset . '</div>';
			echo Ui::card( __( 'Події', 'vextra-core' ), $body ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			return;
		}

		$t = '<table class="vx-table vx-table--log"><thead><tr><th scope="col">' . esc_html__( 'Час', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Рівень', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Тип', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Повідомлення', 'vextra-core' ) . '</th><th scope="col" class="vx-num">HTTP</th><th scope="col" class="vx-num">' . esc_html__( 'мс', 'vextra-core' ) . '</th></tr></thead><tbody>';
		foreach ( $data['rows'] as $row ) {
			$ts     = strtotime( (string) $row['created_at'] . ' UTC' );
			$lvl    = in_array( $row['level'], EventLog::LEVELS, true ) ? (string) $row['level'] : 'info';
			$ctx    = (string) ( $row['context'] ?? '' );
			$pretty = '';
			if ( '' !== $ctx ) {
				$decoded = json_decode( $ctx, true );
				$pretty  = null === $decoded ? $ctx : (string) wp_json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			}
			$t .= '<tr><td class="vx-mono">' . esc_html( false === $ts ? '' : wp_date( 'd.m.Y H:i:s', $ts ) ) . '</td>';
			$t .= '<td>' . Ui::level_badge( $lvl ) . '</td>';
			$t .= '<td><span class="vx-chip">' . esc_html( Ui::type_label( (string) $row['type'] ) ) . '</span></td>';
			$t .= '<td class="vx-msg">' . esc_html( (string) $row['message'] );
			if ( '' !== $pretty ) {
				$t .= '<details class="vx-details"><summary>' . esc_html__( 'Контекст', 'vextra-core' ) . '</summary><pre class="vx-pre">' . esc_html( $pretty ) . '</pre></details>';
			}
			$t .= '</td><td class="vx-num">' . esc_html( null === $row['status'] ? '' : (string) $row['status'] ) . '</td>';
			$t .= '<td class="vx-num">' . esc_html( null === $row['duration_ms'] ? '' : (string) $row['duration_ms'] ) . '</td></tr>';
		}
		$t .= '</tbody></table>';

		$from = ( $page - 1 ) * self::PER_PAGE + 1;
		$to   = min( $total, $from + count( $data['rows'] ) - 1 );
		$prev = $page > 1 ? add_query_arg( 'paged', $page - 1, $this->filter_url( $base_url, $level, $type ) ) : '';
		$next = $page < $pages ? add_query_arg( 'paged', $page + 1, $this->filter_url( $base_url, $level, $type ) ) : '';
		$body = Ui::tablewrap( __( 'Журнал подій', 'vextra-core' ), $t ) . Ui::pager( $from, $to, $total, $prev, $next );
		echo Ui::card( __( 'Події', 'vextra-core' ), $body, __( 'Нові записи зверху. «Контекст» розгортає технічні деталі (секрети в журнал не потрапляють).', 'vextra-core' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
	}

	/**
	 * Base URL with the active filters (pager links keep them, same param names as before).
	 *
	 * @param string $base  Tab URL.
	 * @param string $level Level.
	 * @param string $type  Type.
	 */
	private function filter_url( string $base, string $level, string $type ): string {
		return add_query_arg(
			array_filter(
				[
					'level' => $level,
					'type'  => $type,
				]
			),
			$base
		);
	}

	/**
	 * Select field (label outside the tooltip).
	 *
	 * @param string            $name    Field name.
	 * @param string            $label   UA label.
	 * @param array<int,string> $options Allowed values.
	 * @param string            $current Selected.
	 * @param string            $tip     Tooltip text.
	 */
	private function select( string $name, string $label, array $options, string $current, string $tip ): string {
		$id  = 'vx-log-' . $name;
		$out = '<div class="vx-field"><span class="vx-label"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>' . Ui::tooltip( $label, $tip ) . '</span><select class="vx-input" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"><option value="">' . esc_html__( 'усі', 'vextra-core' ) . '</option>';
		foreach ( $options as $o ) {
			$text = 'level' === $name ? Ui::level_label( $o ) : Ui::type_label( $o );
			$out .= '<option value="' . esc_attr( $o ) . '"' . selected( $current, $o, false ) . '>' . esc_html( $text ) . '</option>';
		}
		return $out . '</select></div>';
	}
}
