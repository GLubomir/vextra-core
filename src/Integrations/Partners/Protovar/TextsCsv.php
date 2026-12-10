<?php
/**
 * CSV round trip of Protovar product texts (TASK-083): streaming export, staged upload, dry-run / apply import.
 *
 * Export columns `id;lang;name;category_path;params;current_text;state;tier;feed_text;rev`, delimiter `;`, UTF-8 BOM, RFC 4180 quoting
 * (`fputcsv` with an empty escape char), keyset batches of 200 (constant queries per batch, nothing but one batch in memory). Every cell
 * that starts with `= + - @ TAB CR` gets a leading `'` (CSV / formula injection).
 *
 * Import = `stage()` (extension + finfo MIME + size + row limit + header checked, file moved with 0600 into the PRIVATE dir under a random
 * name, random token in a transient bound to the user, 30 min) -> `scan()` without apply (dry run: nothing written) -> `scan()` with apply.
 * Preview and apply are the SAME code path, so apply re-validates every row against the current database. Text is `wp_kses_post`-ed, never
 * evaluated. Written texts get state `ai_draft|manual` + text lock and NEVER a reviewer (approval = «Позначити перевіреним» or the box).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Seo\ProductIndexGate;

final class TextsCsv {

	public const HEADER    = [ 'id', 'lang', 'name', 'category_path', 'params', 'current_text', 'state', 'tier', 'feed_text', 'rev' ];
	public const MAX_CELL  = 20000;
	public const TRANSIENT = 'vx_pv_txt_';
	public const TTL       = 1800;
	private const PREFIX   = 'vxtexts-';
	private const BATCH    = 200;
	private const CHUNK    = 100;
	// `text/html`: libmagic reports a CSV whose cells hold `<a href>` / `<table>` / `<script>` fragments as HTML. Still gated by the header check
	// (columns `id` + `text`), so a real HTML / PHP / image file is refused; the staged file is never served or executed.
	private const MIMES = [ 'text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel', 'text/html' ];

	/**
	 * Adapter.
	 *
	 * @var Polylang|null
	 */
	private ?Polylang $pll;

	/**
	 * Query helper.
	 *
	 * @var TextQuery
	 */
	private TextQuery $query;

	public function __construct( ?Polylang $pll, ?TextQuery $query = null ) {
		$this->pll   = $pll;
		$this->query = $query ?? new TextQuery( $pll );
	}

	// ------------------------------------------------------------------------------------------------ limits + labels.

	/**
	 * Maximum data rows of one file.
	 *
	 * @param bool $cli WP-CLI run.
	 */
	public static function max_rows( bool $cli ): int {
		/**
		 * Maximum data rows of one text CSV import (admin 500, CLI 5 000 by default).
		 *
		 * @param int  $rows Limit.
		 * @param bool $cli  WP-CLI.
		 */
		return max( 1, (int) apply_filters( 'vextra/core/texts/import_max_rows', $cli ? 5000 : 500, $cli ) );
	}

	/**
	 * Maximum upload size in bytes (5 MB).
	 */
	public static function max_bytes(): int {
		/**
		 * Maximum size of an uploaded text CSV in bytes.
		 *
		 * @param int $bytes Limit.
		 */
		return max( 1024, (int) apply_filters( 'vextra/core/texts/import_max_bytes', 5 * MB_IN_BYTES ) );
	}

	/**
	 * Label of a reject / refusal / warning code (UA, translated).
	 *
	 * @param string $code Code.
	 */
	public static function label( string $code ): string {
		$map = [
			'columns'       => __( 'Невірна кількість колонок у рядку', 'vextra-core' ),
			'bad_id'        => __( 'id не є цілим числом', 'vextra-core' ),
			'duplicate'     => __( 'Повторний id у файлі', 'vextra-core' ),
			'missing'       => __( 'Запису з таким id немає', 'vextra-core' ),
			'not_product'   => __( 'id не є товаром (сторінка, варіація чи інший тип)', 'vextra-core' ),
			'not_protovar'  => __( 'Товар не з Protovar', 'vextra-core' ),
			'trashed'       => __( 'Товар у кошику', 'vextra-core' ),
			'bad_status'    => __( 'Недоступний статус товару', 'vextra-core' ),
			'forbidden'     => __( 'Немає прав редагувати товар', 'vextra-core' ),
			'lang_mismatch' => __( 'Мова рядка не збігається з мовою товару', 'vextra-core' ),
			'empty_text'    => __( 'Порожній текст', 'vextra-core' ),
			'too_long'      => __( 'Текст довший за 20 000 символів', 'vextra-core' ),
			'approved'      => __( 'Схвалений текст: потрібен дозвіл на перезапис', 'vextra-core' ),
			'unchanged'     => __( 'Без змін', 'vextra-core' ),
			'rev'           => __( 'Текст змінено після експорту', 'vextra-core' ),
			'thin'          => __( 'Текст коротший за 150 символів: сторінка лишиться закритою від індексації', 'vextra-core' ),
			'ru_dup'        => __( 'RU-текст збігається з українським', 'vextra-core' ),
			'overlap'       => __( 'Схожий на інший текст', 'vextra-core' ),
			'ext'           => __( 'Потрібен файл .csv або .txt', 'vextra-core' ),
			'size'          => __( 'Файл більший за дозволений розмір', 'vextra-core' ),
			'mime'          => __( 'Файл не схожий на текстовий CSV', 'vextra-core' ),
			'header'        => __( 'У заголовку немає колонок id і text (current_text)', 'vextra-core' ),
			'rows'          => __( 'У файлі більше рядків, ніж дозволено', 'vextra-core' ),
			'upload'        => __( 'Файл не завантажено', 'vextra-core' ),
			'storage'       => __( 'Немає приватної теки для файлу', 'vextra-core' ),
			'token'         => __( 'Файл не знайдено або термін дії минув: завантажте його ще раз', 'vextra-core' ),
		];
		return $map[ $code ] ?? $code;
	}

	// ------------------------------------------------------------------------------------------------ export.

	/**
	 * Stream the export of a filter to an open stream. Admin cap 20 000 rows (filter), `$max` 0 = unlimited (CLI).
	 *
	 * @param array<string,mixed> $filters Normalised `TextQuery` filters.
	 * @param resource            $out     Output stream (`php://output`, file).
	 * @param int                 $max     Row cap, 0 = none.
	 * @param bool                $flush   Flush the web server buffer after every batch.
	 * @return int Rows written.
	 */
	public function export( array $filters, $out, int $max = 0, bool $flush = false ): int {
		fwrite( $out, "\xEF\xBB\xBF" );
		$this->put( $out, self::HEADER );
		$last = 0;
		$n    = 0;
		while ( true ) {
			$take = self::BATCH;
			if ( $max > 0 ) {
				$take = min( $take, $max - $n );
			}
			if ( $take <= 0 ) {
				break;
			}
			$rows = $this->query->batch( $filters, $last, $take );
			if ( array() === $rows ) {
				break;
			}
			$ids = array_map( static fn( array $r ): int => $r['ID'], $rows );
			self::prime( $ids );
			$langs = $this->query->languages_of( $ids );
			$cats  = TextQuery::primary_terms( $ids );
			foreach ( $rows as $r ) {
				$id    = $r['ID'];
				$last  = $id;
				$state = (string) get_post_meta( $id, ProductBuilder::META_SOURCE, true ); // Primed meta cache: a read, no WC object per row (constant queries per batch).
				$tier  = (string) get_post_meta( $id, TextState::META_TIER, true );
				$this->put(
					$out,
					[
						(string) $id,
						$langs[ $id ] ?? '',
						html_entity_decode( $r['post_title'], ENT_QUOTES, 'UTF-8' ),
						TextQuery::path( $cats[ $id ] ?? 0 ),
						$this->params( $id ),
						$r['post_content'],
						in_array( $state, TextState::SOURCES, true ) ? $state : 'feed',
						in_array( $tier, TextState::TIERS, true ) ? $tier : '',
						(string) get_post_meta( $id, TextState::META_FEED_TEXT, true ),
						self::rev( $r['post_content'] ),
					]
				);
				++$n;
			}
			if ( $flush ) {
				flush();
			}
			wp_cache_flush_runtime();
		}
		return $n;
	}

	/**
	 * First 10 chars of the text fingerprint (conflict hint on import).
	 *
	 * @param string $html Saved description.
	 */
	public static function rev( string $html ): string {
		return substr( TextState::fingerprint( $html ), 0, 10 );
	}

	/**
	 * Prime post, meta and term caches of a batch with ONE query set (`suppress_filters`: no Polylang language filter).
	 *
	 * @param int[] $ids Product ids.
	 */
	private static function prime( array $ids ): void {
		if ( array() === $ids ) {
			return;
		}
		new \WP_Query(
			[
				'post_type'              => 'product',
				'post_status'            => 'any',
				'post__in'               => $ids,
				'posts_per_page'         => count( $ids ),
				'orderby'                => 'post__in',
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'suppress_filters'       => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => true,
				'lazy_load_term_meta'    => false,
			]
		);
	}

	/**
	 * `Name: value | Name: value` of the visible attributes, read from the primed meta + term caches (read only, no WC object per row).
	 *
	 * @param int $id Product id.
	 */
	private function params( int $id ): string {
		$attrs = get_post_meta( $id, '_product_attributes', true );
		if ( ! is_array( $attrs ) ) {
			return '';
		}
		$parts = [];
		foreach ( $attrs as $a ) {
			if ( ! is_array( $a ) || empty( $a['is_visible'] ) || empty( $a['name'] ) ) {
				continue;
			}
			$name = (string) $a['name'];
			$vals = [];
			if ( ! empty( $a['is_taxonomy'] ) ) {
				$terms = get_object_term_cache( $id, $name );
				$terms = false === $terms ? wp_get_object_terms( $id, $name ) : $terms;
				foreach ( is_array( $terms ) ? $terms : [] as $t ) {
					$vals[] = $t instanceof \WP_Term ? $t->name : '';
				}
				$label = wc_attribute_label( $name );
			} else {
				$vals  = explode( '|', (string) ( $a['value'] ?? '' ) );
				$label = $name;
			}
			$vals = array_values( array_filter( array_map( static fn( string $v ): string => trim( wp_strip_all_tags( html_entity_decode( $v, ENT_QUOTES, 'UTF-8' ) ) ), $vals ), static fn( string $v ): bool => '' !== $v ) );
			if ( array() !== $vals ) {
				$parts[] = trim( $label ) . ': ' . implode( ', ', $vals );
			}
		}
		return implode( ' | ', $parts );
	}

	/**
	 * Write one CSV row (every cell neutralised against formula injection).
	 *
	 * @param resource          $out  Stream.
	 * @param array<int,string> $cells Cells.
	 */
	private function put( $out, array $cells ): void {
		fputcsv( $out, array_map( [ self::class, 'cell' ], $cells ), ';', '"', '', "\r\n" );
	}

	/**
	 * Cell value safe for spreadsheets: a leading `= + - @ TAB CR` gets a `'` prefix.
	 *
	 * @param string $v Value.
	 */
	public static function cell( string $v ): string {
		return '' !== $v && in_array( $v[0], [ '=', '+', '-', '@', "\t", "\r" ], true ) ? "'" . $v : $v;
	}

	// ------------------------------------------------------------------------------------------------ staging.

	/**
	 * Validate an uploaded / local file and move it to the private dir.
	 *
	 * @param string $tmp      Uploaded temp file (or a local file for the CLI).
	 * @param string $orig     Client file name (used ONLY for the extension check).
	 * @param int    $user     User id the token is bound to.
	 * @param bool   $uploaded `move_uploaded_file()` (admin) vs `copy()`.
	 * @param bool   $cli      WP-CLI limits (5 000 rows).
	 * @return array{token:string,rows:int}|\WP_Error Error code = a `label()` code.
	 */
	public function stage( string $tmp, string $orig, int $user, bool $uploaded = true, bool $cli = false ): array|\WP_Error {
		$ext = strtolower( (string) pathinfo( $orig, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, [ 'csv', 'txt' ], true ) ) {
			return new \WP_Error( 'ext', self::label( 'ext' ) );
		}
		if ( '' === $tmp || ! is_file( $tmp ) || ( $uploaded && ! is_uploaded_file( $tmp ) ) ) {
			return new \WP_Error( 'upload', self::label( 'upload' ) );
		}
		$pre = $this->precheck( $tmp, $cli );
		if ( is_wp_error( $pre ) ) {
			return $pre;
		}
		$rows = $pre;

		$dir = ( new Feed() )->private_dir();
		if ( is_wp_error( $dir ) ) {
			return new \WP_Error( 'storage', self::label( 'storage' ) );
		}
		$this->purge( $dir );
		$name  = self::PREFIX . bin2hex( random_bytes( 16 ) ) . '.csv';
		$path  = $dir . '/' . $name;
		$umask = umask( 0077 );
		try {
			$ok = $uploaded ? move_uploaded_file( $tmp, $path ) : copy( $tmp, $path );
			if ( $ok ) {
				@chmod( $path, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}
		} finally {
			umask( $umask );
		}
		if ( ! $ok ) {
			return new \WP_Error( 'storage', self::label( 'storage' ) );
		}
		$token = bin2hex( random_bytes( 20 ) );
		set_transient(
			self::TRANSIENT . $token,
			[
				'user'    => $user,
				'file'    => $name,
				'created' => time(),
				'rows'    => $rows,
			],
			self::TTL
		);
		return [
			'token' => $token,
			'rows'  => $rows,
		];
	}

	/**
	 * Size, MIME (finfo), header and row-limit checks of a file (no extension check, nothing written).
	 *
	 * @param string $tmp File.
	 * @param bool   $cli WP-CLI limits.
	 * @return int|\WP_Error Data rows.
	 */
	public function precheck( string $tmp, bool $cli ): int|\WP_Error {
		$size = (int) filesize( $tmp );
		if ( $size <= 0 || $size > self::max_bytes() ) {
			return new \WP_Error( 'size', self::label( 'size' ) );
		}
		$mime = '';
		if ( function_exists( 'finfo_open' ) ) {
			$fi = finfo_open( FILEINFO_MIME_TYPE );
			if ( false !== $fi ) {
				$mime = (string) finfo_file( $fi, $tmp );
				finfo_close( $fi );
			}
		}
		if ( ! in_array( $mime, self::MIMES, true ) ) {
			return new \WP_Error( 'mime', self::label( 'mime' ) );
		}
		$h = fopen( $tmp, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( false === $h ) {
			return new \WP_Error( 'upload', self::label( 'upload' ) );
		}
		$head = $this->header( $h );
		if ( is_wp_error( $head ) ) {
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return $head;
		}
		$rows = 0;
		$max  = self::max_rows( $cli );
		while ( false !== ( $r = fgetcsv( $h, 0, $head['delim'], '"', '' ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition
			if ( array( null ) === $r ) {
				continue;
			}
			if ( ++$rows > $max ) {
				fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				return new \WP_Error( 'rows', self::label( 'rows' ) );
			}
		}
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $rows;
	}

	/**
	 * Staged file of a token, bound to the user (token shape, transient, owner, expiry, file all checked; the path is built from the
	 * random name only).
	 *
	 * @param string $token Token from the request (untrusted).
	 * @param int    $user  Current user id.
	 * @return array{path:string,rows:int}|\WP_Error
	 */
	public function staged( string $token, int $user ): array|\WP_Error {
		if ( 1 !== preg_match( '/^[a-f0-9]{40}$/', $token ) ) {
			return new \WP_Error( 'token', self::label( 'token' ) );
		}
		$meta = get_transient( self::TRANSIENT . $token );
		if ( ! is_array( $meta ) || (int) ( $meta['user'] ?? 0 ) !== $user || $user <= 0 || (int) ( $meta['created'] ?? 0 ) < time() - self::TTL
			|| 1 !== preg_match( '/^' . self::PREFIX . '[a-f0-9]{32}\.csv$/', (string) ( $meta['file'] ?? '' ) ) ) {
			return new \WP_Error( 'token', self::label( 'token' ) );
		}
		$dir = ( new Feed() )->private_dir();
		if ( is_wp_error( $dir ) ) {
			return new \WP_Error( 'storage', self::label( 'storage' ) );
		}
		$path = $dir . '/' . $meta['file'];
		if ( ! is_file( $path ) || is_link( $path ) || ! $this->safe_owner( $path ) ) {
			return new \WP_Error( 'token', self::label( 'token' ) );
		}
		return [
			'path' => $path,
			'rows' => (int) ( $meta['rows'] ?? 0 ),
		];
	}

	/**
	 * Delete a staged file + its token (own tokens only).
	 *
	 * @param string $token Token.
	 * @param int    $user  Current user id.
	 */
	public function discard( string $token, int $user ): void {
		$s = $this->staged( $token, $user );
		if ( ! is_wp_error( $s ) ) {
			wp_delete_file( $s['path'] );
			delete_transient( self::TRANSIENT . $token );
		}
	}

	/**
	 * Delete staged files older than one hour.
	 *
	 * @param string $dir Private dir.
	 * @return int Files removed.
	 */
	public function purge( string $dir = '' ): int {
		if ( '' === $dir ) {
			$d = ( new Feed() )->private_dir();
			if ( is_wp_error( $d ) ) {
				return 0;
			}
			$dir = $d;
		}
		$n = 0;
		foreach ( (array) glob( $dir . '/' . self::PREFIX . '*.csv' ) as $f ) {
			if ( is_string( $f ) && is_file( $f ) && ! is_link( $f ) && filemtime( $f ) < time() - HOUR_IN_SECONDS ) {
				wp_delete_file( $f );
				++$n;
			}
		}
		return $n;
	}

	/**
	 * POSIX: owned by the web user and not group / world accessible (SEC-135 style). Windows has no such bits: true.
	 *
	 * @param string $path File.
	 */
	private function safe_owner( string $path ): bool {
		if ( DIRECTORY_SEPARATOR === '\\' || ! function_exists( 'posix_geteuid' ) ) {
			return true;
		}
		$owner = fileowner( $path );
		$perms = fileperms( $path );
		return false !== $owner && false !== $perms && posix_geteuid() === $owner && 0 === ( $perms & 0077 );
	}

	// ------------------------------------------------------------------------------------------------ parse + scan.

	/**
	 * Header of an open file: delimiter sniffed from the first line, column indexes. Leaves the pointer after the header row.
	 *
	 * @param resource $h Open file.
	 * @return array{delim:string,n:int,id:int,text:int,lang:int,rev:int}|\WP_Error
	 */
	private function header( $h ): array|\WP_Error {
		rewind( $h );
		$line = (string) fgets( $h, 65536 );
		if ( str_starts_with( $line, "\xEF\xBB\xBF" ) ) {
			$line = substr( $line, 3 );
		}
		$counts = [
			';'  => substr_count( $line, ';' ),
			','  => substr_count( $line, ',' ),
			"\t" => substr_count( $line, "\t" ),
		];
		arsort( $counts );
		$delim = (string) array_key_first( $counts );
		if ( 0 === $counts[ $delim ] ) {
			$delim = ';';
		}
		rewind( $h );
		if ( "\xEF\xBB\xBF" === fread( $h, 3 ) ) {
			$skip = 3;
		} else {
			$skip = 0;
		}
		fseek( $h, $skip );
		$row = fgetcsv( $h, 0, $delim, '"', '' );
		if ( ! is_array( $row ) ) {
			return new \WP_Error( 'header', self::label( 'header' ) );
		}
		$names = [];
		foreach ( $row as $i => $name ) {
			$names[ strtolower( trim( (string) $name ) ) ] ??= (int) $i;
		}
		$text = $names['text'] ?? ( $names['current_text'] ?? -1 );
		if ( ! isset( $names['id'] ) || $text < 0 ) {
			return new \WP_Error( 'header', self::label( 'header' ) );
		}
		return [
			'delim' => $delim,
			'n'     => count( $row ),
			'id'    => $names['id'],
			'text'  => $text,
			'lang'  => $names['lang'] ?? -1,
			'rev'   => $names['rev'] ?? -1,
		];
	}

	/**
	 * Sanitised import text: invalid UTF-8 dropped, line endings normalised, the export escape `'` removed ONLY before `= + - @`,
	 * `wp_kses_post`. CSV cells are not slashed (nothing to `wp_unslash`).
	 *
	 * @param string $raw Cell.
	 */
	public static function clean( string $raw ): string {
		$t = (string) wp_check_invalid_utf8( $raw, true );
		$t = str_replace( [ "\r\n", "\r" ], "\n", $t );
		if ( 1 === preg_match( "/^'[=+\\-@]/", $t ) ) {
			$t = substr( $t, 1 );
		}
		return trim( wp_kses_post( $t ) );
	}

	/**
	 * Run the file through validation (and, with `apply`, the writes). ONE code path for preview, apply and CLI.
	 *
	 * Options: `state` ai_draft|manual, `allow` (overwrite approved texts), `apply`, `cli`, `user` (0 = no capability check),
	 * `collect` all|rejected|none, `time_limit` seconds (0 = none; apply stops with `stopped` = true).
	 *
	 * @param string              $path File.
	 * @param array<string,mixed> $opts Options.
	 * @return array{rows:int,counts:array<string,int>,reasons:array<string,int>,warnings:array<string,int>,verdicts:array<int,array<string,mixed>>,stopped:bool}|\WP_Error
	 */
	public function scan( string $path, array $opts ): array|\WP_Error {
		$opts  = $opts + [
			'state'      => 'ai_draft',
			'allow'      => false,
			'apply'      => false,
			'cli'        => false,
			'user'       => 0,
			'collect'    => 'all',
			'time_limit' => 0,
		];
		$state = in_array( (string) $opts['state'], [ 'ai_draft', 'manual' ], true ) ? (string) $opts['state'] : 'ai_draft';
		$h     = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( false === $h ) {
			return new \WP_Error( 'token', self::label( 'token' ) );
		}
		$head = $this->header( $h );
		if ( is_wp_error( $head ) ) {
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return $head;
		}
		$res   = [
			'rows'     => 0,
			'counts'   => [
				'new'       => 0,
				'changed'   => 0,
				'unchanged' => 0,
				'rejected'  => 0,
				'warned'    => 0,
				'applied'   => 0,
			],
			'reasons'  => [],
			'warnings' => [],
			'verdicts' => [],
			'stopped'  => false,
		];
		$max   = self::max_rows( (bool) $opts['cli'] );
		$t0    = microtime( true );
		$seen  = [];
		$file  = [];
		$line  = 1;
		$chunk = [];
		$done  = false;
		while ( ! $done ) {
			$chunk = [];
			while ( count( $chunk ) < self::CHUNK ) {
				$r = fgetcsv( $h, 0, $head['delim'], '"', '' );
				if ( false === $r ) {
					$done = true;
					break;
				}
				++$line;
				if ( array( null ) === $r ) {
					continue;
				}
				if ( $res['rows'] + count( $chunk ) >= $max ) {
					$done = true;
					break;
				}
				$chunk[] = [ $line, $r ];
			}
			if ( array() === $chunk ) {
				break;
			}
			if ( $opts['apply'] && (int) $opts['time_limit'] > 0 && microtime( true ) - $t0 > (int) $opts['time_limit'] ) {
				$res['stopped'] = true;
				break;
			}
			$this->chunk( $chunk, $head, $opts, $state, $seen, $file, $res );
			$res['rows'] += count( $chunk );
			if ( $opts['apply'] ) {
				wp_cache_flush_runtime();
			}
		}
		fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $res;
	}

	/**
	 * Validate (and apply) one chunk of rows.
	 *
	 * @param array<int,array{0:int,1:array<int,?string>}>       $chunk Rows.
	 * @param array<string,mixed>                                $head  Header map.
	 * @param array<string,mixed>                                $opts  Options.
	 * @param string                                             $state Target state.
	 * @param array<int,bool>                                    $seen  Ids seen in the file.
	 * @param array<int,array{0:int,1:string,2:array<int,bool>}> $file Shingles of accepted rows of the file.
	 * @param array<string,mixed>                                $res   Result (by reference).
	 */
	private function chunk( array $chunk, array $head, array $opts, string $state, array &$seen, array &$file, array &$res ): void {
		global $wpdb;
		$ids = [];
		foreach ( $chunk as [ , $r ] ) {
			$raw = trim( (string) ( $r[ $head['id'] ] ?? '' ) );
			if ( 1 === preg_match( '/^[0-9]{1,12}$/', $raw ) && (int) $raw > 0 ) {
				$ids[] = (int) $raw;
			}
		}
		$info = [];
		if ( array() !== $ids ) {
			$sql = "SELECT p.ID, p.post_type, p.post_status, p.post_title, m.meta_value AS partner FROM {$wpdb->posts} p LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.ID IN (" . implode( ',', array_unique( $ids ) ) . ')';
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( $sql, ProductBuilder::META_PARTNER ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB
				$info[ (int) $row['ID'] ] = $row;
			}
			$good = [];
			foreach ( $info as $id => $row ) {
				if ( 'product' === $row['post_type'] && ProductBuilder::PARTNER === (string) $row['partner'] && in_array( $row['post_status'], [ 'publish', 'draft', 'pending', 'private' ], true ) ) {
					$good[] = $id;
				}
			}
			self::prime( $good );
		}
		$langs   = $this->query->languages_of( $ids );
		$default = null !== $this->pll ? $this->pll->default_language() : '';

		foreach ( $chunk as [ $ln, $r ] ) {
			$v = [
				'line'     => $ln,
				'id'       => 0,
				'name'     => '',
				'lang'     => '',
				'status'   => 'rejected',
				'reason'   => '',
				'warnings' => [],
				'overlap'  => null,
			];
			$p = null;

			$reason = '';
			$raw_id = trim( (string) ( $r[ $head['id'] ] ?? '' ) );
			if ( count( $r ) !== $head['n'] ) {
				$reason = 'columns';
			} elseif ( 1 !== preg_match( '/^[0-9]{1,12}$/', $raw_id ) || (int) $raw_id <= 0 ) {
				$reason = 'bad_id';
			} else {
				$id      = (int) $raw_id;
				$v['id'] = $id;
				if ( isset( $seen[ $id ] ) ) {
					$reason = 'duplicate';
				} else {
					$seen[ $id ] = true;
					$row         = $info[ $id ] ?? null;
					if ( null === $row ) {
						$reason = 'missing';
					} elseif ( 'product' !== $row['post_type'] ) {
						$reason = 'not_product';
					} elseif ( ProductBuilder::PARTNER !== (string) $row['partner'] ) {
						$reason = 'not_protovar';
					} elseif ( 'trash' === $row['post_status'] ) {
						$reason = 'trashed';
					} elseif ( ! in_array( $row['post_status'], [ 'publish', 'draft', 'pending', 'private' ], true ) ) {
						$reason = 'bad_status';
					} elseif ( (int) $opts['user'] > 0 && ! user_can( (int) $opts['user'], 'edit_product', $id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
						$reason = 'forbidden';
					} else {
						$v['name'] = html_entity_decode( (string) $row['post_title'], ENT_QUOTES, 'UTF-8' );
						$v['lang'] = $langs[ $id ] ?? '';
					}
				}
			}
			if ( '' === $reason && $head['lang'] >= 0 ) {
				$want = strtolower( trim( (string) ( $r[ $head['lang'] ] ?? '' ) ) );
				if ( 'ua' === $want || 'uk' === $want ) {
					$want = '' !== $default ? $default : $want;
				}
				if ( '' !== $want && '' !== $v['lang'] && $want !== $v['lang'] ) {
					$reason = 'lang_mismatch';
				}
			}
			$clean = '';
			if ( '' === $reason ) {
				$cell = (string) ( $r[ $head['text'] ] ?? '' );
				if ( mb_strlen( $cell, 'UTF-8' ) > self::MAX_CELL ) {
					$reason = 'too_long';
				} else {
					$clean = self::clean( $cell );
					if ( '' === TextState::plain( $clean ) ) {
						$reason = 'empty_text';
					}
				}
			}
			if ( '' === $reason ) {
				$p = wc_get_product( $v['id'] );
				if ( ! $p instanceof \WC_Product ) {
					$reason = 'missing';
				} elseif ( TextState::is_approved( $p ) && empty( $opts['allow'] ) ) {
					$reason = 'approved';
				}
			}
			if ( '' !== $reason || ! $p instanceof \WC_Product ) {
				$v['reason'] = $reason;
				$this->tally( $res, $v, $opts );
				continue;
			}

			// Accepted so far.
			$cur  = (string) $p->get_description( 'edit' );
			$same = TextState::fingerprint( $cur ) === TextState::fingerprint( $clean );
			if ( $same ) {
				$v['status']     = 'unchanged';
				$v['warnings'][] = 'unchanged';
				$this->tally( $res, $v, $opts );
				continue;
			}
			$v['status'] = in_array( TextState::state( $p ), [ 'feed', 'composed' ], true ) ? 'new' : 'changed';
			if ( $head['rev'] >= 0 ) {
				$rev = trim( (string) ( $r[ $head['rev'] ] ?? '' ) );
				if ( '' !== $rev && $rev !== self::rev( $cur ) ) {
					$v['warnings'][] = 'rev';
				}
			}
			$plain = TextState::plain( $clean );
			if ( mb_strlen( $plain, 'UTF-8' ) < ProductBuilder::THIN_CHARS ) {
				$v['warnings'][] = 'thin';
			}
			$is_ru = null !== $this->pll && '' !== $v['lang'] && $v['lang'] !== $default;
			if ( $is_ru && null !== $this->pll ) {
				$ua = $this->pll->translate_post( $v['id'], $default );
				$u  = $ua > 0 && $ua !== $v['id'] ? wc_get_product( $ua ) : null;
				if ( $u instanceof \WC_Product && TextState::fingerprint( (string) $u->get_description( 'edit' ) ) === TextState::fingerprint( $clean ) ) {
					$v['warnings'][] = 'ru_dup';
				}
			}
			$ov           = TextOverlap::check( $plain, $v['id'], (string) $p->get_meta( TextState::META_FEED_TEXT, true ), $file, $this->pll );
			$v['overlap'] = $ov;
			if ( null !== $ov['pct'] && $ov['pct'] > TextOverlap::threshold() ) {
				$v['warnings'][] = 'overlap';
			}
			$sh = TextOverlap::shingles( $plain );
			if ( array() !== $sh ) {
				$file[] = [ $v['id'], $v['name'], $sh ];
			}
			if ( $opts['apply'] ) {
				$id = $v['id'];
				ProductIndexGate::batch(
					$id,
					static function () use ( $p, $clean, $state, $is_ru ): void {
						TextState::set_imported_text( $p, $clean, $state, $is_ru );
						$p->save();
					}
				);
				$v['applied'] = true;
			}
			$this->tally( $res, $v, $opts );
		}
	}

	/**
	 * Count a verdict and keep it for display.
	 *
	 * @param array<string,mixed> $res  Result (by reference).
	 * @param array<string,mixed> $v    Verdict.
	 * @param array<string,mixed> $opts Options.
	 */
	private function tally( array &$res, array $v, array $opts ): void {
		++$res['counts'][ $v['status'] ];
		if ( 'rejected' === $v['status'] ) {
			$res['reasons'][ $v['reason'] ] = ( $res['reasons'][ $v['reason'] ] ?? 0 ) + 1;
		}
		if ( ! empty( $v['applied'] ) ) {
			++$res['counts']['applied'];
		}
		$warn = array_diff( (array) $v['warnings'], [ 'unchanged' ] );
		if ( array() !== $warn ) {
			++$res['counts']['warned'];
			foreach ( $warn as $w ) {
				$res['warnings'][ $w ] = ( $res['warnings'][ $w ] ?? 0 ) + 1;
			}
		}
		$keep = (string) $opts['collect'];
		if ( 'all' === $keep || ( 'rejected' === $keep && ( 'rejected' === $v['status'] || array() !== $warn ) ) ) {
			$res['verdicts'][] = $v;
		}
	}

	/**
	 * Log one apply (counts only, never the text).
	 *
	 * @param int                 $user Acting user (0 = CLI).
	 * @param array<string,mixed> $res  Scan result.
	 */
	public static function log_apply( int $user, array $res ): void {
		EventLog::add(
			'info',
			'system',
			sprintf( 'Тексти: імпорт CSV (користувач #%1$d): застосовано %2$d, без змін %3$d, відхилено %4$d.', $user, $res['counts']['applied'], $res['counts']['unchanged'], $res['counts']['rejected'] ),
			[
				'user'    => $user,
				'applied' => $res['counts']['applied'],
				'reasons' => $res['reasons'],
			]
		);
	}
}
