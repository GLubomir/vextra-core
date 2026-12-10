<?php
/**
 * Protovar YML feed reader (ADR-009): streaming, memory-flat. UA feed `<name>` / `<name_ua>` = Ukrainian, RU feed `<name>` = Russian.
 *
 * Download: `wp_safe_remote_get( stream => true, redirection => 0 )`, https only (SEC-119), into a private temp file created under
 * `umask(0077)` + chmod 0600 (SEC-118; never inside the web root; fallback `uploads/vextra-private/` with a deny file), deleted in `finally`.
 * Local fixture (TASK-072, dev only): filter `vextra/protovar/feed_source` ( '' , 'UA'|'RU' ) may return a readable local XML path; it is
 * honoured ONLY when `wp_get_environment_type()` is `local` (the file is read in place, never deleted). Parse: `XMLReader` with LIBXML_NONET, no entity substitution,
 * no DTD loading (no XXE), one `<offer>` at a time. Failures return/record a WP_Error + an EventLog row; the API breaker is untouched.
 *
 * @package Vextra\Core
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM / XMLReader API properties.

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;

final class Feed {

	private const MAX_BYTES  = 40 * 1024 * 1024;
	private const DROP_PARAM = 'Дроп-ціна';

	/**
	 * Last error of offers() / categories().
	 *
	 * @var \WP_Error|null
	 */
	private ?\WP_Error $error = null;

	/**
	 * RU feed problem (offers still stream, with ruMissing).
	 *
	 * @var \WP_Error|null
	 */
	private ?\WP_Error $ru_error = null;

	/**
	 * Categories read from the UA feed.
	 *
	 * @var array<int,string>|null
	 */
	private ?array $categories = null;

	/**
	 * Category parents read from the UA feed (`parentId` attribute; empty when the feed has none): id => parent id.
	 *
	 * @var array<int,int>
	 */
	private array $parents = [];

	/**
	 * RU map size after offers() ran.
	 *
	 * @var int
	 */
	private int $ru_count = 0;

	/**
	 * Offers per partner category after offers() ran.
	 *
	 * @var array<string,int>
	 */
	private array $category_counts = [];

	/**
	 * Read-only mode (report commands): no «Feed read» / «downloaded» Журнал rows. Errors are still logged.
	 *
	 * @var bool
	 */
	private bool $quiet = false;

	/**
	 * Switch the read-only mode.
	 *
	 * @param bool $on Quiet.
	 */
	public function quiet( bool $on = true ): self {
		$this->quiet = $on;
		return $this;
	}

	public function is_configured(): bool {
		return '' !== Protovar::setting( 'FEED_URL' ) && '' !== Protovar::setting( 'FEED_URL_RU' );
	}

	public function error(): ?\WP_Error {
		return $this->error;
	}

	public function ru_error(): ?\WP_Error {
		return $this->ru_error;
	}

	public function ru_count(): int {
		return $this->ru_count;
	}

	/**
	 * Offers per partner category id (filled by offers()).
	 *
	 * @return array<string,int>
	 */
	public function category_counts(): array {
		return $this->category_counts;
	}

	/**
	 * Stream merged offers: pass 1 builds `id => RU name` from the RU feed, pass 2 streams the UA feed.
	 * On a fatal problem the generator ends early and error() holds the reason.
	 *
	 * @return \Generator<int,OfferDto>
	 */
	public function offers(): \Generator {
		$this->error           = null;
		$this->ru_error        = null;
		$this->categories      = null;
		$this->parents         = [];
		$this->ru_count        = 0;
		$this->category_counts = [];
		$t0                    = microtime( true );

		$ua_url = Protovar::setting( 'FEED_URL' );
		if ( '' === $ua_url ) {
			$this->fail( new \WP_Error( 'vx_pv_feed_not_configured', 'Фід UA не задано.' ), 'UA' );
			return;
		}

		$ru_map = [];
		$ru_url = Protovar::setting( 'FEED_URL_RU' );
		if ( '' === $ru_url ) {
			$this->ru_error = new \WP_Error( 'vx_pv_feed_not_configured', 'Фід RU не задано.' );
		} else {
			$ru_local = $this->local_source( 'RU' );
			$ru_file  = '' !== $ru_local ? $ru_local : $this->download( $ru_url, 'RU' );
			if ( is_wp_error( $ru_file ) ) {
				$this->ru_error = $ru_file;
			} else {
				try {
					foreach ( $this->read( $ru_file, 'RU' ) as $kind => $item ) {
						if ( 'offer' === $kind ) {
							$ru_map[ $item['id'] ] = $item['name'];
						}
					}
				} catch ( \Throwable $e ) {
					$this->ru_error = $this->fail( new \WP_Error( 'vx_pv_feed_parse', $e->getMessage() ), 'RU' );
				} finally {
					if ( '' === $ru_local ) {
						$this->discard( $ru_file );
					}
				}
			}
		}
		$this->ru_count = count( $ru_map );

		$ua_local = $this->local_source( 'UA' );
		$ua_file  = '' !== $ua_local ? $ua_local : $this->download( $ua_url, 'UA' );
		if ( is_wp_error( $ua_file ) ) {
			$this->error = $ua_file;
			return;
		}

		$n = 0;
		try {
			$cats = [];
			foreach ( $this->read( $ua_file, 'UA' ) as $kind => $item ) {
				if ( 'category' === $kind ) {
					$cats[ (int) $item['id'] ] = $item['name'];
					$this->note_parent( $item );
					continue;
				}
				++$n;
				$this->categories              = $cats;
				$cid                           = (string) $item['category'];
				$this->category_counts[ $cid ] = ( $this->category_counts[ $cid ] ?? 0 ) + 1; // phpcs:ignore WordPress.Arrays.MultipleStatementAlignment
				$ru                            = $ru_map[ $item['id'] ] ?? '';
				yield $this->dto( $item, $ru );
			}
			$this->categories = $cats;
			if ( ! $this->quiet ) {
				EventLog::add( 'info', 'feed', sprintf( 'Feed read: UA %d offers, RU %d, %d categories.', $n, $this->ru_count, count( $cats ) ), [], null, (int) round( ( microtime( true ) - $t0 ) * 1000 ) );
			}
		} catch ( \Throwable $e ) {
			$this->fail( new \WP_Error( 'vx_pv_feed_parse', $e->getMessage() ), 'UA' );
		} finally {
			if ( '' === $ua_local ) {
				$this->discard( $ua_file );
			}
		}
	}

	/**
	 * Remember `parentId` of a category item (0 / self / non-digit = root).
	 *
	 * @param array<string,string> $item Category item from read().
	 */
	private function note_parent( array $item ): void {
		$parent = (string) ( $item['parent'] ?? '' );
		if ( '' !== $parent && ctype_digit( $parent ) && (int) $parent > 0 && $parent !== (string) $item['id'] ) {
			$this->parents[ (int) $item['id'] ] = (int) $parent;
		}
	}

	/**
	 * Parents of the categories read by offers() / categories(): id => parent id (only categories that have one; the feed may have none).
	 *
	 * @return array<int,int>
	 */
	public function category_parents(): array {
		return $this->parents;
	}

	/**
	 * Categories of the UA feed (flat id => name). Reuses the result of offers() when it already ran.
	 *
	 * @return array<int,string>|\WP_Error
	 */
	public function categories(): array|\WP_Error {
		if ( null !== $this->categories ) {
			return $this->categories;
		}
		$url = Protovar::setting( 'FEED_URL' );
		if ( '' === $url ) {
			return $this->fail( new \WP_Error( 'vx_pv_feed_not_configured', 'Фід UA не задано.' ), 'UA' );
		}
		$local = $this->local_source( 'UA' );
		$file  = '' !== $local ? $local : $this->download( $url, 'UA' );
		if ( is_wp_error( $file ) ) {
			return $file;
		}
		$cats = [];
		try {
			foreach ( $this->read( $file, 'UA' ) as $kind => $item ) {
				if ( 'category' === $kind ) {
					$cats[ (int) $item['id'] ] = $item['name'];
					$this->note_parent( $item );
				} else {
					break; // Categories precede offers.
				}
			}
		} catch ( \Throwable $e ) {
			return $this->fail( new \WP_Error( 'vx_pv_feed_parse', $e->getMessage() ), 'UA' );
		} finally {
			if ( '' === $local ) {
				$this->discard( $file );
			}
		}
		$this->categories = $cats;
		return $cats;
	}

	/**
	 * Dto.
	 *
	 * @param array<string,mixed> $item Parsed offer.
	 * @param string              $ru   RU name ('' = none).
	 */
	private function dto( array $item, string $ru ): OfferDto {
		$name_ua = '' !== $item['name_ua'] ? $item['name_ua'] : $item['name'];
		return new OfferDto(
			$item['id'],
			$name_ua,
			'' !== $ru ? $ru : $name_ua,
			$item['price'],
			$item['available'],
			$item['category'],
			$item['pictures'],
			$item['vendor_code'],
			$item['vendor'],
			$item['description'],
			$item['params'],
			'' === $ru
		);
	}

	/**
	 * Parse a feed file: yields ('category'|'offer') => array. Offers are read one at a time.
	 * Throws on malformed / truncated XML.
	 *
	 * @param string $file  Path.
	 * @param string $label UA|RU (messages).
	 * @return \Generator<string,array<string,mixed>>
	 * @throws \RuntimeException On malformed XML.
	 */
	private function read( string $file, string $label ): \Generator {
		$prev = libxml_use_internal_errors( true );
		libxml_clear_errors();
		$reader = new \XMLReader();
		if ( ! $reader->open( $file, null, LIBXML_NONET | LIBXML_COMPACT ) ) {
			libxml_use_internal_errors( $prev );
			throw new \RuntimeException( 'Фід ' . esc_html( $label ) . ': не вдалося відкрити XML.' );
		}

		try {
			$ok = $reader->read();
			while ( $ok ) {
				if ( \XMLReader::ELEMENT === $reader->nodeType && 'category' === $reader->name ) {
					$id     = (string) $reader->getAttribute( 'id' );
					$parent = (string) $reader->getAttribute( 'parentId' );
					$name   = trim( $reader->readString() );
					if ( '' !== $id ) {
						yield 'category' => [
							'id'     => $id,
							'name'   => $name,
							'parent' => $parent,
						];
					}
					$ok = $reader->next();
					continue;
				}
				if ( \XMLReader::ELEMENT === $reader->nodeType && 'offer' === $reader->name ) {
					$doc  = new \DOMDocument();
					$node = @$reader->expand( $doc ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- warning on malformed XML; handled below as an error.
					if ( false === $node ) {
						throw new \RuntimeException( 'Фід ' . esc_html( $label ) . ': XML пошкоджено.' );
					}
					if ( $node instanceof \DOMElement ) {
						$item = $this->parse_offer( $node );
						if ( '' !== $item['id'] ) {
							yield 'offer' => $item;
						}
					}
					unset( $node, $doc );
					$ok = $reader->next();
					continue;
				}
				$ok = $reader->read();
			}
			$errors = libxml_get_errors();
			foreach ( $errors as $err ) {
				if ( $err->level >= LIBXML_ERR_ERROR ) {
					throw new \RuntimeException( 'Фід ' . $label . ': XML пошкоджено або обірвано (' . trim( $err->message ) . ').' );
				}
			}
		} finally {
			$reader->close();
			libxml_clear_errors();
			libxml_use_internal_errors( $prev );
		}
	}

	/**
	 * Flatten one `<offer>` element.
	 *
	 * @param \DOMElement $offer Offer.
	 * @return array<string,mixed>
	 */
	private function parse_offer( \DOMElement $offer ): array {
		$item = [
			'id'          => trim( $offer->getAttribute( 'id' ) ),
			'available'   => 'true' === strtolower( trim( $offer->getAttribute( 'available' ) ) ),
			'name'        => '',
			'name_ua'     => '',
			'price'       => 0.0,
			'category'    => '',
			'pictures'    => [],
			'vendor_code' => '',
			'vendor'      => '',
			'description' => '',
			'params'      => [],
		];
		foreach ( $offer->childNodes as $child ) {
			if ( ! $child instanceof \DOMElement ) {
				continue;
			}
			$text = trim( $child->textContent );
			switch ( $child->nodeName ) {
				case 'name':
					$item['name'] = $text;
					break;
				case 'name_ua':
					$item['name_ua'] = $text;
					break;
				case 'price':
					$price         = is_numeric( $text ) ? (float) $text : 0.0;
					$item['price'] = $price > 0 ? $price : 0.0;
					break;
				case 'categoryId':
					$item['category'] = $text;
					break;
				case 'picture':
					if ( 0 === strpos( $text, 'https://' ) ) {
						$item['pictures'][] = $text;
					}
					break;
				case 'vendorCode':
					$item['vendor_code'] = $text;
					break;
				case 'vendor':
					$item['vendor'] = $text;
					break;
				case 'description':
					$item['description'] = $text;
					break;
				case 'param':
					$pname = trim( $child->getAttribute( 'name' ) );
					if ( '' !== $pname && self::DROP_PARAM !== $pname && '' !== $text ) {
						$item['params'][] = [ $pname, $text ];
					}
					break;
			}
		}
		return $item;
	}

	/**
	 * Download to a private temp file. Returns the path or WP_Error (logged).
	 *
	 * @param string $url   Feed URL (secret: never logged).
	 * @param string $label UA|RU.
	 * @return string|\WP_Error
	 */
	private function download( string $url, string $label ): string|\WP_Error {
		if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) {
			return $this->fail( new \WP_Error( 'vx_pv_feed_scheme', 'Фід ' . $label . ': дозволено лише https.' ), $label );
		}
		$dir = $this->private_dir();
		if ( is_wp_error( $dir ) ) {
			return $this->fail( $dir, $label );
		}
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$tmp   = '';
		$umask = umask( 0077 ); // SEC-118: the temp file is never world/group readable, even for a moment.
		try {
			$tmp = wp_tempnam( 'vxpv-' . strtolower( $label ) . '.xml', $dir );
			if ( '' !== $tmp && is_string( $tmp ) ) {
				@chmod( $tmp, 0600 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			}
		} finally {
			umask( $umask );
		}
		if ( '' === $tmp || ! is_string( $tmp ) ) {
			return $this->fail( new \WP_Error( 'vx_pv_feed_tmp', 'Не вдалося створити тимчасовий файл.' ), $label );
		}

		$t0  = microtime( true );
		$res = wp_safe_remote_get(
			$url,
			[
				'stream'              => true,
				'filename'            => $tmp,
				'timeout'             => 60,
				'limit_response_size' => self::MAX_BYTES,
				'user-agent'          => Client::user_agent(),
				'redirection'         => 0, // SEC-119: a redirect is a failure (no hop to another host / private IP).
			]
		);
		$ms  = (int) round( ( microtime( true ) - $t0 ) * 1000 );

		if ( is_wp_error( $res ) ) {
			$this->discard( $tmp );
			return $this->fail( new \WP_Error( 'vx_pv_feed_http', 'Фід ' . $label . ': ' . $res->get_error_message() ), $label );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			$this->discard( $tmp );
			return $this->fail( new \WP_Error( 'vx_pv_feed_http', 'Фід ' . $label . ': HTTP ' . $code ), $label, $code );
		}
		$size = is_file( $tmp ) ? (int) filesize( $tmp ) : 0;
		if ( $size <= 0 ) {
			$this->discard( $tmp );
			return $this->fail( new \WP_Error( 'vx_pv_feed_empty', 'Фід ' . $label . ': порожня відповідь.' ), $label, $code );
		}
		$head = ltrim( (string) file_get_contents( $tmp, false, null, 0, 512 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( 0 !== strpos( $head, '<?xml' ) && 0 !== strpos( $head, '<yml_catalog' ) ) {
			$this->discard( $tmp );
			return $this->fail( new \WP_Error( 'vx_pv_feed_format', 'Фід ' . $label . ': це не XML.' ), $label, $code );
		}
		if ( ! $this->quiet ) {
			EventLog::add( 'info', 'feed', sprintf( 'Feed %s downloaded: %s.', $label, size_format( $size, 1 ) ), [], $code, $ms );
		}
		return $tmp;
	}

	/**
	 * Private directory for temp files: the system temp dir unless it sits inside the WP root, else uploads/vextra-private.
	 *
	 * @return string|\WP_Error
	 */
	public function private_dir(): string|\WP_Error {
		$tmp  = rtrim( wp_normalize_path( get_temp_dir() ), '/' );
		$root = rtrim( wp_normalize_path( ABSPATH ), '/' );
		if ( '' !== $tmp && is_dir( $tmp ) && wp_is_writable( $tmp ) && 0 !== stripos( $tmp . '/', $root . '/' ) ) {
			return $tmp;
		}
		$uploads = wp_upload_dir( null, false );
		$dir     = rtrim( wp_normalize_path( (string) $uploads['basedir'] ), '/' ) . '/vextra-private';
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new \WP_Error( 'vx_pv_feed_tmp', 'Немає приватної теки для тимчасових файлів.' );
		}
		$files = [
			'.htaccess' => "Require all denied\nDeny from all\n",
			'index.php' => "<?php\n// Silence is golden.\n",
		];
		foreach ( $files as $name => $content ) {
			if ( ! is_file( $dir . '/' . $name ) ) {
				file_put_contents( $dir . '/' . $name, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
		return $dir;
	}

	/**
	 * Local fixture file for a feed (dev only, `WP_ENVIRONMENT_TYPE=local`), '' = use the real feed.
	 *
	 * @param string $label UA|RU.
	 */
	private function local_source( string $label ): string {
		if ( 'local' !== wp_get_environment_type() || ! has_filter( 'vextra/protovar/feed_source' ) ) {
			return '';
		}
		/**
		 * Local fixture XML path for a feed (dev/test only; ignored outside the local environment).
		 *
		 * @param string $path  '' = real feed.
		 * @param string $label UA|RU.
		 */
		$path = (string) apply_filters( 'vextra/protovar/feed_source', '', $label );
		return '' !== $path && is_file( $path ) && is_readable( $path ) ? $path : '';
	}

	private function discard( string $file ): void {
		if ( '' !== $file && is_file( $file ) ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * Record + log an error (redacted by EventLog) and return it.
	 *
	 * @param \WP_Error $error  Error.
	 * @param string    $label  UA|RU.
	 * @param int|null  $status HTTP status.
	 */
	private function fail( \WP_Error $error, string $label, ?int $status = null ): \WP_Error {
		$error = new \WP_Error( $error->get_error_code(), (string) Redactor::clean( $error->get_error_message() ) );
		if ( 'RU' !== $label ) {
			$this->error = $error;
		}
		EventLog::add( 'error', 'feed', $error->get_error_message(), [ 'feed' => $label ], $status );
		return $error;
	}
}
