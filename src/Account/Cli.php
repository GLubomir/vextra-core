<?php
/**
 * WP-CLI `wp vextra account status|purge` (TASK-052a). Read-only status of the settings the verified sign-up relies on + live claim rows;
 * `purge` deletes expired claim tokens and stale queue rows now (the daily job does the same).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Account;

final class Cli {

	/**
	 * Woo / WP settings of the flow and the value they must hold (`wp vextra cart apply-config` writes the Woo ones).
	 */
	public const BASELINE = [
		'woocommerce_enable_myaccount_registration'   => 'yes',
		'woocommerce_registration_generate_username'  => 'yes',
		'woocommerce_registration_generate_password'  => 'yes',
		'woocommerce_enable_signup_and_login_from_checkout' => 'no',
		'woocommerce_enable_delayed_account_creation' => 'no',
		'woocommerce_enable_checkout_login_reminder'  => 'yes',
	];

	public function register(): void {
		\WP_CLI::add_command(
			'vextra account status',
			[ $this, 'status' ],
			[ 'shortdesc' => 'Account module: settings baseline, users_can_register, live claim tokens / queue rows. Read-only.' ]
		);
		\WP_CLI::add_command(
			'vextra account purge',
			[ $this, 'purge' ],
			[ 'shortdesc' => 'Delete expired claim tokens and stale claim queue rows.' ]
		);
	}

	/**
	 * Command: status.
	 */
	public function status(): void {
		$bad = 0;
		foreach ( self::BASELINE as $name => $want ) {
			$have = (string) get_option( $name, '' );
			$ok   = $have === $want;
			$bad += $ok ? 0 : 1;
			\WP_CLI::line( sprintf( '%s %s = %s (want %s)', $ok ? 'ok  ' : 'DIFF', $name, '' === $have ? '(empty)' : $have, $want ) );
		}
		$open = '0' !== (string) get_option( 'users_can_register', '0' );
		$bad += $open ? 1 : 0;
		\WP_CLI::line( sprintf( '%s users_can_register = %s (want 0)', $open ? 'DIFF' : 'ok  ', (string) get_option( 'users_can_register', '0' ) ) );
		$counts = Tokens::counts();
		\WP_CLI::line( sprintf( 'claim tokens: %d, queued claim mails: %d, module: %s', $counts['tokens'], $counts['queue'], Module::active() ? 'on' : 'off' ) );
		if ( $bad > 0 ) {
			\WP_CLI::warning( sprintf( '%d setting(s) differ: run `wp vextra cart apply-config`.', $bad ) );
			return;
		}
		\WP_CLI::success( 'Account settings match the baseline.' );
	}

	/**
	 * Command: purge.
	 */
	public function purge(): void {
		\WP_CLI::success( sprintf( 'Removed %d expired row(s).', Tokens::purge() ) );
	}
}
