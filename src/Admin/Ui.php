<?php
/**
 * Render helpers of the Vextra admin UI (TASK-076a). Every method RETURNS ready HTML; plain-text arguments are escaped here,
 * arguments named `*_html` must already be escaped (they come from another Ui helper or `esc_*`). CSS: `assets/admin/vx-admin.css`.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Admin;

use Vextra\Core\Security\TwoFactorPolicy;

final class Ui {

	/**
	 * Tooltip id counter (unique per request).
	 *
	 * @var int
	 */
	private static int $tip_seq = 0;

	/**
	 * Question-mark tooltip: button + `role="tooltip"` box (opened by `vx-admin.js`).
	 *
	 * @param string $label Short subject, used in the accessible name «Пояснення: …».
	 * @param string $text  Explanation.
	 */
	public static function tooltip( string $label, string $text ): string {
		++self::$tip_seq;
		$id = 'vx-tip-' . self::$tip_seq;
		return '<span class="vx-tipwrap"><button type="button" class="vx-tip" aria-label="' . esc_attr( 'Пояснення: ' . $label ) . '" aria-describedby="' . esc_attr( $id ) . '">?</button>'
			. '<span role="tooltip" id="' . esc_attr( $id ) . '" class="vx-tipbox">' . esc_html( $text ) . '</span></span>';
	}

	/**
	 * Status badge (icon + text, never colour only).
	 *
	 * @param string $text Text.
	 * @param string $tone success|warning|danger|info|neutral.
	 * @param string $icon One decorative character.
	 */
	public static function badge( string $text, string $tone = 'neutral', string $icon = '' ): string {
		$tone = in_array( $tone, [ 'success', 'warning', 'danger', 'info', 'neutral' ], true ) ? $tone : 'neutral';
		$icon = '' !== $icon ? $icon : [
			'success' => '✓',
			'warning' => '!',
			'danger'  => '!',
			'info'    => 'i',
			'neutral' => '–',
		][ $tone ];
		return '<span class="vx-badge vx-badge--' . esc_attr( $tone ) . '"><span aria-hidden="true">' . esc_html( $icon ) . '</span>' . esc_html( $text ) . '</span>';
	}

	/**
	 * Compact «launch blocked: 2FA» badge, or '' when every staff account has 2FA (or the plugin is not active).
	 * Same detector as the global notice (`TwoFactorPolicy::staff_without_two_factor()`), same target (profile → Two-Factor options).
	 */
	public static function two_factor_badge(): string {
		$list = TwoFactorPolicy::staff_without_two_factor();
		if ( null === $list || array() === $list ) {
			return '';
		}
		$url = get_edit_profile_url( get_current_user_id() ) . '#two-factor-options';
		return '<span class="vx-badge vx-badge--warning vx-badge--2fa"><span aria-hidden="true">!</span><a href="' . esc_url( $url ) . '">' . esc_html__( 'Запуск заблоковано: 2FA', 'vextra-core' ) . '</a></span>';
	}

	/**
	 * Tab strip (real links, `aria-current`).
	 *
	 * @param array<string,string> $tabs    key => label.
	 * @param string               $current Active key.
	 * @param callable             $url     key => URL.
	 * @param string               $aria    Landmark name.
	 */
	public static function tabs( array $tabs, string $current, callable $url, string $aria ): string {
		$out = '<nav class="vx-tabs" aria-label="' . esc_attr( $aria ) . '">';
		foreach ( $tabs as $key => $label ) {
			$out .= '<a href="' . esc_url( (string) $url( (string) $key ) ) . '"' . ( (string) $key === $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		return $out . '</nav>';
	}

	/**
	 * Page header: the one H1 of the screen, status badge, 2FA badge, intro paragraph.
	 *
	 * @param string $title      H1 text.
	 * @param string $intro      One short paragraph (what is here and why).
	 * @param string $badge_html Status badge (from `badge()`), optional.
	 */
	public static function header( string $title, string $intro = '', string $badge_html = '' ): string {
		$out = '<div class="vx-head"><div class="vx-head__row"><h1 class="vx-h1">' . esc_html( $title ) . '</h1>' . $badge_html . self::two_factor_badge() . '</div>';
		if ( '' !== $intro ) {
			$out .= '<p class="vx-intro">' . esc_html( $intro ) . '</p>';
		}
		return $out . '</div>';
	}

	/**
	 * Card: head (H2 + optional tooltip + extra html) and body.
	 *
	 * @param string $title      H2 text.
	 * @param string $body_html  Body (already escaped).
	 * @param string $tip        Tooltip text for the title, optional.
	 * @param string $head_html  Extra head content on the right (already escaped).
	 * @param string $extra_class Extra root class (e.g. `vx-card--x`).
	 */
	public static function card( string $title, string $body_html, string $tip = '', string $head_html = '', string $extra_class = '' ): string {
		return '<section class="vx-card' . ( '' !== $extra_class ? ' ' . esc_attr( $extra_class ) : '' ) . '"><header class="vx-card__head"><h2 class="vx-card__title">' . esc_html( $title ) . ( '' !== $tip ? self::tooltip( $title, $tip ) : '' ) . '</h2>' . $head_html . '</header><div class="vx-card__body">' . $body_html . '</div></section>';
	}

	/**
	 * Stat widget.
	 *
	 * @param string $label      Label.
	 * @param string $tip        Tooltip text.
	 * @param string $value_html Big value (already escaped; may hold a badge).
	 * @param string $sub        Plain secondary line.
	 * @param string $action_html Link / button (already escaped).
	 */
	public static function stat( string $label, string $tip, string $value_html, string $sub = '', string $action_html = '' ): string {
		return '<section class="vx-card vx-stat"><h2 class="vx-stat__label">' . esc_html( $label ) . ( '' !== $tip ? self::tooltip( $label, $tip ) : '' ) . '</h2>'
			. '<div class="vx-stat__value">' . $value_html . '</div>'
			. ( '' !== $sub ? '<div class="vx-stat__sub">' . esc_html( $sub ) . '</div>' : '' )
			. $action_html . '</section>';
	}

	/**
	 * Hint under a field.
	 *
	 * @param string $text Text.
	 */
	public static function field_hint( string $text ): string {
		return '<p class="vx-hint">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Empty state.
	 *
	 * @param string $title       Bold line.
	 * @param string $text        Explanation + next action.
	 * @param string $action_html Optional button / link (already escaped).
	 * @param string $id          Optional DOM id (JS toggles it).
	 * @param bool   $hidden      Render hidden.
	 */
	public static function empty_state( string $title, string $text, string $action_html = '', string $id = '', bool $hidden = false ): string {
		return '<div class="vx-empty vx-empty--inline"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . ( $hidden ? ' hidden' : '' ) . '><span class="vx-empty__icon" aria-hidden="true">▤</span><div><strong>' . esc_html( $title ) . '</strong><p>' . esc_html( $text ) . '</p></div>' . $action_html . '</div>';
	}

	/**
	 * Inline notice (flash message).
	 *
	 * @param string $tone success|warning|error.
	 * @param string $text Plain text.
	 */
	public static function notice( string $tone, string $text ): string {
		$tone = in_array( $tone, [ 'success', 'warning', 'error' ], true ) ? $tone : 'success';
		$icon = 'success' === $tone ? '✓' : '!';
		return '<div class="vx-notice vx-notice--' . esc_attr( $tone ) . '" role="' . ( 'error' === $tone ? 'alert' : 'status' ) . '"><span aria-hidden="true">' . esc_html( $icon ) . '</span><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * First-setup steps.
	 *
	 * @param array<int,array{title:string,text:string,done:bool,link:string,link_label:string}> $steps Steps in order.
	 */
	public static function steps( array $steps ): string {
		$current = -1;
		foreach ( $steps as $i => $s ) {
			if ( empty( $s['done'] ) ) {
				$current = (int) $i;
				break;
			}
		}
		$out = '<ol class="vx-steps">';
		foreach ( array_values( $steps ) as $i => $s ) {
			$state = ! empty( $s['done'] ) ? 'is-done' : ( $i === $current ? 'is-current' : 'is-todo' );
			$sr    = ! empty( $s['done'] ) ? 'Виконано' : ( $i === $current ? 'Наступний крок' : 'Ще не виконано' );
			$out  .= '<li class="vx-step ' . $state . '"><span class="vx-step__mark" aria-hidden="true">' . ( ! empty( $s['done'] ) ? '✓' : esc_html( (string) ( $i + 1 ) ) ) . '</span>'
				. '<div class="vx-step__text"><strong>' . esc_html( (string) $s['title'] ) . '</strong><span>' . esc_html( (string) $s['text'] ) . '</span><span class="vx-sr">' . esc_html( $sr ) . '</span></div>'
				. '<a class="vx-link" href="' . esc_url( (string) $s['link'] ) . '">' . esc_html( (string) $s['link_label'] ) . '</a></li>';
		}
		return $out . '</ol>';
	}

	/**
	 * Key/value list.
	 *
	 * @param array<int,array{0:string,1:string,2?:string}> $rows [label, value_html, tooltip text].
	 */
	public static function dl( array $rows ): string {
		$out = '<dl class="vx-dl">';
		foreach ( $rows as $r ) {
			$out .= '<div><dt>' . esc_html( $r[0] ) . ( ! empty( $r[2] ) ? ' ' . self::tooltip( $r[0], (string) $r[2] ) : '' ) . '</dt><dd>' . $r[1] . '</dd></div>';
		}
		return $out . '</dl>';
	}
}
