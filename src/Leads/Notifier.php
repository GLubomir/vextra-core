<?php
/**
 * Notification seam (TASK-080a). After a lead is stored the Rest layer fires
 * `do_action( 'vextra/leads/created', string $type, int $id )` (`$type` = `quick_order` | `callback`, `$id` = order id / callback row id; no PII in
 * the arguments). This class is the e-mail listener; a future Telegram sender adds ANOTHER listener on the same action and reads the record by id.
 * A failure here never fails the request.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Leads;

use Vextra\Core\Guard\RateLimiter;
use Vextra\Core\Leads\Emails\CallbackEmail;
use Vextra\Core\Leads\Emails\QuickOrderEmail;
use Vextra\Core\Support\Log;

final class Notifier {

	public const ACTION = 'vextra/leads/created';

	public function register(): void {
		add_action( self::ACTION, [ $this, 'mail' ], 10, 2 );
	}

	/**
	 * SEC-141: the store-wide ceiling fired. ONE owner alert per hour (e-mail + log line); the ceiling itself stays. No PII.
	 *
	 * @param string $kind `quick` | `callback`.
	 */
	public static function cap_alert( string $kind ): void {
		try {
			$hit = RateLimiter::hit( 'leads_cap_alert', $kind, 1, HOUR_IN_SECONDS );
			if ( ! $hit['allowed'] ) {
				return;
			}
			Log::error( 'Leads store-wide ceiling reached (possible flood): ' . $kind, [ 'kind' => $kind ], 'leads' );
			do_action( 'vextra/leads/cap_reached', $kind ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- our own namespaced hook.
			$new = get_option( 'woocommerce_new_order_settings', [] );
			$to  = is_array( $new ) ? trim( (string) ( $new['recipient'] ?? '' ) ) : '';
			$to  = '' !== $to ? $to : (string) get_option( 'admin_email' );
			wp_mail(
				$to,
				'Ліміт заявок вичерпано (' . ( 'quick' === $kind ? 'швидкі замовлення' : 'передзвоніть мені' ) . ')',
				implode(
					PHP_EOL,
					[
						'Загальний ліміт заявок на годину досягнуто: нові заявки відхиляються (429).',
						'Це може бути і великий попит, і спам-атака. Перегляньте останні заявки; перевірте, що ключі Turnstile задані.',
					]
				)
			);
		} catch ( \Throwable $e ) {
			Log::warning( 'Leads cap alert failed: ' . get_class( $e ), [], 'leads' );
		}
	}

	/**
	 * E-mail the store.
	 *
	 * @param mixed $type `quick_order` | `callback`.
	 * @param mixed $id   Order id / row id.
	 */
	public function mail( $type, $id = 0 ): void {
		try {
			$email_id = 'quick_order' === $type ? QuickOrderEmail::ID : ( 'callback' === $type ? CallbackEmail::ID : '' );
			if ( '' === $email_id || ! function_exists( 'WC' ) || ! WC() ) {
				return;
			}
			foreach ( (array) WC()->mailer()->get_emails() as $email ) {
				if ( $email instanceof \WC_Email && $email->id === $email_id && method_exists( $email, 'trigger' ) ) {
					if ( ! $email->trigger( absint( $id ) ) ) {
						Log::warning( 'Lead e-mail not sent', [ 'type' => (string) $type ], 'leads' );
					}
					return;
				}
			}
		} catch ( \Throwable $e ) {
			Log::warning( 'Lead e-mail failed: ' . get_class( $e ), [ 'type' => (string) $type ], 'leads' );
		}
	}
}
