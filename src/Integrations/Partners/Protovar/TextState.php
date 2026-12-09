<?php
/**
 * Product text ownership (TASK-081, docs/seo/product-descriptions-plan.md): state machine + text-only lock + the ONE helper
 * every feed write site uses.
 *
 * State `_vx_desc_source`: `feed | composed | ai_draft | reviewed | manual` (empty = legacy = `feed`). Sync writes the description only
 * while the state is `feed|composed`, `_vx_lock_text` is empty and the saved text still is the one sync wrote (fingerprint equals
 * `_vx_text_feed_hash`); a text changed by ANY path flips the product to `manual` + lock (auto-protect, NO reviewer: not a human claim).
 * `reviewed` / `manual` count as "owner approved" for the index gate only when `_vx_text_reviewer` is set (explicit choice in the box).
 * `_vx_lock_content` (whole content block) is separate and untouched.
 *
 * One fingerprint for every compare: md5 of the plain text (tags -> spaces, entities decoded, NBSP -> space, whitespace collapsed), so a
 * routine classic-editor round trip (markup / entities / wpautop) never looks like an edit.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;

final class TextState {

	public const META_TIER      = '_vx_text_tier';
	public const META_AT        = '_vx_text_reviewed_at';
	public const META_REVIEWER  = '_vx_text_reviewer';
	public const META_LOCK_TEXT = '_vx_lock_text';
	public const META_FEED_HASH = '_vx_text_feed_hash';
	public const META_FEED_TEXT = '_vx_feed_text'; // TASK-083: plain feed text (overlap check), follows the feed even for protected texts.

	public const SOURCES = [ 'feed', 'composed', 'ai_draft', 'reviewed', 'manual' ];
	public const TIERS   = [ 'T0', 'T1', 'T2', 'T3' ];

	/**
	 * Plain, normalised text of a description.
	 *
	 * @param string $html Description (HTML or plain).
	 */
	public static function plain( string $html ): string {
		$s = (string) preg_replace( '@<(script|style)\b[^>]*>.*?</\1>@isu', ' ', $html );
		$s = (string) preg_replace( '/<[^>]*>/u', ' ', $s );
		$s = html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$s = str_replace( [ "\xC2\xA0", "\xE2\x80\xAF", "\xE2\x80\x8B" ], ' ', $s );
		return trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
	}

	/**
	 * Fingerprint of a description (single source for every hash compare).
	 *
	 * @param string $html Description.
	 */
	public static function fingerprint( string $html ): string {
		return md5( self::plain( $html ) );
	}

	/**
	 * Plain text length in characters.
	 *
	 * @param string $html Description.
	 */
	public static function plain_length( string $html ): int {
		return mb_strlen( self::plain( $html ), 'UTF-8' );
	}

	/**
	 * Thin = plain text shorter than `ProductBuilder::THIN_CHARS`.
	 *
	 * @param string $html Description.
	 */
	public static function thin( string $html ): bool {
		return self::plain_length( $html ) < ProductBuilder::THIN_CHARS;
	}

	/**
	 * Text state of a product (legacy / unknown = `feed`).
	 *
	 * @param \WC_Product $p Product.
	 */
	public static function state( \WC_Product $p ): string {
		$s = (string) $p->get_meta( ProductBuilder::META_SOURCE, true );
		return in_array( $s, self::SOURCES, true ) ? $s : 'feed';
	}

	/**
	 * `_vx_lock_text` set.
	 *
	 * @param \WC_Product $p Product.
	 */
	public static function is_locked( \WC_Product $p ): bool {
		$v = (string) $p->get_meta( self::META_LOCK_TEXT, true );
		return '' !== $v && '0' !== $v;
	}

	/**
	 * Owner approved the text in the box: state `reviewed|manual` AND a reviewer is recorded.
	 *
	 * @param \WC_Product $p Product.
	 */
	public static function is_approved( \WC_Product $p ): bool {
		return in_array( self::state( $p ), [ 'reviewed', 'manual' ], true ) && (int) $p->get_meta( self::META_REVIEWER, true ) > 0;
	}

	/**
	 * Sync must not write the description.
	 *
	 * @param \WC_Product $p Product.
	 */
	public static function is_text_protected( \WC_Product $p ): bool {
		return self::is_locked( $p ) || ! in_array( self::state( $p ), [ 'feed', 'composed' ], true );
	}

	/**
	 * Is the saved text different from what sync last wrote (hash set and not equal)?
	 *
	 * @param \WC_Product $p Product.
	 */
	public static function is_edited( \WC_Product $p ): bool {
		$hash = (string) $p->get_meta( self::META_FEED_HASH, true );
		return '' !== $hash && self::fingerprint( (string) $p->get_description( 'edit' ) ) !== $hash;
	}

	/**
	 * Auto-protect: `manual` + text lock, no reviewer / date (not a human approval). Meta only; the caller saves.
	 *
	 * @param \WC_Product $p Product.
	 */
	public static function protect( \WC_Product $p ): void {
		$p->update_meta_data( ProductBuilder::META_SOURCE, 'manual' );
		$p->update_meta_data( self::META_LOCK_TEXT, '1' );
		$p->delete_meta_data( self::META_REVIEWER );
		$p->delete_meta_data( self::META_AT );
	}

	/**
	 * Feed text write of ONE product (all four sync sites). Writes description, state, `_vx_thin` and the hash only when the text
	 * is not protected; a text edited by another path flips the product to `manual` + lock (logged once) and is kept.
	 * Meta + description are set on the object; the caller saves.
	 *
	 * @param \WC_Product $p    Product (UA, RU twin or variable parent).
	 * @param string      $desc Feed description.
	 * @return bool True when the description was written.
	 */
	public static function apply_feed_text( \WC_Product $p, string $desc ): bool {
		self::store_feed_text( $p, $desc ); // BEFORE the protection check: a protected text still compares against the latest feed text.
		if ( ! self::is_text_protected( $p ) && self::is_edited( $p ) ) {
			self::protect( $p );
			EventLog::add( 'info', 'sync', 'Текст товару #' . $p->get_id() . ' змінено поза фідом: збережено, оновлення тексту з фіду вимкнено (захищено автоматично).', [ 'product' => $p->get_id() ] );
		}
		if ( self::is_text_protected( $p ) ) {
			return false;
		}
		$p->set_description( $desc );
		if ( ! in_array( (string) $p->get_meta( ProductBuilder::META_SOURCE, true ), [ 'feed', 'composed' ], true ) ) {
			$p->update_meta_data( ProductBuilder::META_SOURCE, 'feed' );
		}
		$p->update_meta_data( self::META_FEED_HASH, self::fingerprint( $desc ) );
		self::write_thin( $p, $desc );
		return true;
	}

	/**
	 * `_vx_feed_text` = plain feed text (no HTML), written only when it differs from the stored value; empty plain text removes it.
	 * Meta only on the object; the caller saves.
	 *
	 * @param \WC_Product $p    Product.
	 * @param string      $desc Feed description.
	 * @return bool True when the object meta changed.
	 */
	public static function store_feed_text( \WC_Product $p, string $desc ): bool {
		$plain = self::plain( $desc );
		if ( (string) $p->get_meta( self::META_FEED_TEXT, true ) === $plain ) {
			return false;
		}
		if ( '' === $plain ) {
			$p->delete_meta_data( self::META_FEED_TEXT );
		} else {
			$p->update_meta_data( self::META_FEED_TEXT, $plain );
		}
		return true;
	}

	/**
	 * State transition shared by the product box, the worklist bulk action and the CSV import (meta only, the caller saves and recomputes
	 * the gate inside `ProductIndexGate::batch()`).
	 *
	 * Sets the state; `reviewed|manual` with a reviewer id records reviewer + date (the only human approval the gate trusts), any other
	 * combination clears both; back to `feed|composed` drops the feed hash (the next sync writes its text); an RU twin gets
	 * `_vx_ru_untranslated` = 0 only for an approved text, otherwise 1.
	 *
	 * @param \WC_Product $p          Product.
	 * @param string      $state      One of SOURCES.
	 * @param int|null    $reviewer   User id or null (no human claim).
	 * @param bool        $is_ru_twin Non-default-language member.
	 */
	public static function transition( \WC_Product $p, string $state, ?int $reviewer, bool $is_ru_twin ): void {
		$p->update_meta_data( ProductBuilder::META_SOURCE, $state );
		$approved = in_array( $state, [ 'reviewed', 'manual' ], true ) && null !== $reviewer && $reviewer > 0;
		if ( $approved ) {
			$p->update_meta_data( self::META_REVIEWER, (string) $reviewer );
			$p->update_meta_data( self::META_AT, current_time( 'mysql' ) );
		} else {
			$p->delete_meta_data( self::META_REVIEWER );
			$p->delete_meta_data( self::META_AT );
			if ( in_array( $state, [ 'feed', 'composed' ], true ) ) {
				$p->delete_meta_data( self::META_FEED_HASH );
			}
		}
		if ( $is_ru_twin ) {
			$p->update_meta_data( ProductBuilder::META_RU, $approved ? '0' : '1' );
		}
	}

	/**
	 * Imported (CSV) text: description, state (`ai_draft|manual`, NO reviewer), text lock, thin flag. The caller saves inside the gate batch.
	 *
	 * @param \WC_Product $p          Product.
	 * @param string      $html       Sanitised text.
	 * @param string      $state      `ai_draft` or `manual`.
	 * @param bool        $is_ru_twin RU twin.
	 */
	public static function set_imported_text( \WC_Product $p, string $html, string $state, bool $is_ru_twin = false ): void {
		$p->set_description( $html );
		self::transition( $p, $state, null, $is_ru_twin );
		$p->update_meta_data( self::META_LOCK_TEXT, '1' );
		self::write_thin( $p, $html );
	}

	/**
	 * `_vx_thin` from the effective text.
	 *
	 * @param \WC_Product $p    Product.
	 * @param string      $html Text.
	 */
	public static function write_thin( \WC_Product $p, string $html ): void {
		if ( self::thin( $html ) ) {
			$p->update_meta_data( ProductBuilder::META_THIN, '1' );
		} else {
			$p->delete_meta_data( ProductBuilder::META_THIN );
		}
	}
}
