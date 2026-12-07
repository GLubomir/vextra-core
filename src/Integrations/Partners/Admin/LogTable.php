<?php
/**
 * "Журнал" tab: filters (GET, allow-listed), 50 per page, newest first, redacted context in <details>. Read-only: no delete action.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Admin;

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
		$pages = max( 1, (int) ceil( $data['total'] / self::PER_PAGE ) );

		echo '<form method="get" class="vx-pv-filters">';
		echo '<input type="hidden" name="page" value="' . esc_attr( ProtovarPage::SLUG ) . '"><input type="hidden" name="tab" value="log">';
		$this->select( 'level', 'Рівень', EventLog::LEVELS, $level );
		$this->select( 'type', 'Тип', EventLog::TYPES, $type );
		echo '<button class="button" type="submit">' . esc_html__( 'Фільтрувати', 'vextra-core' ) . '</button> ';
		/* translators: %d: rows */
		echo '<span class="description">' . esc_html( sprintf( __( 'Записів: %d. Зберігається 30 днів.', 'vextra-core' ), $data['total'] ) ) . '</span>';
		echo '</form>';

		echo '<div class="vx-pv-scroll"><table class="widefat striped vx-pv-log"><thead><tr>';
		foreach ( [ 'Час', 'Рівень', 'Тип', 'Повідомлення', 'Статус', 'мс' ] as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( array() === $data['rows'] ) {
			echo '<tr><td colspan="6">' . esc_html__( 'Записів немає.', 'vextra-core' ) . '</td></tr>';
		}
		foreach ( $data['rows'] as $row ) {
			$ts     = strtotime( (string) $row['created_at'] . ' UTC' );
			$lvl    = in_array( $row['level'], EventLog::LEVELS, true ) ? (string) $row['level'] : 'info';
			$ctx    = (string) ( $row['context'] ?? '' );
			$pretty = '';
			if ( '' !== $ctx ) {
				$decoded = json_decode( $ctx, true );
				$pretty  = null === $decoded ? $ctx : (string) wp_json_encode( $decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			}
			echo '<tr><td>' . esc_html( false === $ts ? '' : wp_date( 'Y-m-d H:i:s', $ts ) ) . '</td>';
			echo '<td><span class="vx-pv-badge vx-pv-badge--' . esc_attr( $lvl ) . '">' . esc_html( $lvl ) . '</span></td>';
			echo '<td>' . esc_html( (string) $row['type'] ) . '</td>';
			echo '<td>' . esc_html( (string) $row['message'] );
			if ( '' !== $pretty ) {
				echo '<details><summary>' . esc_html__( 'Контекст', 'vextra-core' ) . '</summary><pre>' . esc_html( $pretty ) . '</pre></details>';
			}
			echo '</td><td>' . esc_html( null === $row['status'] ? '' : (string) $row['status'] ) . '</td>';
			echo '<td>' . esc_html( null === $row['duration_ms'] ? '' : (string) $row['duration_ms'] ) . '</td></tr>';
		}
		echo '</tbody></table></div>';

		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				paginate_links(
					[
						'base'    => esc_url_raw( add_query_arg( 'paged', '%#%', $base_url ) ),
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
	 * Select.
	 *
	 * @param string            $name    Field name.
	 * @param string            $label   UA label.
	 * @param array<int,string> $options Allowed values.
	 * @param string            $current Selected.
	 */
	private function select( string $name, string $label, array $options, string $current ): void {
		echo '<label>' . esc_html( $label ) . ' <select name="' . esc_attr( $name ) . '"><option value="">' . esc_html__( 'усі', 'vextra-core' ) . '</option>';
		foreach ( $options as $o ) {
			echo '<option value="' . esc_attr( $o ) . '"' . selected( $current, $o, false ) . '>' . esc_html( $o ) . '</option>';
		}
		echo '</select></label> ';
	}
}
