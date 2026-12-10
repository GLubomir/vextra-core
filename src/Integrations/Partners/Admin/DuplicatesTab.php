<?php
/**
 * «Дублікати» tab of Vextra > Protovar (TASK-085): the same product listed by the partner under 2+ offer ids.
 *
 * Reads only the stored list (DupReview::stored(), written by the refresh job) + one query for the applied view: nothing is computed on a
 * page view. Views (GET `view`): open sets (tier filter, name search, 20 per page), applied losers, «не дублікати» pairs, «потребує уваги».
 * Writes go through admin-post.php: `manage_woocommerce` first (403), a distinct nonce per action (403), then every posted value is
 * validated against the stored data (set key must exist, winner must be a member, losers re-read from the stored list). Every stored /
 * product string is escaped late. Assets: `vx-admin.css` + `protovar-dups.{css,js}` (this tab only, Admin\Assets).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Admin;

use Vextra\Core\Admin\Ui;
use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Partners\Protovar\DupApplier;
use Vextra\Core\Integrations\Partners\Protovar\DupFinder;
use Vextra\Core\Integrations\Partners\Protovar\DupReview;
use Vextra\Core\Integrations\Partners\Protovar\Sync;

final class DuplicatesTab {

	public const PER_PAGE  = 20;
	public const BULK_MAX  = 50;
	public const BULK_TIME = 25;
	private const CAP      = 'manage_woocommerce';
	private const VIEWS    = [ 'open', 'applied', 'notdup', 'attention' ];
	private const ERRORS   = [
		'vx_pv_no_redirections' => 'dup_noredir',
		'vx_pv_dup_ru'          => 'dup_ru',
		'vx_pv_dup_loop'        => 'dup_loop',
		'vx_pv_dup_slug'        => 'dup_slug',
		'vx_pv_dup_swap_gate'   => 'dup_swap_gate',
		'vx_pv_dup_big'         => 'dup_big',
	];

	public function register(): void {
		add_action( 'admin_post_vextra_pv_dup_refresh', [ $this, 'handle_refresh' ] );
		add_action( 'admin_post_vextra_pv_dup_notdup', [ $this, 'handle_notdup' ] );
		add_action( 'admin_post_vextra_pv_dup_notdup_undo', [ $this, 'handle_notdup_undo' ] );
		add_action( 'admin_post_vextra_pv_dup_apply', [ $this, 'handle_apply' ] );
		add_action( 'admin_post_vextra_pv_dup_bulk', [ $this, 'handle_bulk' ] );
		add_action( 'admin_post_vextra_pv_dup_undo', [ $this, 'handle_undo' ] );
		add_action( 'admin_post_vextra_pv_dup_swap', [ $this, 'handle_swap' ] );
	}

	/**
	 * Notice codes (translated).
	 *
	 * @param string $code Code.
	 */
	public static function notice( string $code ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display counters only.
		$n = isset( $_GET['n'] ) ? absint( $_GET['n'] ) : 0;
		$m = isset( $_GET['m'] ) ? absint( $_GET['m'] ) : 0;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$map = [
			'dup_queued'    => [ 'success', __( 'Оновлення списку дублікатів поставлено в чергу.', 'vextra-core' ) ],
			'dup_already'   => [ 'warning', __( 'Оновлення списку дублікатів уже в черзі.', 'vextra-core' ) ],
			'dup_noqueue'   => [ 'error', __( 'Action Scheduler недоступний.', 'vextra-core' ) ],
			'dup_notdup'    => [ 'success', __( 'Набір позначено «Не дублікати»: ці пари більше не пропонуватимуться.', 'vextra-core' ) ],
			'dup_restored'  => [ 'success', __( 'Пару повернуто: вона знову може потрапити до списку після оновлення.', 'vextra-core' ) ],
			'dup_stale'     => [ 'warning', __( 'Дані набору застаріли: натисніть «Оновити» і спробуйте ще раз.', 'vextra-core' ) ],
			/* translators: 1: products, 2: redirects */
			'dup_applied'   => [ 'success', sprintf( __( 'Застосовано: %1$d товар(ів) стали чернетками, записано 301: %2$d.', 'vextra-core' ), $n, $m ) ],
			/* translators: 1: sets applied, 2: sets failed */
			'dup_bulk'      => [ $m > 0 ? 'warning' : 'success', sprintf( __( 'Точні збіги: застосовано наборів %1$d, не застосовано %2$d (подробиці в Журналі). Решта — наступним натисканням.', 'vextra-core' ), $n, $m ) ],
			'dup_undone'    => [ 'success', __( 'Дубль повернуто: перенаправлення видалено, товар опубліковано (або залишено чернеткою з причиною, якщо не проходить перевірку).', 'vextra-core' ) ],
			'dup_swapped'   => [ 'success', __( 'Переможця змінено: усі дублі набору тепер ведуть напряму на новий товар.', 'vextra-core' ) ],
			'dup_failed'    => [ 'error', __( 'Дію не виконано, нічого не змінено: подробиці в Журналі.', 'vextra-core' ) ],
			'dup_noredir'   => [ 'error', __( 'Модуль «Перенаправлення» Rank Math вимкнено: дублі не застосовано, нічого не змінено.', 'vextra-core' ) ],
			'dup_ru'        => [ 'error', __( 'RU-версія дубля опублікована, а RU-версія переможця — ні: RU не перенаправляється на UA. Оберіть іншого переможця або опублікуйте його RU-версію.', 'vextra-core' ) ],
			'dup_loop'      => [ 'error', __( 'Адреса переможця сама має перенаправлення: це створило б ланцюжок. Нічого не змінено.', 'vextra-core' ) ],
			'dup_slug'      => [ 'error', __( 'Початкову адресу дубля вже зайнято іншим записом: повернення скасовано (без «-2»).', 'vextra-core' ) ],
			'dup_swap_gate' => [ 'error', __( 'Новий переможець не пройде публікацію (SKU / ціна / фото): зміну скасовано.', 'vextra-core' ) ],
			'dup_big'       => [ 'error', __( 'Набір завеликий: потребує перегляду вручну.', 'vextra-core' ) ],
			'dup_gate_ack'  => [ 'warning', __( 'Обраний переможець має noindex, а інший товар набору індексується: поставте позначку підтвердження, щоб застосувати.', 'vextra-core' ) ],
			'dup_confirm'   => [ 'warning', __( 'Сайт відкритий для індексації: введіть слово підтвердження, щоб змінити перенаправлення.', 'vextra-core' ) ],
			'dup_busy'      => [ 'warning', __( 'Зараз триває синхронізація — спробуйте пізніше.', 'vextra-core' ) ],
			'dup_dump'      => [ 'error', __( 'Резервну копію БД не створено: масове застосування скасовано.', 'vextra-core' ) ],
		];
		return isset( $map[ $code ] ) ? Ui::notice( $map[ $code ][0], $map[ $code ][1] ) : '';
	}

	/**
	 * Render.
	 *
	 * @param string $base_url Tab URL.
	 */
	public function render( string $base_url ): void {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui helpers and local builders return escaped HTML.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET filters, allow-listed.
		$view   = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'open';
		$view   = in_array( $view, self::VIEWS, true ) ? $view : 'open';
		$tier   = isset( $_GET['tier'] ) ? sanitize_key( wp_unslash( $_GET['tier'] ) ) : '';
		$tier   = in_array( $tier, DupFinder::TIERS, true ) ? $tier : '';
		$search = isset( $_GET['s'] ) ? mb_substr( sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ), 0, 100 ) : '';
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$list    = DupReview::stored();
		$notdup  = DupReview::notdup();
		$applied = DupReview::applied();
		$alerts  = DupReview::active_alerts();
		$exact   = 0;
		$likely  = 0;
		foreach ( $list['sets'] as $s ) {
			if ( 'exact' === ( $s['tier'] ?? '' ) ) {
				++$exact;
			} else {
				++$likely;
			}
		}
		$losers = 0;
		foreach ( $applied as $l ) {
			$losers += count( $l );
		}
		$n     = static fn( int $v ): string => esc_html( number_format_i18n( $v ) );
		$info  = Ui::dl(
			[
				[ __( 'Точні збіги', 'vextra-core' ), $n( $exact ), __( 'Однакові назва, бренд і характеристики (включно з упаковкою): той самий товар під різними номерами партнера.', 'vextra-core' ) ],
				[ __( 'Ймовірні збіги', 'vextra-core' ), $n( $likely ), __( 'Однакові назва і бренд, характеристики відрізняються лише розмірами / упаковкою або є спільне фото. Перевірте відмінності перед застосуванням.', 'vextra-core' ) ],
				[ __( 'Застосовано (дублів)', 'vextra-core' ), $n( $losers ) ],
				[ __( 'Не дублікати (пар)', 'vextra-core' ), $n( count( $notdup ) ) ],
				[ __( 'Потребує уваги', 'vextra-core' ), $n( count( $alerts ) ) ],
				[ __( 'Оновлено', 'vextra-core' ), esc_html( $list['at'] > 0 ? wp_date( 'd.m.Y H:i', $list['at'] ) : '—' ) ],
			]
		);
		$info .= '<div class="vx-row">' . $this->form( 'vextra_pv_dup_refresh', [], __( 'Оновити', 'vextra-core' ), 'vx-btn vx-btn--secondary' ) . '</div>';
		echo Ui::card( __( 'Дублікати', 'vextra-core' ), $info, __( 'Список будується з уже імпортованих товарів (без фіду) після кожної повної синхронізації або кнопкою «Оновити» (у черзі).', 'vextra-core' ) );

		$url = static fn( array $q ): string => add_query_arg( $q, $base_url );
		echo Ui::seg(
			[
				[
					'label'   => __( 'Відкриті', 'vextra-core' ),
					'url'     => $url( [ 'view' => 'open' ] ),
					'current' => 'open' === $view,
					'count'   => count( $list['sets'] ),
				],
				[
					'label'   => __( 'Застосовані', 'vextra-core' ),
					'url'     => $url( [ 'view' => 'applied' ] ),
					'current' => 'applied' === $view,
					'count'   => $losers,
				],
				[
					'label'   => __( 'Не дублікати', 'vextra-core' ),
					'url'     => $url( [ 'view' => 'notdup' ] ),
					'current' => 'notdup' === $view,
					'count'   => count( $notdup ),
				],
				[
					'label'   => __( 'Потребує уваги', 'vextra-core' ),
					'url'     => $url( [ 'view' => 'attention' ] ),
					'current' => 'attention' === $view,
					'count'   => count( $alerts ),
				],
			],
			__( 'Вигляд списку дублікатів', 'vextra-core' )
		);

		if ( 'open' === $view ) {
			$this->render_open( $list, $tier, $search, $page, $base_url );
		} elseif ( 'notdup' === $view ) {
			$this->render_notdup( $notdup );
		} else {
			$this->render_applied( $applied, $alerts, 'attention' === $view );
		}
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Open sets.
	 *
	 * @param array<string,mixed> $data     Stored list.
	 * @param string              $tier     Tier filter.
	 * @param string              $search   Search.
	 * @param int                 $page     Page.
	 * @param string              $base_url Tab URL.
	 */
	private function render_open( array $data, string $tier, string $search, int $page, string $base_url ): void {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped builders.
		$f  = '<form method="get" class="vx-filters"><input type="hidden" name="page" value="' . esc_attr( ProtovarPage::SLUG ) . '"><input type="hidden" name="tab" value="duplicates"><input type="hidden" name="view" value="open">';
		$f .= '<label class="vx-field"><span class="vx-label">' . esc_html__( 'Збіг', 'vextra-core' ) . '</span><select class="vx-select" name="tier"><option value="">' . esc_html__( 'Усі', 'vextra-core' ) . '</option><option value="exact"' . selected( $tier, 'exact', false ) . '>' . esc_html__( 'Точні', 'vextra-core' ) . '</option><option value="likely"' . selected( $tier, 'likely', false ) . '>' . esc_html__( 'Ймовірні', 'vextra-core' ) . '</option></select></label>';
		$f .= '<label class="vx-field"><span class="vx-label">' . esc_html__( 'Назва', 'vextra-core' ) . '</span><input class="vx-input vx-input--search" type="search" name="s" value="' . esc_attr( $search ) . '"></label>';
		$f .= '<div class="vx-filters__btns"><button class="vx-btn vx-btn--primary" type="submit">' . esc_html__( 'Показати', 'vextra-core' ) . '</button>';
		$f .= '' !== $search || '' !== $tier ? '<a class="vx-btn vx-btn--ghost" href="' . esc_url( $base_url ) . '">' . esc_html__( 'Скинути', 'vextra-core' ) . '</a>' : '';
		$f .= '</div></form>';
		echo Ui::card( __( 'Фільтр', 'vextra-core' ), $f, '', '', 'vx-card--filters' );

		$open = [];
		foreach ( $data['sets'] as $key => $s ) {
			if ( ! is_array( $s ) || ! DupReview::valid_key( (string) $key ) || ( '' !== $tier && $tier !== $s['tier'] ) ) {
				continue;
			}
			if ( '' !== $search ) {
				$hit = false;
				foreach ( (array) $s['members'] as $m ) {
					$hit = $hit || false !== mb_stripos( (string) $m['name'], $search );
				}
				if ( ! $hit ) {
					continue;
				}
			}
			$open[ (string) $key ] = $s;
		}
		$total = count( $open );
		$pages = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$page  = min( $page, $pages );
		$rows  = array_slice( $open, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE, true );
		echo $this->bulk_bar( $data );
		if ( array() === $rows ) {
			echo Ui::card( __( 'Набори дублів', 'vextra-core' ), Ui::empty_state( '' !== $search || '' !== $tier ? __( 'Нічого не знайдено', 'vextra-core' ) : __( 'Дублів не знайдено', 'vextra-core' ), __( 'Набори з\'являються після оновлення, коли той самий товар імпортовано під кількома номерами партнера.', 'vextra-core' ) ) );
			return;
		}
		$this->prime( $rows );
		foreach ( $rows as $key => $s ) {
			echo $this->set_card( (string) $key, $s );
		}
		$from = ( $page - 1 ) * self::PER_PAGE + 1;
		$args = array_filter(
			[
				'view' => 'open',
				'tier' => $tier,
				's'    => '' !== $search ? rawurlencode( $search ) : '',
			]
		);
		$base = add_query_arg( $args, $base_url );
		echo Ui::pager( $from, $from + count( $rows ) - 1, $total, $page > 1 ? add_query_arg( 'paged', $page - 1, $base ) : '', $page < $pages ? add_query_arg( 'paged', $page + 1, $base ) : '' );
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Sets eligible for the bulk «apply recommendations»: tier exact, not too big, suggested winner without the index-gate warning.
	 *
	 * @param array<string,mixed> $data Stored list.
	 * @return array<string,array<string,mixed>>
	 */
	public static function bulk_sets( array $data ): array {
		return array_filter(
			(array) $data['sets'],
			static fn( $s ): bool => is_array( $s ) && 'exact' === ( $s['tier'] ?? '' ) && empty( $s['big'] ) && empty( $s['gate_warn'] )
		);
	}

	/**
	 * Bulk bar (exact tier only, confirm with the number of products that leave the catalog).
	 *
	 * @param array<string,mixed> $data Stored list.
	 */
	private function bulk_bar( array $data ): string {
		$sets = self::bulk_sets( $data );
		if ( array() === $sets ) {
			return '';
		}
		$take   = array_slice( $sets, 0, self::BULK_MAX, true );
		$losers = 0;
		foreach ( $take as $s ) {
			$losers += count( (array) $s['members'] ) - 1;
		}
		$label   = sprintf( /* translators: %d: sets */ __( 'Застосувати рекомендації для точних збігів (%d)', 'vextra-core' ), count( $sets ) );
		$confirm = sprintf( /* translators: 1: products, 2: sets */ __( 'З каталогу буде прибрано %1$d товар(ів) (UA + їхні RU-версії) з %2$d наборів: чернетки + 301 на рекомендованого переможця. Продовжити?', 'vextra-core' ), $losers, count( $take ) );
		$hint    = count( $sets ) > self::BULK_MAX ? '<span class="vx-hint">' . esc_html( sprintf( /* translators: %d: max */ __( 'За один раз — до %d наборів; решта — наступним натисканням.', 'vextra-core' ), self::BULK_MAX ) ) . '</span>' : '';
		return '<div class="vx-actionbar vx-dup-bulk">' . $this->form( 'vextra_pv_dup_bulk', [ 'expect' => (string) count( $sets ) ], $label, 'vx-btn vx-btn--primary', $confirm ) . $hint . '<span class="vx-hint">' . esc_html__( 'Лише точні збіги, де рекомендований переможець проходить індекс-гейт. Ймовірні збіги — по одному.', 'vextra-core' ) . '</span></div>';
	}

	/**
	 * One set card.
	 *
	 * @param string              $key Key.
	 * @param array<string,mixed> $s   Set.
	 */
	private function set_card( string $key, array $s ): string {
		$sug   = (int) $s['suggested'];
		$title = (string) ( $s['members'][ $sug ]['name'] ?? '' );
		$head  = ( 'exact' === $s['tier'] ? Ui::badge( __( 'точний збіг', 'vextra-core' ), 'success' ) : Ui::badge( __( 'ймовірний збіг', 'vextra-core' ), 'warning' ) )
			. ( ! empty( $s['big'] ) ? ' ' . Ui::badge( __( 'потребує перегляду', 'vextra-core' ), 'danger' ) : '' );
		$t     = '<table class="vx-table vx-dup__table"><thead><tr><th scope="col">' . esc_html__( 'Переможець', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Товар', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Пропозиція', 'vextra-core' ) . '</th><th scope="col" class="vx-num">' . esc_html__( 'Ціна', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Наявність', 'vextra-core' ) . '</th><th scope="col" class="vx-num">' . esc_html__( 'Фото', 'vextra-core' ) . '</th><th scope="col" class="vx-num">' . esc_html__( 'Текст', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Індексація', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Категорія', 'vextra-core' ) . '</th></tr></thead><tbody>';
		foreach ( (array) $s['members'] as $id => $m ) {
			$id     = (int) $id;
			$radio  = '<input type="radio" class="vx-dup__radio" name="winner" value="' . esc_attr( (string) $id ) . '" form="vx-dup-' . esc_attr( $key ) . '" data-idx="' . esc_attr( (string) (int) $m['idx'] ) . '"' . checked( $id, $sug, false ) . ( ! empty( $s['big'] ) ? ' disabled' : '' ) . ' aria-label="' . esc_attr( sprintf( /* translators: %s: product name */ __( 'Переможець: %s', 'vextra-core' ), (string) $m['name'] ) ) . '">';
			$thumb  = (int) $m['thumb'] > 0 ? wp_get_attachment_image(
				(int) $m['thumb'],
				[ 48, 48 ],
				false,
				[
					'loading' => 'lazy',
					'class'   => 'vx-dup__thumb',
					'alt'     => '',
				]
			) : '';
			$cat    = (int) $m['cat'] > 0 ? get_term_field( 'name', (int) $m['cat'], 'product_cat' ) : '';
			$stock  = 'instock' === $m['stock'] ? Ui::badge( __( 'є', 'vextra-core' ), 'success' ) : Ui::badge( __( 'немає', 'vextra-core' ), 'neutral' );
			$gate   = 1 === (int) $m['idx'] ? Ui::badge( __( 'index', 'vextra-core' ), 'success' ) : Ui::badge( __( 'noindex', 'vextra-core' ), 'neutral' );
			$sugtag = $id === $sug ? ' ' . Ui::badge( __( 'рекомендовано', 'vextra-core' ), 'info' ) : '';
			$t     .= '<tr class="vx-dup__row' . ( $id === $sug ? ' is-winner' : '' ) . '"><td>' . $radio . '</td>'
				. '<td class="vx-dup__name"><div class="vx-dup__cell">' . $thumb . '<span><a class="vx-link" href="' . esc_url( (string) $m['url'] ) . '" target="_blank" rel="noopener">' . esc_html( (string) $m['name'] ) . '</a>' . $sugtag . '<span class="vx-hint">#' . esc_html( (string) $id ) . ( '' !== (string) $m['gkey'] ? ' · ' . esc_html( substr( (string) $m['gkey'], 0, 8 ) ) : '' ) . '</span></span></div></td>'
				. '<td class="vx-mono">' . esc_html( (string) $m['offer'] ) . '</td>'
				. '<td class="vx-num">' . esc_html( number_format_i18n( (float) $m['price'], 0 ) . ' ₴' ) . '</td>'
				. '<td>' . $stock . '</td>'
				. '<td class="vx-num">' . esc_html( (string) (int) $m['pics'] ) . ( (int) $m['shared'] > 0 ? ' <span class="vx-hint">' . esc_html( sprintf( /* translators: %d: shared pictures */ __( '(%d спільн.)', 'vextra-core' ), (int) $m['shared'] ) ) . '</span>' : '' ) . '</td>'
				. '<td class="vx-num">' . esc_html( '~' . number_format_i18n( (int) $m['text'] ) ) . '</td>'
				. '<td>' . $gate . '</td>'
				. '<td>' . esc_html( is_string( $cat ) ? $cat : '' ) . '</td></tr>';
		}
		$t   .= '</tbody></table>';
		$body = Ui::tablewrap( __( 'Товари набору', 'vextra-core' ), $t );
		if ( array() !== (array) $s['diff'] ) {
			$body .= '<p class="vx-dup__diff">' . esc_html( sprintf( /* translators: %s: param names */ __( 'Відрізняється: %s. Якщо це різні розміри / кольори — краще об\'єднати їх у товар з варіаціями («Можливі групи»), а не перенаправляти.', 'vextra-core' ), implode( ', ', array_map( 'strval', (array) $s['diff'] ) ) ) ) . '</p>';
		}
		if ( ! empty( $s['gate_warn'] ) ) {
			$body .= Ui::notice( 'warning', __( 'Рекомендований переможець не проходить індекс-гейт (noindex), а інший товар набору проходить: після застосування товар може випасти з пошуку. Перевірте вибір.', 'vextra-core' ) );
		}
		$idx = array_unique( array_map( static fn( $m ): int => (int) ( $m['idx'] ?? 0 ), (array) $s['members'] ) );
		if ( count( $idx ) > 1 && empty( $s['big'] ) ) { // Only a set with mixed gate results can produce the warning (JS shows it for the chosen winner).
			$body .= '<p class="vx-hint vx-dup__gatewarn"' . ( empty( $s['gate_warn'] ) ? ' hidden' : '' ) . '>' . esc_html__( 'Обраний переможець має noindex, а інший товар набору індексується: товар може випасти з пошуку.', 'vextra-core' )
				. ' <label class="vx-dup-ack"><input type="checkbox" name="gate_ack" value="1" form="vx-dup-' . esc_attr( $key ) . '"> ' . esc_html__( 'Підтверджую вибір переможця з noindex', 'vextra-core' ) . '</label></p>';
		}
		$body .= '<div class="vx-row vx-dup__acts">' . $this->actions( $key, $s ) . '</div>';
		return '<div class="vx-dup" data-vx-dup="' . esc_attr( $key ) . '">' . Ui::card( $title, $body, '', $head ) . '</div>';
	}

	/**
	 * Card actions.
	 *
	 * @param string              $key Key.
	 * @param array<string,mixed> $s   Set.
	 */
	private function actions( string $key, array $s ): string {
		$apply = '';
		if ( empty( $s['big'] ) ) {
			$confirm = 'likely' === $s['tier']
				? sprintf( /* translators: %s: differing params */ __( 'Ймовірний збіг (відрізняється: %s). Інші товари стануть чернетками з 301 на обраного переможця. Продовжити?', 'vextra-core' ), implode( ', ', array_map( 'strval', (array) $s['diff'] ) ) )
				: __( 'Інші товари набору стануть чернетками з 301 на обраного переможця (UA -> UA, RU -> RU). Продовжити?', 'vextra-core' );
			$apply   = '<form id="vx-dup-' . esc_attr( $key ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="vx-inline-form"><input type="hidden" name="action" value="vextra_pv_dup_apply"><input type="hidden" name="key" value="' . esc_attr( $key ) . '">'
				. wp_nonce_field( 'vextra_pv_dup_apply', '_wpnonce', true, false )
				. '<button type="submit" class="vx-btn vx-btn--primary vx-btn--sm" data-vx-confirm="' . esc_attr( $confirm ) . '">' . esc_html__( 'Це дублікати', 'vextra-core' ) . '</button></form>';
		}
		return $apply . $this->form( 'vextra_pv_dup_notdup', [ 'key' => $key ], __( 'Не дублікати', 'vextra-core' ), 'vx-btn vx-btn--ghost vx-btn--sm' );
	}

	/**
	 * Applied losers (or only those of alerted winners).
	 *
	 * @param array<int,array<int,array<string,mixed>>> $applied   Winner => losers.
	 * @param array<int,array<string,mixed>>            $alerts    Active alerts.
	 * @param bool                                      $attention Only alerted winners.
	 */
	private function render_applied( array $applied, array $alerts, bool $attention ): void {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped builders.
		if ( $attention ) {
			$applied = array_intersect_key( $applied, $alerts );
		}
		if ( array() === $applied ) {
			echo Ui::card( $attention ? __( 'Потребує уваги', 'vextra-core' ) : __( 'Застосовані', 'vextra-core' ), Ui::empty_state( __( 'Порожньо', 'vextra-core' ), $attention ? __( 'Переможці всіх застосованих наборів у порядку.', 'vextra-core' ) : __( 'Ще не застосовано жодного набору.', 'vextra-core' ) ) );
			return;
		}
		$ids = array_keys( $applied );
		foreach ( $applied as $list ) {
			foreach ( $list as $l ) {
				$ids[] = (int) $l['id'];
			}
		}
		_prime_post_caches( array_values( array_unique( $ids ) ), false, true );
		$confirm = '1' === (string) get_option( 'blog_public' );
		$t       = '<table class="vx-table"><thead><tr><th scope="col">' . esc_html__( 'Дубль (чернетка, 301)', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Переможець', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Коли', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Хто', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Стан', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Дії', 'vextra-core' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $applied, 0, 200, true ) as $w => $list ) {
			$alert = $alerts[ (int) $w ] ?? null;
			$state = null === $alert ? Ui::badge( __( 'в порядку', 'vextra-core' ), 'success' ) : Ui::badge( 'stock' === $alert['kind'] ? __( 'потребує уваги: немає в наявності', 'vextra-core' ) : __( 'потребує уваги: переможець недоступний', 'vextra-core' ), 'danger' );
			foreach ( $list as $l ) {
				$t .= '<tr><td>' . esc_html( get_the_title( (int) $l['id'] ) ) . '<span class="vx-hint">#' . esc_html( (string) $l['id'] ) . ' · /' . esc_html( (string) $l['from'] ) . '/</span></td>'
					. '<td>' . $this->winner_cell( (int) $w ) . '</td>'
					. '<td class="vx-mono">' . esc_html( $l['at'] > 0 ? wp_date( 'd.m.Y H:i', (int) $l['at'] ) : '—' ) . '</td>'
					. '<td>' . esc_html( (string) $l['by'] ) . '</td>'
					. '<td>' . $state . '</td>'
					. '<td class="vx-td-act"><div class="vx-row">' . $this->applied_actions( (int) $l['id'], $confirm ) . '</div></td></tr>';
			}
		}
		$t .= '</tbody></table>';
		echo Ui::card( $attention ? __( 'Потребує уваги', 'vextra-core' ) : __( 'Застосовані', 'vextra-core' ), Ui::tablewrap( __( 'Застосовані дублі', 'vextra-core' ), $t ), __( '«Повернути» знову публікує дубль (якщо він проходить перевірку публікації) і видаляє його 301. «Зробити переможцем» міняє місцями: інші дублі перенаправляються напряму на новий товар.', 'vextra-core' ) );
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Winner cell of the applied view: live winner = link; winner merged into a live parent = link to the parent (where the 301s go);
	 * trashed / unpublished winner = plain text (no draft preview link).
	 *
	 * @param int $w UA winner.
	 */
	private function winner_cell( int $w ): string {
		$id = '<span class="vx-hint">#' . esc_html( (string) $w ) . '</span>';
		if ( 'publish' === get_post_status( $w ) ) {
			return '<a class="vx-link" href="' . esc_url( (string) get_permalink( $w ) ) . '" target="_blank" rel="noopener">' . esc_html( get_the_title( $w ) ) . '</a>' . $id;
		}
		$parent = (int) get_post_meta( $w, '_vx_merged_into', true );
		if ( $parent > 1 && 'publish' === get_post_status( $parent ) ) {
			return '<a class="vx-link" href="' . esc_url( (string) get_permalink( $parent ) ) . '" target="_blank" rel="noopener">' . esc_html( get_the_title( $parent ) ) . '</a>'
				. '<span class="vx-hint">' . esc_html( sprintf( /* translators: 1: winner id, 2: parent id */ __( '#%1$d об\'єднано в товар з варіаціями #%2$d', 'vextra-core' ), $w, $parent ) ) . '</span>';
		}
		return esc_html( get_the_title( $w ) ) . $id;
	}

	/**
	 * Undo / swap forms of one applied loser — '' in this build step.
	 *
	 * @param int  $loser   UA loser.
	 * @param bool $confirm Typed confirmation required (site is public).
	 */
	private function applied_actions( int $loser, bool $confirm ): string {
		$word = $confirm ? '<label class="vx-dup-confirm"><span class="vx-hint">' . esc_html( sprintf( /* translators: %s: confirm word */ __( 'Введіть «%s»', 'vextra-core' ), self::word() ) ) . '</span><input class="vx-input" type="text" name="confirm" autocomplete="off" required></label>' : '';
		$flip = $confirm ? __( 'Сайт відкритий для індексації: зміна перенаправлень обробляється пошуковиками тижнями. ', 'vextra-core' ) : '';
		$undo = $this->form( 'vextra_pv_dup_undo', [ 'loser' => (string) $loser ], __( 'Повернути', 'vextra-core' ), 'vx-btn vx-btn--secondary vx-btn--sm', $flip . __( 'Повернути цей товар у каталог і видалити його 301?', 'vextra-core' ), $word );
		$swap = $this->form( 'vextra_pv_dup_swap', [ 'loser' => (string) $loser ], __( 'Змінити переможця', 'vextra-core' ), 'vx-btn vx-btn--ghost vx-btn--sm', $flip . __( 'Зробити цей товар переможцем? Поточний переможець і інші дублі отримають 301 на нього.', 'vextra-core' ), $word );
		return $undo . $swap;
	}

	/**
	 * Typed confirmation word (UA source; the RU translation is accepted too).
	 */
	private static function word(): string {
		return __( 'ПІДТВЕРДЖУЮ', 'vextra-core' );
	}

	/**
	 * Typed confirmation present when the site is public (blog_public = 1); else back with a notice.
	 *
	 * @param string $view View to return to.
	 */
	private function typed_confirm( string $view ): void {
		if ( '1' !== (string) get_option( 'blog_public' ) ) {
			return;
		}
		$got = isset( $_POST['confirm'] ) && is_string( $_POST['confirm'] ) ? mb_strtoupper( trim( sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) ), 'UTF-8' ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		if ( ! in_array( $got, [ 'ПІДТВЕРДЖУЮ', mb_strtoupper( self::word(), 'UTF-8' ) ], true ) ) {
			$this->back( 'dup_confirm', $view );
		}
	}

	/**
	 * «Не дублікати» pairs.
	 *
	 * @param array<string,bool> $notdup Pairs.
	 */
	private function render_notdup( array $notdup ): void {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped builders.
		if ( array() === $notdup ) {
			echo Ui::card( __( 'Не дублікати', 'vextra-core' ), Ui::empty_state( __( 'Порожньо', 'vextra-core' ), __( 'Пари, позначені «Не дублікати», більше не пропонуються.', 'vextra-core' ) ) );
			return;
		}
		$pairs = array_slice( array_keys( $notdup ), -300 );
		$ids   = [];
		foreach ( $pairs as $p ) {
			foreach ( explode( '-', $p ) as $i ) {
				$ids[] = (int) $i;
			}
		}
		_prime_post_caches( array_values( array_unique( $ids ) ), false, false );
		$t = '<table class="vx-table"><thead><tr><th scope="col">' . esc_html__( 'Товар A', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Товар B', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Дії', 'vextra-core' ) . '</th></tr></thead><tbody>';
		foreach ( array_reverse( $pairs ) as $p ) {
			[ $a, $b ] = array_map( 'intval', explode( '-', $p ) );
			$t        .= '<tr><td>' . esc_html( get_the_title( $a ) ) . '<span class="vx-hint">#' . esc_html( (string) $a ) . '</span></td><td>' . esc_html( get_the_title( $b ) ) . '<span class="vx-hint">#' . esc_html( (string) $b ) . '</span></td>'
				. '<td class="vx-td-act">' . $this->form( 'vextra_pv_dup_notdup_undo', [ 'pair' => $p ], __( 'Скасувати', 'vextra-core' ), 'vx-btn vx-btn--secondary vx-btn--sm' ) . '</td></tr>';
		}
		$t .= '</tbody></table>';
		echo Ui::card( __( 'Не дублікати', 'vextra-core' ), Ui::tablewrap( __( 'Пари «Не дублікати»', 'vextra-core' ), $t ) );
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Prime the thumbnails + categories of the shown sets (2 queries).
	 *
	 * @param array<string,array<string,mixed>> $rows Sets.
	 */
	private function prime( array $rows ): void {
		$att  = [];
		$cats = [];
		foreach ( $rows as $s ) {
			foreach ( (array) $s['members'] as $m ) {
				if ( (int) $m['thumb'] > 0 ) {
					$att[] = (int) $m['thumb'];
				}
				if ( (int) $m['cat'] > 0 ) {
					$cats[] = (int) $m['cat'];
				}
			}
		}
		if ( array() !== $att ) {
			_prime_post_caches( array_values( array_unique( $att ) ), false, true );
		}
		if ( array() !== $cats ) {
			_prime_term_caches( array_values( array_unique( $cats ) ), false );
		}
	}

	/**
	 * «Це дублікати»: stored set + posted winner (must be a member); losers = the other members of the stored set.
	 */
	public function handle_apply(): void {
		$this->guard( 'vextra_pv_dup_apply' );
		$key    = $this->posted_key();
		$set    = DupReview::stored()['sets'][ $key ];
		$winner = isset( $_POST['winner'] ) && is_string( $_POST['winner'] ) ? absint( $_POST['winner'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		if ( $winner <= 1 || ! isset( $set['members'][ $winner ] ) ) {
			wp_die( esc_html__( 'Переможець не належить до набору.', 'vextra-core' ), '', [ 'response' => 403 ] );
		}
		if ( DupFinder::gate_warning( (array) $set['members'], $winner ) && empty( $_POST['gate_ack'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
			$this->back( 'dup_gate_ack' );
		}
		if ( Sync::locked() ) {
			$this->back( 'dup_busy' );
		}
		$res = ( new DupApplier() )->apply_set( $key, $winner, $this->login() );
		if ( is_wp_error( $res ) ) {
			$this->back( $this->error_code( $res ) );
		}
		$this->back( 'dup_applied', 'open', [ count( $res['losers'] ), (int) $res['redirects'] ] );
	}

	/**
	 * Bulk «apply recommendations» for exact sets: up to BULK_MAX sets, BULK_TIME seconds; the rest waits for the next click.
	 */
	public function handle_bulk(): void {
		$this->guard( 'vextra_pv_dup_bulk' );
		$expect = isset( $_POST['expect'] ) && is_string( $_POST['expect'] ) ? absint( $_POST['expect'] ) : -1; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$sets   = self::bulk_sets( DupReview::stored() );
		if ( count( $sets ) !== $expect || array() === $sets ) {
			$this->back( 'dup_stale' );
		}
		if ( Sync::locked() ) {
			$this->back( 'dup_busy' );
		}
		$app = new DupApplier();
		if ( ! $app->redirections_ok() ) {
			$this->back( 'dup_noredir' );
		}
		$dump = Sync::dump( DupApplier::DUMP_LABEL );
		if ( is_wp_error( $dump ) ) {
			EventLog::add( 'error', 'import', 'Дублікати: масове застосування скасовано — резервну копію БД не створено (' . $dump->get_error_message() . ').' );
			$this->back( 'dup_dump' );
		}
		$t0   = microtime( true );
		$ok   = 0;
		$fail = 0;
		foreach ( array_slice( $sets, 0, self::BULK_MAX, true ) as $key => $s ) {
			if ( microtime( true ) - $t0 > self::BULK_TIME ) {
				break;
			}
			$res = $app->apply_set( (string) $key, (int) $s['suggested'], $this->login() );
			if ( is_wp_error( $res ) ) {
				++$fail;
				EventLog::add( 'warning', 'import', sprintf( 'Дублікати: набір %s не застосовано — %s', substr( (string) $key, 0, 8 ), $res->get_error_message() ) );
			} else {
				++$ok;
			}
		}
		EventLog::add( 'info', 'import', sprintf( 'Дублікати: масове застосування точних збігів (%s): наборів %d, помилок %d, резервна копія %s.', $this->login(), $ok, $fail, wp_basename( (string) $dump ) ) );
		$this->back( 'dup_bulk', 'open', [ $ok, $fail ] );
	}

	/**
	 * «Повернути»: posted id must be an applied UA loser.
	 */
	public function handle_undo(): void {
		$this->guard( 'vextra_pv_dup_undo' );
		$loser = $this->posted_loser();
		$this->typed_confirm( 'applied' );
		$res = ( new DupApplier() )->undo( $loser, $this->login() );
		$this->back( is_wp_error( $res ) ? $this->error_code( $res ) : 'dup_undone', 'applied' );
	}

	/**
	 * «Змінити переможця»: posted id must be an applied UA loser; the old winner is read from its meta.
	 */
	public function handle_swap(): void {
		$this->guard( 'vextra_pv_dup_swap' );
		$new = $this->posted_loser();
		$this->typed_confirm( 'applied' );
		if ( Sync::locked() ) {
			$this->back( 'dup_busy', 'applied' );
		}
		$old = (int) get_post_meta( $new, DupReview::META_OF, true );
		$res = ( new DupApplier() )->swap( $old, $new, $this->login() );
		$this->back( is_wp_error( $res ) ? $this->error_code( $res ) : 'dup_swapped', 'applied' );
	}

	/**
	 * Posted loser id: must be listed in DupReview::applied() (UA, Protovar, state duplicate), else 403.
	 */
	private function posted_loser(): int {
		$id = isset( $_POST['loser'] ) && is_string( $_POST['loser'] ) ? absint( $_POST['loser'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		if ( $id > 1 ) {
			foreach ( DupReview::applied() as $list ) {
				foreach ( $list as $l ) {
					if ( (int) $l['id'] === $id ) {
						return $id;
					}
				}
			}
		}
		wp_die( esc_html__( 'Невідомий дубль.', 'vextra-core' ), '', [ 'response' => 403 ] );
	}

	/**
	 * Notice code of an error.
	 *
	 * @param \WP_Error $e Error.
	 */
	private function error_code( \WP_Error $e ): string {
		$code = (string) $e->get_error_code();
		if ( isset( self::ERRORS[ $code ] ) ) {
			return self::ERRORS[ $code ];
		}
		return str_contains( $code, 'stale' ) || str_contains( $code, 'unknown' ) ? 'dup_stale' : 'dup_failed';
	}

	public function handle_refresh(): void {
		$this->guard( 'vextra_pv_dup_refresh' );
		$res = DupReview::enqueue();
		$this->back( 'queued' === $res ? 'dup_queued' : ( 'already' === $res ? 'dup_already' : 'dup_noqueue' ) );
	}

	/**
	 * «Не дублікати»: every pair of the stored set's members (posted ids never read).
	 */
	public function handle_notdup(): void {
		$this->guard( 'vextra_pv_dup_notdup' );
		$key = $this->posted_key();
		$set = DupReview::stored()['sets'][ $key ];
		DupReview::set_notdup( DupReview::pairs_of( array_map( 'intval', array_keys( (array) $set['members'] ) ) ), true );
		DupReview::forget( $key );
		EventLog::add( 'info', 'import', sprintf( 'Дублікати: набір %s позначено «не дублікати» (%s).', substr( $key, 0, 8 ), $this->login() ) );
		$this->back( 'dup_notdup', 'open' );
	}

	/**
	 * «Скасувати» a not-duplicates pair: must exist in the stored pairs.
	 */
	public function handle_notdup_undo(): void {
		$this->guard( 'vextra_pv_dup_notdup_undo' );
		$pair = isset( $_POST['pair'] ) && is_string( $_POST['pair'] ) ? sanitize_text_field( wp_unslash( $_POST['pair'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		if ( ! isset( DupReview::notdup()[ $pair ] ) ) {
			wp_die( esc_html__( 'Невідома пара.', 'vextra-core' ), '', [ 'response' => 403 ] );
		}
		DupReview::set_notdup( [ $pair ], false );
		EventLog::add( 'info', 'import', sprintf( 'Дублікати: пару %s повернуто зі списку «не дублікати» (%s).', $pair, $this->login() ) );
		$this->back( 'dup_restored', 'notdup' );
	}

	/**
	 * Posted set key: format + present in the stored list, else 403.
	 */
	private function posted_key(): string {
		$key = isset( $_POST['key'] ) && is_string( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		if ( ! DupReview::valid_key( $key ) || ! is_array( DupReview::stored()['sets'][ $key ] ?? null ) ) {
			wp_die( esc_html__( 'Невідомий набір дублів.', 'vextra-core' ), '', [ 'response' => 403 ] );
		}
		return $key;
	}

	private function guard( string $action ): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			wp_die( esc_html__( 'Недостатньо прав.', 'vextra-core' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( $action ); // 403 on failure.
	}

	private function login(): string {
		return sanitize_user( (string) wp_get_current_user()->user_login, true );
	}

	/**
	 * Redirect back with a notice code.
	 *
	 * @param string $notice Code.
	 * @param string $view   View.
	 * @param int[]  $nums   Counters for the notice (n, m).
	 */
	private function back( string $notice, string $view = 'open', array $nums = [] ): never {
		$q = [
			'page'      => ProtovarPage::SLUG,
			'tab'       => 'duplicates',
			'view'      => in_array( $view, self::VIEWS, true ) ? $view : 'open',
			'vx_notice' => $notice,
		];
		if ( array() !== $nums ) {
			$q['n'] = absint( $nums[0] ?? 0 );
			$q['m'] = absint( $nums[1] ?? 0 );
		}
		wp_safe_redirect( add_query_arg( $q, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * POST form.
	 *
	 * @param string               $action  admin-post action (also the nonce action).
	 * @param array<string,string> $fields  Hidden fields.
	 * @param string               $label   Button label.
	 * @param string               $css     Classes.
	 * @param string               $confirm Confirm text.
	 * @param string               $extra   Extra inner HTML (already escaped).
	 */
	private function form( string $action, array $fields, string $label, string $css, string $confirm = '', string $extra = '' ): string {
		$h = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="vx-inline-form"><input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		foreach ( $fields as $k => $v ) {
			$h .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		return $h . wp_nonce_field( $action, '_wpnonce', true, false ) . $extra
			. '<button type="submit" class="' . esc_attr( $css ) . '"' . ( '' !== $confirm ? ' data-vx-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>' . esc_html( $label ) . '</button></form>';
	}
}
