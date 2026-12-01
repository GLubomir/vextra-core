<?php
/**
 * Passwords + edit-account hygiene (TASK-052a item 8, Resolved Q5).
 *
 * One rule for every password-setting path (claim POST, `validate_password_reset` = Woo + wp-login reset, `woocommerce_save_account_details_errors`,
 * wp-admin profile `user_profile_update_errors`): at least 10 characters for customers / 12 for staff roles, at most 72 bytes, not equal to the
 * e-mail or the login, not one of the most common passwords. No composition rules. Woo's zxcvbn strength meter is dequeued on account pages.
 *
 * Edit-account (Woo form, `template_redirect` 9, before Woo's handler at 10): changing the e-mail requires the correct current password and
 * counts a per-user bucket; otherwise the posted address is replaced by the current one (Woo then never runs its "already registered" check)
 * and one error is shown. A saved password change destroys every other session (`wp_destroy_other_sessions()`; core keeps the current
 * token) and queues the "password changed" notice (owner decision, round 2: the ADMIN "password changed" mail of a password reset is sent only for
 * staff accounts, never for customers: core `after_password_reset` path and Woo's `woocommerce_disable_password_change_notification`); a saved e-mail change queues the notice to the OLD address. Core's own synchronous
 * change mails are off for this path only (`send_password_change_email`, `send_email_change_email`). The display name may not be the login.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

use Vextra\Core\Guard\RateLimiter;
use Vextra\Core\Integrations\WooCommerce\WooCommerce;
use Vextra\Core\Plugin;
use Vextra\Core\Guard\Request;
use Vextra\Core\Security\Store;

final class Passwords {

	public const MAX_BYTES = 72;

	/**
	 * Common passwords that pass the length rule (lower-cased). Shorter common ones are already refused by the minimum.
	 */
	private const COMMON = [
		'1234567890',
		'0987654321',
		'12345678910',
		'123456789a',
		'1234567890q',
		'123123123123',
		'1111111111',
		'0000000000',
		'1q2w3e4r5t',
		'1q2w3e4r5t6y',
		'q1w2e3r4t5',
		'qwertyuiop',
		'qwerty1234',
		'qwerty12345',
		'qwerty123456',
		'password12',
		'password123',
		'password1234',
		'passw0rd123',
		'iloveyou12',
		'abcdefghij',
		'abc1234567',
		'asdfghjkl1',
		'zxcvbnm123',
		'qazwsxedc1',
		'qazwsxedcrfv',
		'1qaz2wsx3edc',
		'administrator',
		'admin12345',
		'welcome123',
		'letmein123',
		'football123',
		'superman123',
		'sunshine123',
		'princess123',
		'monkey12345',
		'dragon12345',
		'baseball123',
		'michael123',
		'qwertyuiop123',
		'йцукенгшщз',
		'пароль1234',
		'пароль12345',
		'ukraine123',
		'ukraine2022',
	];

	/**
	 * Current Woo edit-account save of this request (core change mails off, our notices on).
	 *
	 * @var bool
	 */
	private static bool $woo_save = false;

	/**
	 * Address before an allowed e-mail change ('' = none).
	 *
	 * @var string
	 */
	private static string $old_email = '';

	/**
	 * A new password passed the rules in this save.
	 *
	 * @var bool
	 */
	private static bool $new_password = false;

	/**
	 * User whose password is being reset in this request (`password_reset`, fired first by core and Woo).
	 *
	 * @var \WP_User|null
	 */
	private static ?\WP_User $resetting = null;

	/**
	 * Priority of core's admin-mail callback removed for the current reset (null = none).
	 *
	 * @var int|null
	 */
	private static ?int $removed = null;

	public function register(): void {
		add_action( 'validate_password_reset', [ $this, 'check_reset' ], 10, 2 );
		add_action( 'woocommerce_save_account_details_errors', [ $this, 'check_account' ], 10, 2 );
		add_action( 'user_profile_update_errors', [ $this, 'check_profile' ], 10, 3 );
		add_action( 'template_redirect', [ $this, 'pre_save_account' ], 9 );
		add_action( 'woocommerce_save_account_details', [ $this, 'after_save' ], 10, 1 );
		add_filter( 'send_password_change_email', [ $this, 'core_mail' ], 99 );
		add_filter( 'send_email_change_email', [ $this, 'core_mail' ], 99 );
		add_action( 'wp_enqueue_scripts', [ $this, 'dequeue_meter' ], 100 );
		$this->register_admin_notice();
	}

	/**
	 * Admin "password changed" mail only for staff (also callable on its own, e.g. by the dev check under WP-CLI).
	 */
	public function register_admin_notice(): void {
		add_action( 'password_reset', [ $this, 'remember_reset' ], 1, 1 );
		add_action( 'after_password_reset', [ $this, 'core_admin_notice' ], 1, 1 );
		add_action( 'after_password_reset', [ $this, 'restore_core_notice' ], 999, 0 );
		$woo = Plugin::instance()->integration( 'woocommerce' );
		if ( $woo instanceof WooCommerce ) {
			$woo->on_disable_password_change_notification( [ $this, 'woo_admin_notice' ] );
		}
	}

	/**
	 * Staff role (stricter minimum).
	 *
	 * @param \WP_User|null $user User (null = new customer).
	 */
	public static function is_staff( ?\WP_User $user ): bool {
		if ( null === $user || (int) $user->ID <= 0 ) {
			return false;
		}
		foreach ( [ 'manage_options', 'manage_woocommerce', 'edit_posts', 'edit_products', 'edit_shop_orders', 'vx_owner_bot' ] as $cap ) {
			if ( user_can( $user, $cap ) ) {
				return true;
			}
		}
		return array() !== array_diff( (array) $user->roles, [ 'customer', 'subscriber' ] );
	}

	/**
	 * Minimum length for a user.
	 *
	 * @param \WP_User|null $user  User (null = new customer).
	 * @param bool|null     $staff Force the staff / customer minimum (null = from the user).
	 */
	public static function min_length( ?\WP_User $user, ?bool $staff = null ): int {
		$staff = $staff ?? self::is_staff( $user );
		return max( 8, Config::get( $staff ? 'password_min_staff' : 'password_min' ) );
	}

	/**
	 * Validate a new password. Empty WP_Error = accepted.
	 *
	 * @param string        $pass  Password (raw).
	 * @param \WP_User|null $user  Account (null = new customer).
	 * @param string        $email E-mail of the account.
	 * @param string        $login Login of the account.
	 * @param bool|null     $staff Force the staff / customer minimum (null = from the user).
	 */
	public static function check( string $pass, ?\WP_User $user, string $email, string $login, ?bool $staff = null ): \WP_Error {
		$errors = new \WP_Error();
		$min    = self::min_length( $user, $staff );
		$chars  = function_exists( 'mb_strlen' ) ? mb_strlen( $pass, 'UTF-8' ) : strlen( $pass );
		$lower  = function_exists( 'mb_strtolower' ) ? mb_strtolower( $pass, 'UTF-8' ) : strtolower( $pass );
		if ( $chars < $min ) {
			/* translators: %d: minimum number of characters. */
			$errors->add( 'vx_password_short', sprintf( __( 'Пароль має містити щонайменше %d символів.', 'vextra-core' ), $min ) );
		} elseif ( strlen( $pass ) > self::MAX_BYTES ) {
			$errors->add( 'vx_password_long', __( 'Пароль задовгий: до 72 латинських символів (кирилиця займає вдвічі більше місця).', 'vextra-core' ) );
		} elseif ( ( '' !== $email && strtolower( trim( $email ) ) === $lower ) || ( '' !== $login && strtolower( $login ) === $lower ) ) {
			$errors->add( 'vx_password_same', __( 'Пароль не може збігатися з e-mail чи логіном.', 'vextra-core' ) );
		} elseif ( in_array( $lower, self::COMMON, true ) || 1 === preg_match( '/^(.)\1+$/u', $pass ) ) {
			$errors->add( 'vx_password_common', __( 'Цей пароль надто поширений. Оберіть інший.', 'vextra-core' ) );
		}
		return $errors;
	}

	/**
	 * `validate_password_reset` (Woo lost-password form and wp-login.php `rp`): only when a new password is posted.
	 *
	 * @param mixed $errors WP_Error.
	 * @param mixed $user   WP_User.
	 */
	public function check_reset( $errors, $user = null ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Woo / core verified the reset key; the password is only measured.
		$pass = '';
		foreach ( [ 'password_1', 'pass1' ] as $field ) {
			if ( isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) && '' !== $_POST[ $field ] ) {
				$pass = (string) $_POST[ $field ]; // Raw like Woo / core pass it to the reset.
				break;
			}
		}
		// phpcs:enable
		if ( '' === $pass || ! $errors instanceof \WP_Error || ! $user instanceof \WP_User ) {
			return;
		}
		$this->merge( $errors, self::check( $pass, $user, (string) $user->user_email, (string) $user->user_login ) );
	}

	/**
	 * `woocommerce_save_account_details_errors`.
	 *
	 * @param mixed $errors WP_Error.
	 * @param mixed $user   stdClass of the save.
	 */
	public function check_account( $errors, $user = null ): void {
		if ( ! $errors instanceof \WP_Error || ! is_object( $user ) ) {
			return;
		}
		$current = wp_get_current_user();
		if ( isset( $user->display_name ) && '' !== (string) $user->display_name && 0 === strcasecmp( trim( (string) $user->display_name ), (string) $current->user_login ) ) {
			$errors->add( 'vx_display_login', __( 'Відображуване ім’я не може збігатися з логіном.', 'vextra-core' ) );
		}
		if ( ! empty( $user->user_pass ) && is_string( $user->user_pass ) ) {
			$email = isset( $user->user_email ) ? (string) $user->user_email : (string) $current->user_email;
			$check = self::check( $user->user_pass, $current, $email, (string) $current->user_login );
			$this->merge( $errors, $check );
			self::$new_password = ! $check->has_errors();
		}
	}

	/**
	 * `user_profile_update_errors` (wp-admin profile / user edit).
	 *
	 * @param mixed $errors WP_Error.
	 * @param mixed $update Update flag.
	 * @param mixed $user   stdClass.
	 */
	public function check_profile( $errors, $update = false, $user = null ): void {
		unset( $update );
		if ( ! $errors instanceof \WP_Error || ! is_object( $user ) || empty( $user->user_pass ) || ! is_string( $user->user_pass ) ) {
			return;
		}
		$target = isset( $user->ID ) && (int) $user->ID > 0 ? get_userdata( (int) $user->ID ) : false;
		$target = $target instanceof \WP_User ? $target : null;
		$staff  = isset( $user->role ) && is_string( $user->role ) && ! in_array( $user->role, [ '', 'customer', 'subscriber' ], true );
		$check  = self::check( $user->user_pass, $target, isset( $user->user_email ) ? (string) $user->user_email : '', isset( $user->user_login ) ? (string) $user->user_login : '', $staff || self::is_staff( $target ) );
		$this->merge( $errors, $check );
	}

	/**
	 * `template_redirect` 9: e-mail change of the Woo edit-account form needs the current password (+ per-user bucket).
	 */
	public function pre_save_account(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified below like Woo.
		if ( 'POST' !== Request::method() || ! isset( $_POST['action'] ) || 'save_account_details' !== $_POST['action'] || ! is_user_logged_in() ) {
			return;
		}
		$nonce = isset( $_POST['save-account-details-nonce'] ) && is_string( $_POST['save-account-details-nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['save-account-details-nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'save_account_details' ) ) {
			return;
		}
		self::$woo_save = true;
		$user           = wp_get_current_user();
		$posted         = isset( $_POST['account_email'] ) && is_string( $_POST['account_email'] ) ? sanitize_email( wp_unslash( $_POST['account_email'] ) ) : '';
		if ( '' === $posted || 0 === strcasecmp( $posted, (string) $user->user_email ) ) {
			return;
		}
		$current = isset( $_POST['password_current'] ) && is_string( $_POST['password_current'] ) ? (string) $_POST['password_current'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- password, compared only.
		// phpcs:enable
		$hit = RateLimiter::hit( 'acct_email_change', Store::subject( 'u:' . (int) $user->ID ), Config::get( 'email_change_limit' ), Config::get( 'email_change_window' ) );
		if ( ! $hit['allowed'] ) {
			$this->refuse_email( __( 'Забагато спроб змінити e-mail. Спробуйте пізніше.', 'vextra-core' ), $user );
			return;
		}
		if ( '' === $current || ! wp_check_password( $current, (string) $user->user_pass, (int) $user->ID ) ) {
			$this->refuse_email( __( 'Щоб змінити e-mail, введіть правильний поточний пароль.', 'vextra-core' ), $user );
			return;
		}
		self::$old_email = (string) $user->user_email;
		// Woo refuses a current password posted without a new one ("fill out all password fields"): here it only authorised the e-mail change.
		$new1 = isset( $_POST['password_1'] ) && is_string( $_POST['password_1'] ) ? (string) $_POST['password_1'] : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- nonce verified above; presence check only.
		$new2 = isset( $_POST['password_2'] ) && is_string( $_POST['password_2'] ) ? (string) $_POST['password_2'] : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- presence check only.
		if ( '' === $new1 && '' === $new2 ) {
			unset( $_POST['password_current'] );
		}
	}

	/**
	 * `woocommerce_save_account_details` (only after a successful save).
	 *
	 * @param mixed $user_id User.
	 */
	public function after_save( $user_id = 0 ): void {
		$user = is_numeric( $user_id ) ? get_userdata( (int) $user_id ) : false;
		if ( ! $user instanceof \WP_User || get_current_user_id() !== (int) $user->ID ) {
			return;
		}
		if ( self::$new_password ) {
			wp_destroy_other_sessions();
			Emails::queue_notice( (int) $user->ID, 'password' );
		}
		if ( '' !== self::$old_email && 0 !== strcasecmp( self::$old_email, (string) $user->user_email ) ) {
			Emails::queue_notice( (int) $user->ID, 'email', self::$old_email );
		}
		self::$new_password = false;
		self::$old_email    = '';
	}

	/**
	 * `send_password_change_email` / `send_email_change_email`: our queued notices replace core's mails for the Woo edit-account save.
	 *
	 * @param mixed $send Core default.
	 * @return mixed
	 */
	public function core_mail( $send ) {
		return self::$woo_save ? false : $send;
	}

	/**
	 * `password_reset` priority 1 (core `reset_password()` and Woo `WC_Shortcode_My_Account::reset_password()` fire it before anything else).
	 *
	 * @param mixed $user User.
	 */
	public function remember_reset( $user = null ): void {
		self::$resetting = $user instanceof \WP_User ? $user : null;
	}

	/**
	 * `after_password_reset` priority 1 (core path, wp-login.php `rp`): drop core's admin mail (priority 10) for a customer.
	 *
	 * @param mixed $user User.
	 */
	public function core_admin_notice( $user = null ): void {
		$priority = has_action( 'after_password_reset', 'wp_password_change_notification' );
		if ( $user instanceof \WP_User && ! self::is_staff( $user ) && false !== $priority ) {
			remove_action( 'after_password_reset', 'wp_password_change_notification', (int) $priority );
			self::$removed = (int) $priority;
		}
	}

	/**
	 * `after_password_reset` priority 999: put core's callback back for the next reset of this process (only what core_admin_notice() removed).
	 */
	public function restore_core_notice(): void {
		if ( null !== self::$removed ) {
			add_action( 'after_password_reset', 'wp_password_change_notification', self::$removed );
			self::$removed = null;
		}
	}

	/**
	 * `woocommerce_disable_password_change_notification`: true (= no admin mail) when the account being reset is not staff.
	 *
	 * @param mixed $disabled Woo default (false).
	 * @return mixed
	 */
	public function woo_admin_notice( $disabled ) {
		return null !== self::$resetting && ! self::is_staff( self::$resetting ) ? true : $disabled;
	}

	/**
	 * Woo's zxcvbn meter (~800 KB) is not used: the rule is the length.
	 */
	public function dequeue_meter(): void {
		if ( function_exists( 'is_account_page' ) && is_account_page() ) {
			wp_dequeue_script( 'wc-password-strength-meter' );
		}
	}

	/**
	 * Keep the current address in the POST (no "already registered" check) and stop the save with one error.
	 *
	 * @param string   $text Message.
	 * @param \WP_User $user Current user.
	 */
	private function refuse_email( string $text, \WP_User $user ): void {
		$_POST['account_email'] = (string) $user->user_email;
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( esc_html( $text ), 'error' );
		}
	}

	/**
	 * Copy errors.
	 *
	 * @param \WP_Error $into Target.
	 * @param \WP_Error $from Source.
	 */
	private function merge( \WP_Error $into, \WP_Error $from ): void {
		foreach ( $from->get_error_codes() as $code ) {
			$into->add( $code, (string) $from->get_error_message( $code ) );
		}
	}
}
