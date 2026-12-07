<?php
/**
 * Removes secrets from any text/array that is about to be stored or printed (ADR-009 section 2).
 *
 * Replaces: the API key, both feed URLs (full, without scheme, path, query, each query value, url-encoded and JSON-escaped
 * variants), Authorization / X-Api-Key header values and any 32+ char token with `[скрито]`.
 * Generic key-based scrubbing of context arrays stays in `Support\Log::scrub` (reused by EventLog, not forked).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

final class Redactor {

	public const MASK = '[скрито]';

	/**
	 * Redact a string or, recursively, the string values of an array.
	 *
	 * @param string|array<mixed> $value Raw value.
	 * @return string|array<mixed>
	 */
	public static function clean( string|array $value ): string|array {
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				if ( is_string( $v ) || is_array( $v ) ) {
					$value[ $k ] = self::clean( $v );
				}
			}
			return $value;
		}
		return self::clean_string( $value );
	}

	private static function clean_string( string $text ): string {
		if ( '' === $text ) {
			return $text;
		}
		foreach ( self::secrets() as $secret ) {
			$text = str_replace( $secret, self::MASK, $text );
		}
		$text = (string) preg_replace( '/(authorization|x-api-key)(["\']?\s*[:=]\s*["\']?)[^\r\n,;"\']+/i', '$1$2' . self::MASK, $text );
		return (string) preg_replace( '/[A-Za-z0-9_\-]{32,}/', self::MASK, $text );
	}

	/**
	 * Literal secret strings, longest first.
	 *
	 * @return array<int,string>
	 */
	private static function secrets(): array {
		$out = [];
		$add = static function ( string $s ) use ( &$out ): void {
			if ( strlen( $s ) < 6 ) {
				return;
			}
			foreach ( [ $s, rawurlencode( $s ), str_replace( '/', '\\/', $s ) ] as $variant ) {
				$out[ $variant ] = true;
			}
		};

		$add( Protovar::setting( 'API_KEY' ) );
		foreach ( [ 'FEED_URL', 'FEED_URL_RU' ] as $name ) {
			$url = Protovar::setting( $name );
			if ( '' === $url ) {
				continue;
			}
			$add( $url );
			$parts = wp_parse_url( $url );
			if ( ! is_array( $parts ) ) {
				continue;
			}
			$host  = (string) ( $parts['host'] ?? '' );
			$path  = (string) ( $parts['path'] ?? '' );
			$query = (string) ( $parts['query'] ?? '' );
			$add( $host . $path . ( '' !== $query ? '?' . $query : '' ) );
			$add( $host . $path );
			$add( $path . ( '' !== $query ? '?' . $query : '' ) );
			if ( strlen( $path ) >= 10 ) {
				$add( $path );
			}
			$add( $query );
			parse_str( $query, $args );
			foreach ( $args as $arg ) {
				if ( is_string( $arg ) ) {
					$add( $arg );
				}
			}
		}

		$list = array_keys( $out );
		usort( $list, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		return $list;
	}
}
