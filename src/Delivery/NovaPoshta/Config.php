<?php
/**
 * `wp vextra np apply-config` (TASK-073a): idempotent Woo configuration. ONE shipping zone "Україна" (country UA) with only `vx_novaposhta`;
 * COD gateway on (title / description stored in Ukrainian, translated at render by `Gateways`); bacs / cheque left alone (disabled).
 * Zones / methods created by someone else are reported, never deleted.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Delivery\NovaPoshta;

final class Config {

	public const ZONE_OPTION = 'vextra_np_zone_id';
	public const ZONE_NAME   = 'Україна';

	/**
	 * Callback.
	 *
	 * @return array{changes:string[],foreign:string[]}
	 */
	public function apply(): array {
		$report = [
			'changes' => [],
			'foreign' => [],
		];
		if ( ! class_exists( '\WC_Shipping_Zone' ) || ! function_exists( 'WC' ) ) {
			return $report;
		}

		// Zone: ours by stored id, else adopt a zone named exactly like ours that has no foreign methods, else create.
		$zone_id = (int) get_option( self::ZONE_OPTION, 0 );
		$zone    = $zone_id > 0 ? new \WC_Shipping_Zone( $zone_id ) : null;
		if ( null === $zone || 0 === (int) $zone->get_id() ) {
			$zone = new \WC_Shipping_Zone( null ); // Not 0: id 0 is Woo's "locations not covered" zone.
			$zone->set_zone_name( self::ZONE_NAME );
			$zone->set_zone_order( 0 );
			$zone->save();
			update_option( self::ZONE_OPTION, (int) $zone->get_id(), false );
			$report['changes'][] = 'shipping zone "' . self::ZONE_NAME . '" created (#' . $zone->get_id() . ')';
		}
		if ( self::ZONE_NAME !== $zone->get_zone_name() ) {
			$zone->set_zone_name( self::ZONE_NAME );
			$zone->save();
			$report['changes'][] = 'zone renamed';
		}
		$has_ua = false;
		foreach ( $zone->get_zone_locations() as $loc ) {
			if ( 'country' === $loc->type && 'UA' === $loc->code ) {
				$has_ua = true;
			}
		}
		if ( ! $has_ua ) {
			$zone->clear_locations( [ 'country' ] );
			$zone->add_location( 'UA', 'country' );
			$zone->save();
			$report['changes'][] = 'zone region = UA';
		}
		$found = false;
		foreach ( $zone->get_shipping_methods() as $instance_id => $method ) {
			if ( ShippingMethod::ID === $method->id && ! $found ) {
				$found = true;
				if ( ! $method->is_enabled() ) {
					// Public API only: a disabled instance is re-created (its only setting is the label).
					$zone->delete_shipping_method( (int) $instance_id );
					$zone->add_shipping_method( ShippingMethod::ID );
					$report['changes'][] = 'NP method re-created (was disabled)';
				}
			} else {
				$report['foreign'][] = 'method ' . $method->id . ' in zone "' . self::ZONE_NAME . '" (#' . $instance_id . ')';
			}
		}
		if ( ! $found ) {
			$zone->add_shipping_method( ShippingMethod::ID );
			$report['changes'][] = 'method vx_novaposhta added';
		}
		foreach ( \WC_Shipping_Zones::get_zones() as $other ) {
			if ( (int) $other['id'] !== (int) $zone->get_id() ) {
				$report['foreign'][] = 'zone "' . $other['zone_name'] . '" (#' . $other['id'] . ')';
			}
		}

		// COD gateway.
		$gateways = \WC()->payment_gateways() ? \WC()->payment_gateways()->payment_gateways() : [];
		if ( isset( $gateways['cod'] ) ) {
			$cod  = $gateways['cod'];
			$want = [
				'enabled'     => 'yes',
				'title'       => Gateways::TITLE_UK,
				'description' => Gateways::DESCRIPTION_UK,
			];
			foreach ( $want as $key => $value ) {
				if ( (string) $cod->get_option( $key ) !== $value ) {
					$cod->update_option( $key, $value );
					$report['changes'][] = 'cod ' . $key . ' = ' . $value;
				}
			}
			if ( [] !== (array) $cod->get_option( 'enable_for_methods', [] ) ) {
				$cod->update_option( 'enable_for_methods', [] );
				$report['changes'][] = 'cod enable_for_methods cleared';
			}
		}
		return $report;
	}
}
