<?php
/**
 * Store API extension of the Nova Poshta choice (TASK-073a): namespace `vextra-np`, `{ city_ref, warehouse_ref }`.
 *
 * - `checkout` (POST): refs travel in `extensions.vextra-np`; `woocommerce_store_api_checkout_update_order_from_request` validates them against the
 *   LOCAL directory (both required when the order ships; city active; warehouse active, branch / postomat, belongs to the city) and throws a
 *   `RouteException` (HTTP 400, localised) otherwise, so a direct `POST /wc/store/v1/checkout` cannot bypass the picker. Saved on the order:
 *   `_vx_np_city_ref/_city_name/_wh_ref/_wh_name/_wh_type/_lang` (names in the order language) + the shipping address mirror (city = city name, address_1 = warehouse).
 * - `cart` (read + update callback): the picker stores the pending choice in the Woo session (validated), the cart response echoes it back.
 * Exposes `vextra/np/enabled` (filter, default true) for the picker.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Delivery\NovaPoshta;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

final class StoreApi {

	public const NAMESPACE_ = 'vextra-np';
	public const SESSION    = 'vx_np_choice';

	public const META_CITY_REF = '_vx_np_city_ref';
	public const META_CITY     = '_vx_np_city_name';
	public const META_WH_REF   = '_vx_np_wh_ref';
	public const META_WH       = '_vx_np_wh_name';
	public const META_WH_TYPE  = '_vx_np_wh_type';
	public const META_LANG     = '_vx_np_lang';

	/**
	 * Directory.
	 *
	 * @var Directory
	 */
	private Directory $directory;

	public function __construct( Directory $directory ) {
		$this->directory = $directory;
	}

	/**
	 * Whether the NP picker flow is active (the picker of TASK-073b reads this).
	 */
	public static function enabled(): bool {
		return (bool) apply_filters( 'vextra/np/enabled', true );
	}

	public function register(): void {
		// The block library may already have fired its loaded hook when the module registers (plugins_loaded 20).
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			$this->register_extension();
		} else {
			add_action( 'woocommerce_blocks_loaded', [ $this, 'register_extension' ] );
		}
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'handle_order' ], 20, 2 );
	}

	public function register_extension(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		foreach ( [ 'checkout', 'cart' ] as $endpoint ) {
			woocommerce_store_api_register_endpoint_data(
				[
					'endpoint'        => $endpoint,
					'namespace'       => self::NAMESPACE_,
					'schema_callback' => [ $this, 'schema' ],
					'data_callback'   => [ $this, 'data' ],
					'schema_type'     => ARRAY_A,
				]
			);
		}
		if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			woocommerce_store_api_register_update_callback(
				[
					'namespace' => self::NAMESPACE_,
					'callback'  => [ $this, 'update_cart_choice' ],
				]
			);
		}
	}

	/**
	 * Callback.
	 *
	 * @return array<string,mixed>
	 */
	public function schema(): array {
		$prop = [
			'type'        => 'string',
			'context'     => [ 'view', 'edit' ],
			'readonly'    => false,
			'default'     => '',
			'arg_options' => [
				'sanitize_callback' => [ __CLASS__, 'sanitize_ref' ],
				'validate_callback' => [ __CLASS__, 'validate_ref' ],
			],
		];
		return [
			'city_ref'      => $prop,
			'warehouse_ref' => $prop,
		];
	}

	/**
	 * Callback.
	 *
	 * @return array<string,string>
	 */
	public function data(): array {
		$choice = self::session_choice();
		return [
			'city_ref'      => $choice['city_ref'],
			'warehouse_ref' => $choice['warehouse_ref'],
		];
	}

	/**
	 * Callback.
	 *
	 * @param mixed $value Raw ref.
	 */
	public static function sanitize_ref( $value ): string {
		return is_string( $value ) ? strtolower( sanitize_text_field( $value ) ) : '';
	}

	/**
	 * Empty or a 36-char ref.
	 *
	 * @param mixed $value Value.
	 */
	public static function validate_ref( $value ): bool {
		return is_string( $value ) && ( '' === $value || 1 === preg_match( Rest::REF_REGEX, $value ) );
	}

	/**
	 * Cart update callback: remember a VALID choice in the session (invalid / empty clears it).
	 *
	 * @param mixed $data Posted `extensions.vextra-np`.
	 */
	public function update_cart_choice( $data ): void {
		if ( ! function_exists( 'WC' ) || ! \WC()->session ) {
			return;
		}
		$city = is_array( $data ) ? self::sanitize_ref( $data['city_ref'] ?? '' ) : '';
		$wh   = is_array( $data ) ? self::sanitize_ref( $data['warehouse_ref'] ?? '' ) : '';
		if ( '' === $city || '' === $wh || is_wp_error( $this->resolve( $city, $wh ) ) ) {
			\WC()->session->set( self::SESSION, null );
			return;
		}
		\WC()->session->set(
			self::SESSION,
			[
				'city_ref'      => $city,
				'warehouse_ref' => $wh,
			]
		);
	}

	/**
	 * Callback.
	 *
	 * @return array{city_ref:string,warehouse_ref:string}
	 */
	private static function session_choice(): array {
		$out = [
			'city_ref'      => '',
			'warehouse_ref' => '',
		];
		if ( function_exists( 'WC' ) && \WC()->session ) {
			$s = \WC()->session->get( self::SESSION );
			if ( is_array( $s ) ) {
				$out['city_ref']      = self::sanitize_ref( $s['city_ref'] ?? '' );
				$out['warehouse_ref'] = self::sanitize_ref( $s['warehouse_ref'] ?? '' );
			}
		}
		return $out;
	}

	/**
	 * Validate the refs against the directory.
	 *
	 * @param string $city_ref City ref.
	 * @param string $wh_ref   Warehouse ref.
	 * @return array{city:array<string,mixed>,wh:array<string,mixed>}|\WP_Error
	 */
	public function resolve( string $city_ref, string $wh_ref ) {
		if ( 1 !== preg_match( Rest::REF_REGEX, $city_ref ) || 1 !== preg_match( Rest::REF_REGEX, $wh_ref ) ) {
			return new \WP_Error( 'vx_np_invalid', __( 'Оберіть місто та відділення або поштомат Нової Пошти зі списку', 'vextra-core' ) );
		}
		$city = $this->directory->city( $city_ref );
		if ( null === $city || 1 !== (int) $city['active'] ) {
			return new \WP_Error( 'vx_np_city', __( 'Невідоме місто Нової Пошти. Оберіть місто зі списку', 'vextra-core' ) );
		}
		$wh = $this->directory->warehouse( $wh_ref );
		if ( null === $wh || 1 !== (int) $wh['active'] || ! in_array( $wh['type'], [ 'branch', 'postomat' ], true ) ) {
			return new \WP_Error( 'vx_np_warehouse', __( 'Відділення або поштомат недоступні. Оберіть інше зі списку', 'vextra-core' ) );
		}
		if ( strtolower( (string) $wh['city_ref'] ) !== $city_ref ) {
			return new \WP_Error( 'vx_np_mismatch', __( 'Відділення не належить обраному місту. Оберіть відділення зі списку', 'vextra-core' ) );
		}
		return [
			'city' => $city,
			'wh'   => $wh,
		];
	}

	/**
	 * Validate + save on the order being created from the Store API checkout request.
	 *
	 * @param mixed $order   Order.
	 * @param mixed $request Request.
	 * @throws RouteException On invalid refs.
	 */
	public function handle_order( $order, $request = null ): void {
		if ( ! $order instanceof \WC_Order || ! self::enabled() || ! $this->order_ships() ) {
			return;
		}
		$ext    = $request instanceof \WP_REST_Request ? $request->get_param( 'extensions' ) : null;
		$posted = is_array( $ext ) && is_array( $ext[ self::NAMESPACE_ ] ?? null ) ? $ext[ self::NAMESPACE_ ] : [];
		$city   = self::sanitize_ref( $posted['city_ref'] ?? '' );
		$wh     = self::sanitize_ref( $posted['warehouse_ref'] ?? '' );
		if ( '' === $city && '' === $wh ) {
			$session = self::session_choice();
			$city    = $session['city_ref'];
			$wh      = $session['warehouse_ref'];
		}
		if ( '' === $city || '' === $wh ) {
			self::fail( 'vx_np_required', __( 'Оберіть місто та відділення або поштомат Нової Пошти', 'vextra-core' ) );
		}
		$res = $this->resolve( $city, $wh );
		if ( is_wp_error( $res ) ) {
			self::fail( (string) $res->get_error_code(), $res->get_error_message() );
		}

		$lang = str_starts_with( (string) get_locale(), 'ru' ) ? 'ru' : 'uk';
		$this->write_choice( $order, $res, $city, $wh, $lang );
	}

	/**
	 * Write a RESOLVED choice on the order: NP meta (names in `$lang`) + the shipping address mirror. Shared by the checkout handler and the admin
	 * order box (TASK-080b). Does not save the order; callers pass what `resolve()` returned.
	 *
	 * @param \WC_Order                                              $order    Order.
	 * @param array{city:array<string,mixed>,wh:array<string,mixed>} $resolved Result of `resolve()`.
	 * @param string                                                 $city_ref City ref.
	 * @param string                                                 $wh_ref   Warehouse ref.
	 * @param string                                                 $lang     uk|ru (language of the stored names).
	 */
	public function write_choice( \WC_Order $order, array $resolved, string $city_ref, string $wh_ref, string $lang ): void {
		$city_name = Directory::pick( (string) $resolved['city']['name_uk'], (string) $resolved['city']['name_ru'], $lang );
		$wh_name   = Directory::pick( (string) $resolved['wh']['name_uk'], (string) $resolved['wh']['name_ru'], $lang );

		$order->update_meta_data( self::META_CITY_REF, $city_ref );
		$order->update_meta_data( self::META_CITY, $city_name );
		$order->update_meta_data( self::META_WH_REF, $wh_ref );
		$order->update_meta_data( self::META_WH, $wh_name );
		$order->update_meta_data( self::META_WH_TYPE, (string) $resolved['wh']['type'] );
		$order->update_meta_data( self::META_LANG, $lang );

		$order->set_shipping_city( $city_name );
		$order->set_shipping_address_1( $wh_name );
		$order->set_shipping_address_2( '' );
		$order->set_shipping_postcode( '' );
		$order->set_shipping_state( '' );
	}

	/**
	 * The order contains something that ships.
	 */
	private function order_ships(): bool {
		if ( function_exists( 'WC' ) && \WC()->cart instanceof \WC_Cart ) {
			return (bool) \WC()->cart->needs_shipping();
		}
		return true;
	}

	/**
	 * Callback.
	 *
	 * @param string $code    Error code.
	 * @param string $message Localised message.
	 * @return never
	 * @throws RouteException Always.
	 */
	private static function fail( string $code, string $message ): void {
		throw new RouteException( $code, esc_html( $message ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped above.
	}
}
