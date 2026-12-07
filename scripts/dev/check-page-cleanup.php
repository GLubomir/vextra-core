<?php
/**
 * DEV ONLY (TASK-057 G2/G4). Asserts the page cleanup contracts on the local site; READ-ONLY (no data is changed).
 *
 * Run: `wp eval-file wp-content/plugins/vextra-core/scripts/dev/check-page-cleanup.php` (after `wp vextra seo cleanup-pages`).
 * The numeric ids below (10, 166, 167) are LOCAL expectations only; the command itself resolves its targets by slug / Woo option / Polylang group.
 * Safety asserts use synthetic WP_Post objects, no real page is tampered with. Exit code 1 on any FAIL.
 *
 * @package Vextra\Core
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 'wp-cli only' );
}
if ( 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'Dev scripts run only when WP_ENVIRONMENT_TYPE is "local".' );
}

use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Integrations\RankMath\RankMath;
use Vextra\Core\Plugin;
use Vextra\Core\Seo\LaunchPages;
use Vextra\Core\Seo\PageCleanup;

$fails = 0;
$check = static function ( bool $ok, string $label, string $detail = '' ) use ( &$fails ): void {
	if ( ! $ok ) {
		++$fails;
	}
	WP_CLI::log( ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( ! $ok && '' !== $detail ? ' :: ' . $detail : '' ) );
};

$post = static fn( array $over = [] ): WP_Post => new WP_Post(
	(object) array_merge(
		[
			'ID'          => 9999,
			'post_type'   => 'page',
			'post_name'   => 'refund_returns',
			'post_status' => 'draft',
			'post_parent' => 0,
		],
		$over
	)
);

// AC6: mismatch asserts (pure).
$check( '' === PageCleanup::refund_mismatch( $post(), 9999 ), 'refund: matching page accepted' );
$check( '' === PageCleanup::refund_mismatch( $post(), 0 ), 'refund: option 0 accepted' );
$check( '' !== PageCleanup::refund_mismatch( $post( [ 'post_name' => 'something-else' ] ), 9999 ), 'refund: slug mismatch refused' );
$check( '' !== PageCleanup::refund_mismatch( $post(), 12 ), 'refund: option id mismatch refused' );
$check( '' !== PageCleanup::refund_mismatch( $post( [ 'post_type' => 'product' ] ), 9999 ), 'refund: non-page refused' );
$check( '' !== PageCleanup::refund_mismatch( $post( [ 'post_parent' => 5 ] ), 9999 ), 'refund: child page refused' );
$check( '' !== PageCleanup::refund_mismatch( null, 10 ), 'refund: missing post refused' );
$dest = $post(
	[
		'ID'          => 23,
		'post_name'   => 'warranty',
		'post_status' => 'publish',
	]
);
$check( '' === PageCleanup::destination_mismatch( $dest, 10 ), 'destination: published warranty accepted' );
$check( '' !== PageCleanup::destination_mismatch( $post( [ 'ID' => 23, 'post_name' => 'warranty', 'post_status' => 'draft' ] ), 10 ), 'destination: unpublished refused' );
$check( '' !== PageCleanup::destination_mismatch( $dest, 23 ), 'destination: equal to source refused (loop)' );
$check( '' !== PageCleanup::destination_mismatch( null, 10 ), 'destination: missing refused' );
$check( '' !== PageCleanup::destination_mismatch( $post( [ 'ID' => 23, 'post_name' => 'faq', 'post_status' => 'publish' ] ), 10 ), 'destination: other slug refused' );
$check( '/warranty/' === PageCleanup::safe_path( 'http://example.test/warranty/' ), 'safe_path: local path kept' );
$check( '' === PageCleanup::safe_path( 'http://example.test//evil.test/x' ), 'safe_path: protocol-relative path refused' );
$check( '' === PageCleanup::safe_path( 'http://example.test' ), 'safe_path: empty path refused' );

// AC5: state after the command (local expectations).
$check( 'trash' === get_post_status( 10 ), 'page 10 is in the trash', (string) get_post_status( 10 ) );
$check( '' === (string) get_option( PageCleanup::REFUND_OPTION, '' ), 'Woo option refund_returns dropped' );
$check( -1 === (int) wc_get_page_id( 'refund_returns' ), 'wc_get_page_id(refund_returns) = -1 (not recreated)' );
$rm   = Plugin::instance()->integration( 'rank_math' );
$rm   = $rm instanceof RankMath ? $rm : new RankMath();
$rows = $rm->find_redirects_from( 'refund_returns' );
$warr = (int) ( new LaunchPages( Plugin::instance()->integration( 'polylang' ) instanceof Polylang ? Plugin::instance()->integration( 'polylang' ) : new Polylang() ) )->find( 'warranty' );
$check( 1 === count( $rows ), 'exactly one Rank Math redirect from refund_returns', (string) count( $rows ) );
$check( 1 === count( $rows ) && 301 === (int) $rows[0]['header_code'] && untrailingslashit( (string) get_permalink( $warr ) ) === untrailingslashit( $rows[0]['url_to'] ), 'redirect is a 301 to the warranty permalink' );
$check( [] === $rm->find_redirects_from( 'warranty' ), 'no redirect starts at the warranty path (no loop)' );

// AC7/8: blog placeholders.
foreach ( [ 166, 167 ] as $id ) {
	$check( 'publish' === get_post_status( $id ), "page $id still published" );
	$check( $rm->is_post_noindex( $id ), "page $id noindex" );
	$robots = get_post_meta( $id, 'rank_math_robots', true );
	$check( is_array( $robots ) && ! in_array( 'nofollow', $robots, true ), "page $id robots meta has no nofollow" );
}
$hits = [];
foreach ( wp_get_nav_menus() as $menu ) {
	foreach ( (array) wp_get_nav_menu_items( $menu->term_id, [ 'post_status' => 'any' ] ) as $item ) {
		if ( 'post_type' === $item->type && 'page' === $item->object && in_array( (int) $item->object_id, [ 10, 166, 167 ], true ) ) {
			$hits[] = $item->ID;
		}
	}
}
$check( [] === $hits, 'no menu item points at pages 10 / 166 / 167', implode( ',', $hits ) );

WP_CLI::log( $fails > 0 ? "FAILED: $fails" : 'ALL PASS' );
if ( $fails > 0 ) {
	WP_CLI::halt( 1 );
}
