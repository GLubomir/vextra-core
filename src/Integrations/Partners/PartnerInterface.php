<?php
/**
 * A dropshipping partner (ADR-009). Thin on purpose: catalog and order methods are added by the tasks that need them.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners;

interface PartnerInterface {

	/**
	 * Stable machine id (e.g. `protovar`).
	 */
	public function id(): string;

	/**
	 * Human label (UA).
	 */
	public function label(): string;

	/**
	 * Are the credentials defined? Never exposes the values.
	 */
	public function is_configured(): bool;

	/**
	 * Static facts the rest of the system may branch on (carriers, payment methods, ...).
	 *
	 * @return array<string,mixed>
	 */
	public function capabilities(): array;

	/**
	 * Connection check.
	 *
	 * @return array{name:string,status:string}|\WP_Error
	 */
	public function ping(): array|\WP_Error;
}
