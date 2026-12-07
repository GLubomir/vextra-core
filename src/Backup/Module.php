<?php
/**
 * Backup module (TASK-070): pure-PHP streaming gzip SQL dump of the site DB (no mysqldump on OSPanel). CLI + PHP API, no web entry point.
 *
 * Docs: docs/system/modules/backup.md.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Backup;

use Vextra\Core\Contracts\ModuleInterface;

final class Module implements ModuleInterface {

	public function id(): string {
		return 'backup';
	}

	public function is_enabled(): bool {
		return true;
	}

	public function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			( new Cli( new Dumper(), new Verifier() ) )->register();
		}
	}
}
