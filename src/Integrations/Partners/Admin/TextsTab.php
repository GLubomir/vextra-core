<?php
/**
 * «Тексти» tab of Vextra > Protovar (TASK-083): worklist of Protovar product texts (counters, filters, bulk actions), categories without own
 * text, CSV export / import (3 steps). Render only: SQL lives in `Protovar\TextQuery`, CSV in `Protovar\TextsCsv`, writes in the admin-post
 * handlers of `ProtovarPage` (capability + nonce there). Views via `view=`: products (default) | categories | import.
 *
 * List = ONE count query + ONE page query (all columns in the row) + one language lookup + one term-cache prime; no per-row object reads.
 * Every value is escaped at output; no state change from any GET.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Admin;

use Vextra\Core\Admin\CategoryCatalogFields;
use Vextra\Core\Admin\Ui;
use Vextra\Core\Integrations\Partners\Protovar\TextOverlap;
use Vextra\Core\Integrations\Partners\Protovar\TextQuery;
use Vextra\Core\Integrations\Partners\Protovar\TextsCsv;
use Vextra\Core\Integrations\Partners\Protovar\TextState;
use Vextra\Core\Integrations\Polylang\Polylang;

final class TextsTab {

	public const VIEWS = [ 'products', 'categories', 'import' ];

	/**
	 * Adapter.
	 *
	 * @var Polylang|null
	 */
	private ?Polylang $pll;

	/**
	 * SQL builder.
	 *
	 * @var TextQuery
	 */
	private TextQuery $query;

	/**
	 * CSV service.
	 *
	 * @var TextsCsv
	 */
	private TextsCsv $csv;

	public function __construct( ?Polylang $pll ) {
		$this->pll   = $pll;
		$this->query = new TextQuery( $pll );
		$this->csv   = new TextsCsv( $pll, $this->query );
	}

	/**
	 * Render the tab.
	 */
	public function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET views / filters.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( (string) $_GET['view'] ) ) : 'products';
		$view = in_array( $view, self::VIEWS, true ) ? $view : 'products';
		// phpcs:enable
		$items = [];
		foreach ( [
			'products'   => __( 'Товари', 'vextra-core' ),
			'categories' => __( 'Категорії без тексту', 'vextra-core' ),
			'import'     => __( 'Імпорт / експорт CSV', 'vextra-core' ),
		] as $key => $label ) {
			$items[] = [
				'label'   => $label,
				'url'     => $this->url( $key ),
				'current' => $key === $view,
			];
		}
		echo Ui::seg( $items, __( 'Розділи вкладки «Тексти»', 'vextra-core' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui helper escapes.
		if ( 'categories' === $view ) {
			$this->view_categories();
		} elseif ( 'import' === $view ) {
			$this->view_import();
		} else {
			$this->view_products();
		}
	}

	// ------------------------------------------------------------------------------------------------ helpers.

	/**
	 * Tab URL.
	 *
	 * @param string              $view View.
	 * @param array<string,mixed> $args Extra query args (empty values dropped).
	 */
	private function url( string $view, array $args = [] ): string {
		$base = [
			'page' => ProtovarPage::SLUG,
			'tab'  => 'texts',
			'view' => $view,
		];
		foreach ( $args as $k => $v ) {
			if ( '' !== $v && null !== $v && false !== $v && 0 !== $v ) {
				$base[ $k ] = is_bool( $v ) ? '1' : $v;
			}
		}
		return add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $base ) ), admin_url( 'admin.php' ) );
	}

	/**
	 * Filter array -> query args (defaults omitted).
	 *
	 * @param array<string,mixed> $f   Filters.
	 * @param int                 $per Per page.
	 * @return array<string,mixed>
	 */
	public static function filter_args( array $f, int $per = 50 ): array {
		return [
			'state'    => $f['state'],
			'thin'     => $f['thin'],
			'gate'     => $f['gate'],
			'ru'       => ! empty( $f['ru'] ) ? '1' : '',
			'tier'     => $f['tier'],
			'cat'      => (int) $f['cat'],
			'tl'       => $f['lang'], // NOT `lang`: Polylang reads that query var and stores its admin language filter.
			's'        => $f['s'],
			'sort'     => 'id_desc' === $f['sort'] ? '' : $f['sort'],
			'per_page' => 50 === $per ? '' : $per,
		];
	}

	/**
	 * Language columns: slug => label (default language first; `UA` / `RU` for the two store languages).
	 *
	 * @return array<string,string>
	 */
	private function languages(): array {
		$out = [];
		if ( null === $this->pll ) {
			return $out;
		}
		$def = $this->pll->default_language();
		$all = array_keys( $this->query->lang_tt() );
		usort( $all, static fn( string $a, string $b ): int => ( $b === $def ) <=> ( $a === $def ) );
		foreach ( $all as $slug ) {
			$out[ $slug ] = $slug === $def ? 'UA' : strtoupper( 'ru' === $slug ? 'ru' : $slug );
		}
		return $out;
	}

	/**
	 * Tone of a state badge.
	 *
	 * @param string $state State.
	 */
	private function state_tone( string $state ): string {
		return [
			'feed'     => 'neutral',
			'composed' => 'neutral',
			'ai_draft' => 'info',
			'reviewed' => 'success',
			'manual'   => 'warning',
		][ $state ] ?? 'neutral';
	}

	/**
	 * Post form head (admin-post + nonce).
	 *
	 * @param string $action Action = nonce action.
	 * @param string $class  Form class.
	 * @param string $extra  Extra attributes (already escaped).
	 */
	private function form_open( string $action, string $class = '', string $extra = '' ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '' ) . $extra . '><input type="hidden" name="action" value="' . esc_attr( $action ) . '">' . wp_nonce_field( $action, '_wpnonce', true, false );
	}

	/**
	 * Hidden inputs that carry the filters to a POST handler (`rf[...]`).
	 *
	 * @param array<string,mixed> $f   Filters.
	 * @param int                 $per Per page.
	 */
	private function hidden_filters( array $f, int $per ): string {
		$h = '';
		foreach ( self::filter_args( $f, $per ) as $k => $v ) {
			if ( '' !== $v && 0 !== $v ) {
				$h .= '<input type="hidden" name="rf[' . esc_attr( $k ) . ']" value="' . esc_attr( (string) $v ) . '">';
			}
		}
		return $h;
	}

	// ------------------------------------------------------------------------------------------------ products view.

	/**
	 * Worklist.
	 */
	private function view_products(): void {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui helpers and local builders return escaped HTML.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET filters, whitelisted by TextQuery::normalize().
		$raw  = array_map( static fn( $v ) => is_scalar( $v ) ? (string) wp_unslash( $v ) : '', array_intersect_key( $_GET, array_flip( [ 'state', 'thin', 'gate', 'ru', 'tier', 'cat', 'tl', 's', 'sort' ] ) ) );
		$f    = $this->query->normalize( $raw );
		$per  = TextQuery::per_page( isset( $_GET['per_page'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['per_page'] ) ) : '' );
		$page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$n     = static fn( int $v ): string => esc_html( number_format_i18n( $v ) );
		$langs = $this->languages();

		$c    = $this->query->counters();
		$none = $c['total'] <= 0;
		echo $this->counters_card( $c, $f, $per, $langs );

		// Filters.
		$sel    = static function ( string $name, string $label, array $opts, string $cur ): string {
			$o = '';
			foreach ( $opts as $k => $l ) {
				$o .= '<option value="' . esc_attr( (string) $k ) . '"' . selected( $cur, (string) $k, false ) . '>' . esc_html( $l ) . '</option>';
			}
			return '<label class="vx-field"><span class="vx-label">' . esc_html( $label ) . '</span><select class="vx-input" name="' . esc_attr( $name ) . '">' . $o . '</select></label>';
		};
		$labels = ProductTextBox::labels();
		$fm     = '<form method="get" class="vx-filters"><input type="hidden" name="page" value="' . esc_attr( ProtovarPage::SLUG ) . '"><input type="hidden" name="tab" value="texts"><input type="hidden" name="view" value="products">';
		$fm    .= $sel( 'state', __( 'Стан тексту', 'vextra-core' ), [ '' => __( 'Усі', 'vextra-core' ) ] + $labels, $f['state'] );
		$fm    .= $sel(
			'tier',
			__( 'Рівень', 'vextra-core' ),
			[
				''     => __( 'Усі', 'vextra-core' ),
				'T0'   => 'T0',
				'T1'   => 'T1',
				'T2'   => 'T2',
				'T3'   => 'T3',
				'none' => __( 'Без рівня', 'vextra-core' ),
			],
			$f['tier']
		);
		$fm    .= $sel(
			'gate',
			__( 'Індексація', 'vextra-core' ),
			[
				''    => __( 'Усі', 'vextra-core' ),
				'yes' => __( 'Відкрита', 'vextra-core' ),
				'no'  => __( 'Закрита (noindex)', 'vextra-core' ),
			],
			$f['gate']
		);
		$fm    .= $sel(
			'thin',
			__( 'Короткий текст', 'vextra-core' ),
			[
				''    => __( 'Усі', 'vextra-core' ),
				'yes' => __( 'Так (< 150 символів)', 'vextra-core' ),
				'no'  => __( 'Ні', 'vextra-core' ),
			],
			$f['thin']
		);
		if ( array() !== $langs ) {
			$fm .= $sel( 'tl', __( 'Мова', 'vextra-core' ), [ '' => __( 'Усі', 'vextra-core' ) ] + $langs, $f['lang'] );
		}
		$fm .= $sel( 'cat', __( 'Категорія', 'vextra-core' ), [ '' => __( 'Усі', 'vextra-core' ) ] + $this->category_options(), (string) ( $f['cat'] > 0 ? $f['cat'] : '' ) );
		$fm .= '<label class="vx-field"><span class="vx-label">' . esc_html__( 'Назва', 'vextra-core' ) . '</span><input class="vx-input vx-input--search" type="search" name="s" value="' . esc_attr( $f['s'] ) . '"></label>';
		$fm .= $sel(
			'per_page',
			__( 'На сторінці', 'vextra-core' ),
			[
				'20'  => '20',
				'50'  => '50',
				'100' => '100',
			],
			(string) $per
		);
		if ( array() !== $langs ) {
			$fm .= '<label class="vx-check" for="vx-txt-ru"><input type="checkbox" id="vx-txt-ru" name="ru" value="1"' . checked( $f['ru'], true, false ) . '> <span>' . esc_html__( 'Очікує перекладу RU', 'vextra-core' ) . '</span></label>';
		}
		$fm .= '<div class="vx-filters__btns"><button class="vx-btn vx-btn--primary" type="submit">' . esc_html__( 'Фільтрувати', 'vextra-core' ) . '</button><a class="vx-btn vx-btn--ghost" href="' . esc_url( $this->url( 'products' ) ) . '">' . esc_html__( 'Скинути', 'vextra-core' ) . '</a></div></form>';
		echo Ui::card( __( 'Фільтри', 'vextra-core' ), $fm, '', '', 'vx-card--filters' );

		// List.
		$total = $this->query->total( $f );
		$pages = max( 1, (int) ceil( $total / $per ) );
		$page  = min( $page, $pages );
		$rows  = $total > 0 ? $this->query->page( $f, $per, ( $page - 1 ) * $per ) : [];

		$export = $this->form_open( 'vextra_pv_texts_export', 'vx-inline-form' ) . $this->hidden_filters( $f, $per ) . '<button type="submit" class="vx-btn vx-btn--secondary vx-btn--sm"' . ( $total <= 0 ? ' disabled' : '' ) . '>' . esc_html__( 'Експорт CSV (за фільтром)', 'vextra-core' ) . '</button></form>';

		if ( array() === $rows ) {
			$body = Ui::empty_state(
				$none ? __( 'Товарів Protovar ще немає', 'vextra-core' ) : __( 'Нічого не знайдено', 'vextra-core' ),
				$none ? __( 'Після імпорту товарів тут з\'явиться список їхніх текстів.', 'vextra-core' ) : __( 'Змініть фільтри або натисніть «Скинути».', 'vextra-core' )
			);
			echo Ui::card( __( 'Тексти товарів', 'vextra-core' ), $body, '', $export );
			return;
		}

		$ids   = array_map( static fn( array $r ): int => $r['ID'], $rows );
		$lang  = $this->query->languages_of( $ids );
		$cats  = TextQuery::primary_terms( $ids );
		$by_pg = $this->bulk_bar( $f, $per );

		$t = '<table class="vx-table vx-txt-table"><thead><tr><th scope="col" class="vx-pv-c-sel"><input type="checkbox" data-vx-checkall aria-label="' . esc_attr__( 'Вибрати всі на сторінці', 'vextra-core' ) . '"></th>'
			. '<th scope="col">' . esc_html__( 'Товар', 'vextra-core' ) . '</th>'
			. ( array() !== $langs ? '<th scope="col">' . esc_html__( 'Мова', 'vextra-core' ) . '</th>' : '' )
			. '<th scope="col" class="vx-num">' . esc_html__( 'Символів', 'vextra-core' ) . '</th>'
			. '<th scope="col" class="vx-num">' . esc_html__( 'Слів', 'vextra-core' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Стан', 'vextra-core' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Рівень', 'vextra-core' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Індексація', 'vextra-core' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Категорія', 'vextra-core' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$plain = TextState::plain( $r['content'] );
			$chars = mb_strlen( $plain, 'UTF-8' );
			$words = '' === $plain ? 0 : count( (array) preg_split( '/\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY ) );
			$slug  = $lang[ $r['ID'] ] ?? '';
			$edit  = admin_url( 'post.php?post=' . $r['ID'] . '&action=edit' );
			$st    = Ui::badge( $labels[ $r['state'] ] ?? $r['state'], $this->state_tone( $r['state'] ) );
			if ( $r['ru'] ) {
				$st .= ' ' . Ui::badge( __( 'RU очікує', 'vextra-core' ), 'warning', '!' );
			}
			$t .= '<tr><td class="vx-pv-c-sel"><input type="checkbox" name="ids[]" value="' . (int) $r['ID'] . '" aria-label="' . esc_attr( sprintf( /* translators: %s: product name */ __( 'Вибрати: %s', 'vextra-core' ), $r['title'] ) ) . '"></td>'
				. '<td><a class="vx-link" href="' . esc_url( $edit ) . '">' . esc_html( '' !== $r['title'] ? $r['title'] : '#' . $r['ID'] ) . '</a>' . ( 'publish' !== $r['status'] ? ' ' . Ui::badge( $r['status'], 'neutral' ) : '' ) . '</td>'
				. ( array() !== $langs ? '<td>' . esc_html( $langs[ $slug ] ?? '—' ) . '</td>' : '' )
				. '<td class="vx-num">' . esc_html( number_format_i18n( $chars ) ) . ( $r['thin'] ? ' ' . Ui::badge( __( 'короткий', 'vextra-core' ), 'warning' ) : '' ) . '</td>'
				. '<td class="vx-num">' . esc_html( number_format_i18n( $words ) ) . '</td>'
				. '<td>' . $st . '</td>'
				. '<td>' . ( 'none' === $r['tier'] ? '<span class="vx-hint">—</span>' : esc_html( $r['tier'] ) ) . '</td>'
				. '<td>' . ( $r['gate'] ? Ui::badge( __( 'так', 'vextra-core' ), 'success' ) : Ui::badge( __( 'ні', 'vextra-core' ), 'warning' ) ) . '</td>'
				. '<td>' . esc_html( TextQuery::path( $cats[ $r['ID'] ] ?? 0 ) ) . '</td></tr>';
		}
		$t .= '</tbody></table>';

		$from  = ( $page - 1 ) * $per + 1;
		$to    = $from + count( $rows ) - 1;
		$args  = self::filter_args( $f, $per );
		$pager = Ui::pager( $from, $to, $total, $page > 1 ? $this->url( 'products', $args + [ 'paged' => $page - 1 ] ) : '', $page < $pages ? $this->url( 'products', $args + [ 'paged' => $page + 1 ] ) : '' );

		$body = $this->form_open( 'vextra_pv_texts_bulk', 'vx-stack' ) . $this->hidden_filters( $f, $per ) . $by_pg . Ui::tablewrap( __( 'Тексти товарів Protovar', 'vextra-core' ), $t ) . $pager . '</form>';
		echo Ui::card( __( 'Тексти товарів', 'vextra-core' ), $body, __( 'Позначте рядки і оберіть дію. «Позначити перевіреним» відкриває сторінку для індексації, якщо вона проходить пороги якості.', 'vextra-core' ), $export );
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Bulk action bar.
	 *
	 * @param array<string,mixed> $f   Filters.
	 * @param int                 $per Per page.
	 */
	private function bulk_bar( array $f, int $per ): string {
		unset( $f, $per );
		$o  = '<option value="">' . esc_html__( 'Дія з вибраними…', 'vextra-core' ) . '</option>';
		$o .= '<option value="reviewed">' . esc_html__( 'Позначити перевіреним', 'vextra-core' ) . '</option>';
		foreach ( TextState::TIERS as $t ) {
			/* translators: %s: tier code */
			$o .= '<option value="tier:' . esc_attr( $t ) . '">' . esc_html( sprintf( __( 'Рівень: %s', 'vextra-core' ), $t ) ) . '</option>';
		}
		$o .= '<option value="tier:none">' . esc_html__( 'Рівень: без рівня', 'vextra-core' ) . '</option>';
		return '<div class="vx-txt-bar" role="group" aria-label="' . esc_attr__( 'Дії з вибраними', 'vextra-core' ) . '"><label class="vx-sr" for="vx-txt-bulk">' . esc_html__( 'Дія з вибраними', 'vextra-core' ) . '</label><select class="vx-input" id="vx-txt-bulk" name="bulk">' . $o . '</select>'
			. '<button type="submit" class="vx-btn vx-btn--secondary vx-btn--sm">' . esc_html__( 'Застосувати', 'vextra-core' ) . '</button>'
			. '<span class="vx-hint">' . esc_html( sprintf( /* translators: %d: max rows */ __( 'Не більше %d рядків за раз.', 'vextra-core' ), 100 ) ) . '</span></div>';
	}

	/**
	 * Counters card: state x language, tier, thin, gate. Every number is a link that applies the filter.
	 *
	 * @param array<string,mixed>  $c     Counters.
	 * @param array<string,mixed>  $f     Current filters.
	 * @param int                  $per   Per page.
	 * @param array<string,string> $langs Language columns.
	 */
	private function counters_card( array $c, array $f, int $per, array $langs ): string {
		$link   = function ( int $n, array $over ) use ( $per ): string {
			$base = self::filter_args( $this->query->normalize( [] ), $per );
			return '<a href="' . esc_url( $this->url( 'products', array_merge( $base, $over ) ) ) . '">' . esc_html( number_format_i18n( $n ) ) . '</a>';
		};
		$labels = ProductTextBox::labels();
		$cols   = array() !== $langs ? $langs : [ '' => __( 'Усі', 'vextra-core' ) ];

		$t = '<div class="vx-txt-scroll"><table class="vx-table vx-txt-counters"><thead><tr><th scope="col">' . esc_html__( 'Стан тексту', 'vextra-core' ) . '</th>';
		foreach ( $cols as $label ) {
			$t .= '<th scope="col" class="vx-num">' . esc_html( $label ) . '</th>';
		}
		$t .= array() !== $langs ? '<th scope="col" class="vx-num">' . esc_html__( 'Разом', 'vextra-core' ) . '</th>' : '';
		$t .= '</tr></thead><tbody>';
		foreach ( $labels as $state => $label ) {
			$t  .= '<tr><th scope="row">' . esc_html( $label ) . '</th>';
			$sum = 0;
			foreach ( array_keys( $cols ) as $slug ) {
				$n    = (int) ( $c['state'][ $state ][ $slug ] ?? 0 );
				$sum += $n;
				$t   .= '<td class="vx-num">' . $link(
					$n,
					[
						'state' => $state,
						'tl'    => $slug,
					]
				) . '</td>';
			}
			$t .= array() !== $langs ? '<td class="vx-num">' . $link( array_sum( array_map( 'intval', (array) ( $c['state'][ $state ] ?? [] ) ) ), [ 'state' => $state ] ) . '</td>' : '';
			$t .= '</tr>';
		}
		$t .= '</tbody></table></div>';

		$tier_items = [];
		foreach ( array_merge( TextState::TIERS, [ 'none' ] ) as $tier ) {
			$tier_items[] = [
				'label'   => 'none' === $tier ? __( 'Без рівня', 'vextra-core' ) : $tier,
				'url'     => $this->url( 'products', array_merge( self::filter_args( $this->query->normalize( [] ), $per ), [ 'tier' => $tier ] ) ),
				'current' => $f['tier'] === $tier,
				'count'   => (int) ( $c['tier'][ $tier ] ?? 0 ),
			];
		}
		$yn     = function ( string $key, string $yes, string $no ) use ( $c, $f, $per ): array {
			$base = self::filter_args( $this->query->normalize( [] ), $per );
			return [
				[
					'label'   => $yes,
					'url'     => $this->url( 'products', array_merge( $base, [ $key => 'yes' ] ) ),
					'current' => 'yes' === $f[ $key ],
					'count'   => (int) ( $c[ $key ]['yes'] ?? 0 ),
				],
				[
					'label'   => $no,
					'url'     => $this->url( 'products', array_merge( $base, [ $key => 'no' ] ) ),
					'current' => 'no' === $f[ $key ],
					'count'   => (int) ( $c[ $key ]['no'] ?? 0 ),
				],
			];
		};
		$extra  = '<div class="vx-txt-counters__row"><strong>' . esc_html__( 'Рівень', 'vextra-core' ) . '</strong>' . Ui::seg( $tier_items, __( 'Фільтр за рівнем', 'vextra-core' ) ) . '</div>';
		$extra .= '<div class="vx-txt-counters__row"><strong>' . esc_html__( 'Короткий текст', 'vextra-core' ) . '</strong>' . Ui::seg( $yn( 'thin', __( 'Короткі (< 150)', 'vextra-core' ), __( 'Достатньої довжини', 'vextra-core' ) ), __( 'Фільтр за довжиною', 'vextra-core' ) ) . '</div>';
		$extra .= '<div class="vx-txt-counters__row"><strong>' . esc_html__( 'Індексація', 'vextra-core' ) . '</strong>' . Ui::seg( $yn( 'gate', __( 'Відкрита', 'vextra-core' ), __( 'Закрита', 'vextra-core' ) ), __( 'Фільтр за індексацією', 'vextra-core' ) ) . '</div>';
		if ( array() !== $langs ) {
			$extra .= '<div class="vx-txt-counters__row"><a class="vx-link" href="' . esc_url( $this->url( 'products', array_merge( self::filter_args( $this->query->normalize( [] ), $per ), [ 'ru' => '1' ] ) ) ) . '">' . esc_html__( 'RU-товари, що очікують перекладу', 'vextra-core' ) . '</a></div>';
		}
		return Ui::card(
			sprintf( /* translators: %s: number of products */ __( 'Огляд текстів (%s товарів)', 'vextra-core' ), number_format_i18n( (int) $c['total'] ) ),
			Ui::tablewrap( __( 'Стани текстів за мовами', 'vextra-core' ), $t ) . $extra,
			__( 'Усі числа рахуються з бази одним запитом на групу; кожне — посилання на відповідний фільтр.', 'vextra-core' )
		);
	}

	/**
	 * Category options for the filter: id => path (default-language categories only).
	 *
	 * @return array<int,string>
	 */
	private function category_options(): array {
		$tree = TextQuery::tree();
		$ids  = array_keys( $tree );
		$def  = null !== $this->pll ? $this->pll->default_language() : '';
		if ( null !== $this->pll ) {
			$this->pll->prime_terms( $ids );
		}
		$out = [];
		foreach ( $ids as $id ) {
			if ( null !== $this->pll ) {
				$l = $this->pll->term_language( $id );
				if ( '' !== $l && $l !== $def ) {
					continue;
				}
			}
			$out[ $id ] = TextQuery::path( $id );
		}
		asort( $out, SORT_NATURAL | SORT_FLAG_CASE );
		return $out;
	}

	// ------------------------------------------------------------------------------------------------ categories view.

	/**
	 * Data of the categories view (also used by the check script): default-language categories with own-text flags and the RU twin.
	 * One terms query (the cached tree), one term-meta prime, one Polylang prime; no per-row queries.
	 *
	 * @return array{rows:array<int,array<string,mixed>>,ua_none:int,ru_none:int}
	 */
	public function category_data(): array {
		$tree = TextQuery::tree();
		$ids  = array_keys( $tree );
		update_termmeta_cache( $ids );
		$def = '';
		$ru  = '';
		if ( null !== $this->pll ) {
			$this->pll->prime_terms( $ids );
			$def = $this->pll->default_language();
			foreach ( array_keys( $this->query->lang_tt() ) as $slug ) {
				if ( $slug !== $def ) {
					$ru = $slug;
					break;
				}
			}
		}
		$kids = [];
		foreach ( $tree as $id => $t ) {
			$kids[ $t['parent'] ][] = $id;
		}
		$sum     = function ( int $id ) use ( &$sum, $tree, $kids ): int {
			$n = $tree[ $id ]['count'] ?? 0;
			foreach ( $kids[ $id ] ?? [] as $k ) {
				$n += $sum( $k );
			}
			return $n;
		};
		$has     = static function ( int $id ) use ( $tree ): array {
			$intro = '' !== TextState::plain( (string) get_term_meta( $id, CategoryCatalogFields::META_INTRO, true ) );
			$desc  = '' !== TextState::plain( (string) ( $tree[ $id ]['description'] ?? '' ) );
			return [ $intro, $desc ];
		};
		$rows    = [];
		$ua_none = 0;
		$ru_none = 0;
		foreach ( $tree as $id => $t ) {
			if ( null !== $this->pll ) {
				$l = $this->pll->term_language( $id );
				if ( '' !== $l && $l !== $def ) {
					continue;
				}
			}
			[ $intro, $desc ] = $has( $id );
			$twin             = '' !== $ru && null !== $this->pll ? $this->pll->translate_term( $id, $ru ) : 0;
			$twin             = $twin > 0 && isset( $tree[ $twin ] ) && $twin !== $id ? $twin : 0;
			$t_intro          = false;
			$t_desc           = false;
			if ( $twin > 0 ) {
				[ $t_intro, $t_desc ] = $has( $twin );
			}
			$ua_text = $intro || $desc;
			$ru_text = $t_intro || $t_desc;
			if ( ! $ua_text ) {
				++$ua_none;
			}
			if ( '' !== $ru && ! $ru_text ) {
				++$ru_none;
			}
			$rows[] = [
				'id'       => $id,
				'name'     => $t['name'],
				'path'     => TextQuery::path( $id ),
				'products' => $sum( $id ),
				'intro'    => $intro,
				'desc'     => $desc,
				'twin'     => $twin,
				'ru_on'    => '' !== $ru,
				't_intro'  => $t_intro,
				't_desc'   => $t_desc,
				'ua_text'  => $ua_text,
				'ru_text'  => $ru_text,
			];
		}
		usort( $rows, static fn( array $a, array $b ): int => strnatcasecmp( $a['path'], $b['path'] ) );
		return [
			'rows'    => $rows,
			'ua_none' => $ua_none,
			'ru_none' => $ru_none,
		];
	}

	/**
	 * Categories without own text.
	 */
	private function view_categories(): void {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui helpers and local builders return escaped HTML.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET filters.
		$cf   = isset( $_GET['cf'] ) ? sanitize_key( wp_unslash( (string) $_GET['cf'] ) ) : 'ua_none';
		$cf   = in_array( $cf, [ 'ua_none', 'ru_none', 'ru_missing' ], true ) ? $cf : 'ua_none';
		$hp   = isset( $_GET['hp'] ) && '1' === sanitize_key( wp_unslash( (string) $_GET['hp'] ) );
		$per  = TextQuery::per_page( isset( $_GET['per_page'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['per_page'] ) ) : '' );
		$page = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$d     = $this->category_data();
		$has_l = null !== $this->pll && array() !== array_diff( array_keys( $this->query->lang_tt() ), [ $this->pll->default_language() ] );

		$stats = '<div class="vx-txt-stats">'
			. Ui::stat( __( 'UA без тексту', 'vextra-core' ), __( 'Категорії, у яких порожні і вступний текст, і опис.', 'vextra-core' ), esc_html( number_format_i18n( $d['ua_none'] ) ) )
			. ( $has_l ? Ui::stat( __( 'RU без тексту', 'vextra-core' ), __( 'Українські категорії, у чиєї RU-пари немає ні вступного тексту, ні опису (або пари немає).', 'vextra-core' ), esc_html( number_format_i18n( $d['ru_none'] ) ) ) : '' )
			. '</div>';
		echo Ui::card( __( 'Категорії без власного тексту', 'vextra-core' ), $stats ); // phpcs:ignore

		$rows  = array_values(
			array_filter(
				$d['rows'],
				static function ( array $r ) use ( $cf, $hp ): bool {
					if ( $hp && $r['products'] < 1 ) {
						return false;
					}
					if ( 'ua_none' === $cf ) {
						return ! $r['ua_text'];
					}
					if ( 'ru_none' === $cf ) {
						return $r['ua_text'] && $r['ru_on'] && ! $r['ru_text'];
					}
					return $r['ru_on'] && $r['twin'] <= 0;
				}
			)
		);
		$items = [];
		foreach ( [
			'ua_none'    => __( 'Немає тексту (UA)', 'vextra-core' ),
			'ru_none'    => __( 'UA є, RU-пара без тексту', 'vextra-core' ),
			'ru_missing' => __( 'Немає RU-пари', 'vextra-core' ),
		] as $k => $label ) {
			if ( 'ua_none' !== $k && ! $has_l ) {
				continue;
			}
			$items[] = [
				'label'   => $label,
				'url'     => $this->url(
					'categories',
					[
						'cf' => $k,
						'hp' => $hp,
					]
				),
				'current' => $k === $cf,
			];
		}
		$toggle = '<a class="vx-btn vx-btn--secondary vx-btn--sm" href="' . esc_url(
			$this->url(
				'categories',
				[
					'cf' => $cf,
					'hp' => ! $hp,
				]
			)
		) . '">' . esc_html( $hp ? __( 'Показати й порожні категорії', 'vextra-core' ) : __( 'Лише категорії з товарами', 'vextra-core' ) ) . '</a>';
		$head   = '<div class="vx-txt-bar">' . Ui::seg( $items, __( 'Фільтр категорій', 'vextra-core' ) ) . $toggle . '</div>';

		$total = count( $rows );
		$pages = max( 1, (int) ceil( $total / $per ) );
		$page  = min( $page, $pages );
		$slice = array_slice( $rows, ( $page - 1 ) * $per, $per );
		if ( array() === $slice ) {
			echo Ui::card( __( 'Категорії', 'vextra-core' ), $head . Ui::empty_state( __( 'Нічого не знайдено', 'vextra-core' ), __( 'У цьому фільтрі всі категорії мають текст.', 'vextra-core' ) ) );
			return;
		}
		$yes = static fn( bool $v ): string => $v ? Ui::badge( __( 'є', 'vextra-core' ), 'success' ) : Ui::badge( __( 'немає', 'vextra-core' ), 'warning' );
		$t   = '<table class="vx-table"><thead><tr><th scope="col">' . esc_html__( 'Категорія', 'vextra-core' ) . '</th><th scope="col" class="vx-num">' . esc_html__( 'Товарів', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Вступ UA', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Опис UA', 'vextra-core' ) . '</th>'
			. ( $has_l ? '<th scope="col">' . esc_html__( 'RU-пара', 'vextra-core' ) . '</th>' : '' ) . '</tr></thead><tbody>';
		foreach ( $slice as $r ) {
			$edit = admin_url( 'term.php?taxonomy=product_cat&tag_ID=' . (int) $r['id'] . '&post_type=product' );
			$t   .= '<tr><td><a class="vx-link" href="' . esc_url( $edit ) . '">' . esc_html( $r['path'] ) . '</a></td><td class="vx-num">' . esc_html( number_format_i18n( $r['products'] ) ) . '</td><td>' . $yes( $r['intro'] ) . '</td><td>' . $yes( $r['desc'] ) . '</td>';
			if ( $has_l ) {
				if ( $r['twin'] > 0 ) {
					$t .= '<td><a class="vx-link" href="' . esc_url( admin_url( 'term.php?taxonomy=product_cat&tag_ID=' . (int) $r['twin'] . '&post_type=product' ) ) . '">' . esc_html__( 'Відкрити', 'vextra-core' ) . '</a> ' . esc_html__( 'вступ', 'vextra-core' ) . ' ' . $yes( $r['t_intro'] ) . ' ' . esc_html__( 'опис', 'vextra-core' ) . ' ' . $yes( $r['t_desc'] ) . '</td>';
				} else {
					$t .= '<td>' . Ui::badge( __( 'пари немає', 'vextra-core' ), 'danger' ) . '</td>';
				}
			}
			$t .= '</tr>';
		}
		$t    .= '</tbody></table>';
		$from  = ( $page - 1 ) * $per + 1;
		$to    = $from + count( $slice ) - 1;
		$args  = [
			'cf'       => $cf,
			'hp'       => $hp,
			'per_page' => 50 === $per ? '' : $per,
		];
		$pager = Ui::pager( $from, $to, $total, $page > 1 ? $this->url( 'categories', $args + [ 'paged' => $page - 1 ] ) : '', $page < $pages ? $this->url( 'categories', $args + [ 'paged' => $page + 1 ] ) : '' );
		echo Ui::card( __( 'Категорії', 'vextra-core' ), $head . Ui::tablewrap( __( 'Категорії без тексту', 'vextra-core' ), $t ) . $pager, __( 'Текст категорії редагується на її власній сторінці (посилання в першій колонці).', 'vextra-core' ) );
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	// ------------------------------------------------------------------------------------------------ import view.

	/**
	 * Import: upload (1), dry-run preview (2), result (3).
	 */
	private function view_import(): void {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui helpers and local builders return escaped HTML.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET; the token is validated against the user + transient.
		$token = isset( $_GET['t'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['t'] ) ) : '';
		$done  = isset( $_GET['done'] );
		$ow    = isset( $_GET['ow'] ) && '1' === sanitize_key( wp_unslash( (string) $_GET['ow'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$user = get_current_user_id();

		if ( $done ) {
			$r = get_transient( 'vx_pv_txt_res_' . $user );
			if ( is_array( $r ) ) {
				echo $this->result_card( $r );
			}
		}
		if ( '' !== $token ) {
			$s = $this->csv->staged( $token, $user );
			if ( is_wp_error( $s ) ) {
				echo Ui::notice( 'error', $s->get_error_message() );
				$token = '';
			} else {
				echo $this->preview_card( $token, $s, $ow );
				return;
			}
		}
		echo $this->upload_card();
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Step 1 + export + CLI hints.
	 */
	private function upload_card(): string {
		$rows = TextsCsv::max_rows( false );
		$mb   = (int) round( TextsCsv::max_bytes() / MB_IN_BYTES );
		$h    = '<ol class="vx-hint"><li>' . esc_html__( 'Експортуйте тексти (кнопка «Експорт CSV» на вкладці «Товари» — вона бере поточний фільтр).', 'vextra-core' ) . '</li>'
			. '<li>' . esc_html__( 'Відредагуйте колонку current_text (або text). Колонку id не змінюйте.', 'vextra-core' ) . '</li>'
			. '<li>' . esc_html__( 'Завантажте файл: спершу буде попередній перегляд, нічого не записується.', 'vextra-core' ) . '</li></ol>';
		$f    = $this->form_open( 'vextra_pv_texts_upload', 'vx-stack', ' enctype="multipart/form-data"' )
			. '<label class="vx-field"><span class="vx-label">' . esc_html__( 'Файл CSV', 'vextra-core' ) . '</span><input class="vx-input" type="file" name="csv" accept=".csv,.txt,text/csv,text/plain" required></label>'
			. '<p class="vx-hint">' . esc_html( sprintf( /* translators: 1: max rows 2: max MB */ __( 'До %1$d рядків і %2$d МБ. Роздільник «;», «,» або табуляція визначається автоматично. Більші файли — командою WP-CLI.', 'vextra-core' ), $rows, $mb ) ) . '</p>'
			. '<div class="vx-row"><button type="submit" class="vx-btn vx-btn--primary">' . esc_html__( 'Завантажити і перевірити', 'vextra-core' ) . '</button></div></form>';
		$cli  = '<p class="vx-hint"><code class="vx-code">wp vextra texts import &lt;file&gt; --dry-run</code></p>';
		return Ui::card( __( 'Імпорт текстів з CSV', 'vextra-core' ), $h . $f . $cli, __( 'Імпортований текст отримує стан «Чернетка (ШІ)» або «Написано вручну», блокування оновлення з фіду і ніколи не відкриває індексацію сам: схвалення — окремою дією «Позначити перевіреним».', 'vextra-core' ) );
	}

	/**
	 * Step 2: dry-run preview of a staged file + apply / cancel forms.
	 *
	 * @param string                      $token Token.
	 * @param array{path:string,rows:int} $s     Staged file.
	 * @param bool                        $ow    Preview with «allow overwriting approved».
	 */
	private function preview_card( string $token, array $s, bool $ow ): string {
		$res = $this->csv->scan(
			$s['path'],
			[
				'allow'   => $ow,
				'user'    => get_current_user_id(),
				'collect' => 'all',
			]
		);
		if ( is_wp_error( $res ) ) {
			return Ui::notice( 'error', $res->get_error_message() );
		}
		$c   = $res['counts'];
		$out = '<div class="vx-txt-stats">'
			. Ui::stat( __( 'Нові', 'vextra-core' ), __( 'Перший власний текст замість тексту з фіду.', 'vextra-core' ), esc_html( number_format_i18n( $c['new'] ) ) )
			. Ui::stat( __( 'Змінені', 'vextra-core' ), __( 'Заміна вже власного тексту.', 'vextra-core' ), esc_html( number_format_i18n( $c['changed'] ) ) )
			. Ui::stat( __( 'Без змін', 'vextra-core' ), __( 'Текст збігається з поточним — пропускається.', 'vextra-core' ), esc_html( number_format_i18n( $c['unchanged'] ) ) )
			. Ui::stat( __( 'Відхилено', 'vextra-core' ), __( 'Рядки з помилкою — причина в таблиці нижче.', 'vextra-core' ), esc_html( number_format_i18n( $c['rejected'] ) ) )
			. '</div><p class="vx-hint">' . esc_html( sprintf( /* translators: 1: rows 2: warnings */ __( 'Рядків у файлі: %1$d. З попередженнями: %2$d (не блокують запис).', 'vextra-core' ), $res['rows'], $c['warned'] ) ) . '</p>';

		$t = '<table class="vx-table vx-txt-preview"><thead><tr><th scope="col">' . esc_html__( 'Рядок', 'vextra-core' ) . '</th><th scope="col">id</th><th scope="col">' . esc_html__( 'Товар', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Результат', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Схожість', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Попередження', 'vextra-core' ) . '</th></tr></thead><tbody>';
		foreach ( $res['verdicts'] as $v ) {
			if ( 'rejected' === $v['status'] ) {
				$status = Ui::badge( TextsCsv::label( (string) $v['reason'] ), 'danger' );
			} elseif ( 'unchanged' === $v['status'] ) {
				$status = Ui::badge( __( 'без змін', 'vextra-core' ), 'neutral' );
			} else {
				$status = Ui::badge( 'new' === $v['status'] ? __( 'новий', 'vextra-core' ) : __( 'змінено', 'vextra-core' ), 'success' );
			}
			$ov = '—';
			if ( is_array( $v['overlap'] ) ) {
				if ( null === $v['overlap']['pct'] ) {
					$ov = esc_html__( 'н/д', 'vextra-core' );
				} else {
					$hit = (int) $v['overlap']['pct'] > TextOverlap::threshold();
					$ov  = Ui::badge( (int) $v['overlap']['pct'] . '%', $hit ? 'danger' : 'neutral' );
					if ( $hit ) {
						$near = 'feed' === $v['overlap']['src'] ? __( 'текст фіду', 'vextra-core' ) : (string) $v['overlap']['name'];
						$ov  .= ' <span class="vx-hint">' . esc_html( sprintf( /* translators: %s: closest product */ __( 'найближчий: %s', 'vextra-core' ), $near ) ) . '</span>';
					}
				}
			}
			$w = [];
			foreach ( (array) $v['warnings'] as $code ) {
				if ( 'unchanged' !== $code && 'overlap' !== $code ) {
					$w[] = esc_html( TextsCsv::label( (string) $code ) );
				}
			}
			$t .= '<tr><td class="vx-num">' . (int) $v['line'] . '</td><td class="vx-mono">' . ( $v['id'] > 0 ? (int) $v['id'] : '—' ) . '</td><td>' . esc_html( (string) $v['name'] ) . '</td><td>' . $status . '</td><td>' . $ov . '</td><td>' . implode( '<br>', $w ) . '</td></tr>';
		}
		$t .= '</tbody></table>';

		$accept  = (int) $c['new'] + (int) $c['changed'];
		$apply   = $this->form_open( 'vextra_pv_texts_apply', 'vx-stack' ) . '<input type="hidden" name="t" value="' . esc_attr( $token ) . '">'
			. '<fieldset class="vx-field"><legend class="vx-label">' . esc_html__( 'Стан імпортованих текстів', 'vextra-core' ) . '</legend>'
			. '<label class="vx-check"><input type="radio" name="state" value="ai_draft" checked> <span>' . esc_html__( 'Чернетка (ШІ) — за замовчуванням', 'vextra-core' ) . '</span></label>'
			. '<label class="vx-check"><input type="radio" name="state" value="manual"> <span>' . esc_html__( 'Написано вручну (схвалення все одно окремою дією)', 'vextra-core' ) . '</span></label></fieldset>'
			. '<label class="vx-check"><input type="checkbox" name="allow" value="1"' . checked( $ow, true, false ) . '> <span>' . esc_html__( 'Дозволити перезапис схвалених текстів (перевірених / ручних з автором)', 'vextra-core' ) . '</span></label>'
			. '<div class="vx-row"><button type="submit" class="vx-btn vx-btn--primary"' . ( $accept <= 0 ? ' disabled' : '' ) . ' data-vx-confirm="' . esc_attr__( 'Записати тексти? Дію не можна скасувати зі сторінки (зробіть резервну копію БД).', 'vextra-core' ) . '">' . esc_html( sprintf( /* translators: %d: rows */ __( 'Записати (%d)', 'vextra-core' ), $accept ) ) . '</button></div></form>';
		$cancel  = $this->form_open( 'vextra_pv_texts_cancel', 'vx-inline-form' ) . '<input type="hidden" name="t" value="' . esc_attr( $token ) . '"><button type="submit" class="vx-btn vx-btn--ghost">' . esc_html__( 'Скасувати', 'vextra-core' ) . '</button></form>';
		$ow_link = '<p><a class="vx-link" href="' . esc_url(
			$this->url(
				'import',
				[
					't'  => $token,
					'ow' => ! $ow,
				]
			)
		) . '">' . esc_html( $ow ? __( 'Показати без дозволу перезапису схвалених', 'vextra-core' ) : __( 'Показати з дозволом перезапису схвалених', 'vextra-core' ) ) . '</a></p>';
		return Ui::card( __( 'Попередній перегляд (нічого не записано)', 'vextra-core' ), $out . $ow_link . Ui::tablewrap( __( 'Рядки файлу', 'vextra-core' ), $t ) . $apply . $cancel );
	}

	/**
	 * Step 3 result card.
	 *
	 * @param array<string,mixed> $r Stored result.
	 */
	private function result_card( array $r ): string {
		$h = '<p>' . esc_html( sprintf( /* translators: 1: applied 2: skipped */ __( 'Записано: %1$d. Пропущено: %2$d.', 'vextra-core' ), (int) $r['applied'], (int) $r['skipped'] ) ) . '</p>';
		if ( ! empty( $r['stopped'] ) ) {
			$h .= Ui::notice( 'warning', __( 'Час виконання вичерпано: частину рядків записано. Завантажте файл ще раз — записані рядки будуть позначені «без змін».', 'vextra-core' ) );
		}
		$li = '';
		foreach ( (array) ( $r['reasons'] ?? [] ) as $code => $n ) {
			$li .= '<li>' . esc_html( TextsCsv::label( (string) $code ) . ': ' . (int) $n ) . '</li>';
		}
		if ( (int) ( $r['unchanged'] ?? 0 ) > 0 ) {
			$li .= '<li>' . esc_html( TextsCsv::label( 'unchanged' ) . ': ' . (int) $r['unchanged'] ) . '</li>';
		}
		return Ui::card( __( 'Результат імпорту', 'vextra-core' ), $h . ( '' !== $li ? '<ul class="vx-hint">' . $li . '</ul>' : '' ) );
	}
}
