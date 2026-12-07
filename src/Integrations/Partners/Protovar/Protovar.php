<?php
/**
 * Protovar Drop adapter (ADR-009). Credentials come ONLY from wp-config constants:
 * VX_PROTOVAR_API_KEY, VX_PROTOVAR_FEED_URL (UA), VX_PROTOVAR_FEED_URL_RU. Values are never printed, logged or stored.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\PartnerInterface;

final class Protovar implements PartnerInterface {

	/**
	 * Client.
	 *
	 * @var Client
	 */
	private Client $client;

	public function __construct( ?Client $client = null ) {
		$this->client = $client ?? new Client();
	}

	/**
	 * One credential. `$name` = API_KEY | FEED_URL | FEED_URL_RU. The filter exists for the local check scripts only
	 * (simulate a missing / wrong value); production never hooks it.
	 *
	 * @param string $name Constant suffix.
	 */
	public static function setting( string $name ): string {
		$const = 'VX_PROTOVAR_' . $name;
		$value = defined( $const ) ? trim( (string) constant( $const ) ) : '';
		/**
		 * Filters a Protovar credential (dev/test only).
		 *
		 * @param string $value Value from wp-config.
		 * @param string $name  API_KEY | FEED_URL | FEED_URL_RU.
		 */
		return trim( (string) apply_filters( 'vextra/protovar/setting', $value, $name ) );
	}

	public function id(): string {
		return 'protovar';
	}

	public function label(): string {
		return 'Protovar Drop';
	}

	public function is_configured(): bool {
		return '' !== self::setting( 'API_KEY' );
	}

	public function client(): Client {
		return $this->client;
	}

	public function feed(): Feed {
		return new Feed();
	}

	/**
	 * Static facts (ADR-009 section 9: Nova Poshta only, COD).
	 *
	 * @return array<string,mixed>
	 */
	public function capabilities(): array {
		return [
			'carriers'         => [ 'Нова Пошта' ],
			'payment_methods'  => [ 'cod' ],
			'catalog_feed'     => true,
			'order_forwarding' => false,
		];
	}

	/**
	 * Ping.
	 *
	 * @return array{name:string,status:string}|\WP_Error
	 */
	public function ping(): array|\WP_Error {
		$res = $this->client->me();
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data   = isset( $res['partner'] ) && is_array( $res['partner'] ) ? $res['partner'] : $res;
		$name   = (string) ( $data['name'] ?? $data['company'] ?? $data['title'] ?? '' );
		$status = (string) ( $data['status'] ?? ( ! empty( $res['ok'] ) ? 'ok' : '' ) );
		return [
			'name'   => sanitize_text_field( $name ),
			'status' => sanitize_text_field( $status ),
		];
	}
}
