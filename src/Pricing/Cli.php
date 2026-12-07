<?php
/**
 * WP-CLI: `wp vextra price preview <drop> [--product=<id>] [--format=table|json]`.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Pricing;

final class Cli {

	public function register(): void {
		\WP_CLI::add_command(
			'vextra price preview',
			[ $this, 'preview' ],
			[ 'shortdesc' => 'Selling price for a drop price with the saved rules. Usage: wp vextra price preview <drop> [--product=<id>] [--format=table|json].' ]
		);
	}

	/**
	 * Preview.
	 *
	 * @param array<int,string>   $args  Positional (drop).
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function preview( array $args, array $assoc ): void {
		if ( ! isset( $args[0] ) || ! is_numeric( $args[0] ) ) {
			\WP_CLI::error( 'Usage: wp vextra price preview <drop> (a number > 0).' );
		}
		$product = isset( $assoc['product'] ) ? absint( $assoc['product'] ) : null;
		$res     = Engine::price( (float) $args[0], $product );
		if ( is_wp_error( $res ) ) {
			\WP_CLI::error( $res->get_error_message() );
		}
		$row = [
			'drop'   => (float) $args[0],
			'price'  => $res['price'],
			'markup' => $res['markup'],
			'source' => $res['source'],
			'rule'   => $res['rule'],
		];
		$fmt = isset( $assoc['format'] ) && 'json' === $assoc['format'] ? 'json' : 'table';
		\WP_CLI\Utils\format_items( $fmt, [ $row ], array_keys( $row ) );
	}
}
