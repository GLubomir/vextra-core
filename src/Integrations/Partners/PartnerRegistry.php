<?php
/**
 * Registered partners by id.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners;

final class PartnerRegistry {

	/**
	 * Partners by id.
	 *
	 * @var array<string,PartnerInterface>
	 */
	private array $partners = [];

	public function register( PartnerInterface $partner ): void {
		$this->partners[ $partner->id() ] = $partner;
	}

	public function get( string $id ): ?PartnerInterface {
		return $this->partners[ $id ] ?? null;
	}

	/**
	 * All partners.
	 *
	 * @return array<string,PartnerInterface>
	 */
	public function all(): array {
		return $this->partners;
	}
}
