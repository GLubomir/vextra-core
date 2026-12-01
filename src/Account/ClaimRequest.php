<?php
/**
 * The ONE entry of the verified sign-up (TASK-052a): both the register form and the thank-you offer end here. The request thread never
 * looks at account existence: it validates the e-mail format (caller), counts the e-mail bucket and the global ceiling, stores the sealed
 * payload and queues ONE Action Scheduler action `vextra/account/send_claim` (group `vextra-account`, args = [ e-mail HMAC ], deduped while
 * pending). Every caller then answers with `text()`, whatever happened. The job decides: no account -> claim link mail (token), account ->
 * "you already have an account" mail (login + lost-password links, no token). Mail goes only to that address.
 *
 * Buckets (keys = HMAC of the normalised e-mail, never the address), counted the same whatever the account state (round 5, SEC-090): a mail to
 * the address within `dedupe_window` (15 min) or a pending job = no new mail and NO quota spent; `acct_email` 3 / 24 h per (address, client IP)
 * pair, so a stranger cannot burn the owner's quota; `acct_email_all` 10 / 24 h per address (nuisance ceiling); `acct_claim_all` store-wide
 * per hour. Over a bucket = no mail, same answer, one sampled log line with the reason only.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

use Vextra\Core\Guard\CheckoutThrottle;
use Vextra\Core\Guard\ClientIp;
use Vextra\Core\Guard\Failsafe;
use Vextra\Core\Guard\RateLimiter;
use Vextra\Core\Guard\Responder;
use Vextra\Core\Integrations\WooCommerce\WooCommerce;
use Vextra\Core\Plugin;
use Vextra\Core\Security\Store;
use Vextra\Core\Support\Log;

final class ClaimRequest {

	public const JOB     = 'vextra/account/send_claim';
	public const GROUP   = 'vextra-account';
	public const SOURCES = [ 'register', 'offer' ];

	/**
	 * Max length of an accepted address.
	 */
	public const MAX_LENGTH = 100;

	/**
	 * The neutral answer of both entries (UA source / RU translation).
	 */
	public static function text(): string {
		return __( 'Якщо адресу можна використати, ми надіслали лист із посиланням. Воно діє 24 години.', 'vextra-core' );
	}

	/**
	 * Inline format error (the only distinguishable answer: it depends on the text typed, never on existence).
	 */
	public static function format_text(): string {
		return __( 'Введіть коректну адресу e-mail латиницею, до 100 символів.', 'vextra-core' );
	}

	/**
	 * Clean + validate an address as typed. '' = rejected (format only).
	 *
	 * @param mixed $raw Posted value (unslashed).
	 */
	public static function clean( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$email = trim( $raw );
		if ( '' === $email || strlen( $email ) > self::MAX_LENGTH || 1 === preg_match( '/[^\x21-\x7E]/', $email ) ) {
			return ''; // Empty, too long, spaces inside, non-ASCII (IDN) or control characters.
		}
		$clean = sanitize_email( $email );
		return '' !== $clean && $clean === $email && is_email( $clean ) ? strtolower( $clean ) : '';
	}

	/**
	 * Count, store and queue. Never reveals anything; never throws.
	 *
	 * @param string $email    Address from clean() (or the order's billing e-mail).
	 * @param string $source   `register` | `offer`.
	 * @param string $lang     Language slug of the request / order.
	 * @param int    $order_id Order of the offer (0 for the register form).
	 */
	public static function submit( string $email, string $source, string $lang, int $order_id = 0 ): void {
		Failsafe::run( 'account-claim-submit', static fn() => self::queue( $email, $source, $lang, $order_id ) );
	}

	/**
	 * Job handlers (also under WP-CLI, where Action Scheduler runs queued actions).
	 */
	public function register_jobs(): void {
		add_action( self::JOB, [ $this, 'job' ], 10, 1 );
	}

	/**
	 * Job `vextra/account/send_claim`.
	 *
	 * @param mixed $key E-mail HMAC (the only argument).
	 */
	public function job( $key = '' ): void {
		if ( ! is_string( $key ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $key ) ) {
			return;
		}
		$data = Tokens::take_queue( $key );
		if ( null === $data || ! isset( $data['email'] ) || ! is_string( $data['email'] ) || ! is_email( $data['email'] ) ) {
			return;
		}
		$email = (string) $data['email'];
		$lang  = Lang::valid( $data['lang'] ?? '' );
		$ok    = false;
		if ( false !== email_exists( $email ) ) {
			$ok = Emails::already_registered( $email, $lang );
		} else {
			$token = Tokens::issue(
				[
					'email'  => $email,
					'lang'   => $lang,
					'source' => in_array( $data['source'] ?? '', self::SOURCES, true ) ? (string) $data['source'] : 'register',
					'order'  => absint( $data['order'] ?? 0 ),
				]
			);
			$ok    = '' !== $token && Emails::claim_link( $email, $lang, $token );
		}
		if ( ! $ok ) {
			Log::warning( 'Claim mail not sent', [ 'ref' => substr( $key, 0, 12 ) ], 'account' );
			return;
		}
		// Same marker for both kinds of mail: the request thread never learns which one went out.
		RateLimiter::hit( 'acct_sent', Store::subject( 'e:' . Config::email_key( CheckoutThrottle::normalise_email( $email ) ) ), 1, max( 60, Config::get( 'dedupe_window' ) ) );
	}

	/**
	 * Was a claim / already-registered mail sent to this address within `dedupe_window`?
	 *
	 * @param string $key E-mail HMAC.
	 */
	private static function recently_mailed( string $key ): bool {
		return RateLimiter::peek( 'acct_sent', Store::subject( 'e:' . $key ), 1 )['count'] > 0;
	}

	/**
	 * Request-thread work (inside Failsafe).
	 *
	 * @param string $email    Address.
	 * @param string $source   Entry.
	 * @param string $lang     Language.
	 * @param int    $order_id Order (offer).
	 */
	private static function queue( string $email, string $source, string $lang, int $order_id ): void {
		$norm = CheckoutThrottle::normalise_email( $email );
		if ( '' === $norm ) {
			return;
		}
		$key = Config::email_key( $norm );
		$woo = Plugin::instance()->integration( 'woocommerce' );
		$as  = $woo instanceof WooCommerce && $woo->has_action_scheduler();
		// SEC-090: a mail of the last `dedupe_window` (or a pending job) for this address = nothing new and NO quota spent.
		if ( self::recently_mailed( $key ) || ( $as && as_has_scheduled_action( self::JOB, [ $key ], self::GROUP ) ) ) {
			Responder::log( 'dedupe', 'claim-' . $source, 'account' );
			return;
		}
		if ( ! RateLimiter::hit( 'acct_email', Store::subject( 'e:' . $key . '|' . ClientIp::hash() ), Config::get( 'email_limit' ), Config::get( 'email_window' ) )['allowed'] ) {
			Responder::log( 'email-limit', 'claim-' . $source, 'account' );
			return;
		}
		if ( ! RateLimiter::hit( 'acct_email_all', Store::subject( 'e:' . $key ), Config::get( 'email_cap' ), Config::get( 'email_window' ) )['allowed'] ) {
			Responder::log( 'email-cap', 'claim-' . $source, 'account' );
			return;
		}
		if ( ! RateLimiter::hit( 'acct_claim_all', Store::subject( 'all' ), Config::get( 'global_limit' ), Config::get( 'global_window' ) )['allowed'] ) {
			Responder::log( 'global-limit', 'claim-' . $source, 'account' );
			return;
		}

		$payload = [
			'email'  => $email,
			'lang'   => Lang::valid( $lang ),
			'source' => in_array( $source, self::SOURCES, true ) ? $source : 'register',
			'order'  => max( 0, $order_id ),
		];
		if ( ! Tokens::put_queue( $key, $payload ) ) {
			Log::warning( 'Claim payload not stored', [ 'ref' => substr( $key, 0, 12 ) ], 'account' );
			return;
		}
		if ( $as && $woo instanceof WooCommerce && $woo->enqueue_async_action( self::JOB, [ $key ], self::GROUP ) ) {
			return;
		}
		// No Action Scheduler (degraded): send after the response, parity of the answer text kept, timing parity not guaranteed.
		add_action( 'shutdown', static fn() => ( new self() )->job( $key ), 1 );
	}
}
