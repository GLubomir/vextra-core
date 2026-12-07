<?php
/**
 * Feed text cleaning (TASK-072, ADR-009 SEO review): one sanitiser for product names, descriptions and local attribute values.
 *
 * Removes tags, URLs, bare domains, e-mails, UA phone numbers (shape `+380 / 380 / 0XX` + 7 digits only, so specs such as
 * `18650 3000 mAh` or model numbers survive) and whole supplier words matched with letter boundaries (`протовар*`, `protovar*`,
 * `дроп`, `дропшип*`, `дроп-ціна`, `опт`, `оптом`, `оптов*`, `постачальник*`; «оптичний», «оптимальний», «дропс» are kept), then
 * collapses whitespace. Descriptions become `<p>` paragraphs of escaped text: no remote HTML or `<img>` ever reaches post content.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

final class TextSanitizer {

	private const NB = '(?<![\p{L}\p{N}])'; // Not preceded by a letter/digit.
	private const NA = '(?![\p{L}\p{N}])';  // Not followed by a letter/digit.

	/**
	 * Patterns removed from every text (order matters: URLs before domains, e-mails before domains).
	 *
	 * @return array<int,string>
	 */
	private static function patterns(): array {
		$nb = self::NB;
		$na = self::NA;
		return [
			'~(?:https?://|ftp://|www\.)[^\s<>"\']+~iu',
			'~[\w.+\-]+@[\w\-]+(?:\.[\w\-]+)+~iu',
			'~' . $nb . '[a-z0-9][a-z0-9\-]*(?:\.[a-z0-9\-]+)*\.(?:com\.ua|com|net|org|ua|ru|info|shop|store)(?:/[^\s<>"\']*)?' . $na . '~iu',
			'~(?<![\d\w+])(?:\+?38[\s\-]?)?\(?0\d{2}\)?[\s\-]*\d{3}[\s\-]*\d{2}[\s\-]*\d{2}(?!\d)~u',
			'~' . $nb . '(?:протовар|protovar)[\p{L}\-]*' . $na . '~iu',
			'~' . $nb . 'дроп(?:ш[\p{L}]*|-?ціна|-?цена)?' . $na . '~iu',
			'~' . $nb . 'опт(?:ом|ов[\p{L}]*)?' . $na . '~iu',
			'~' . $nb . 'постачальник[\p{L}]*' . $na . '~iu',
		];
	}

	/**
	 * Plain text without supplier traces (single line or multi-line; newlines kept as "\n").
	 *
	 * @param string $text Raw feed text.
	 */
	public static function plain( string $text ): string {
		$text = html_entity_decode( wp_strip_all_tags( $text, false ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = wp_strip_all_tags( $text, false ); // Entities could have hidden markup.
		$text = str_replace( [ "\r\n", "\r" ], "\n", $text );
		$text = (string) preg_replace( self::patterns(), ' ', $text );
		$text = (string) preg_replace( '/[^\S\n]+/u', ' ', $text );
		$text = (string) preg_replace( '/ +([,.;:!?)])/u', '$1', $text );
		$text = (string) preg_replace( '/\( *\)|\[ *\]/u', '', $text );
		$text = (string) preg_replace( '/[,;:]\s*(?=[,;:.])/u', '', $text );
		$text = (string) preg_replace( "/ *\n */u", "\n", $text );
		$text = (string) preg_replace( "/\n{3,}/u", "\n\n", $text );
		return self::trim_edges( $text, '\s\-–—,;:' );
	}

	/**
	 * Product name: plain, one line, ALL CAPS (> 70 % of letters) turned to sentence case, capped at 200 chars.
	 *
	 * @param string $name Raw name.
	 */
	public static function name( string $name ): string {
		$name = trim( (string) preg_replace( '/\s+/u', ' ', self::plain( $name ) ) );
		$name = self::trim_edges( $name, '\s\-–—,;:\/' );
		if ( self::is_shouting( $name ) ) {
			// Letters-only words are lowered (model codes with digits keep their case), then the first letter is raised.
			$lower = (string) preg_replace_callback( '/(?<![\p{L}\p{N}\-])\p{L}+(?![\p{L}\p{N}\-])/u', static fn( array $m ): string => mb_strtolower( $m[0], 'UTF-8' ), $name );
			$name  = mb_strtoupper( mb_substr( $lower, 0, 1 ), 'UTF-8' ) . mb_substr( $lower, 1 );
		}
		return mb_substr( $name, 0, 200 );
	}

	/**
	 * Attribute value / short text: plain, one line, capped.
	 *
	 * @param string $value Raw value.
	 * @param int    $max   Max length.
	 */
	public static function value( string $value, int $max = 200 ): string {
		$value = trim( (string) preg_replace( '/\s+/u', ' ', self::plain( $value ) ) );
		return mb_substr( sanitize_text_field( $value ), 0, $max );
	}

	/**
	 * Description as escaped paragraphs (`<p>` / `<br>`), '' when nothing is left.
	 *
	 * @param string $text Raw feed description.
	 */
	public static function description_html( string $text ): string {
		$plain = self::plain( $text );
		return '' === $plain ? '' : trim( wpautop( esc_html( $plain ) ) );
	}

	/**
	 * Visible length of a description (plain text, whitespace collapsed).
	 *
	 * @param string $text Raw feed description.
	 */
	public static function length( string $text ): int {
		return mb_strlen( trim( (string) preg_replace( '/\s+/u', ' ', self::plain( $text ) ) ) );
	}

	/**
	 * Multibyte-safe trim of a character class at both ends (PHP `trim()` is byte-based and would cut UTF-8 letters).
	 *
	 * @param string $text  Text.
	 * @param string $class Regex character-class body.
	 */
	private static function trim_edges( string $text, string $class ): string {
		return (string) preg_replace( '/^[' . $class . ']+|[' . $class . ']+$/u', '', $text );
	}

	/**
	 * More than 70 % of the letters are uppercase (and there are at least 8 letters).
	 *
	 * @param string $text Text.
	 */
	private static function is_shouting( string $text ): bool {
		$letters = (int) preg_match_all( '/\p{L}/u', $text );
		if ( $letters < 8 ) {
			return false;
		}
		$upper = (int) preg_match_all( '/\p{Lu}/u', $text );
		return $upper / $letters > 0.7;
	}
}
