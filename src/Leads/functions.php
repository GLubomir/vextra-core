<?php
/**
 * Public functions of the Leads module for the theme (TASK-080a). The theme wraps every call in `function_exists`.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

use Vextra\Core\Leads\Module;

if ( ! function_exists( 'vx_leads_enabled' ) ) {
	/**
	 * Is the one-click order / callback feature live (module registered, kill switch off)? The theme prints its buttons only when true.
	 */
	function vx_leads_enabled(): bool {
		return Module::active();
	}
}
