<?php
/**
 * WP-CLI: `wp vextra lists setup [--dry-run]` (TASK-051a). Idempotent: sets the titles of the four list pages, makes sure their content holds the
 * theme shortcode (`[vx_wishlist]` / `[vx_compare]`) and marks them noindex in Rank Math. Pages are found by UA slug + Polylang twins, never by id;
 * no other page is touched. Safe to re-run (a second run reports `ok` for every page and changes nothing).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Lists;

use Vextra\Core\Integrations\RankMath\RankMath;
use Vextra\Core\Seo\LaunchPages;

final class Cli {

	/**
	 * UA slug => shortcode and titles per language.
	 */
	private const PAGES = [
		'wishlist' => [
			'shortcode' => '[vx_wishlist]',
			'titles'    => [
				'uk' => 'Обране',
				'ru' => 'Избранное',
			],
		],
		'compare'  => [
			'shortcode' => '[vx_compare]',
			'titles'    => [
				'uk' => 'Порівняння товарів',
				'ru' => 'Сравнение товаров',
			],
		],
	];

	/**
	 * Page finder.
	 *
	 * @var LaunchPages
	 */
	private LaunchPages $pages;

	/**
	 * Rank Math adapter (null = noindex is only forced by the robots guard).
	 *
	 * @var RankMath|null
	 */
	private ?RankMath $rank_math;

	public function __construct( LaunchPages $pages, ?RankMath $rank_math ) {
		$this->pages     = $pages;
		$this->rank_math = $rank_math;
	}

	public function register(): void {
		\WP_CLI::add_command(
			'vextra lists setup',
			[ $this, 'setup' ],
			[ 'shortdesc' => 'Idempotent setup of the wishlist / compare pages: titles, shortcode content, Rank Math noindex. Flag --dry-run only reports.' ]
		);
	}

	/**
	 * `wp vextra lists setup [--dry-run]`.
	 *
	 * @param array<int,string>   $args  Positional args (unused).
	 * @param array<string,mixed> $assoc Flags.
	 */
	public function setup( $args = [], $assoc = [] ): void {
		unset( $args );
		$dry     = ! empty( $assoc['dry-run'] );
		$changed = 0;
		$found   = 0;
		foreach ( self::PAGES as $slug => $def ) {
			foreach ( $this->pages->pair( $slug ) as $lang => $post_id ) {
				$post_id = (int) $post_id;
				$post    = $post_id > 0 ? get_post( $post_id ) : null;
				if ( ! $post instanceof \WP_Post || 'page' !== $post->post_type ) {
					continue;
				}
				++$found;
				$todo   = [];
				$update = [ 'ID' => $post_id ];
				$title  = $def['titles'][ (string) $lang ] ?? '';
				if ( '' !== $title && $post->post_title !== $title ) {
					$update['post_title'] = $title;
					$todo[]               = 'title';
				}
				if ( false === strpos( (string) $post->post_content, $def['shortcode'] ) ) {
					$update['post_content'] = $def['shortcode'];
					$todo[]                 = 'content';
				}
				if ( null !== $this->rank_math && ! $this->rank_math->is_post_noindex( $post_id ) ) {
					$todo[] = 'robots';
				}
				if ( array() !== $todo && ! $dry ) {
					if ( count( $update ) > 1 ) {
						$done = wp_update_post( $update, true );
						if ( is_wp_error( $done ) ) {
							\WP_CLI::warning( sprintf( 'Page %d (%s / %s): update failed: %s', $post_id, $slug, (string) $lang, $done->get_error_message() ) );
							continue;
						}
					}
					if ( null !== $this->rank_math ) {
						$this->rank_math->set_post_noindex( $post_id );
					}
				}
				$changed += array() === $todo ? 0 : 1;
				\WP_CLI::log( sprintf( 'Page %d (%s / %s): %s', $post_id, $slug, (string) $lang, array() === $todo ? 'ok' : ( $dry ? 'would change ' : 'changed ' ) . implode( ', ', $todo ) ) );
			}
		}
		LaunchPages::forget_list_ids();
		if ( 0 === $found ) {
			\WP_CLI::warning( 'No wishlist / compare pages found (slugs wishlist, compare).' );
			return;
		}
		\WP_CLI::success( sprintf( '%d page(s) found, %d %s.', $found, $changed, $dry ? 'to change' : 'changed' ) );
	}
}
