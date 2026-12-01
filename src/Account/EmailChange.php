<?php
/**
 * Verified, neutral e-mail change of the Woo edit-account form (TASK-052a round 5, SEC-086 / SEC-087).
 *
 * Request (`Passwords::pre_save_account`, after the current password + per-user and per-IP buckets): the posted address is NEVER saved by Woo
 * (the old one stays active, Woo never runs its "already registered" check) and the page always says the same «we sent a confirmation link to
 * the new address». After a successful save `request()` queues ONE job `vextra/account/send_email_change` (args = user id, the new address
 * sealed with the server key, language). The job sends nothing at all when the new address already belongs to an account (the requester
 * learns nothing; the owner of that address is not bothered); otherwise it issues a single-use 24 h claim-style token (kind `change`, bound to
 * the user id and to an HMAC of the CURRENT address) and mails the link `<account page>/?vx-email-confirm=<token>` to the NEW address.
 *
 * Confirm (`template_redirect` 4, account page): only for the logged-in owner of the token (a logged-out visit, e.g. a mail scanner prefetch,
 * changes nothing and keeps the token; another account = refused, token kept). The token is consumed, the address re-checked (still free,
 * current address unchanged since the request), then `wp_update_user()` + Woo billing e-mail, the verified-address HMAC follows, and the OLD
 * address gets the "e-mail changed" notice (core's own change mail is off for this path). Every failure = one neutral «link invalid» notice.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

use Vextra\Core\Guard\Failsafe;
use Vextra\Core\Support\Log;

final class EmailChange {

	public const JOB   = 'vextra/account/send_email_change';
	public const PARAM = 'vx-email-confirm';
	public const KIND  = 'change';

	public function register(): void {
		$this->register_jobs();
		add_action( 'template_redirect', [ $this, 'confirm' ], 4 );
	}

	/**
	 * Job handler (also under WP-CLI).
	 */
	public function register_jobs(): void {
		add_action( self::JOB, [ $this, 'job' ], 10, 3 );
	}

	/**
	 * The neutral answer of an e-mail change request.
	 *
	 * @param bool $combined True when other account fields were saved in the same request.
	 */
	public static function sent_text( bool $combined = false ): string {
		if ( $combined ) {
			return __( 'Інші дані збережено. На нову адресу надіслано посилання для підтвердження, поки що діє поточна адреса.', 'vextra-core' );
		}
		return __( 'Ми надіслали посилання для підтвердження на нову адресу. До підтвердження діє поточний e-mail.', 'vextra-core' );
	}

	/**
	 * Queue the confirmation mail for a user (never throws, never reports anything).
	 *
	 * @param int    $user_id User.
	 * @param string $email   Requested new address (format-valid).
	 * @param string $lang    Language slug of the request.
	 */
	public static function request( int $user_id, string $email, string $lang ): void {
		Failsafe::run(
			'account-email-change',
			static function () use ( $user_id, $email, $lang ): void {
				$box  = Tokens::seal_server( [ 'email' => strtolower( trim( $email ) ) ] );
				$args = [ $user_id, $box, Lang::valid( $lang ) ];
				if ( '' === $box ) {
					return;
				}
				if ( function_exists( 'as_enqueue_async_action' ) && (int) as_enqueue_async_action( self::JOB, $args, ClaimRequest::GROUP ) > 0 ) {
					return;
				}
				add_action( 'shutdown', static fn() => ( new self() )->job( ...$args ), 1 );
			}
		);
	}

	/**
	 * Job `vextra/account/send_email_change`.
	 *
	 * @param mixed $user_id User.
	 * @param mixed $box     Sealed new address.
	 * @param mixed $lang    Language slug.
	 */
	public function job( $user_id = 0, $box = '', $lang = '' ): void {
		$user = is_numeric( $user_id ) ? get_userdata( (int) $user_id ) : false;
		$data = Tokens::open_server( $box );
		$new  = is_array( $data ) && isset( $data['email'] ) && is_string( $data['email'] ) ? $data['email'] : '';
		if ( ! $user instanceof \WP_User || ! is_email( $new ) ) {
			return;
		}
		if ( false !== email_exists( $new ) ) {
			return; // Taken (or already the own address): nothing is sent, nothing is revealed.
		}
		$token = Tokens::issue(
			[
				'email' => $new,
				'kind'  => self::KIND,
				'user'  => (int) $user->ID,
				'from'  => self::address_hash( (string) $user->user_email ),
				'lang'  => Lang::valid( $lang ),
			]
		);
		if ( '' === $token || ! Emails::email_change_link( $new, Lang::valid( $lang ), $token ) ) {
			Log::warning( 'E-mail change mail not sent', [ 'kind' => 'change' ], 'account' );
		}
	}

	/**
	 * `template_redirect` 4: confirmation link on the account page.
	 */
	public function confirm(): void {
		if ( ! isset( $_GET[ self::PARAM ] ) || ! function_exists( 'is_account_page' ) || ! is_account_page() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the single-use token is the credential.
			return;
		}
		$token = is_string( $_GET[ self::PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::PARAM ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		nocache_headers();
		if ( ! is_user_logged_in() ) {
			$this->notice( __( 'Увійдіть в акаунт, щоб підтвердити новий e-mail.', 'vextra-core' ), 'notice' );
			return; // A prefetch / logged-out visit never consumes the token.
		}
		$user = wp_get_current_user();
		$data = Tokens::read( $token );
		if ( null === $data || self::KIND !== ( $data['kind'] ?? '' ) || (int) ( $data['user'] ?? 0 ) !== (int) $user->ID ) {
			$this->invalid();
			return; // Another account's link stays untouched.
		}
		$new = (string) $data['email'];
		if ( ! Tokens::consume( $token ) || ! hash_equals( (string) ( $data['from'] ?? '' ), self::address_hash( (string) $user->user_email ) ) || false !== email_exists( $new ) ) {
			$this->invalid();
			return;
		}
		$old = (string) $user->user_email;
		add_filter( 'send_email_change_email', '__return_false', 999 );
		$result = wp_update_user(
			[
				'ID'         => (int) $user->ID,
				'user_email' => $new,
			]
		);
		remove_filter( 'send_email_change_email', '__return_false', 999 );
		if ( is_wp_error( $result ) ) {
			$this->invalid();
			return;
		}
		try {
			$customer = new \WC_Customer( (int) $user->ID );
			$customer->set_billing_email( $new );
			$customer->save();
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		update_user_meta( (int) $user->ID, Claim::META_EMAIL, hash_hmac( 'sha256', strtolower( $new ), wp_salt( 'auth' ) ) );
		Emails::queue_notice( (int) $user->ID, 'email', $old );
		$this->notice( __( 'E-mail змінено.', 'vextra-core' ), 'success' );
		wp_safe_redirect( wc_get_account_endpoint_url( 'edit-account' ) );
		exit;
	}

	/**
	 * HMAC of an address (the token stays valid only while the account keeps the address it had at request time).
	 *
	 * @param string $email Address.
	 */
	private static function address_hash( string $email ): string {
		return hash_hmac( 'sha256', 'vx-email-change|' . strtolower( trim( $email ) ), wp_salt( 'auth' ) );
	}

	private function invalid(): void {
		$this->notice( __( 'Посилання для зміни e-mail недійсне або застаріло.', 'vextra-core' ), 'error' );
	}

	/**
	 * Woo notice.
	 *
	 * @param string $text Text.
	 * @param string $type Notice type.
	 */
	private function notice( string $text, string $type ): void {
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( esc_html( $text ), $type );
		}
	}
}
