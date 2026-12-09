<?php
/**
 * Partners module (TASK-071, ADR-009): partner registry, Protovar adapter, event log + prune, admin (Vextra > Protovar),
 * CLI (`wp vextra protovar`, `wp vextra price`), pricing price guard, schema upgrade, breaker notice; TASK-072: import / sync / re-price
 * Action Scheduler handlers, partner meta description, product override fields; TASK-074: order forwarding (AS job, dry_run gate), custom
 * order statuses, webhook (REST), 30-minute status poll, e-mails, order actions + "Замовлення" tab.
 *
 * Docs: docs/system/modules/protovar.md, docs/system/modules/pricing.md.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners;

use Vextra\Core\Contracts\ModuleInterface;
use Vextra\Core\Integrations\Partners\Admin\PricingAjax;
use Vextra\Core\Integrations\Partners\Admin\ProductPricingFields;
use Vextra\Core\Integrations\Partners\Admin\ProductTextBox;
use Vextra\Core\Integrations\Partners\Admin\ProtovarPage;
use Vextra\Core\Integrations\Partners\Protovar\Cli as ProtovarCli;
use Vextra\Core\Integrations\Partners\Protovar\Emails\AttentionEmail;
use Vextra\Core\Integrations\Partners\Protovar\Emails\ShippedEmail;
use Vextra\Core\Integrations\Partners\Protovar\MetaDescription;
use Vextra\Core\Integrations\Partners\Protovar\OrderActions;
use Vextra\Core\Integrations\Partners\Protovar\OrderForwarder;
use Vextra\Core\Integrations\Partners\Protovar\OrderPoll;
use Vextra\Core\Integrations\Partners\Protovar\OrderStatuses;
use Vextra\Core\Integrations\Partners\Protovar\Protovar;
use Vextra\Core\Integrations\Partners\Protovar\Reprice;
use Vextra\Core\Integrations\Partners\Protovar\Sync;
use Vextra\Core\Integrations\Partners\Protovar\TextsCli;
use Vextra\Core\Integrations\Partners\Protovar\Webhook;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Integrations\RankMath\RankMath;
use Vextra\Core\Plugin;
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
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) { // No Action Scheduler query on front-end GET (ADR-004, TASK-075).
			add_action( 'action_scheduler_init', [ EventLog::class, 'ensure_scheduled' ] );
		}

		if ( class_exists( 'WooCommerce' ) ) {
			( new PriceGuard() )->register();
			( new Sync() )->register();
			( new Reprice() )->register();
			( new OrderStatuses() )->register();
			( new OrderForwarder( $protovar->client() ) )->register();
			( new OrderPoll( $protovar->client() ) )->register();
			( new Webhook() )->register();
			add_filter( 'woocommerce_email_classes', [ self::class, 'emails' ] );
			$rank = Plugin::instance()->integration( 'rankmath' );
			$pll  = Plugin::instance()->integration( 'polylang' );
			if ( $rank instanceof RankMath && ! is_admin() ) {
				( new MetaDescription( $rank, $pll instanceof Polylang && $pll->is_ready() ? $pll : null ) )->register();
			}
		}

		if ( is_admin() ) {
			( new ProtovarPage( $protovar ) )->register();
			( new PricingAjax() )->register();
			( new ProductPricingFields() )->register();
			$pll_text = Plugin::instance()->integration( 'polylang' );
			( new ProductTextBox( $pll_text instanceof Polylang && $pll_text->is_ready() ? $pll_text : null ) )->register(); // TASK-081.
			if ( class_exists( 'WooCommerce' ) ) {
				( new OrderActions( $protovar->client() ) )->register();
			}
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			( new ProtovarCli( $protovar ) )->register();
			( new PriceCli() )->register();
			( new TextsCli() )->register(); // TASK-083.
		}
	}

	/**
	 * Register the partner e-mails (WC_Email is loaded by then).
	 *
	 * @param mixed $emails E-mail objects.
	 * @return mixed
	 */
	public static function emails( $emails ) {
		if ( is_array( $emails ) && class_exists( 'WC_Email' ) ) {
			$emails['VX_PV_Shipped']   = new ShippedEmail();
			$emails['VX_PV_Attention'] = new AttentionEmail();
		}
		return $emails;
	}
}
