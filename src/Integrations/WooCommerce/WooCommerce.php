<?php
/**
 * WooCommerce adapter: availability + version, options read on every request, block-type list filter.
 *
 * Performance (TASK-010): `primed_options()` is the list of Woo options that are read one by one on every front request
 * (verified on Woo 11.3.0 with the query log: custom orders table sync, feature flags, catalog, gateway, brands); the
 * Performance module reads them with one `wp_prime_option_caches()` call. `on_block_types()` hooks the documented filter
 * `woocommerce_get_block_types`. Both are registered in docs/compat/integrations.md; a changed name only means a miss.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\WooCommerce;

use Vextra\Core\Integrations\AbstractIntegration;

final class WooCommerce extends AbstractIntegration {

	/**
	 * Options Woo reads singly on every request (non-autoloaded or missing). Order irrelevant.
	 */
	private const PRIMED_OPTIONS = [
		'pickup_location_pickup_locations',
		'wc_brands_show_description',
		'wc_feature_woocommerce_additional_variation_images_enabled',
		'wc_feature_woocommerce_brands_enabled',
		'wc_pending_batch_processes',
		'woocommerce_address_autocomplete_provider',
		'woocommerce_bacs_accounts',
		'woocommerce_bacs_settings',
		'woocommerce_cheque_settings',
		'woocommerce_coming_soon_page_id',
		'woocommerce_brand_permalink',
		'woocommerce_catalog_columns',
		'woocommerce_catalog_rows',
		'woocommerce_custom_orders_table_background_sync_mode',
		'woocommerce_custom_orders_table_data_sync_enabled',
		'woocommerce_default_catalog_orderby',
		'woocommerce_demo_store',
		'woocommerce_enable_delayed_account_creation',
		'woocommerce_enable_guest_checkout',
		'woocommerce_enable_myaccount_registration',
		'woocommerce_hooked_blocks_version',
		'woocommerce_notify_low_stock_amount',
		'woocommerce_refund_returns_page_id',
		'woocommerce_registration_generate_password',
		'woocommerce_show_marketplace_suggestions',
		'woocommerce_tax_total_display',
		'woocommerce_thumbnail_cropping',
	];

	/**
	 * GET parameters of Woo's customer e-mail verification handler (send, verify key, verify user), Woo 11.3.
	 */
	public const EMAIL_VERIFICATION_PARAMS = [ 'wc_send_verification', 'wc_verify_email_key', 'wc_verify_email_user' ];

	/**
	 * Option of Woo's verification e-mail (`enabled` = `no` keeps the feature off; written by `wp vextra cart apply-config`).
	 */
	public const EMAIL_VERIFICATION_OPTION = 'woocommerce_customer_verify_email_settings';

	public function id(): string {
		return 'woocommerce';
	}

	protected function detect(): bool {
		return class_exists( 'WooCommerce' );
	}

	public function version(): ?string {
		return defined( 'WC_VERSION' ) ? (string) WC_VERSION : null;
	}

	/**
	 * Options Woo reads singly on every front request.
	 *
	 * @return string[]
	 */
	public function primed_options(): array {
		return self::PRIMED_OPTIONS;
	}

	/**
	 * Woo 11 customer e-mail verification (`Internal\CustomerEmailVerification`, since 11.0): its "confirm your e-mail" prompt on the account
	 * Orders panel, its send / verify GET handler and its mail form a SECOND guest-order linking path (`woocommerce_customer_email_verified`
	 * -> `wc_update_new_customer_past_orders()`, also fired after every password reset). TASK-052a round 3: the verified claim of the Account
	 * module is the only linking path, so this switches all of it off through public names only: the linking callback is removed (now and
	 * again at priority 1 of the action), the prompt filter answers false, the mail is disabled, and the three GET parameters of the handler
	 * are dropped at `template_redirect` 1 (Woo reads them at 10). Fallback: names missing in a future Woo = nothing to switch off.
	 */
	public function disable_customer_email_verification(): void {
		if ( ! $this->is_available() ) {
			return;
		}
		$unlink = static function (): void {
			remove_action( 'woocommerce_customer_email_verified', 'wc_update_new_customer_past_orders' );
		};
		$unlink();
		add_action( 'init', $unlink, 1 );
		add_action( 'woocommerce_customer_email_verified', $unlink, 1 );
		add_filter( 'woocommerce_customer_email_verification_should_show_prompt', '__return_false', 99 );
		add_filter( 'woocommerce_email_enabled_customer_verify_email', '__return_false', 99 );
		add_action(
			'template_redirect',
			static function (): void {
				foreach ( self::EMAIL_VERIFICATION_PARAMS as $param ) {
					unset( $_GET[ $param ], $_REQUEST[ $param ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- parameters are only removed.
				}
			},
			1
		);
	}

	/**
	 * Is Woo's verification-linking callback hooked right now (compat rule)?
	 */
	public function email_verification_links_orders(): bool {
		return $this->is_available() && false !== has_action( 'woocommerce_customer_email_verified', 'wc_update_new_customer_past_orders' );
	}

	/**
	 * Filter `woocommerce_disable_password_change_notification` (Woo 11.3 `WC_Shortcode_My_Account::reset_password()`: true = no admin "password
	 * changed" mail; the filter has no argument, the caller tracks the user). Fallback: nothing registered (Woo default = mail sent).
	 *
	 * @param callable $callback Receives the bool, returns it.
	 */
	public function on_disable_password_change_notification( callable $callback ): void {
		if ( $this->is_available() ) {
			add_filter( 'woocommerce_disable_password_change_notification', $callback, 20 );
		}
	}

	/**
	 * Filter the Woo block type class list (runs when Woo registers its blocks, on `init`).
	 *
	 * @param callable $callback Receives and returns the list of block type class names (e.g. `ProductCollection`).
	 */
	public function on_block_types( callable $callback ): void {
		add_filter( 'woocommerce_get_block_types', $callback, 99 );
	}

	/**
	 * Hooks of the Woo REST product write path (SEC-151, RestMetaGuard): the documented `woocommerce_rest_pre_insert_{post_type}_object` filters
	 * of products and variations (Woo 11.3, `WC_REST_Products_Controller` / `WC_REST_Product_Variations_Controller::prepare_object_for_database`)
	 * and the core `rest_request_before_callbacks` filter. Fallback: Woo absent = nothing registered (no REST routes either).
	 *
	 * @param callable $on_object  `( $object, $request, $creating )` returns the object.
	 * @param callable $on_request `( $response, $handler, $request )` returns the response.
	 */
	public function on_rest_product_write( callable $on_object, callable $on_request ): void {
		if ( ! $this->is_available() ) {
			return;
		}
		add_filter( 'woocommerce_rest_pre_insert_product_object', $on_object, 99, 3 );
		add_filter( 'woocommerce_rest_pre_insert_product_variation_object', $on_object, 99, 3 );
		add_filter( 'rest_request_before_callbacks', $on_request, 1, 3 );
	}

	/**
	 * Ids of the products on sale (`wc_get_product_ids_on_sale`, cached by Woo in a transient). Includes variable parents with
	 * sale children and the ids of every language. Fallback: [].
	 *
	 * @return int[]
	 */
	public function sale_product_ids(): array {
		if ( ! $this->is_available() || ! function_exists( 'wc_get_product_ids_on_sale' ) ) {
			return [];
		}
		return array_values( array_filter( array_map( 'absint', (array) wc_get_product_ids_on_sale() ) ) );
	}

	/**
	 * Whether Action Scheduler (bundled with Woo) can enqueue jobs. Fallback: false.
	 */
	public function has_action_scheduler(): bool {
		return $this->is_available() && function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_has_scheduled_action' );
	}

	/**
	 * Enqueue ONE async Action Scheduler job: no new job while an identical one is pending. True also when it is already pending.
	 * Fallback: false.
	 *
	 * @param string            $hook  Action hook.
	 * @param array<int,string> $args  Job args (scalars only).
	 * @param string            $group Action Scheduler group.
	 */
	public function enqueue_async_action( string $hook, array $args, string $group ): bool {
		if ( ! $this->has_action_scheduler() ) {
			return false;
		}
		if ( as_has_scheduled_action( $hook, $args, $group ) ) {
			return true;
		}
		return 0 !== (int) as_enqueue_async_action( $hook, $args, $group );
	}

	/**
	 * Drop Woo's `the_posts` priming filter of the variable-product transients: the catalog template reads them for exactly its cards
	 * (`ProductCardData::prime`), so Woo's pass would repeat the query (its thumbnail priming stays: it runs first and the card images need it). Public WP hook API on
	 * Woo's query object; absent object / callbacks = nothing removed (the repeat costs queries, nothing breaks).
	 */
	public function drop_loop_priming(): void {
		if ( ! $this->is_available() || ! function_exists( 'WC' ) ) {
			return;
		}
		$query = WC()->query ?? null;
		if ( is_object( $query ) ) {
			remove_filter( 'the_posts', [ $query, 'prime_variable_products_transients' ], 10 );
		}
	}

	/**
	 * Register a daily recurring Action Scheduler job once (no-op when it exists or Action Scheduler is missing).
	 *
	 * @param string $hook  Action hook.
	 * @param string $group Action Scheduler group.
	 */
	public function schedule_daily( string $hook, string $group ): void {
		if ( ! $this->has_action_scheduler() || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		// `as_has_scheduled_action()` is a query on EVERY front request: verified at most once per 6 hours (autoloaded marker, no query to read it).
		$marker = 'vx_core_sched_' . md5( $hook . '|' . $group );
		$last   = (int) get_option( $marker, 0 );
		if ( $last > 0 && time() - $last < 6 * HOUR_IN_SECONDS ) {
			return;
		}
		if ( ! as_has_scheduled_action( $hook, [], $group ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, $hook, [], $group );
		}
		update_option( $marker, time(), true );
	}

	/**
	 * `exclude-from-catalog` visibility term_taxonomy_id (0 when unknown). Fallback: 0.
	 */
	public function hidden_term_tt(): int {
		if ( ! $this->is_available() || ! function_exists( 'wc_get_product_visibility_term_ids' ) ) {
			return 0;
		}
		$ids = (array) wc_get_product_visibility_term_ids();
		return (int) ( $ids['exclude-from-catalog'] ?? 0 );
	}

	/**
	 * Current My Account view (TASK-064, per-view `<title>`): '' when this is not the account page, `login` (logged out), `dashboard`, or
	 * the endpoint slug (`orders`, `view-order`, `downloads`, `edit-address`, `edit-account`, `lost-password`). Public conditional tags only.
	 */
	public function account_endpoint(): string {
		if ( ! $this->is_available() || ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
			return '';
		}
		if ( function_exists( 'is_wc_endpoint_url' ) ) {
			foreach ( [ 'lost-password', 'view-order', 'orders', 'downloads', 'edit-address', 'edit-account' ] as $endpoint ) {
				if ( is_wc_endpoint_url( $endpoint ) ) {
					return $endpoint;
				}
			}
		}
		return is_user_logged_in() ? 'dashboard' : 'login';
	}

	/**
	 * Parent-resolved product ids of a cart (variation -> parent), without starting a session: without an argument the cart is read
	 * only when Woo has already loaded it (`WC()->cart`). Fallback: [].
	 *
	 * @param object|null $cart A `WC_Cart` (e.g. the filter argument of `woocommerce_cart_crosssell_ids`) or null for the current one.
	 * @return int[]
	 */
	public function cart_product_ids( ?object $cart = null ): array {
		if ( ! $this->is_available() || ! function_exists( 'WC' ) ) {
			return [];
		}
		$cart = $cart ?? ( WC()->cart ?? null );
		if ( ! is_object( $cart ) || ! method_exists( $cart, 'get_cart_contents' ) ) {
			return [];
		}
		$ids = [];
		foreach ( (array) $cart->get_cart_contents() as $item ) {
			$id = is_array( $item ) ? absint( $item['product_id'] ?? 0 ) : 0;
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Load the cart (session + contents) for a REST request that needs it. Public Woo function `wc_load_cart()`. Fallback: no-op.
	 */
	public function load_cart(): void {
		if ( $this->is_available() && function_exists( 'wc_load_cart' ) && function_exists( 'WC' ) && null === ( WC()->cart ?? null ) ) {
			wc_load_cart();
		}
	}

	/**
	 * Id of the Woo customer session of this request (the cookie hash is validated by Woo; a logged-in shopper = the user id, a guest = `t_<hash>`).
	 * Loads the cart / session without creating a cookie. Fallback: ''.
	 */
	public function customer_session_id(): string {
		$this->load_cart();
		if ( ! $this->is_available() || ! function_exists( 'WC' ) || ! is_object( WC()->session ?? null ) || ! method_exists( WC()->session, 'get_customer_id' ) ) {
			return '';
		}
		return (string) WC()->session->get_customer_id();
	}

	/**
	 * Upsell and cross-sell ids of a product (CRUD getters). Fallback: both empty.
	 *
	 * @param int $product_id Product id.
	 * @return array{upsell:int[],cross:int[]}
	 */
	public function manual_links( int $product_id ): array {
		$out = [
			'upsell' => [],
			'cross'  => [],
		];
		if ( ! $this->is_available() || ! function_exists( 'wc_get_product' ) || $product_id <= 0 ) {
			return $out;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return $out;
		}
		$out['upsell'] = array_values( array_filter( array_map( 'absint', $product->get_upsell_ids() ) ) );
		$out['cross']  = array_values( array_filter( array_map( 'absint', $product->get_cross_sell_ids() ) ) );
		return $out;
	}

	/**
	 * Parent product id of a variation, the id itself for anything else. Core post API only (the post row is cached, no product object is
	 * built). Fallback: the id.
	 *
	 * @param int $product_id Product or variation id.
	 */
	public function parent_id( int $product_id ): int {
		if ( ! $this->is_available() || $product_id <= 0 ) {
			return $product_id;
		}
		if ( 'product_variation' === get_post_type( $product_id ) ) {
			$parent = (int) wp_get_post_parent_id( $product_id );
			return $parent > 0 ? $parent : $product_id;
		}
		return $product_id;
	}

	/**
	 * Guarded SQL adapter over Woo's product lookup table (the only direct SQL of the catalog module). Never null; every method
	 * answers an empty value when the table is missing.
	 */
	public function lookup(): Lookup {
		return new Lookup();
	}

	/**
	 * The ids of a list that are on sale RIGHT NOW (`WC_Product::is_on_sale()` honours the sale schedule, so a sale whose end
	 * date has passed but whose lookup row is stale is dropped). Products are loaded through CRUD (caches primed in one query per 200). Fallback: [].
	 *
	 * @param int[] $ids Product ids.
	 * @return int[]
	 */
	public function on_sale_now( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
		if ( array() === $ids || ! $this->is_available() || ! function_exists( 'wc_get_product' ) ) {
			return [];
		}
		$out = [];
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			// One query primes the post and meta caches of the chunk. NOT wc_get_products(): Polylang rewrites `include` / `post__in`
			// to the translations in the CURRENT language, which would swap the ids.
			new \WP_Query(
				[
					'post__in'            => $chunk,
					'post_type'           => 'product',
					'post_status'         => 'publish',
					'posts_per_page'      => count( $chunk ),
					'orderby'             => 'none',
					'ignore_sticky_posts' => true,
					'no_found_rows'       => true,
					'lang'                => '',
					'suppress_filters'    => true,
				]
			);
			foreach ( $chunk as $id ) {
				$product = wc_get_product( $id );
				if ( $product instanceof \WC_Product && 'publish' === $product->get_status() && $product->is_on_sale() ) {
					$out[] = (int) $product->get_id();
				}
			}
		}
		return $out;
	}

	/**
	 * Review counters of a product: the stored ones and the ones recomputed from APPROVED reviews only, with Woo's own public helpers
	 * (`WC_Comments::get_*_for_product()`, uncached SQL, nothing is saved). `[ 'stored' => [...], 'fresh' => [...] ]` or null.
	 *
	 * @param int $product_id Product id.
	 * @return array{stored:array<string,mixed>,fresh:array<string,mixed>}|null
	 */
	public function review_counters( int $product_id ): ?array {
		if ( ! $this->is_available() || ! class_exists( 'WC_Comments' ) ) {
			return null;
		}
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}
		return [
			'stored' => [
				'count'  => (int) $product->get_review_count( 'edit' ),
				'avg'    => (string) round( (float) $product->get_average_rating( 'edit' ), 2 ),
				'counts' => (array) $product->get_rating_counts( 'edit' ),
			],
			'fresh'  => [
				'count'  => (int) \WC_Comments::get_review_count_for_product( $product ),
				'avg'    => (string) round( (float) \WC_Comments::get_average_rating_for_product( $product ), 2 ),
				'counts' => (array) \WC_Comments::get_rating_counts_for_product( $product ),
			],
		];
	}

	/**
	 * Store the recomputed review counters (`WC_Comments::clear_transients()`: the very routine Woo runs on a comment change).
	 *
	 * @param int $product_id Product id.
	 */
	public function recount_reviews( int $product_id ): void {
		if ( $this->is_available() && class_exists( 'WC_Comments' ) ) {
			\WC_Comments::clear_transients( $product_id );
		}
	}

	/**
	 * Ids of products whose stored rating counter says reviews exist while no approved top-level review comment does (SELECT on the Woo
	 * product lookup table, `rating_count`; INTERNAL read, docs/compat/integrations.md). Fallback: [].
	 *
	 * @param int $limit Max ids.
	 * @return int[]
	 */
	public function products_with_phantom_ratings( int $limit = 200 ): array {
		global $wpdb;
		if ( ! $this->is_available() || ! isset( $wpdb->wc_product_meta_lookup ) ) {
			return [];
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT l.product_id FROM {$wpdb->wc_product_meta_lookup} l
				INNER JOIN {$wpdb->posts} p ON p.ID = l.product_id AND p.post_type = 'product' AND p.post_status <> 'trash'
				WHERE l.rating_count > 0
				AND NOT EXISTS ( SELECT 1 FROM {$wpdb->comments} c WHERE c.comment_post_ID = l.product_id AND c.comment_approved = '1' AND c.comment_parent = 0 )
				LIMIT %d",
				$limit
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Store low-stock threshold (option `woocommerce_notify_low_stock_amount`, default 2). Fallback: 2.
	 */
	public function low_stock_threshold(): int {
		return $this->is_available() ? max( 0, (int) get_option( 'woocommerce_notify_low_stock_amount', 2 ) ) : 2;
	}

	/**
	 * Enqueue a single Action Scheduler job after a delay (no dedup). Fallback: false.
	 *
	 * @param string            $hook  Action hook.
	 * @param array<int,string> $args  Job args (scalars only).
	 * @param string            $group Action Scheduler group.
	 * @param int               $delay Seconds from now.
	 */
	public function enqueue_single_action( string $hook, array $args, string $group, int $delay ): bool {
		if ( ! $this->has_action_scheduler() || ! function_exists( 'as_schedule_single_action' ) ) {
			return false;
		}
		return 0 !== (int) as_schedule_single_action( time() + max( 0, $delay ), $hook, $args, $group );
	}

	/**
	 * Number of pending or running Action Scheduler jobs of a hook / group (capped at 2: callers only test for "none"). Fallback: 0.
	 *
	 * @param string $hook  Action hook.
	 * @param string $group Action Scheduler group.
	 */
	public function open_actions( string $hook, string $group ): int {
		if ( ! $this->has_action_scheduler() || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return 0;
		}
		$count = 0;
		foreach ( [ 'pending', 'in-progress' ] as $status ) {
			$count += count(
				(array) as_get_scheduled_actions(
					[
						'hook'     => $hook,
						'group'    => $group,
						'status'   => $status,
						'per_page' => 2,
					],
					'ids'
				)
			);
		}
		return $count;
	}

	/**
	 * Register ONE string property under `extensions.<namespace>` of the Store API checkout endpoint (documented
	 * `woocommerce_store_api_register_endpoint_data()`, no storage, no output: the value is only read by the caller from the request).
	 * Called now when Woo's blocks are already loaded, else on `woocommerce_blocks_loaded`. Fallback: false (nothing registered).
	 *
	 * @param string $extension Extension namespace (`vextra`).
	 * @param string $property  Property name (`turnstile`).
	 * @param string $label     Schema description.
	 */
	public function register_checkout_extension( string $extension, string $property, string $label ): bool {
		if ( ! $this->is_available() ) {
			return false;
		}
		$register = static function () use ( $extension, $property, $label ): void {
			if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
				return;
			}
			woocommerce_store_api_register_endpoint_data(
				[
					'endpoint'        => 'checkout',
					'namespace'       => $extension,
					'schema_callback' => static fn(): array => [
						$property => [
							'description' => $label,
							'type'        => [ 'string', 'null' ],
							'context'     => [],
							'readonly'    => false,
							'arg_options' => [
								'validate_callback' => static fn( $value ): bool => null === $value || is_string( $value ),
								'sanitize_callback' => static fn( $value ): string => is_string( $value ) ? substr( sanitize_text_field( $value ), 0, 2100 ) : '',
							],
						],
					],
					'data_callback'   => static fn(): array => [],
				]
			);
		};
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			$register();
		} else {
			add_action( 'woocommerce_blocks_loaded', $register );
		}
		return true;
	}

	/**
	 * Exception the Store API turns into a JSON error (`code`, `message`, HTTP status) when thrown from a checkout hook. Fallback: null.
	 *
	 * @param string $code    Machine error code.
	 * @param string $message Message shown to the shopper.
	 * @param int    $status  HTTP status.
	 */
	public function route_exception( string $code, string $message, int $status ): ?\Exception {
		$class = '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException';
		return $this->is_available() && class_exists( $class ) ? new $class( $code, $message, $status ) : null;
	}

	/**
	 * Hook the documented action that fires while the Store API checkout copies the request onto the order
	 * (`woocommerce_store_api_checkout_update_order_from_request`, arguments: order, request).
	 *
	 * @param callable $callback Callback.
	 * @param int      $priority Priority.
	 */
	public function on_checkout_order_update( callable $callback, int $priority = 10 ): void {
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', $callback, $priority, 2 );
	}

	/**
	 * Block checkout page (not the order-received / order-pay endpoints): the page that loads the Turnstile script.
	 */
	public function is_checkout_form_page(): bool {
		return $this->is_available() && function_exists( 'is_checkout' ) && is_checkout() && ! ( function_exists( 'is_wc_endpoint_url' ) && ( is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'order-pay' ) ) );
	}
}
