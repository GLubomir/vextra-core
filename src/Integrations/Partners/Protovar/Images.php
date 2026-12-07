<?php
/**
 * Product picture sideloading for the Protovar importer (TASK-072, ADR-009 section 3, SEC-062).
 *
 * Per URL: https only, extension allow-list jpg/jpeg/png/webp (URL path), `wp_safe_remote_get` (private IPs blocked) with
 * `redirection => 0`, 20 s timeout, size cap 5 MB, then the real type is checked (`wp_check_filetype_and_ext` + `getimagesize`) before
 * `media_handle_sideload()`. Dedupe: attachment meta `_vx_src_sha1` (sha1 of the URL) + `_vx_src_url`; a URL already in the library is
 * reused, never downloaded twice. File name `<product-slug>-<n>.<ext>` (partner webp bytes kept), alt: featured = name, gallery n =
 * `<name> – фото <n>`. A failed picture is skipped and logged (file name only, never the URL).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Polylang\Polylang;

final class Images {

	public const MAX_BYTES  = 5 * 1024 * 1024;
	public const SHA_META   = '_vx_src_sha1';
	public const URL_META   = '_vx_src_url';
	public const MAX_PIXELS = 40000000; // SEC-122: 40 MP cap before any resize.
	public const HOSTS      = [ 'protovar.com.ua', 'drop.protovar.com.ua' ]; // SEC-122 default picture hosts (filter `vextra/protovar/image_hosts`).
	private const EXT       = [ 'jpg', 'jpeg', 'png', 'webp' ];
	private const MIME      = [ 'image/jpeg', 'image/png', 'image/webp' ];

	/**
	 * Sha1 -> attachment id (one query per run).
	 *
	 * @var array<string,int>|null
	 */
	private ?array $known = null;

	/**
	 * Downloads done in this run (HTTP counter, idempotency check).
	 *
	 * @var int
	 */
	public int $downloads = 0;

	/**
	 * Polylang adapter or null.
	 *
	 * @var Polylang|null
	 */
	private ?Polylang $polylang;

	public function __construct( ?Polylang $polylang = null ) {
		$this->polylang = $polylang;
	}

	/**
	 * Attachments for a picture list, in order. Failed pictures are skipped (logged).
	 *
	 * @param array<int,string> $urls       Picture URLs.
	 * @param int               $product_id Parent product (UA).
	 * @param string            $slug       Product slug (file names).
	 * @param string            $name       Product name (alt).
	 * @param string            $offer_id   Offer id (log context).
	 * @return array<int,int> Attachment ids.
	 */
	public function attach( array $urls, int $product_id, string $slug, string $name, string $offer_id ): array {
		$ids = [];
		$n   = 0;
		foreach ( array_values( array_unique( $urls ) ) as $url ) {
			++$n;
			$id = $this->one( (string) $url, $product_id, $slug, $name, $n, $offer_id );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * Can this URL be accepted at all (scheme + extension), without downloading.
	 *
	 * @param string $url URL.
	 */
	public static function url_ok( string $url ): bool {
		return '' !== self::ext_of( $url );
	}

	/**
	 * Alt text of picture n.
	 *
	 * @param string $name Product name.
	 * @param int    $n    1-based position.
	 */
	public static function alt( string $name, int $n ): string {
		return 1 === $n ? $name : $name . ' – фото ' . $n;
	}

	/**
	 * One picture -> attachment id (0 = rejected).
	 *
	 * @param string $url        URL.
	 * @param int    $product_id Product.
	 * @param string $slug       Slug.
	 * @param string $name       Name.
	 * @param int    $n          Position.
	 * @param string $offer_id   Offer id.
	 */
	private function one( string $url, int $product_id, string $slug, string $name, int $n, string $offer_id ): int {
		$sha   = sha1( $url );
		$known = $this->known();
		if ( isset( $known[ $sha ] ) && 'attachment' === get_post_type( $known[ $sha ] ) ) {
			return $known[ $sha ];
		}
		$ext = self::ext_of( $url );
		$tag = sanitize_file_name( (string) wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		if ( '' === $ext ) {
			$this->warn( $offer_id, 'Фото відхилено: дозволено лише https, дозволений хост і jpg/jpeg/png/webp.', $tag );
			return 0;
		}

		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		$tmp = wp_tempnam( 'vxpv-img' );
		if ( ! is_string( $tmp ) || '' === $tmp ) {
			$this->warn( $offer_id, 'Фото: не вдалося створити тимчасовий файл.', $tag );
			return 0;
		}
		++$this->downloads;
		$res  = wp_safe_remote_get(
			$url,
			[
				'timeout'             => 20,
				'redirection'         => 0,
				'stream'              => true,
				'filename'            => $tmp,
				'limit_response_size' => self::MAX_BYTES + 1,
				'user-agent'          => Client::user_agent(),
			]
		);
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		$size = is_file( $tmp ) ? (int) filesize( $tmp ) : 0;
		if ( is_wp_error( $res ) || 200 !== $code || $size <= 0 || $size > self::MAX_BYTES ) {
			wp_delete_file( $tmp );
			$why = is_wp_error( $res ) ? $res->get_error_code() : ( 200 !== $code ? 'HTTP ' . $code : ( $size > self::MAX_BYTES ? 'більше 5 МБ' : 'порожній файл' ) );
			$this->warn( $offer_id, 'Фото не завантажено (' . $why . ').', $tag );
			return 0;
		}

		$file  = $slug . '-' . $n . '.' . ( 'jpeg' === $ext ? 'jpg' : $ext );
		$check = wp_check_filetype_and_ext(
			$tmp,
			$file,
			[
				'jpg|jpeg|jpe' => 'image/jpeg',
				'png'          => 'image/png',
				'webp'         => 'image/webp',
			]
		);
		$info  = @getimagesize( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- non-images return false.
		$real  = is_array( $info ) ? (string) ( $info['mime'] ?? '' ) : '';
		if ( empty( $check['type'] ) || ! in_array( (string) $check['type'], self::MIME, true ) || ! in_array( $real, self::MIME, true ) ) {
			wp_delete_file( $tmp );
			$this->warn( $offer_id, 'Фото відхилено: вміст не є зображенням jpg/png/webp.', $tag );
			return 0;
		}
		if ( (int) ( $info[0] ?? 0 ) * (int) ( $info[1] ?? 0 ) > self::MAX_PIXELS ) {
			wp_delete_file( $tmp );
			$this->warn( $offer_id, 'Фото відхилено: більше 40 мегапікселів.', $tag );
			return 0;
		}
		if ( ! empty( $check['proper_filename'] ) ) {
			$file = (string) $check['proper_filename'];
		}

		$alt = self::alt( $name, $n );
		$id  = media_handle_sideload(
			[
				'name'     => $file,
				'tmp_name' => $tmp,
			],
			$product_id,
			$alt,
			[ 'post_name' => sanitize_title( pathinfo( $file, PATHINFO_FILENAME ) ) ] // Latin attachment slug (never the Cyrillic alt).
		);
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			$this->warn( $offer_id, 'Фото не збережено: ' . $id->get_error_message(), $tag );
			return 0;
		}
		$id = (int) $id;
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		update_post_meta( $id, self::SHA_META, $sha );
		update_post_meta( $id, self::URL_META, esc_url_raw( $url ) );
		if ( null !== $this->polylang ) {
			$this->polylang->set_post_language( $id, $this->polylang->default_language() );
		}
		$this->known[ $sha ] = $id;
		return $id;
	}

	/**
	 * Map sha1 -> attachment id of every imported picture (one query, memoised per run).
	 *
	 * @return array<string,int>
	 */
	private function known(): array {
		if ( null === $this->known ) {
			global $wpdb;
			$rows        = $wpdb->get_results( $wpdb->prepare( "SELECT meta_value, post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", self::SHA_META ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery
			$this->known = [];
			foreach ( (array) $rows as $row ) {
				$this->known[ (string) $row['meta_value'] ] = (int) $row['post_id'];
			}
		}
		return $this->known;
	}

	/**
	 * Allowed extension of a URL ('' = rejected: not https or not jpg/jpeg/png/webp).
	 *
	 * @param string $url URL.
	 */
	private static function ext_of( string $url ): string {
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			return '';
		}
		if ( ! self::host_ok( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) ) ) {
			return '';
		}
		$ext = strtolower( (string) pathinfo( (string) wp_parse_url( $url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		return in_array( $ext, self::EXT, true ) ? $ext : '';
	}

	/**
	 * Picture host allow-list (SEC-122): exact host or a subdomain of an allowed host.
	 *
	 * @param string $host Lower-case host.
	 */
	public static function host_ok( string $host ): bool {
		/**
		 * Allowed picture hosts of the Protovar import (exact host; subdomains of a listed host are allowed too).
		 *
		 * @param string[] $hosts Hosts.
		 */
		$hosts = (array) apply_filters( 'vextra/protovar/image_hosts', self::HOSTS );
		foreach ( $hosts as $h ) {
			$h = strtolower( trim( (string) $h ) );
			if ( '' !== $h && ( $host === $h || str_ends_with( $host, '.' . $h ) ) ) {
				return true;
			}
		}
		return false;
	}

	private function warn( string $offer_id, string $message, string $file ): void {
		EventLog::add(
			'warning',
			'import',
			'Протовар #' . $offer_id . ': ' . $message,
			[
				'offer' => $offer_id,
				'file'  => mb_substr( $file, 0, 80 ),
			]
		);
	}
}
