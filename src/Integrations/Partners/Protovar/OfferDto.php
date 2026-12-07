<?php
/**
 * One merged feed offer (UA + RU names). Immutable.
 *
 * @package Vextra\Core
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName -- DTO property names fixed by the task spec (camelCase).

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

final class OfferDto {

	/**
	 * Constructor.
	 *
	 * @param string                              $id          Offer id.
	 * @param string                              $nameUa      Ukrainian name (`name_ua`, fallback `name`).
	 * @param string                              $nameRu      Russian name (RU feed `name`, fallback nameUa).
	 * @param float                               $price       Drop price (0 = missing / invalid).
	 * @param bool                                $available   `@available`.
	 * @param string                              $categoryId  Partner category id.
	 * @param array<int,string>                   $pictures    https URLs, trimmed.
	 * @param string                              $vendorCode  Vendor code ('' = missing).
	 * @param string                              $vendor      Vendor ('' = missing).
	 * @param string                              $description Plain text.
	 * @param array<int,array{0:string,1:string}> $params  [name, value] pairs without the drop-price param.
	 * @param bool                                $ruMissing   No RU name found (nameRu is a fallback).
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $nameUa,
		public readonly string $nameRu,
		public readonly float $price,
		public readonly bool $available,
		public readonly string $categoryId,
		public readonly array $pictures,
		public readonly string $vendorCode,
		public readonly string $vendor,
		public readonly string $description,
		public readonly array $params,
		public readonly bool $ruMissing = false,
	) {}
}
