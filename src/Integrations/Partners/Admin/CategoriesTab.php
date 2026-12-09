<?php
/**
 * «Категорії» tab of Vextra > Protovar (TASK-078): find partner categories instantly, map many at once to our category tree, toggle
 * import in bulk, and get warned (with a one-click fix) when the partner renumbers a mapped category.
 *
 * Render only: rows / counters / alerts come from `CategoryMapper` (the one implementation shared with the CLI). All ~456 rows are
 * rendered in one server pass; filtering, selection, the target picker and dirty tracking are client-side
 * (`assets/admin/protovar-categories.js`, loaded on this tab only). Save = one admin-post with one JSON field `changes`.
 * Partner names are untrusted feed text: escaped here, set with `textContent` in JS.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Admin;

use Vextra\Core\Admin\Ui;
use Vextra\Core\Integrations\Partners\Protovar\CategoryMapper;

final class CategoriesTab {

	/**
	 * Render the tab.
	 *
	 * @param string               $base_url Tab URL.
	 * @param array<string,string> $errors   Per-row errors of the last failed save (partner id => text).
	 */
	public function render( string $base_url, array $errors = [] ): void {
		unset( $base_url );
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui helpers and local builders return escaped HTML.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only counters of the redirect.
		$ignored = isset( $_GET['vx_ign'] ) ? absint( $_GET['vx_ign'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$feed = CategoryMapper::feed();
		$rows = CategoryMapper::rows();

		foreach ( $errors as $id => $msg ) {
			echo Ui::notice( 'error', '#' . $id . ' ' . $msg );
		}
		if ( $ignored > 0 ) {
			echo Ui::notice( 'warning', sprintf( 'Пропущено рядків: %d (категорій немає у фіді).', $ignored ) );
		}
		if ( array() === $rows ) {
			echo Ui::card(
				__( 'Зіставлення категорій', 'vextra-core' ),
				Ui::empty_state( __( 'Категорій партнера ще немає', 'vextra-core' ), __( 'Якщо фід ще не підключено — спершу перевірте вкладку «Огляд». Інакше завантажте категорії командою нижче: після цього тут з\'явиться список для зіставлення.', 'vextra-core' ) ) . '<p class="vx-hint"><code class="vx-code">wp vextra protovar feed-stats</code></p>'
			);
			return;
		}

		$sum = CategoryMapper::summary( $rows );
		echo $this->alerts( $rows );
		echo $this->header_card( $sum, (int) $feed['at'], $this->has_tree( $rows ) );
		echo $this->main_form( $rows, $sum );
	}

	/**
	 * Does the feed carry a hierarchy at all?
	 *
	 * @param array<int,array<string,mixed>> $rows Rows.
	 */
	private function has_tree( array $rows ): bool {
		foreach ( $rows as $r ) {
			if ( (int) $r['depth'] > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Warning block at the top: one card per renumbering alert with the one-click fixes.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows.
	 */
	private function alerts( array $rows ): string {
		$items = '';
		foreach ( $rows as $r ) {
			$a = $r['alert'];
			if ( ! is_array( $a ) ) {
				continue;
			}
			$saved = '«' . $a['saved_name'] . '»';
			$btns  = '';
			if ( 'moved' === $a['kind'] ) {
				$text = sprintf( 'Партнер змінив номер категорії: %1$s тепер #%2$d (було #%3$d). Нові товари з #%3$d не імпортуються, доки ви не підтвердите.', $saved, $a['new'], $a['old'] );
				$btns = $this->post_form(
					'vextra_pv_map_move',
					[
						'old' => (string) $a['old'],
						'new' => (string) $a['new'],
					],
					sprintf( 'Перенести мапінг на #%d', $a['new'] ),
					'vx-btn vx-btn--primary vx-btn--sm'
				);
			} elseif ( 'gone' === $a['kind'] ) {
				$text = sprintf( 'Категорії %1$s (#%2$d) більше немає у фіді%3$s. Нові товари з неї не імпортуються.', $saved, $a['old'], $a['missing'] ? '' : sprintf( ': тепер під цим номером «%s»', $a['now_name'] ) );
			} else {
				$text = sprintf( 'Назва %1$s (було #%2$d) тепер у кількох категоріях партнера (%3$s). Автоматично перенести неможливо: зніміть зіставлення і зіставте потрібну категорію вручну. Нові товари з #%2$d не імпортуються.', $saved, $a['old'], '#' . implode( ', #', array_map( 'intval', $a['candidates'] ) ) );
			}
			if ( ! $a['missing'] ) {
				$btns .= $this->post_form( 'vextra_pv_map_confirm', [ 'id' => (string) $a['old'] ], 'Це та сама категорія', 'vx-btn vx-btn--secondary vx-btn--sm' );
			}
			$btns  .= $this->post_form(
				'vextra_pv_map_confirm',
				[
					'id'   => (string) $a['old'],
					'mode' => 'unmap',
				],
				'Це інша категорія — зняти зіставлення',
				'vx-btn vx-btn--ghost vx-btn--sm'
			);
			$items .= '<li class="vx-pv-alert"><p>' . esc_html( $text ) . '</p><div class="vx-row">' . $btns . '</div></li>';
		}
		if ( '' === $items ) {
			return '';
		}
		return '<section class="vx-notice vx-notice--warning vx-pv-alerts" role="alert" aria-label="' . esc_attr__( 'Потрібна увага: партнер змінив категорії', 'vextra-core' ) . '"><span aria-hidden="true">!</span><div><strong>' . esc_html__( 'Потрібна увага: партнер змінив категорії', 'vextra-core' ) . '</strong><ul class="vx-pv-alerts__list">' . $items . '</ul></div></section>';
	}

	/**
	 * Small POST form (nonce + admin-post action).
	 *
	 * @param string               $action Action = nonce action.
	 * @param array<string,string> $fields Hidden fields.
	 * @param string               $label  Button text.
	 * @param string               $classes Button classes.
	 */
	private function post_form( string $action, array $fields, string $label, string $classes ): string {
		$h = '';
		foreach ( $fields as $k => $v ) {
			$h .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="vx-inline-form"><input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( $action ) ) . '">' . $h . '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Intro, steps and live counters.
	 *
	 * @param array<string,int> $sum  Summary.
	 * @param int               $at   Feed data time.
	 * @param bool              $tree Hierarchy present.
	 */
	private function header_card( array $sum, int $at, bool $tree ): string {
		$n     = static fn( int $v ): string => esc_html( number_format_i18n( $v ) );
		$steps = Ui::steps(
			[
				[
					'title'      => 'Знайдіть категорію партнера',
					'text'       => 'Пошук за назвою чи номером.',
					'done'       => false,
					'link'       => '#vx-pv-cat-search',
					'link_label' => 'До пошуку',
				],
				[
					'title'      => 'Оберіть, куди її покласти',
					'text'       => 'Категорія вашого магазину.',
					'done'       => false,
					'link'       => '#vx-pv-cat-table',
					'link_label' => 'До списку',
				],
				[
					'title'      => 'Увімкніть імпорт',
					'text'       => 'Лише для потрібних категорій.',
					'done'       => false,
					'link'       => '#vx-pv-cat-table',
					'link_label' => 'До списку',
				],
				[
					'title'      => 'Натисніть «Зберегти»',
					'text'       => 'До збереження нічого не змінюється.',
					'done'       => false,
					'link'       => '#vx-pv-save',
					'link_label' => 'До кнопки',
				],
			]
		);
		$stats = '<div class="vx-pv-stats">'
			. Ui::stat( 'Зіставлено', 'Скільки категорій партнера вже прив\'язано до категорії вашого магазину.', '<span data-pv-n="mapped">' . $n( $sum['mapped'] ) . '</span><span class="vx-pv-of"> з <span data-pv-n="total">' . $n( $sum['total'] ) . '</span></span>' )
			. Ui::stat( 'Імпорт увімкнено', 'Категорії, товари яких імпортуються в магазин. Не позначені категорії ніколи не імпортуються.', '<span data-pv-n="import">' . $n( $sum['import'] ) . '</span>' )
			. Ui::stat( 'Товарів у зіставлених', 'Кількість пропозицій партнера у зіставлених категоріях з усіх у фіді. Рахується по кожній категорії окремо: у батьківської — лише її власні товари.', '<span data-pv-n="offers_mapped">' . $n( $sum['offers_mapped'] ) . '</span><span class="vx-pv-of"> з ' . $n( $sum['offers_total'] ) . '</span>' )
			. Ui::stat( 'Потребує уваги', 'Категорії, де партнер змінив номер або назву. Їх товари не імпортуються, доки ви не підтвердите мапінг (блок угорі).', '<span data-pv-n="attention">' . $n( $sum['attention'] ) . '</span>' )
			. '</div>';
		$intro = '<p class="vx-hint">' . esc_html( 'Мапінг — це відповідність: категорія партнера → категорія вашого магазину. Імпортуються лише категорії з позначкою «Імпорт»; не зіставлені ігноруються. Збереження не запускає імпорт негайно, але наступна автоматична синхронізація (раз на 2 години) створить товари всіх категорій з увімкненим імпортом; повний імпорт вручну запускається на вкладці «Товари». Нові зіставлення за замовчуванням — без імпорту.' ) . '</p>';
		$flat  = $tree ? '' : '<p class="vx-hint">' . esc_html( 'Фід партнера не містить вкладеності категорій, тому список плоский: назви без шляху.' ) . '</p>';
		$at_tx = $at > 0 ? '<p class="vx-hint">' . esc_html( sprintf( 'Дані фіду: %s.', wp_date( 'd.m.Y H:i', $at ) ) ) . '</p>' : '';
		return Ui::card( __( 'Зіставлення категорій', 'vextra-core' ), $intro . $steps . $stats . $flat . $at_tx );
	}

	/**
	 * Toolbar + table + bars + picker + data, inside the save form.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows.
	 * @param array<string,int>              $sum  Summary.
	 */
	private function main_form( array $rows, array $sum ): string {
		$counts = [
			'all'      => count( $rows ),
			'unmapped' => 0,
			'mapped'   => 0,
			'import'   => 0,
			'offers'   => 0,
		];
		foreach ( $rows as $r ) {
			++$counts[ (int) $r['term'] > 0 ? 'mapped' : 'unmapped' ];
			$counts['import'] += $r['import'] && (int) $r['term'] > 0 ? 1 : 0;
			$counts['offers'] += (int) $r['offers'] > 0 ? 1 : 0;
		}
		$labels  = [
			'all'      => 'Усі',
			'unmapped' => 'Не зіставлені',
			'mapped'   => 'Зіставлені',
			'import'   => 'Імпорт увімкнено',
			'offers'   => 'Є товари',
		];
		$filters = '<div class="vx-seg vx-pv-filters" role="group" aria-label="' . esc_attr__( 'Фільтр категорій', 'vextra-core' ) . '">';
		foreach ( $labels as $key => $label ) {
			$filters .= '<button type="button" class="vx-seg__a vx-pv-f" data-f="' . esc_attr( $key ) . '" aria-pressed="' . ( 'all' === $key ? 'true' : 'false' ) . '">' . esc_html( $label ) . ' <span class="vx-count vx-count--zero" data-pv-c="' . esc_attr( $key ) . '">' . esc_html( (string) $counts[ $key ] ) . '</span></button>';
		}
		$filters .= '</div>';

		$toolbar = '<div class="vx-pv-toolbar"><div class="vx-field vx-pv-search"><label class="vx-label" for="vx-pv-cat-search">' . esc_html__( 'Пошук', 'vextra-core' ) . '</label><input type="search" id="vx-pv-cat-search" class="vx-input vx-input--search" autocomplete="off" placeholder="' . esc_attr__( 'Назва, ID або категорія магазину', 'vextra-core' ) . '"></div>' . $filters . '<p class="vx-hint vx-pv-shown" id="vx-pv-shown" role="status" aria-live="polite"></p></div>';

		$bulk = '<div class="vx-pv-bulk" id="vx-pv-bulk" hidden role="region" aria-label="' . esc_attr__( 'Дії з вибраними', 'vextra-core' ) . '"><strong id="vx-pv-bulk-n" aria-live="polite"></strong>'
			. '<button type="button" class="vx-btn vx-btn--secondary vx-btn--sm" id="vx-pv-bulk-assign" aria-haspopup="listbox">' . esc_html__( 'Призначити категорію…', 'vextra-core' ) . '</button>'
			. '<button type="button" class="vx-btn vx-btn--secondary vx-btn--sm" id="vx-pv-bulk-on">' . esc_html__( 'Імпорт: увімкнути', 'vextra-core' ) . '</button>'
			. '<button type="button" class="vx-btn vx-btn--secondary vx-btn--sm" id="vx-pv-bulk-off">' . esc_html__( 'Імпорт: вимкнути', 'vextra-core' ) . '</button>'
			. '<button type="button" class="vx-btn vx-btn--ghost vx-btn--danger vx-btn--sm" id="vx-pv-bulk-unmap">' . esc_html__( 'Зняти зіставлення', 'vextra-core' ) . '</button>'
			. '<button type="button" class="vx-btn vx-btn--ghost vx-btn--sm" id="vx-pv-bulk-clear">' . esc_html__( 'Скасувати вибір', 'vextra-core' ) . '</button></div>';

		$table = '<table class="vx-table vx-table--map vx-pv-table" id="vx-pv-cat-table"><thead><tr>'
			. '<th scope="col" class="vx-pv-c-sel"><input type="checkbox" id="vx-pv-all" aria-label="' . esc_attr__( 'Вибрати всі показані', 'vextra-core' ) . '" title="' . esc_attr__( 'Вибрати всі показані', 'vextra-core' ) . '"></th>'
			. '<th scope="col" class="vx-pv-c-id">ID</th>'
			. '<th scope="col">' . esc_html__( 'Категорія партнера', 'vextra-core' ) . '</th>'
			. '<th scope="col" class="vx-num">' . esc_html__( 'Товарів', 'vextra-core' ) . ' ' . Ui::tooltip( 'Товарів', 'Скільки пропозицій партнера в цій категорії (у дужках — разом з підкатегоріями). Рахується за останнім оновленням фіду.' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Категорія магазину', 'vextra-core' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Імпорт', 'vextra-core' ) . ' ' . Ui::tooltip( 'Імпорт', 'Позначте, щоб товари цієї категорії імпортувались у магазин. Без позначки категорія лише зіставлена — товари не створюються. Потрібна категорія магазину.' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Стан', 'vextra-core' ) . '</th>'
			. '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$table .= $this->row( $r );
		}
		$table .= '</tbody></table>';

		$empty = Ui::empty_state( 'Нічого не знайдено', 'Спробуйте іншу назву або зніміть фільтр.', '', 'vx-pv-empty', true );
		$zero  = Ui::empty_state( 'Ще нічого не зіставлено', 'Почніть з пошуку: знайдіть категорію партнера, оберіть для неї категорію магазину і збережіть.', '', 'vx-pv-zero', $sum['mapped'] > 0 );
		$msg   = '<div class="vx-notice vx-notice--warning" id="vx-pv-msg" role="status" hidden><span aria-hidden="true">!</span><p></p></div>';

		$body = $toolbar . $bulk . $msg . $zero . $empty . Ui::tablewrap( __( 'Категорії партнера', 'vextra-core' ), $table, 'vx-tablewrap--tall' );

		$picker = '<div class="vx-pv-picker" id="vx-pv-picker" hidden role="dialog" aria-label="' . esc_attr__( 'Категорія магазину', 'vextra-core' ) . '"><input type="text" class="vx-input" id="vx-pv-pk-input" role="combobox" aria-expanded="true" aria-controls="vx-pv-pk-list" aria-autocomplete="list" autocomplete="off" aria-label="' . esc_attr__( 'Пошук категорії магазину', 'vextra-core' ) . '" placeholder="' . esc_attr__( 'Назва категорії магазину', 'vextra-core' ) . '"><ul class="vx-pv-pk-list" id="vx-pv-pk-list" role="listbox" aria-label="' . esc_attr__( 'Категорії магазину', 'vextra-core' ) . '"></ul><p class="vx-hint" id="vx-pv-pk-hint"></p></div>';

		$terms = [];
		foreach ( CategoryMapper::terms() as $id => $t ) {
			$terms[] = [ $id, $t['name'], $t['path'], $t['depth'] ];
		}
		$json = '<script type="application/json" id="vx-pv-terms">' . wp_json_encode( $terms, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE ) . '</script>';

		$out  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="vx-pv-map" class="vx-stack">';
		$out .= '<input type="hidden" name="action" value="vextra_pv_save_map">' . wp_nonce_field( 'vextra_pv_save_map', '_wpnonce', true, false ) . '<input type="hidden" name="changes" id="vx-pv-changes" value="">';
		$out .= Ui::card( __( 'Категорії партнера', 'vextra-core' ), $body, __( 'Позначте рядки галочками, щоб призначити їм одну категорію магазину або змінити імпорт одразу для багатьох.', 'vextra-core' ) );
		$out .= '<div class="vx-actionbar" id="vx-pv-save" role="group" aria-label="' . esc_attr__( 'Дії', 'vextra-core' ) . '"><button type="submit" class="vx-btn vx-btn--primary" id="vx-pv-save-btn" disabled>' . esc_html__( 'Зберегти зміни (0)', 'vextra-core' ) . '</button><button type="button" class="vx-btn vx-btn--ghost" id="vx-pv-reset" hidden>' . esc_html__( 'Скасувати зміни', 'vextra-core' ) . '</button><span class="vx-hint" id="vx-pv-save-hint">' . esc_html__( 'Змін немає.', 'vextra-core' ) . '</span></div>';
		$out .= $picker . $json . '</form>';
		return $out;
	}

	/**
	 * One table row.
	 *
	 * @param array<string,mixed> $r Row from CategoryMapper::rows().
	 */
	private function row( array $r ): string {
		$id     = (int) $r['id'];
		$locked = 'renumbered' === $r['status'];
		$term   = (int) $r['term'];
		$hay    = mb_strtolower( $id . ' ' . $r['path'], 'UTF-8' ); // JS appends the CURRENT target path.
		$name   = (string) $r['name'];
		$sub    = (int) $r['subtree_offers'] > (int) $r['offers'] ? ' <span class="vx-hint">(' . esc_html( number_format_i18n( (int) $r['subtree_offers'] ) ) . ')</span>' : '';
		$target = $locked ? '<button type="button" class="vx-btn vx-btn--secondary vx-btn--sm vx-pv-target" disabled>' . esc_html( '' !== (string) $r['term_path'] ? (string) $r['term_path'] : 'Не зіставлено' ) . '</button>'
			: '<button type="button" class="vx-btn vx-btn--secondary vx-btn--sm vx-pv-target" aria-haspopup="listbox" aria-label="' . esc_attr( 'Категорія магазину для «' . $name . '»' ) . '">' . esc_html( $term > 0 ? (string) $r['term_path'] : ( $r['term_gone'] ? 'Категорію видалено' : 'Не зіставлено' ) ) . '</button>';
		$note   = $locked ? '<span class="vx-hint">' . esc_html__( 'Див. попередження угорі сторінки.', 'vextra-core' ) . '</span>' : ( $r['term_gone'] ? '<span class="vx-error">' . esc_html__( 'Категорію магазину видалено — оберіть іншу.', 'vextra-core' ) . '</span>' : '' );
		$kids   = $r['has_children'] && ! $locked ? ' <button type="button" class="vx-btn vx-btn--ghost vx-btn--sm vx-pv-sub">' . esc_html__( '+ підкатегорії', 'vextra-core' ) . '</button>' : '';
		$badge  = $locked ? Ui::badge( 'Потребує уваги', 'warning' ) : ( $term > 0 ? Ui::badge( 'Зіставлено', 'success' ) : ( $r['term_gone'] ? Ui::badge( 'Категорію видалено', 'warning' ) : Ui::badge( 'Не зіставлено', 'neutral' ) ) );
		$path   = (int) $r['depth'] > 0 ? '<span class="vx-pv-path">' . esc_html( (string) $r['path'] ) . '</span>' : '';
		return sprintf(
			'<tr class="vx-pv-row%1$s" data-id="%2$d" data-s="%3$s" data-term="%4$d" data-import="%5$d" data-o-term="%4$d" data-o-import="%5$d" data-offers="%6$d" data-parent="%7$d" data-lock="%8$d" data-status="%9$s" style="--vx-pv-d:%10$d">'
			. '<td class="vx-pv-c-sel"><input type="checkbox" class="vx-pv-sel" aria-label="%11$s"%12$s></td>'
			. '<td class="vx-mono vx-pv-c-id">%2$d</td>'
			. '<td class="vx-pv-c-name"><div class="vx-pv-name" title="%13$s"><span class="vx-pv-nm">%14$s</span>%15$s%16$s%17$s</div></td>'
			. '<td class="vx-num">%6$s%18$s</td>'
			. '<td>%19$s%20$s</td>'
			. '<td><input type="checkbox" class="vx-pv-imp" aria-label="%21$s"%22$s%23$s></td>'
			. '<td class="vx-pv-c-st">%24$s</td></tr>',
			$locked ? ' is-locked' : '',
			$id,
			esc_attr( $hay ),
			$term,
			$r['import'] ? 1 : 0,
			(int) $r['offers'],
			(int) $r['parent'],
			$locked ? 1 : 0,
			esc_attr( (string) $r['status'] ),
			(int) $r['depth'],
			esc_attr( 'Вибрати: ' . $name ),
			$locked ? ' disabled' : '',
			esc_attr( 'ID ' . $id . ' · ' . $r['path'] ),
			esc_html( $name ),
			$path,
			$kids,
			'',
			$sub,
			$target,
			$note,
			esc_attr( 'Імпорт: ' . $name ),
			$r['import'] ? ' checked' : '',
			$locked ? ' disabled' : '',
			$badge
		);
	}
}
