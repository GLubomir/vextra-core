<?php
/**
 * «Можливі групи» tab of Vextra > Protovar (TASK-077): doubtful offer groups that were NOT merged automatically, with one-click
 * «Об'єднати» (same merge path as the automatic one) and «Не групувати» (remembered forever; «Повернути» undoes it).
 *
 * Reads only the cached list (GroupReview::stored(), written by the sync / the refresh job): nothing is computed on a page view.
 * Thumbnails = existing media of the already imported products (one index query + primed meta). Search by stem (GET `s`), 50 rows per
 * page (GET `paged`). Every feed-derived string is escaped. Actions POST to `admin-post.php` (capability + nonce checked there).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Admin;

use Vextra\Core\Admin\Ui;
use Vextra\Core\Integrations\Partners\Protovar\CategoryMap;
use Vextra\Core\Integrations\Partners\Protovar\Counters;
use Vextra\Core\Integrations\Partners\Protovar\DupReview;
use Vextra\Core\Integrations\Partners\Protovar\GroupReview;
use Vextra\Core\Integrations\Partners\Protovar\Grouper;
use Vextra\Core\Integrations\Partners\Protovar\Importer;
use Vextra\Core\Integrations\Partners\Protovar\Sync;

final class GroupsTab {

	public const PER_PAGE = 50;

	/**
	 * Render.
	 *
	 * @param string $base_url Tab URL.
	 */
	public function render( string $base_url ): void {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui helpers and local builders return escaped HTML.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only GET filters.
		$search = isset( $_GET['s'] ) ? mb_substr( sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ), 0, 100 ) : '';
		$page   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$list    = GroupReview::stored();
		$decided = GroupReview::decisions();
		$c       = Counters::groups();
		$n       = static fn( int $v ): string => esc_html( number_format_i18n( $v ) );

		$info  = Ui::dl(
			[
				[ 'Сумнівні групи', $n( $c['doubtful'] ), 'Групи схожих пропозицій, які не об\'єднано автоматично: відрізняється щось, крім кольору чи розміру.' ],
				[ 'Ігноровані', $n( $c['ignored'] ) ],
				[ 'Товари з варіаціями', $n( $c['parents'] ) ],
				[ 'Варіації', $n( $c['variations'] ) ],
				[ 'Оновлено', esc_html( $c['at'] > 0 ? wp_date( 'd.m.Y H:i', $c['at'] ) : '—' ) ],
			]
		);
		$info .= '<div class="vx-row">' . ( Sync::locked() ? '<button type="button" class="vx-btn vx-btn--secondary" disabled>' . esc_html__( 'Оновити', 'vextra-core' ) . '</button><span class="vx-hint">' . esc_html__( 'Триває запуск…', 'vextra-core' ) . '</span>' : $this->form( 'vextra_pv_groups_refresh', '', __( 'Оновити', 'vextra-core' ), 'vx-btn vx-btn--secondary' ) ) . '</div>';
		echo Ui::card( __( 'Групування', 'vextra-core' ), $info, __( 'Список оновлюється після кожної синхронізації або кнопкою «Оновити» (у черзі, читає фід).', 'vextra-core' ) );

		$f  = '<form method="get" class="vx-filters"><input type="hidden" name="page" value="' . esc_attr( ProtovarPage::SLUG ) . '"><input type="hidden" name="tab" value="groups">';
		$f .= '<label class="vx-field"><span class="vx-label">' . esc_html__( 'Назва', 'vextra-core' ) . '</span><input class="vx-input vx-input--search" type="search" name="s" value="' . esc_attr( $search ) . '"></label>';
		$f .= '<div class="vx-filters__btns"><button class="vx-btn vx-btn--primary" type="submit">' . esc_html__( 'Шукати', 'vextra-core' ) . '</button>';
		$f .= '' !== $search ? '<a class="vx-btn vx-btn--ghost" href="' . esc_url( $base_url ) . '">' . esc_html__( 'Скинути', 'vextra-core' ) . '</a>' : '';
		$f .= '</div></form>';
		echo Ui::card( __( 'Пошук', 'vextra-core' ), $f, '', '', 'vx-card--filters' );

		$open    = [];
		$ignored = [];
		foreach ( $list['groups'] as $key => $g ) {
			if ( ! is_array( $g ) || ! Grouper::valid_key( (string) $key ) ) {
				continue;
			}
			$d = $decided[ (string) $key ] ?? '';
			if ( 'ignore' === $d ) {
				$ignored[ (string) $key ] = $g;
			} elseif ( 'merge' !== $d && ( '' === $search || false !== mb_stripos( (string) $g['stem'], $search ) ) ) {
				$open[ (string) $key ] = $g;
			}
		}
		$total = count( $open );
		$pages = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$page  = min( $page, $pages );
		$rows  = array_slice( $open, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE, true );
		$thumb = $this->thumbs( array_merge( $rows, $ignored ) );

		if ( array() === $rows ) {
			$body = Ui::empty_state( '' !== $search ? __( 'Нічого не знайдено', 'vextra-core' ) : __( 'Сумнівних груп немає', 'vextra-core' ), __( 'Групи з\'являються після синхронізації, коли схожі пропозиції відрізняються не лише кольором чи розміром.', 'vextra-core' ) );
		} else {
			$body  = Ui::tablewrap( __( 'Можливі групи', 'vextra-core' ), $this->table( $rows, $thumb, false ) );
			$from  = ( $page - 1 ) * self::PER_PAGE + 1;
			$to    = $from + count( $rows ) - 1;
			$base  = '' !== $search ? add_query_arg( 's', rawurlencode( $search ), $base_url ) : $base_url;
			$body .= Ui::pager( $from, $to, $total, $page > 1 ? add_query_arg( 'paged', $page - 1, $base ) : '', $page < $pages ? add_query_arg( 'paged', $page + 1, $base ) : '' );
		}
		echo Ui::card( __( 'Можливі групи', 'vextra-core' ), $body, __( '«Об\'єднати» створює один товар з варіаціями (старі адреси переспрямовуються 301). «Не групувати» — група більше не пропонується і не об\'єднується автоматично.', 'vextra-core' ) );

		if ( array() !== $ignored ) {
			$ib = '<details class="vx-details"><summary>' . esc_html( sprintf( 'Ігноровані (%s)', number_format_i18n( count( $ignored ) ) ) ) . '</summary>' . Ui::tablewrap( __( 'Ігноровані групи', 'vextra-core' ), $this->table( $ignored, $thumb, true ) ) . '</details>';
			echo Ui::card( __( 'Ігноровані', 'vextra-core' ), $ib );
		}
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Table HTML.
	 *
	 * @param array<string,array<string,mixed>> $rows    Rows.
	 * @param array<string,int[]>               $thumb   Offer id => attachment id.
	 * @param bool                              $ignored Ignored list (only «Повернути»).
	 */
	private function table( array $rows, array $thumb, bool $ignored ): string {
		$dups = $this->dup_groups();
		$cats = CategoryMap::importable();
		$feed = get_option( Sync::CATS, [] );
		$feed = is_array( $feed ) && is_array( $feed['cats'] ?? null ) ? $feed['cats'] : [];
		$t    = '<table class="vx-table"><thead><tr><th scope="col">' . esc_html__( 'Назва', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Категорія', 'vextra-core' ) . '</th><th scope="col" class="vx-num">' . esc_html__( 'Пропозицій', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Фото', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Чому не об\'єднано', 'vextra-core' ) . '</th><th scope="col" class="vx-num">' . esc_html__( 'Дроп-ціна', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Наявність', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Дії', 'vextra-core' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $key => $g ) {
			$term  = (int) ( $cats[ (string) $g['cat'] ] ?? 0 );
			$tname = $term > 0 ? get_term_field( 'name', $term, 'product_cat' ) : (string) ( $feed[ (string) $g['cat'] ][0] ?? '' ) . ' (не імпортується)';
			$imgs  = '';
			$shown = 0;
			foreach ( (array) $g['ids'] as $oid ) {
				$aid = (int) ( $thumb[ (string) $oid ] ?? 0 );
				if ( $aid > 0 && $shown < 4 ) {
					$imgs .= wp_get_attachment_image( $aid, [ 40, 40 ], false, [ 'loading' => 'lazy' ] );
					++$shown;
				}
			}
			$price = (float) $g['min'] > 0 ? ( abs( (float) $g['max'] - (float) $g['min'] ) < 0.01 ? number_format_i18n( (float) $g['min'], 0 ) . ' ₴' : number_format_i18n( (float) $g['min'], 0 ) . '–' . number_format_i18n( (float) $g['max'], 0 ) . ' ₴' ) : '—';
			$why   = Grouper::reasons_text( (array) $g['reasons'] );
			$badge = ! empty( $g['pure_dups'] ) ? ' ' . Ui::badge( __( 'дублі', 'vextra-core' ), 'warning' ) : '';
			if ( isset( $dups[ (string) $key ] ) ) { // TASK-085: a duplicate set lists members of this group.
				$badge .= ' <a class="vx-chip" href="' . esc_url(
					add_query_arg(
						[
							'page' => ProtovarPage::SLUG,
							'tab'  => 'duplicates',
						],
						admin_url( 'admin.php' )
					)
				) . '">' . esc_html__( 'Є ймовірні дублікати → Дублікати', 'vextra-core' ) . '</a>';
			}
			if ( $ignored ) {
				$act = $this->form( 'vextra_pv_group_restore', (string) $key, __( 'Повернути', 'vextra-core' ), 'vx-btn vx-btn--secondary vx-btn--sm' );
			} else {
				$act  = ! empty( $g['mergeable'] ) ? $this->form( 'vextra_pv_group_merge', (string) $key, __( 'Об\'єднати', 'vextra-core' ), 'vx-btn vx-btn--primary vx-btn--sm', __( 'Об\'єднати ці пропозиції в один товар з варіаціями? Старі адреси товарів буде переспрямовано (301).', 'vextra-core' ) ) : '';
				$act .= $this->form( 'vextra_pv_group_ignore', (string) $key, __( 'Не групувати', 'vextra-core' ), 'vx-btn vx-btn--ghost vx-btn--sm' );
			}
			$t .= '<tr><td>' . esc_html( (string) $g['stem'] ) . $badge . '</td>'
				. '<td>' . esc_html( is_string( $tname ) ? $tname : '' ) . '</td>'
				. '<td class="vx-num">' . esc_html( number_format_i18n( (int) $g['n'] ) ) . '</td>'
				. '<td>' . $imgs . '</td>'
				. '<td class="vx-msg">' . esc_html( $why ) . '</td>'
				. '<td class="vx-num">' . esc_html( $price ) . '</td>'
				. '<td>' . esc_html( sprintf( '%1$s з %2$s', number_format_i18n( (int) $g['av'] ), number_format_i18n( (int) $g['n'] ) ) ) . '</td>'
				. '<td class="vx-td-act"><div class="vx-row">' . $act . '</div></td></tr>';
		}
		return $t . '</tbody></table>';
	}

	/**
	 * Group keys that have members in a stored duplicate set (one option read).
	 *
	 * @return array<string,bool>
	 */
	private function dup_groups(): array {
		$out = [];
		foreach ( DupReview::stored()['sets'] as $s ) {
			foreach ( (array) ( $s['groups'] ?? [] ) as $k ) {
				$out[ (string) $k ] = true;
			}
		}
		return $out;
	}

	/**
	 * Offer id => featured image of its imported UA product (one index query, primed meta).
	 *
	 * @param array<string,array<string,mixed>> $rows Rows.
	 * @return array<string,int>
	 */
	private function thumbs( array $rows ): array {
		$index = ( new Importer() )->index();
		$map   = [];
		foreach ( $rows as $g ) {
			foreach ( array_slice( (array) $g['ids'], 0, 8 ) as $oid ) {
				if ( isset( $index[ (string) $oid ] ) ) {
					$map[ (string) $oid ] = (int) $index[ (string) $oid ][0];
				}
			}
		}
		if ( array() === $map ) {
			return [];
		}
		update_meta_cache( 'post', array_values( $map ) );
		$out = [];
		foreach ( $map as $oid => $pid ) {
			$out[ $oid ] = (int) get_post_thumbnail_id( $pid );
		}
		return $out;
	}

	/**
	 * POST form for a row action.
	 *
	 * @param string $action  admin-post action (also the nonce action).
	 * @param string $key     Group key ('' = none).
	 * @param string $label   Button label.
	 * @param string $css     Classes.
	 * @param string $confirm Confirm text.
	 */
	private function form( string $action, string $key, string $label, string $css, string $confirm = '' ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="vx-inline-form">'
			. '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">'
			. ( '' !== $key ? '<input type="hidden" name="key" value="' . esc_attr( $key ) . '">' : '' )
			. wp_nonce_field( $action, '_wpnonce', true, false )
			. '<button type="submit" class="' . esc_attr( $css ) . '"' . ( '' !== $confirm ? ' data-vx-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>' . esc_html( $label ) . '</button></form>';
	}
}
