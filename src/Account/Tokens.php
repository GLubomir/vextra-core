<?php
/**
 * Durable, sealed storage of the sign-up flow (options table: survives object-cache flushes, `autoload = no`).
 *
 * - Claim token: 32 random bytes, base64url (43 chars). Row `vx_acct_t_<sha256(token)>` = `{ exp, box }`; `box` = the payload
 *   `{ email, lang, source, order }` sealed with a key derived from the TOKEN itself + the site salt, so the database holds no e-mail
 *   address in clear and only the link holder can read the row. Single use: `consume()` deletes the row; MySQL reports the deleted row
 *   to exactly one of two parallel requests.
 * - Queue row: `vx_acct_q_<hmac(e-mail)>` = `{ ts, box }`, the payload of a pending `send_claim` job sealed with a server key (the Action
 *   Scheduler table only receives the e-mail HMAC as argument).
 * - `purge()` (daily job): expired token rows and queue rows older than a day.
 * Sealing: libsodium `crypto_secretbox` (WordPress ships sodium_compat when the extension is missing).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

final class Tokens {

	private const TOKEN_PREFIX = 'vx_acct_t_';
	private const QUEUE_PREFIX = 'vx_acct_q_';
	private const PATTERN      = '/^[A-Za-z0-9_-]{43}$/';

	/**
	 * Create a claim token for a payload. Returns the raw token ('' on failure: nothing stored).
	 *
	 * @param array<string,mixed> $payload `email`, `lang`, `source`, `order`.
	 */
	public static function issue( array $payload ): string {
		try {
			$raw = random_bytes( 32 );
		} catch ( \Throwable $e ) {
			unset( $e );
			return '';
		}
		$token = rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- URL-safe encoding of random bytes.
		$box   = self::seal( $payload, self::token_key( $token ) );
		if ( '' === $box ) {
			return '';
		}
		$row = [
			'exp' => time() + max( 60, Config::get( 'token_ttl' ) ),
			'box' => $box,
		];
		return add_option( self::TOKEN_PREFIX . self::hash( $token ), $row, '', false ) ? $token : '';
	}

	/**
	 * Payload of a live token (null for a malformed, unknown, expired or unreadable token). Never mutates anything.
	 *
	 * @param mixed $token Token as received.
	 * @return array<string,mixed>|null
	 */
	public static function read( $token ): ?array {
		if ( ! self::valid_format( $token ) ) {
			return null;
		}
		$row = self::fresh( self::TOKEN_PREFIX . self::hash( $token ) );
		if ( ! is_array( $row ) || ! isset( $row['exp'], $row['box'] ) || (int) $row['exp'] < time() || ! is_string( $row['box'] ) ) {
			return null;
		}
		$data = self::open( $row['box'], self::token_key( $token ) );
		if ( null === $data || ! isset( $data['email'] ) || ! is_string( $data['email'] ) || ! is_email( $data['email'] ) ) {
			return null;
		}
		return $data;
	}

	/**
	 * Delete the row of a token. True only for the request that actually removed it (single use, race-safe).
	 *
	 * @param string $token Raw token.
	 */
	public static function consume( string $token ): bool {
		if ( ! self::valid_format( $token ) ) {
			return false;
		}
		return delete_option( self::TOKEN_PREFIX . self::hash( $token ) );
	}

	/**
	 * Short hash of a token for form-token contexts (never the token).
	 *
	 * @param string $token Raw token.
	 */
	public static function context( string $token ): string {
		return substr( self::hash( $token ), 0, 16 );
	}

	/**
	 * Store (replace) the payload of the claim mail about to be queued. The caller only calls it when no job of this key is pending.
	 *
	 * @param string              $key     E-mail HMAC.
	 * @param array<string,mixed> $payload Payload.
	 */
	public static function put_queue( string $key, array $payload ): bool {
		$box = self::seal( $payload, self::server_key() );
		if ( '' === $box ) {
			return false;
		}
		$row  = [
			'ts'  => time(),
			'box' => $box,
		];
		$name = self::QUEUE_PREFIX . self::key_name( $key );
		update_option( $name, $row, false );
		return is_array( self::fresh( $name ) );
	}

	/**
	 * Read and delete the payload of a pending claim mail (null when absent / unreadable).
	 *
	 * @param string $key E-mail HMAC.
	 * @return array<string,mixed>|null
	 */
	public static function take_queue( string $key ): ?array {
		$name = self::QUEUE_PREFIX . self::key_name( $key );
		$row  = self::fresh( $name );
		if ( ! is_array( $row ) || ! isset( $row['box'] ) || ! is_string( $row['box'] ) ) {
			return null;
		}
		if ( ! delete_option( $name ) ) {
			return null; // Another worker took it.
		}
		return self::open( $row['box'], self::server_key() );
	}

	/**
	 * Seal any small payload with the server key (notice jobs: old e-mail address).
	 *
	 * @param array<string,mixed> $payload Payload.
	 */
	public static function seal_server( array $payload ): string {
		return self::seal( $payload, self::server_key() );
	}

	/**
	 * Open a payload sealed by seal_server().
	 *
	 * @param mixed $box Sealed string.
	 * @return array<string,mixed>|null
	 */
	public static function open_server( $box ): ?array {
		return is_string( $box ) ? self::open( $box, self::server_key() ) : null;
	}

	/**
	 * Delete expired token rows and stale queue rows (daily job; bounded per run).
	 *
	 * @return int Rows removed.
	 */
	public static function purge(): int {
		global $wpdb;
		$removed = 0;
		foreach ( [ self::TOKEN_PREFIX, self::QUEUE_PREFIX ] as $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own non-autoloaded rows, bounded maintenance read.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 500", $wpdb->esc_like( $prefix ) . '%' ) );
			foreach ( (array) $rows as $row ) {
				$value = maybe_unserialize( (string) $row->option_value );
				$stale = self::TOKEN_PREFIX === $prefix
					? ( ! is_array( $value ) || (int) ( $value['exp'] ?? 0 ) < time() )
					: ( ! is_array( $value ) || (int) ( $value['ts'] ?? 0 ) < time() - DAY_IN_SECONDS );
				if ( $stale && delete_option( (string) $row->option_name ) ) {
					++$removed;
				}
			}
		}
		return $removed;
	}

	/**
	 * Live (unexpired) token rows and queue rows (CLI status).
	 *
	 * @return array{tokens:int,queue:int}
	 */
	public static function counts(): array {
		global $wpdb;
		$out = [];
		foreach ( [
			'tokens' => self::TOKEN_PREFIX,
			'queue'  => self::QUEUE_PREFIX,
		] as $label => $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- CLI status of our own rows.
			$out[ $label ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
		}
		return [
			'tokens' => $out['tokens'],
			'queue'  => $out['queue'],
		];
	}

	/**
	 * Well-formed token string.
	 *
	 * @param mixed $token Value.
	 */
	public static function valid_format( $token ): bool {
		return is_string( $token ) && 1 === preg_match( self::PATTERN, $token );
	}

	/**
	 * Row read straight from the database: a job runner processes many actions in one process, and the options cache of that process
	 * (incl. `notoptions`) does not know rows written meanwhile by web requests.
	 *
	 * @param string $name Option name.
	 * @return mixed Null when absent.
	 */
	private static function fresh( string $name ) {
		global $wpdb;
		wp_cache_delete( $name, 'options' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- deliberate uncached read of our own row.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
		return null === $raw ? null : maybe_unserialize( (string) $raw );
	}

	private static function hash( string $token ): string {
		return hash( 'sha256', $token );
	}

	private static function key_name( string $key ): string {
		return substr( preg_replace( '/[^a-f0-9]/', '', strtolower( $key ) ), 0, 64 );
	}

	private static function token_key( string $token ): string {
		return hash_hmac( 'sha256', 'vx-acct-token|' . $token, wp_salt( 'secure_auth' ), true );
	}

	private static function server_key(): string {
		return hash_hmac( 'sha256', 'vx-acct-queue', wp_salt( 'secure_auth' ), true );
	}

	/**
	 * Seal a payload ('' on failure).
	 *
	 * @param array<string,mixed> $payload Data.
	 * @param string              $key     32-byte key.
	 */
	private static function seal( array $payload, string $key ): string {
		$json = wp_json_encode( $payload );
		if ( ! is_string( $json ) || ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return '';
		}
		try {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return base64_encode( $nonce . sodium_crypto_secretbox( $json, $nonce, $key ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext stored as text.
		} catch ( \Throwable $e ) {
			unset( $e );
			return '';
		}
	}

	/**
	 * Open a sealed payload (null when it cannot be authenticated).
	 *
	 * @param string $box Sealed text.
	 * @param string $key 32-byte key.
	 * @return array<string,mixed>|null
	 */
	private static function open( string $box, string $key ): ?array {
		if ( ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return null;
		}
		$bin = base64_decode( $box, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- our own sealed value.
		if ( false === $bin || strlen( $bin ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return null;
		}
		try {
			$plain = sodium_crypto_secretbox_open( substr( $bin, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $bin, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $key );
		} catch ( \Throwable $e ) {
			unset( $e );
			return null;
		}
		if ( ! is_string( $plain ) ) {
			return null;
		}
		$data = json_decode( $plain, true );
		return is_array( $data ) ? $data : null;
	}
}
