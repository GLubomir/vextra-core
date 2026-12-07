<?php
/**
 * Partners module (TASK-071, ADR-009): partner registry, Protovar adapter, event log + prune, admin (Vextra > Protovar),
 * CLI (`wp vextra protovar`, `wp vextra price`), pricing price guard, schema upgrade, breaker notice.
 *
 * Docs: docs/system/modules/protovar.md, docs/system/modules/pricing.md.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners;

use Vextra\Core\Contracts\ModuleInterface;
use Vextra\Core\Integrations\Partners\Admin\PricingAjax;
use Vextra\Core\Integrations\Partners\Admin\ProtovarPage;
use Vextra\Core\Integrations\Partners\Protovar\Cli as ProtovarCli;
use Vextra\Core\Integrations\Partners\Protovar\Protovar;
use Vextra\Core\Pricing\Cli as PriceCli;
use Vextra\Core\Pricing\PriceGuard;
use Vextra\Core\Support\Schema;

final class Module implements ModuleInterface {

	public function id(): string {
		return 'partners';
	}

	public function is_enabled(): bool {
		return true;
	}

	public function register(): void {
		$registry = new PartnerRegistry();
		$protovar = new Protovar();
		$registry->register( $protovar );

		Schema::maybe_upgrade();

		add_action( EventLog::PRUNE_HOOK, [ EventLog::class, 'prune' ] );
		add_action( 'action_scheduler_init', [ EventLog::class, 'ensure_scheduled' ] );

		if ( class_exists( 'WooCommerce' ) ) {
			( new PriceGuard() )->register();
		}

		if ( is_admin() ) {
			( new ProtovarPage( $protovar ) )->register();
			( new PricingAjax() )->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			( new ProtovarCli( $protovar ) )->register();
			( new PriceCli() )->register();
		}
	}
}
