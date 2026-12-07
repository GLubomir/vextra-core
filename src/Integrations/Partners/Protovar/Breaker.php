<?php
/**
 * Circuit breaker for the Protovar API (ADR-009 section 2). Option `vextra_pv_breaker` = {fails, open_until} (autoload off).
 *
 * 5 consecutive failures open it for 15 min (calls return vx_pv_circuit_open without HTTP). After expiry one trial call runs
 * (half-open): success closes, failure re-opens. `open_until > 0` = "needs attention" (admin notice) until a success or reset.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;

final class Breaker {

	public const OPTION    = 'vextra_pv_breaker';
	public const THRESHOLD = 5;
	public const PAUSE     = 900;

	/**
	 * Clock (unix seconds).
	 *
	 * @var callable
	 */
	private $now;

	public function __construct( ?callable $now = null ) {
		$this->now = $now ?? 'time';
	}

	/**
	 * State.
	 *
	 * @return array{fails:int,open_until:int}
	 */
	public function state(): array {
		$raw = get_option( self::OPTION, [] );
		$raw = is_array( $raw ) ? $raw : [];
		return [
			'fails'      => max( 0, (int) ( $raw['fails'] ?? 0 ) ),
			'open_until' => max( 0, (int) ( $raw['open_until'] ?? 0 ) ),
		];
	}

	/**
	 * Calls are paused right now.
	 */
	public function is_open(): bool {
		return $this->state()['open_until'] > (int) ( $this->now )();
	}

	/**
	 * Needs attention: open, or expired but not yet confirmed by a successful trial call.
	 */
	public function needs_attention(): bool {
		return $this->state()['open_until'] > 0;
	}

	public function success(): void {
		$s = $this->state();
		if ( 0 === $s['fails'] && 0 === $s['open_until'] ) {
			return;
		}
		$was_open = $s['open_until'] > 0;
		update_option(
			self::OPTION,
			[
				'fails'      => 0,
				'open_until' => 0,
			],
			false
		);
		if ( $was_open ) {
			EventLog::add( 'info', 'system', 'Circuit breaker closed (successful call).' );
		}
	}

	public function failure(): void {
		$s = $this->state();
		++$s['fails'];
		if ( $s['fails'] >= self::THRESHOLD ) {
			$s['open_until'] = (int) ( $this->now )() + self::PAUSE;
			EventLog::add( 'error', 'system', 'Circuit breaker opened: calls to Protovar paused for 15 minutes.', [ 'fails' => $s['fails'] ] );
		}
		update_option( self::OPTION, $s, false );
	}

	/**
	 * Force-close (admin button "Скинути").
	 */
	public function reset(): void {
		update_option(
			self::OPTION,
			[
				'fails'      => 0,
				'open_until' => 0,
			],
			false
		);
		EventLog::add( 'info', 'system', 'Circuit breaker reset manually.' );
	}
}
