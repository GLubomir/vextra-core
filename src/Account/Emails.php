<?php
/**
 * Account e-mails, UA + RU (TASK-052a item 11). Same approach as order e-mails (TASK-046): the whole mail is built inside
 * `switch_to_locale()` of the recipient language (claim token language / user `locale` meta), links are built from the account page twin of
 * that language (`Lang::account_url()`, never the Host header), Woo's e-mail wrapper + brand header, no tracking pixel, no remote image
 * beyond the brand header.
 *
 * - Own plain-wrapped mails: claim link, "already registered", e-mail changed (to the OLD address), password changed.
 * - Woo `customer_new_account`: sent by the job `vextra/account/send_welcome` (never from the claim POST), no password inside (the password was
 *   typed by the customer). Woo `customer_reset_password`: the LostPassword job fires Woo's notification; this class opens the user's locale
 *   around it and maps the account page id to the user's language so the reset link ends on `/ru/my-account/lost-password/` for an RU user.
 *   Subject + heading of both are re-resolved in that locale unless the owner saved a custom text (same rule as `Multilang\OrderLanguage`).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

use Vextra\Core\Support\Log;

final class Emails {

	public const JOB_WELCOME = 'vextra/account/send_welcome';
	public const JOB_NOTICE  = 'vextra/account/send_notice';

	/**
	 * Woo e-mail ids whose subject / heading follow the recipient locale.
	 */
	private const WOO_IDS = [ 'customer_new_account', 'customer_reset_password' ];

	/**
	 * Language forced on `woocommerce_get_myaccount_page_id` while a Woo account mail is built ('' = none).
	 *
	 * @var string
	 */
	private static string $page_lang = '';

	/**
	 * Locale switches opened by this class (stack).
	 *
	 * @var bool[]
	 */
	private static array $switched = [];

	/**
	 * Our own `customer_new_account` send is running (the automatic one of the claim POST is muted).
	 *
	 * @var bool
	 */
	private static bool $welcome = false;

	/**
	 * Hooks needed in every context where mails are built (request + Action Scheduler + WP-CLI).
	 */
	public function register(): void {
		add_action( self::JOB_WELCOME, [ $this, 'job_welcome' ], 10, 1 );
		add_action( self::JOB_NOTICE, [ $this, 'job_notice' ], 10, 3 );
		add_filter( 'woocommerce_email_enabled_customer_new_account', [ $this, 'mute_auto_welcome' ], 99, 1 );
		add_action( 'woocommerce_reset_password_notification', [ $this, 'open_reset' ], 1, 1 );
		add_action( 'woocommerce_reset_password_notification', [ $this, 'close' ], 999, 0 );
		add_filter( 'woocommerce_get_myaccount_page_id', [ $this, 'page_id' ], 99, 1 );
		foreach ( self::WOO_IDS as $id ) {
			add_filter( 'woocommerce_email_subject_' . $id, [ $this, 'subject' ], 20, 3 );
			add_filter( 'woocommerce_email_heading_' . $id, [ $this, 'heading' ], 20, 3 );
			add_filter( 'woocommerce_email_additional_content_' . $id, [ $this, 'additional_content' ], 20, 3 );
		}
	}

	/**
	 * Claim link mail ("confirm the e-mail and set a password").
	 *
	 * @param string $email Recipient.
	 * @param string $lang  Language slug.
	 * @param string $token Raw claim token.
	 */
	public static function claim_link( string $email, string $lang, string $token ): bool {
		return self::send(
			$email,
			$lang,
			static function () use ( $lang, $token ): array {
				$site = self::site_name();
				$url  = add_query_arg( 'vx-claim', rawurlencode( $token ), Lang::account_url( $lang ) );
				return [
					'subject' => __( 'Підтвердіть e-mail і задайте пароль', 'vextra-core' ),
					'heading' => __( 'Підтвердіть e-mail і задайте пароль', 'vextra-core' ),
					/* translators: %s: store name. */
					'lines'   => [ sprintf( __( 'Ви (або хтось інший) попросили створити акаунт у магазині %s з цією адресою.', 'vextra-core' ), $site ), __( 'Щоб завершити реєстрацію, перейдіть за посиланням і задайте пароль. Посилання діє 24 години й спрацьовує один раз.', 'vextra-core' ) ],
					'button'  => [ __( 'Задати пароль', 'vextra-core' ), $url ],
					'after'   => [ __( 'Якщо це були не ви, просто проігноруйте цей лист: акаунт не буде створено.', 'vextra-core' ) ],
				];
			}
		);
	}

	/**
	 * E-mail change confirmation, sent to the NEW address (round 5, SEC-086).
	 *
	 * @param string $email New address.
	 * @param string $lang  Language slug.
	 * @param string $token Raw token (kind `change`).
	 */
	public static function email_change_link( string $email, string $lang, string $token ): bool {
		return self::send(
			$email,
			$lang,
			static function () use ( $lang, $token ): array {
				$site = self::site_name();
				$url  = add_query_arg( EmailChange::PARAM, rawurlencode( $token ), Lang::account_url( $lang ) );
				return [
					'subject' => __( 'Підтвердіть нову адресу e-mail', 'vextra-core' ),
					'heading' => __( 'Підтвердіть нову адресу e-mail', 'vextra-core' ),
					/* translators: %s: store name. */
					'lines'   => [ sprintf( __( 'Хтось (можливо, ви) попросив змінити e-mail акаунта в магазині %s на цю адресу.', 'vextra-core' ), $site ), __( 'Щоб підтвердити, увійдіть в акаунт і перейдіть за посиланням. Посилання діє 24 години й спрацьовує один раз.', 'vextra-core' ) ],
					'button'  => [ __( 'Підтвердити e-mail', 'vextra-core' ), $url ],
					'after'   => [ __( 'Якщо це були не ви, просто проігноруйте цей лист.', 'vextra-core' ) ],
				];
			}
		);
	}

	/**
	 * "You already have an account" mail: login + lost-password links, never a token.
	 *
	 * @param string $email Recipient.
	 * @param string $lang  Language slug.
	 */
	public static function already_registered( string $email, string $lang ): bool {
		return self::send(
			$email,
			$lang,
			static function () use ( $lang ): array {
				$site = self::site_name();
				return [
					'subject' => __( 'У вас уже є акаунт', 'vextra-core' ),
					'heading' => __( 'У вас уже є акаунт', 'vextra-core' ),
					/* translators: %s: store name. */
					'lines'   => [ sprintf( __( 'Хтось (можливо, ви) попросив створити акаунт у магазині %s з цією адресою. Акаунт із цим e-mail уже існує.', 'vextra-core' ), $site ) ],
					'button'  => [ __( 'Увійти', 'vextra-core' ), Lang::account_url( $lang ) ],
					'after'   => [
						sprintf(
							/* translators: %s: lost-password URL. */
							__( 'Забули пароль? Відновіть його тут: %s', 'vextra-core' ),
							Lang::account_url( $lang, 'lost-password' )
						),
						__( 'Якщо це були не ви, нічого робити не потрібно.', 'vextra-core' ),
					],
				];
			}
		);
	}

	/**
	 * Queue a security notice (`email` = e-mail changed, sent to the OLD address; `password` = password changed).
	 *
	 * @param int    $user_id   User.
	 * @param string $kind      `email` | `password`.
	 * @param string $old_email Previous address (kind `email`).
	 */
	public static function queue_notice( int $user_id, string $kind, string $old_email = '' ): void {
		$box = 'email' === $kind ? Tokens::seal_server( [ 'to' => $old_email ] ) : '';
		if ( function_exists( 'as_enqueue_async_action' ) && (int) as_enqueue_async_action( self::JOB_NOTICE, [ $user_id, $kind, $box ], ClaimRequest::GROUP ) > 0 ) {
			return;
		}
		add_action( 'shutdown', static fn() => ( new self() )->job_notice( $user_id, $kind, $box ), 1 );
	}

	/**
	 * Job `vextra/account/send_notice`.
	 *
	 * @param mixed $user_id User.
	 * @param mixed $kind    `email` | `password`.
	 * @param mixed $box     Sealed old address (kind `email`).
	 */
	public function job_notice( $user_id = 0, $kind = '', $box = '' ): void {
		$user = is_numeric( $user_id ) ? get_userdata( (int) $user_id ) : false;
		if ( ! $user instanceof \WP_User || ! in_array( $kind, [ 'email', 'password' ], true ) ) {
			return;
		}
		$lang = Lang::of_user( (int) $user->ID );
		$to   = (string) $user->user_email;
		if ( 'email' === $kind ) {
			$data = Tokens::open_server( $box );
			$to   = is_array( $data ) && isset( $data['to'] ) && is_string( $data['to'] ) && is_email( $data['to'] ) ? $data['to'] : '';
		}
		if ( '' === $to ) {
			return;
		}
		$ok = self::send(
			$to,
			$lang,
			static function () use ( $kind, $lang ): array {
				$site  = self::site_name();
				$reset = Lang::account_url( $lang, 'lost-password' );
				if ( 'email' === $kind ) {
					return [
						'subject' => __( 'E-mail акаунта змінено', 'vextra-core' ),
						'heading' => __( 'E-mail акаунта змінено', 'vextra-core' ),
						/* translators: %s: store name. */
						'lines'   => [ sprintf( __( 'E-mail вашого акаунта в магазині %s було змінено.', 'vextra-core' ), $site ), __( 'Якщо це зробили не ви, відновіть доступ до акаунта за посиланням нижче й зверніться до нас.', 'vextra-core' ) ],
						'button'  => [ __( 'Відновити доступ', 'vextra-core' ), $reset ],
						'after'   => [],
					];
				}
				return [
					'subject' => __( 'Пароль акаунта змінено', 'vextra-core' ),
					'heading' => __( 'Пароль акаунта змінено', 'vextra-core' ),
					/* translators: %s: store name. */
					'lines'   => [ sprintf( __( 'Пароль вашого акаунта в магазині %s було змінено. Усі інші сеанси завершено.', 'vextra-core' ), $site ), __( 'Якщо це зробили не ви, відновіть пароль за посиланням нижче.', 'vextra-core' ) ],
					'button'  => [ __( 'Відновити пароль', 'vextra-core' ), $reset ],
					'after'   => [],
				];
			}
		);
		if ( ! $ok ) {
			Log::warning( 'Account notice not sent', [ 'kind' => $kind ], 'account' );
		}
	}

	/**
	 * Queue Woo's welcome mail of a claimed account.
	 *
	 * @param int $user_id New customer.
	 */
	public static function queue_welcome( int $user_id ): void {
		if ( function_exists( 'as_enqueue_async_action' ) && (int) as_enqueue_async_action( self::JOB_WELCOME, [ $user_id ], ClaimRequest::GROUP ) > 0 ) {
			return;
		}
		add_action( 'shutdown', static fn() => ( new self() )->job_welcome( $user_id ), 1 );
	}

	/**
	 * Job `vextra/account/send_welcome`: Woo `customer_new_account` in the user's language (no password in the text).
	 *
	 * @param mixed $user_id User.
	 */
	public function job_welcome( $user_id = 0 ): void {
		$user = is_numeric( $user_id ) ? get_userdata( (int) $user_id ) : false;
		if ( ! $user instanceof \WP_User || ! function_exists( 'WC' ) ) {
			return;
		}
		$lang = Lang::of_user( (int) $user->ID );
		$this->open( $lang );
		self::$welcome = true;
		try {
			$emails = WC()->mailer()->get_emails();
			$mail   = $emails['WC_Email_Customer_New_Account'] ?? null;
			if ( $mail instanceof \WC_Email && method_exists( $mail, 'trigger' ) ) {
				$mail->trigger( (int) $user->ID, '', false );
			}
		} catch ( \Throwable $e ) {
			Log::warning( 'Welcome mail failed', [ 'error' => substr( $e->getMessage(), 0, 120 ) ], 'account' );
		} finally {
			self::$welcome = false;
			$this->close();
		}
	}

	/**
	 * `woocommerce_email_enabled_customer_new_account`: Woo's automatic send (fired by `wc_create_new_customer()` inside the claim POST) is muted
	 * while a claim creates the user; the job sends it instead.
	 *
	 * @param mixed $enabled Woo setting.
	 * @return mixed
	 */
	public function mute_auto_welcome( $enabled ) {
		return Claim::creating() && ! self::$welcome ? false : $enabled;
	}

	/**
	 * `woocommerce_reset_password_notification` priority 1: open the user's locale and page language.
	 *
	 * @param mixed $user_login Login.
	 */
	public function open_reset( $user_login = '' ): void {
		$user = is_string( $user_login ) && '' !== $user_login ? get_user_by( 'login', $user_login ) : false;
		$this->open( $user instanceof \WP_User ? Lang::of_user( (int) $user->ID ) : '' );
	}

	/**
	 * Open a language for a Woo mail (locale + account page id).
	 *
	 * @param string $lang Slug.
	 */
	private function open( string $lang ): void {
		self::$switched[] = '' !== $lang && Lang::switch_to( $lang );
		self::$page_lang  = $lang;
	}

	/**
	 * Close what open() / open_reset() opened.
	 */
	public function close(): void {
		self::$page_lang = '';
		if ( array_pop( self::$switched ) ) {
			restore_previous_locale();
		}
	}

	/**
	 * `woocommerce_get_myaccount_page_id` priority 99: the twin of the mail language while a Woo account mail is built.
	 *
	 * @param mixed $page_id Page id.
	 * @return mixed
	 */
	public function page_id( $page_id ) {
		if ( '' === self::$page_lang ) {
			return $page_id;
		}
		$pll  = Lang::pll();
		$base = (int) get_option( 'woocommerce_myaccount_page_id', 0 );
		$twin = null !== $pll && $base > 0 ? $pll->translate_post( $base, self::$page_lang ) : 0;
		return $twin > 0 ? $twin : $page_id;
	}

	/**
	 * Subject of the Woo account mails re-resolved in the active locale (a customised subject is kept).
	 *
	 * @param mixed $subject Subject.
	 * @param mixed $obj     Object.
	 * @param mixed $email   WC_Email.
	 * @return mixed
	 */
	public function subject( $subject, $obj = null, $email = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( $email instanceof \WC_Email && ! $this->customised( $email, 'subject' ) ) {
			return $email->format_string( $email->get_default_subject() );
		}
		return $subject;
	}

	/**
	 * Additional content ("Thanks for reading.") of the Woo account mails re-resolved in the active locale (a customised text is kept).
	 * Woo caches the default at the first form-field build, in whatever locale that was (TASK-069: a RU reset mail ended in Ukrainian).
	 *
	 * @param mixed $content Content.
	 * @param mixed $obj     Object.
	 * @param mixed $email   WC_Email.
	 * @return mixed
	 */
	public function additional_content( $content, $obj = null, $email = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( $email instanceof \WC_Email && method_exists( $email, 'get_default_additional_content' ) && ! $this->customised( $email, 'additional_content' ) ) {
			return $email->format_string( $email->get_default_additional_content() );
		}
		return $content;
	}

	/**
	 * Heading of the Woo account mails re-resolved in the active locale (a customised heading is kept).
	 *
	 * @param mixed $heading Heading.
	 * @param mixed $obj     Object.
	 * @param mixed $email   WC_Email.
	 * @return mixed
	 */
	public function heading( $heading, $obj = null, $email = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( $email instanceof \WC_Email && ! $this->customised( $email, 'heading' ) ) {
			return $email->format_string( $email->get_default_heading() );
		}
		return $heading;
	}

	private function customised( \WC_Email $email, string $field ): bool {
		$saved = get_option( $email->get_option_key(), [] );
		return is_array( $saved ) && isset( $saved[ $field ] ) && '' !== trim( (string) $saved[ $field ] );
	}

	/**
	 * Build (inside the recipient locale) and send one of our mails through the Woo wrapper.
	 *
	 * @param string   $to    Recipient.
	 * @param string   $lang  Language slug.
	 * @param callable $build Returns `subject`, `heading`, `lines` (plain strings), `button` [ label, url ], `after` (plain strings).
	 */
	private static function send( string $to, string $lang, callable $build ): bool {
		if ( ! is_email( $to ) || ! function_exists( 'WC' ) ) {
			return false;
		}
		$switched = '' !== $lang && Lang::switch_to( $lang );
		$failed   = false;
		$capture  = static function () use ( &$failed ): void {
			$failed = true;
		};
		add_action( 'wp_mail_failed', $capture );
		try {
			$parts = $build();
			$html  = '';
			foreach ( (array) $parts['lines'] as $line ) {
				$html .= '<p>' . esc_html( (string) $line ) . '</p>';
			}
			if ( ! empty( $parts['button'][1] ) ) {
				$html .= sprintf(
					'<p><a href="%1$s" style="display:inline-block;padding:12px 20px;border-radius:6px;background:#1f2937;color:#ffffff;text-decoration:none;font-weight:600;">%2$s</a></p><p style="word-break:break-all;font-size:13px;">%3$s</p>',
					esc_url( (string) $parts['button'][1] ),
					esc_html( (string) $parts['button'][0] ),
					esc_html( (string) $parts['button'][1] )
				);
			}
			foreach ( (array) $parts['after'] as $line ) {
				$html .= '<p>' . make_clickable( esc_html( (string) $line ) ) . '</p>';
			}
			$mailer = WC()->mailer();
			$body   = $mailer->wrap_message( (string) $parts['heading'], $html );
			$sent   = (bool) $mailer->send( $to, wp_specialchars_decode( (string) $parts['subject'] ), $body );
		} catch ( \Throwable $e ) {
			unset( $e );
			$sent = false;
		} finally {
			remove_action( 'wp_mail_failed', $capture );
			if ( $switched ) {
				restore_previous_locale();
			}
		}
		return $sent && ! $failed;
	}

	private static function site_name(): string {
		return wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}
}
