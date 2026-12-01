<?php
/**
 * Claim link: `<account page>/?vx-claim=<token>` (TASK-052a item 1).
 *
 * GET never mutates (mail scanners prefetch): the account page of a logged-out visitor renders the set-password form instead of Woo's login
 * form (`pre_do_shortcode_tag` of `woocommerce_my_account`) through the action `vextra/account/claim_form` ( $state, $data ) that the theme
 * prints; without a listener a minimal fallback form prints (the store survives a theme switch). `$state` = `form` | `invalid`: unknown,
 * malformed, expired, used, or an e-mail that got an account meanwhile are ONE identical `invalid` state. Headers: `Cache-Control: private,
 * no-store`, `Referrer-Policy: no-referrer`, `X-Robots-Tag: noindex` (Endpoints). The token is never printed except in the hidden field.
 *
 * POST (`wp_loaded` 10, fields `vx_claim`, `vx_claim_nonce`, `password_1`, `password_2`): form token -> password rules (Passwords) -> the token
 * is consumed in the same step as the user is created (`wc_create_new_customer`, generated username not derived from the e-mail, role
 * `customer`, `locale` = link language) under a MySQL lock of the e-mail; any later failure = `invalid`, the visitor asks for a new link.
 * Then guest orders are linked (`link_orders`, verified e-mail only) and the welcome mail is queued. NEVER logs in: no auth cookie, no Woo
 * session, no `vx_acct`; 303 to `<account page>?vx-claimed=1` ("Акаунт створено. Увійдіть.").
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

use Vextra\Core\Guard\Failsafe;
use Vextra\Core\Guard\Request;
use Vextra\Core\Support\Log;

final class Claim {

	public const PARAM      = 'vx-claim';
	public const FIELD      = 'vx_claim';
	public const NONCE      = 'vx_claim_nonce';
	public const JOB_LINK   = 'vextra/account/link_orders';
	public const META_EMAIL = '_vx_verified_email';

	/**
	 * State of this request: null = not a claim request, else `form` | `invalid`.
	 *
	 * @var string|null
	 */
	private static ?string $state = null;

	/**
	 * Raw token of a `form` state.
	 *
	 * @var string
	 */
	private static string $token = '';

	/**
	 * Language of the token (`form` state).
	 *
	 * @var string
	 */
	private static string $lang = '';

	/**
	 * A claim is creating its user right now (Woo's automatic welcome mail is muted).
	 *
	 * @var bool
	 */
	private static bool $creating = false;

	public function register(): void {
		add_action( 'wp_loaded', [ $this, 'handle_post' ], 10 );
		add_action( 'template_redirect', [ $this, 'resolve_get' ], 2 );
		add_filter( 'pre_do_shortcode_tag', [ $this, 'replace_login' ], 10, 2 );
		add_filter( 'woocommerce_new_customer_username', [ $this, 'username' ], 99, 2 );
		add_filter( 'woocommerce_new_customer_data', [ $this, 'customer_data' ], 99, 1 );
		$this->register_jobs();
	}

	/**
	 * Job handlers (also under WP-CLI).
	 */
	public function register_jobs(): void {
		add_action( self::JOB_LINK, [ $this, 'job_link' ], 10, 1 );
	}

	public static function creating(): bool {
		return self::$creating;
	}

	/**
	 * Is this request a claim page (GET with the param or a claim POST)?
	 */
	public static function active(): bool {
		return null !== self::$state;
	}

	/**
	 * Data for the theme: `state` (`form`|`invalid`|''), `action` (form URL), `fields` (names), `token`, `nonce`, `min_length`, `login_url`.
	 *
	 * @return array<string,mixed>
	 */
	public static function data(): array {
		$state = (string) self::$state;
		$lang  = '' !== self::$lang ? self::$lang : Lang::request();
		$out   = [
			'state'      => $state,
			'action'     => Lang::account_url( $lang ),
			'login_url'  => Lang::account_url( $lang ),
			'min_length' => Passwords::min_length( null ),
			'max_bytes'  => Passwords::MAX_BYTES,
			'fields'     => [
				'token'     => self::FIELD,
				'nonce'     => self::NONCE,
				'password'  => 'password_1',
				'password2' => 'password_2',
			],
			'token'      => '',
			'nonce'      => '',
		];
		if ( 'form' === $state ) {
			$out['token'] = self::$token;
			$out['nonce'] = Config::token( 'claim|' . Tokens::context( self::$token ) );
		}
		return $out;
	}

	/**
	 * `template_redirect` 2: GET of a claim link on the account page (read only).
	 */
	public function resolve_get(): void {
		if ( null !== self::$state || is_user_logged_in() || ! isset( $_GET[ self::PARAM ] ) || ! function_exists( 'is_account_page' ) || ! is_account_page() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the token is the credential; read-only.
			return;
		}
		$raw = is_string( $_GET[ self::PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::PARAM ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$this->set_state_from_token( $raw );
	}

	/**
	 * `pre_do_shortcode_tag`: the claim form replaces Woo's account shortcode output for a claim request.
	 *
	 * @param mixed $output False or earlier replacement.
	 * @param mixed $tag    Shortcode tag.
	 * @return mixed
	 */
	public function replace_login( $output, $tag = '' ) {
		if ( false !== $output || 'woocommerce_my_account' !== $tag || null === self::$state ) {
			return $output;
		}
		$data = self::data();
		ob_start();
		if ( has_action( 'vextra/account/claim_form' ) ) {
			/**
			 * Print the claim (set-password) form. The theme owns the markup.
			 *
			 * @param string              $state `form` | `invalid`.
			 * @param array<string,mixed> $data  See Claim::data().
			 */
			do_action( 'vextra/account/claim_form', $data['state'], $data );
		} else {
			self::fallback( $data );
		}
		return (string) ob_get_clean();
	}

	/**
	 * `wp_loaded` 10: claim POST.
	 */
	public function handle_post(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the form token is verified below (stateless HMAC, see Config::token()).
		if ( 'POST' !== Request::method() || ! isset( $_POST[ self::FIELD ] ) ) {
			return;
		}
		$token = is_string( $_POST[ self::FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::FIELD ] ) ) : '';
		$nonce = isset( $_POST[ self::NONCE ] ) && is_string( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : '';
		$pass1 = isset( $_POST['password_1'] ) && is_string( $_POST['password_1'] ) ? (string) $_POST['password_1'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- password: never sanitised, never output.
		$pass2 = isset( $_POST['password_2'] ) && is_string( $_POST['password_2'] ) ? (string) $_POST['password_2'] : $pass1; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- password.
		// phpcs:enable
		$pass1 = wp_unslash( $pass1 );
		$pass2 = wp_unslash( $pass2 );

		nocache_headers();
		$data = $this->set_state_from_token( $token );
		if ( null === $data ) {
			return; // `invalid` page.
		}
		if ( ! Tokens::valid_format( $token ) || ! Config::check_token( 'claim|' . Tokens::context( $token ), $nonce ) ) {
			$this->notice( __( 'Сторінка застаріла. Відкрийте посилання з листа ще раз.', 'vextra-core' ) );
			return; // Form again, token untouched.
		}
		if ( $pass1 !== $pass2 ) {
			$this->notice( __( 'Паролі не збігаються.', 'vextra-core' ) );
			return;
		}
		$email  = (string) $data['email'];
		$errors = Passwords::check( $pass1, null, $email, '' );
		if ( $errors->has_errors() ) {
			$this->notice( (string) $errors->get_error_message() );
			return;
		}

		$user_id = (int) Failsafe::run( 'account-claim-create', fn(): int => $this->create( $token, $data, $pass1 ), 0 );
		if ( $user_id <= 0 ) {
			self::$state = 'invalid';
			self::$token = '';
			return;
		}
		wp_safe_redirect( add_query_arg( 'vx-claimed', '1', Lang::account_url( self::$lang ) ), 303 );
		exit;
	}

	/**
	 * Consume the token and create the customer. 0 = failed (state `invalid`).
	 *
	 * @param string              $token Raw token.
	 * @param array<string,mixed> $data  Token payload.
	 * @param string              $pass  Password (validated).
	 */
	private function create( string $token, array $data, string $pass ): int {
		global $wpdb;
		$email = (string) $data['email'];
		$lock  = 'vx_claim_' . substr( Config::email_key( strtolower( $email ) ), 0, 40 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL named lock, no table access.
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) {
			return 0;
		}
		try {
			if ( false !== email_exists( $email ) || ! Tokens::consume( $token ) ) {
				return 0; // Registered meanwhile, or the other click won.
			}
			$lang           = Lang::valid( $data['lang'] ?? '' );
			self::$creating = true;
			$extra          = [
				'locale' => Lang::locale( $lang ),
				'source' => 'vextra-claim',
			];
			$order          = absint( $data['order'] ?? 0 ) > 0 && function_exists( 'wc_get_order' ) ? wc_get_order( absint( $data['order'] ) ) : null;
			if ( $order instanceof \WC_Order && 0 === (int) $order->get_customer_id() && 0 === strcasecmp( trim( (string) $order->get_billing_email() ), $email ) ) {
				$extra['first_name'] = (string) $order->get_billing_first_name();
				$extra['last_name']  = (string) $order->get_billing_last_name();
			}
			$user_id = wc_create_new_customer( $email, '', $pass, $extra );
		} finally {
			self::$creating = false;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL named lock.
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		if ( is_wp_error( $user_id ) || (int) $user_id <= 0 ) {
			Log::warning( 'Claim user not created', [ 'reason' => is_wp_error( $user_id ) ? $user_id->get_error_code() : 'unknown' ], 'account' );
			return 0;
		}
		$user_id = (int) $user_id;
		update_user_meta( $user_id, 'locale', Lang::locale( $lang ) );
		update_user_meta( $user_id, self::META_EMAIL, hash_hmac( 'sha256', strtolower( $email ), wp_salt( 'auth' ) ) );
		self::link_orders( $user_id, $email );
		Emails::queue_welcome( $user_id );
		Log::info( 'Account claimed', [ 'source' => (string) ( $data['source'] ?? '' ) ], 'account' );
		return $user_id;
	}

	/**
	 * Attach guest orders of the VERIFIED e-mail: real `shop_order`s (no refund, draft, checkout-draft, trash) with customer id 0 and the same
	 * billing e-mail (case-insensitive, trimmed). Never by phone / name / address, never an order that already has a customer. One note per
	 * order. Up to `link_batch` per run, the rest by Action Scheduler (`vextra/account/link_orders`, args = [ user id ]).
	 *
	 * @param int    $user_id User.
	 * @param string $email   Verified address.
	 * @return int Orders linked in this run.
	 */
	public static function link_orders( int $user_id, string $email ): int {
		if ( $user_id <= 1 || ! is_email( $email ) || ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		$batch    = max( 1, Config::get( 'link_batch' ) );
		$statuses = array_values(
			array_diff( array_keys( wc_get_order_statuses() ), [ 'wc-checkout-draft', 'wc-trash' ] )
		);
		$ids      = wc_get_orders(
			[
				'type'     => 'shop_order',
				'customer' => [ [ 0, $email ] ],
				'status'   => $statuses,
				'limit'    => $batch + 1,
				'orderby'  => 'ID',
				'order'    => 'ASC',
				'return'   => 'ids',
			]
		);
		$ids      = array_map( 'absint', is_array( $ids ) ? $ids : [] );
		$linked   = 0;
		foreach ( array_slice( $ids, 0, $batch ) as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof \WC_Order || $order instanceof \WC_Order_Refund || 'shop_order' !== $order->get_type() || 0 !== (int) $order->get_customer_id()
				|| in_array( $order->get_status(), [ 'checkout-draft', 'trash', 'auto-draft' ], true )
				|| 0 !== strcasecmp( trim( (string) $order->get_billing_email() ), trim( $email ) ) ) {
				continue;
			}
			$order->set_customer_id( $user_id );
			$order->add_order_note( __( "Прив'язано до акаунта після підтвердження e-mail", 'vextra-core' ) );
			$order->save();
			++$linked;
		}
		if ( count( $ids ) > $batch && function_exists( 'as_enqueue_async_action' ) && ! as_has_scheduled_action( self::JOB_LINK, [ $user_id ], ClaimRequest::GROUP ) ) {
			as_enqueue_async_action( self::JOB_LINK, [ $user_id ], ClaimRequest::GROUP );
		}
		return $linked;
	}

	/**
	 * Job `vextra/account/link_orders`: next batch, only while the account still has the verified address.
	 *
	 * @param mixed $user_id User.
	 */
	public function job_link( $user_id = 0 ): void {
		$user = is_numeric( $user_id ) ? get_userdata( (int) $user_id ) : false;
		if ( ! $user instanceof \WP_User ) {
			return;
		}
		$email    = (string) $user->user_email;
		$verified = (string) get_user_meta( (int) $user->ID, self::META_EMAIL, true );
		if ( '' === $verified || ! hash_equals( $verified, hash_hmac( 'sha256', strtolower( $email ), wp_salt( 'auth' ) ) ) ) {
			return; // The address changed since the claim: never link by an unverified address.
		}
		self::link_orders( (int) $user->ID, $email );
	}

	/**
	 * `woocommerce_new_customer_username`: random, never derived from the e-mail or a name.
	 *
	 * @param mixed $username Woo suggestion.
	 * @param mixed $email    E-mail.
	 * @return mixed
	 */
	public function username( $username, $email = '' ) {
		unset( $email );
		for ( $i = 0; $i < 5; $i++ ) {
			$candidate = 'customer-' . strtolower( wp_generate_password( 10, false, false ) );
			if ( ! username_exists( $candidate ) ) {
				return $candidate;
			}
		}
		return $username;
	}

	/**
	 * `woocommerce_new_customer_data`: a claimed account gets a neutral display name / nickname (never the login, never the e-mail).
	 *
	 * @param mixed $data User data.
	 * @return mixed
	 */
	public function customer_data( $data ) {
		if ( ! self::$creating || ! is_array( $data ) ) {
			return $data;
		}
		$name = trim( (string) ( $data['first_name'] ?? '' ) . ' ' . (string) ( $data['last_name'] ?? '' ) );
		if ( '' === $name ) {
			$name = __( 'Покупець', 'vextra-core' );
		}
		$data['display_name'] = $name;
		$data['nickname']     = $name;
		return $data;
	}

	/**
	 * Resolve the state of a token for this request. Returns the payload for a usable token, null otherwise (state `invalid`).
	 *
	 * @param string $token Raw token.
	 * @return array<string,mixed>|null
	 */
	private function set_state_from_token( string $token ): ?array {
		self::$state = 'invalid';
		self::$token = '';
		if ( is_user_logged_in() ) {
			return null; // A signed-in visitor never creates a second account.
		}
		$data = Tokens::read( $token );
		if ( null === $data || isset( $data['kind'] ) || false !== email_exists( (string) $data['email'] ) ) {
			return null; // `kind` set = an e-mail-change token (EmailChange), never a sign-up.
		}
		self::$state = 'form';
		self::$token = $token;
		self::$lang  = Lang::valid( $data['lang'] ?? '' );
		return $data;
	}

	/**
	 * Error notice of the form (printed by the theme with Woo notices).
	 *
	 * @param string $text Message.
	 */
	private function notice( string $text ): void {
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( esc_html( $text ), 'error' );
		}
	}

	/**
	 * Minimal unstyled form when no theme prints `vextra/account/claim_form` (store survives a theme switch).
	 *
	 * @param array<string,mixed> $data Claim::data().
	 */
	private static function fallback( array $data ): void {
		if ( function_exists( 'wc_print_notices' ) ) {
			wc_print_notices();
		}
		if ( 'form' !== $data['state'] ) {
			printf(
				'<p>%1$s</p><p><a href="%2$s" rel="nofollow">%3$s</a></p>',
				esc_html__( 'Посилання недійсне або застаріло. Увійдіть або попросіть новий лист.', 'vextra-core' ),
				esc_url( (string) $data['login_url'] ),
				esc_html__( 'До входу', 'vextra-core' )
			);
			return;
		}
		printf(
			'<form method="post" action="%1$s"><input type="hidden" name="%2$s" value="%3$s"><input type="hidden" name="%4$s" value="%5$s">'
			. '<p><label for="vx-claim-p1">%6$s</label><input type="password" id="vx-claim-p1" name="password_1" autocomplete="new-password" required minlength="%7$d"></p>'
			. '<p><label for="vx-claim-p2">%8$s</label><input type="password" id="vx-claim-p2" name="password_2" autocomplete="new-password" required minlength="%7$d"></p>'
			. '<p><button type="submit">%9$s</button></p></form>',
			esc_url( (string) $data['action'] ),
			esc_attr( self::FIELD ),
			esc_attr( (string) $data['token'] ),
			esc_attr( self::NONCE ),
			esc_attr( (string) $data['nonce'] ),
			esc_html__( 'Новий пароль', 'vextra-core' ),
			(int) $data['min_length'],
			esc_html__( 'Повторіть пароль', 'vextra-core' ),
			esc_html__( 'Створити акаунт', 'vextra-core' )
		);
	}
}
