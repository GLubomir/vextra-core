<?php
/**
 * Language helpers of the Account module: request language (also before Polylang decided, e.g. `wp_loaded`), language <-> locale, and the
 * account page URL of a language built from the page twin (never from the Host header, never from the current request language). Without
 * Polylang every helper degrades to the site language ('' slug).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Plugin;

final class Lang {

	/**
	 * Polylang adapter when ready.
	 */
	public static function pll(): ?Polylang {
		$pll = Plugin::instance()->integration( 'polylang' );
		return $pll instanceof Polylang && $pll->is_ready() ? $pll : null;
	}

	/**
	 * Language slug of the current request: Polylang's, else the language of the URL, else the default ('' without Polylang).
	 */
	public static function request(): string {
		$pll = self::pll();
		if ( null === $pll ) {
			return '';
		}
		$lang = $pll->current_language();
		if ( '' === $lang ) {
			$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only matched against the language list.
			$lang = $pll->language_from_url( home_url( $uri ) );
		}
		return self::valid( $lang );
	}

	/**
	 * A known language slug, else the default one.
	 *
	 * @param mixed $lang Slug.
	 */
	public static function valid( $lang ): string {
		$pll = self::pll();
		if ( null === $pll ) {
			return '';
		}
		return is_string( $lang ) && in_array( $lang, $pll->languages(), true ) ? $lang : $pll->default_language();
	}

	/**
	 * WordPress locale of a language ('' = site locale).
	 *
	 * @param string $lang Slug.
	 */
	public static function locale( string $lang ): string {
		$pll = self::pll();
		return null === $pll || '' === $lang ? '' : $pll->locale_of( $lang );
	}

	/**
	 * Language slug of a WordPress locale (default language when unknown).
	 *
	 * @param string $locale Locale such as `ru_RU`.
	 */
	public static function of_locale( string $locale ): string {
		$pll = self::pll();
		if ( null === $pll ) {
			return '';
		}
		foreach ( $pll->languages() as $lang ) {
			if ( '' !== $locale && $pll->locale_of( (string) $lang ) === $locale ) {
				return (string) $lang;
			}
		}
		return $pll->default_language();
	}

	/**
	 * Language of a user (`locale` user meta), default language when empty.
	 *
	 * @param int $user_id User.
	 */
	public static function of_user( int $user_id ): string {
		$locale = $user_id > 0 ? (string) get_user_meta( $user_id, 'locale', true ) : '';
		return self::of_locale( $locale );
	}

	/**
	 * Account page URL (optionally an endpoint of it) in a language.
	 *
	 * @param string $lang     Slug ('' = default).
	 * @param string $endpoint Woo endpoint key (`lost-password`, `orders` ...), '' for the page itself.
	 */
	public static function account_url( string $lang, string $endpoint = '' ): string {
		$base = (int) get_option( 'woocommerce_myaccount_page_id', 0 );
		$pll  = self::pll();
		$id   = $base;
		if ( $base > 0 && null !== $pll && '' !== $lang ) {
			$twin = $pll->translate_post( $base, $lang );
			$id   = $twin > 0 ? $twin : $base;
		}
		$url = $id > 0 ? (string) get_permalink( $id ) : home_url( '/' );
		if ( '' !== $endpoint && function_exists( 'wc_get_endpoint_url' ) ) {
			$url = (string) wc_get_endpoint_url( $endpoint, '', $url );
		}
		return $url;
	}

	/**
	 * Switch the locale to a language. Returns true when a switch was opened (caller restores with restore_previous_locale()).
	 *
	 * @param string $lang Slug.
	 */
	public static function switch_to( string $lang ): bool {
		$locale = self::locale( $lang );
		return '' !== $locale && (bool) switch_to_locale( $locale ); // Core answers false when the locale is already active.
	}
}
