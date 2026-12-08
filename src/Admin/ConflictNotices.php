<?php
/**
 * Admin notices for active plugin conflicts (TASK-028b). `manage_options` only, no input, no remote calls, nothing stored:
 * a notice disappears as soon as the conflict is gone.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Admin;

use Vextra\Core\Compat\Conflicts;

final class ConflictNotices {

	/**
	 * Rule registry.
	 *
	 * @var Conflicts
	 */
	private Conflicts $conflicts;

	public function __construct( Conflicts $conflicts ) {
		$this->conflicts = $conflicts;
	}

	public function register(): void {
		add_action( 'admin_notices', [ $this, 'render' ] );
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		foreach ( $this->conflicts->evaluate() as $row ) {
			if ( empty( $row['active'] ) ) {
				continue;
			}
			if ( 'staff-without-2fa' === (string) ( $row['id'] ?? '' ) && Assets::has_header_badge() ) {
				continue; // Shown as the compact badge in the page header (TASK-076a); the rule itself is unchanged.
			}
			$title = (string) $row['title'];
			if ( '' !== (string) $row['detail'] ) {
				$title .= ' (' . (string) $row['detail'] . ')';
			}
			$parts = [ Conflicts::sentence( $title ) ];
			if ( ! empty( $row['yielded'] ) ) {
				/* translators: %s: module id */
				$parts[] = Conflicts::sentence( sprintf( __( 'Модуль «%s» вимкнено.', 'vextra-core' ), (string) $row['module'] ) );
			}
			if ( '' !== (string) $row['fix_hint'] ) {
				$parts[] = Conflicts::sentence( (string) $row['fix_hint'] );
			}
			printf(
				'<div class="notice notice-%1$s"><p><strong>vextra-core:</strong> %2$s <code>%3$s</code></p></div>',
				esc_attr( ! empty( $row['blocking'] ) ? 'error' : 'warning' ),
				esc_html( implode( ' ', $parts ) ),
				esc_html( (string) $row['id'] )
			);
		}
	}
}
