<?php
/**
 * DEV ONLY (TASK-083). Checks of the texts worklist, bulk actions, categories view, CSV export / import (dry run + apply), overlap check,
 * `_vx_feed_text` storage, CLI and the admin-post security on the LOCAL site.
 *
 * Run: `wp eval-file wp-content/plugins/vextra-core/scripts/dev/check-texts-83.php`
 * Writes only fixtures titled / slugged `t083...` (UA simple products + RU twins, one variable parent, 2 categories + RU twins, 2 users,
 * ~5 000 raw export rows `t083-bulk-N`); every id is recorded from a SUCCESSFUL create (id > 1, prefix asserted) and deleted at the end by id
 * (also on a fatal, via the shutdown registry). Real / demo products are only read. Sync write sites are driven through
 * `ProductBuilder::create()/update()` with crafted offers (no network). A DB dump (`protovar-t083`) is taken before the first write.
 * Prints FAIL lines + a summary; exit code 1 on any FAIL.
 *
 * @package Vextra\Core
 */

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, WordPress.DB.DirectDatabaseQuery, WordPress.WP.AlternativeFunctions, WordPress.Security

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 'wp-cli only' );
}
if ( 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'Dev scripts run only when WP_ENVIRONMENT_TYPE is "local".' );
}

use Vextra\Core\Admin\CategoryCatalogFields;
use Vextra\Core\Integrations\Partners\Admin\ProductTextBox;
use Vextra\Core\Integrations\Partners\Admin\TextsTab;
use Vextra\Core\Integrations\Partners\Protovar\CategoryMap;
use Vextra\Core\Integrations\Partners\Protovar\Images;
use Vextra\Core\Integrations\Partners\Protovar\OfferDto;
use Vextra\Core\Integrations\Partners\Protovar\ProductBuilder;
use Vextra\Core\Integrations\Partners\Protovar\Sync;
use Vextra\Core\Integrations\Partners\Protovar\TextBulk;
use Vextra\Core\Integrations\Partners\Protovar\TextOverlap;
use Vextra\Core\Integrations\Partners\Protovar\TextQuery;
use Vextra\Core\Integrations\Partners\Protovar\TextsCli;
use Vextra\Core\Integrations\Partners\Protovar\TextsCsv;
use Vextra\Core\Integrations\Partners\Protovar\TextState;
use Vextra\Core\Multilang\ProductSync;
use Vextra\Core\Pricing\Rules;
use Vextra\Core\Seo\ProductIndexGate;

global $wpdb;

$fails = 0;
$total = 0;
$ok    = static function ( bool $cond, string $label ) use ( &$fails, &$total ): void {
	++$total;
	if ( ! $cond ) {
		++$fails;
		echo "FAIL: $label\n";
	}
};
$note = static function ( string $s ): void {
	echo "NOTE: $s\n";
};
$pll = \Vextra\Core\Plugin::instance()->integration( 'polylang' );

// ---------------------------------------------------------------- Registry of created ids + cleanup on every exit.
$made_posts = [];
$made_users = [];
$made_terms = [];
$made_files = [];
$cleanup    = static function () use ( &$made_posts, &$made_users, &$made_terms, &$made_files, $wpdb ): void {
	foreach ( array_reverse( array_unique( $made_posts ) ) as $id ) {
		$post = get_post( (int) $id );
		if ( (int) $id > 1 && $post instanceof WP_Post && 'product' === $post->post_type && ( str_contains( strtolower( (string) $post->post_title ), 't083' ) || '1' === (string) get_post_meta( (int) $id, '_t083_fixture', true ) ) ) {
			wp_delete_post( (int) $id, true );
		}
	}
	$made_posts = [];
	foreach ( $made_users as $uid ) {
		$u = get_userdata( (int) $uid );
		if ( (int) $uid > 1 && $u instanceof WP_User && str_starts_with( $u->user_login, 't083' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( (int) $uid );
		}
	}
	$made_users = [];
	foreach ( $made_terms as $tid ) {
		$t = get_term( (int) $tid, 'product_cat' );
		if ( (int) $tid > 1 && $t instanceof WP_Term && str_starts_with( strtolower( $t->name ), 't083' ) ) {
			wp_delete_term( (int) $tid, 'product_cat' );
		}
	}
	$made_terms = [];
	foreach ( $made_files as $f ) {
		if ( is_file( $f ) && str_contains( basename( $f ), 't083' ) ) {
			wp_delete_file( $f );
		}
	}
	$made_files = [];
};
register_shutdown_function( $cleanup );
$track = static function ( int $id ) use ( &$made_posts ): int {
	if ( $id > 1 ) {
		$made_posts[] = $id;
		update_post_meta( $id, '_t083_fixture', '1' ); // Marker: a fixture renamed to a formula-like title is still recognised.
	}
	return $id;
};

// Leftovers of an aborted earlier run (title prefix t083, recorded-by-name only; raw bulk rows are removed by id below).
foreach ( $wpdb->get_col( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'product' AND ( p.post_title LIKE '%t083%' OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_t083_fixture') ) AND p.post_title NOT LIKE 't083-bulk-%'" ) as $old ) {
	$made_posts[] = (int) $old;
}
$bulk_old = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('product','post') AND post_title LIKE 't083-bulk-%' AND ID > 1" ) );
if ( array() !== $bulk_old ) {
	$in = implode( ',', $bulk_old );
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ($in)" );
	$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ($in) AND post_title LIKE 't083-bulk-%'" );
}
$cleanup();

// ---------------------------------------------------------------- Environment.
$term = 0;
foreach ( CategoryMap::importable() as $t ) {
	if ( \Vextra\Core\Catalog\TermPair::in_language( (int) $t, 'ru' ) > 0 ) {
		$term = (int) $t;
		break;
	}
}
$ok( $term > 0 && null !== $pll, 'environment: mapped category with RU twin + Polylang ready' );
if ( $term <= 0 || null === $pll ) {
	exit( 1 );
}
$d = Sync::dump( 'protovar-t083' );
$ok( ! is_wp_error( $d ), 'DB dump before the first write' );
$rules   = Rules::load();
$builder = new ProductBuilder( $pll, new Images( $pll ) );
$q       = new TextQuery( $pll );
$csv     = new TextsCsv( $pll, $q );
$bulk    = new TextBulk( $pll );
wp_set_current_user( 1 );
$def = $pll->default_language();
$ruc = 'ru';

$long   = static fn( int $n ): string => mb_substr( str_repeat( 'Опис тестового товару t083 для перевірки списку текстів. ', 14 ), 0, $n );
$params = static fn( int $n ): array => array_slice( [ [ 'Матеріал', 'Пластик' ], [ 'Потужність', '5 Вт' ], [ 'Країна виробник', 'Китай' ], [ 'Живлення', 'USB' ] ], 0, $n );
$offer  = static fn( string $id, string $name, string $desc, float $price = 150.0, bool $avail = true, ?array $par = null ): OfferDto => new OfferDto( $id, $name, $name . ' ru', $price, $avail, '1', [], 'T083-' . $id, '', $desc, $par ?? $params( 4 ) );
$mk     = static function ( OfferDto $o ) use ( $builder, $term, $rules, $track, $ok ): array {
	$r = $builder->create( $o, $term, $builder->plan( $o, $term ), $rules );
	if ( is_wp_error( $r ) ) {
		$ok( false, 'create ' . $o->id . ': ' . $r->get_error_message() );
		return [ 0, 0 ];
	}
	return [ $track( (int) $r['id'] ), $track( (int) $r['ru'] ) ];
};
$upd    = static function ( int $ua, OfferDto $o ) use ( $builder, $term, $rules ): array {
	return $builder->update( wc_get_product( $ua ), $o, $term, $builder->plan( $o, $term ), $rules );
};
$meta   = static fn( int $id, string $k ): string => (string) get_post_meta( $id, $k, true );
$set    = static function ( int $id, string $html ): void {
	wp_update_post(
		[
			'ID'           => $id,
			'post_content' => $html,
		]
	);
};
$snap   = static function ( array $ids ) use ( $meta, $wpdb ): string {
	$out = [];
	foreach ( $ids as $id ) {
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key LIKE %s ORDER BY meta_key", $id, '\_vx\_%' ), ARRAY_A );
		$out[ $id ] = [ crc32( (string) get_post_field( 'post_content', $id ) ), $rows ];
	}
	return md5( (string) wp_json_encode( $out ) );
};
$render = static function ( array $get ) use ( $pll ): string {
	$old  = $_GET;
	$_GET = $get;
	ob_start();
	( new TextsTab( $pll ) )->render();
	$html = (string) ob_get_clean();
	$_GET = $old;
	return $html;
};

// ---------------------------------------------------------------- Fixtures: states / tiers / lang / thin / gate spread.
[ $a_ua, $a_ru ] = $mk( $offer( 'a', 't083 Alpha', $long( 200 ) ) );   // feed.
[ $b_ua, $b_ru ] = $mk( $offer( 'b', 't083 Bravo', $long( 200 ) ) );   // -> ai_draft T1.
[ $c_ua, $c_ru ] = $mk( $offer( 'c', '=HYPERLINK("t083")', $long( 220 ) ) ); // -> reviewed (formula-like name).
[ $d_ua, $d_ru ] = $mk( $offer( 'd', 't083 Delta', 'Короткий.' ) );    // thin feed.
$ok( min( $a_ua, $a_ru, $b_ua, $b_ru, $c_ua, $c_ru, $d_ua, $d_ru ) > 1, 'fixtures created (4 UA + 4 RU twins)' );
wp_update_post( [ 'ID' => $c_ua, 'post_title' => '=HYPERLINK("t083")' ] ); // Formula-like name (cleanup recognises it by the fixture marker meta).
$fix = [ $a_ua, $a_ru, $b_ua, $b_ru, $c_ua, $c_ru, $d_ua, $d_ru ];

// Variable parent (UA) with its own state.
$vp = new WC_Product_Variable();
$vp->set_name( 't083 Variable' );
$vp->set_status( 'draft' );
$vp->update_meta_data( '_vx_partner', 'protovar' );
$vp->set_category_ids( [ $term ] );
TextState::apply_feed_text( $vp, $long( 180 ) );
$v_id = $track( (int) $vp->save() );
$ok( $v_id > 1, 'variable parent fixture created' );
$pll->set_post_language( $v_id, $def );
$fix[] = $v_id;

$ai = static function ( int $id, string $state, string $tier, ?string $text = null, ?int $reviewer = null ) use ( $set ): void {
	if ( null !== $text ) {
		$set( $id, $text );
	}
	$p = wc_get_product( $id );
	$p->update_meta_data( ProductBuilder::META_SOURCE, $state );
	if ( '' !== $tier ) {
		$p->update_meta_data( TextState::META_TIER, $tier );
	}
	if ( null !== $reviewer ) {
		$p->update_meta_data( TextState::META_REVIEWER, (string) $reviewer );
		$p->update_meta_data( TextState::META_AT, current_time( 'mysql' ) );
	}
	$p->update_meta_data( TextState::META_LOCK_TEXT, '1' );
	TextState::write_thin( $p, (string) get_post_field( 'post_content', $id ) );
	ProductIndexGate::batch( $id, static fn() => $p->save_meta_data() );
};
$ai( $b_ua, 'ai_draft', 'T1', $long( 210 ) );
$ai( $c_ua, 'reviewed', 'T2', $long( 230 ), 1 );

// ---------------------------------------------------------------- AC1: counters = independent SQL (correlated sub-selects + Polylang API).
$indep = static function () use ( $wpdb, $pll ): array {
	$rows = $wpdb->get_results(
		"SELECT p.ID,
			(SELECT m.meta_value FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_vx_desc_source' LIMIT 1) AS st,
			(SELECT m.meta_value FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_vx_text_tier' LIMIT 1) AS tr,
			(SELECT m.meta_value FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_vx_thin' LIMIT 1) AS thin,
			(SELECT m.meta_value FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_vx_idx' LIMIT 1) AS idx,
			(SELECT m.meta_value FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_vx_ru_untranslated' LIMIT 1) AS ru
		 FROM {$wpdb->posts} p WHERE p.post_type = 'product' AND p.post_status IN ('publish','draft','pending','private')
		 AND (SELECT COUNT(*) FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_vx_partner' AND m.meta_value = 'protovar') > 0",
		ARRAY_A
	);
	$out = [];
	foreach ( $rows as $r ) {
		$st    = in_array( (string) $r['st'], TextState::SOURCES, true ) ? (string) $r['st'] : 'feed';
		$out[] = [
			'id'    => (int) $r['ID'],
			'state' => $st,
			'tier'  => in_array( (string) $r['tr'], TextState::TIERS, true ) ? (string) $r['tr'] : 'none',
			'thin'  => '' !== (string) $r['thin'] && '0' !== (string) $r['thin'],
			'gate'  => '1' === (string) $r['idx'],
			'ru'    => '1' === (string) $r['ru'],
			'lang'  => $pll->post_language( (int) $r['ID'] ),
		];
	}
	return $out;
};
$data = $indep();
$c    = $q->counters();
$ok( $c['total'] === count( $data ), 'AC1 total = independent SQL (' . count( $data ) . ')' );
$sl = [];
foreach ( $data as $r ) {
	$sl[ $r['state'] ][ $r['lang'] ] = ( $sl[ $r['state'] ][ $r['lang'] ] ?? 0 ) + 1;
}
$a = $sl;
$b = $c['state'];
ksort( $a );
ksort( $b );
foreach ( $a as &$x ) {
	ksort( $x );
}
foreach ( $b as &$x ) {
	ksort( $x );
}
unset( $x );
$ok( $a === $b, 'AC1 state x language counters = SQL ' . wp_json_encode( $b ) );
$tc = [];
foreach ( $data as $r ) {
	$tc[ $r['tier'] ] = ( $tc[ $r['tier'] ] ?? 0 ) + 1;
}
ksort( $tc );
$ct = $c['tier'];
ksort( $ct );
$ok( $tc === $ct, 'AC1 tier counters = SQL' );
$ok( count( array_filter( $data, static fn( $r ) => $r['thin'] ) ) === $c['thin']['yes'] && count( array_filter( $data, static fn( $r ) => ! $r['thin'] ) ) === $c['thin']['no'], 'AC1 thin counters = SQL' );
$ok( count( array_filter( $data, static fn( $r ) => $r['gate'] ) ) === $c['gate']['yes'] && count( array_filter( $data, static fn( $r ) => ! $r['gate'] ) ) === $c['gate']['no'], 'AC1 gate counters = SQL' );

$filt = static function ( array $raw ) use ( $q, $data ): array {
	$f   = $q->normalize( $raw );
	$ids = [];
	foreach ( $data as $r ) {
		if ( ( '' === $f['state'] || $r['state'] === $f['state'] )
			&& ( '' === $f['tier'] || $r['tier'] === $f['tier'] )
			&& ( '' === $f['gate'] || ( 'yes' === $f['gate'] ) === $r['gate'] )
			&& ( '' === $f['thin'] || ( 'yes' === $f['thin'] ) === $r['thin'] )
			&& ( '' === $f['lang'] || $r['lang'] === $f['lang'] )
			&& ( ! $f['ru'] || $r['ru'] ) ) {
			$ids[] = $r['id'];
		}
	}
	rsort( $ids );
	return [ $f, $ids ];
};
foreach (
	[
		[ 'state' => 'ai_draft' ],
		[ 'tier' => 'T1' ],
		[ 'gate' => 'no' ],
		[ 'ru' => '1' ],
		[ 'state' => 'feed', 'gate' => 'no', 'tl' => $ruc ],
		[ 'thin' => 'yes', 'tier' => 'none' ],
		[ 'state' => 'reviewed', 'tl' => $def ],
	] as $raw
) {
	[ $f, $ids ] = $filt( $raw );
	$tot         = $q->total( $f );
	$page        = array_map( static fn( $r ) => $r['ID'], $q->page( $f, 100, 0 ) );
	$ok( $tot === count( $ids ), 'AC1 filtered total ' . wp_json_encode( $raw ) . " = SQL ($tot)" );
	$ok( $page === array_slice( $ids, 0, 100 ), 'AC1 filtered page ids ' . wp_json_encode( $raw ) );
}
$html = $render( [] );
$ok( 1 === preg_match( '~href="[^"]*state=ai_draft[^"]*"~', $html ) && 1 === preg_match( '~href="[^"]*tier=T1[^"]*"~', $html ) && 1 === preg_match( '~href="[^"]*gate=no[^"]*"~', $html ) && 1 === preg_match( '~href="[^"]*thin=yes[^"]*"~', $html ), 'AC1 counters are links that apply the filter' );

// ---------------------------------------------------------------- AC2: list.
$ok( 100 === TextQuery::per_page( '500' ) && 50 === TextQuery::per_page( '' ) && 20 === TextQuery::per_page( '20' ) && 100 === TextQuery::per_page( '100' ) && 50 === TextQuery::per_page( '33' ) && 100 === TextQuery::per_page( '99999' ), 'AC2 per_page whitelist / clamp' );
$h50  = $render( [] );
$h500 = $render( [ 'per_page' => '500' ] );
$ok( substr_count( $h50, 'name="ids[]"' ) <= 50 && substr_count( $h500, 'name="ids[]"' ) <= 100 && substr_count( $h500, 'name="ids[]"' ) > 0, 'AC2 default <= 50 rows, per_page=500 clamps to <= 100' );
$h20 = $render( [ 'per_page' => '20', 'state' => 'feed' ] );
$ok( 20 >= substr_count( $h20, 'name="ids[]"' ), 'AC2 per_page=20 -> <= 20 rows' );
preg_match_all( '~href="([^"]*paged=2[^"]*)"~', $h20, $pm );
$ok( array() !== $pm[1] && str_contains( $pm[1][0], 'state=feed' ) && str_contains( $pm[1][0], 'per_page=20' ), 'AC2 paging links keep the filters' );
$one = $render( [ 's' => 't083 Variable', 'per_page' => '20' ] );
$ok( 1 === preg_match( '~post\.php\?post=' . $v_id . '(&#038;|&amp;|&)action=edit~', $one ) && str_contains( $one, 't083 Variable' ), 'AC2 name links to the edit screen (variable parent listed)' );
$plain_a = TextState::plain( (string) get_post_field( 'post_content', $a_ua ) );
$rowa    = $render( [ 's' => 't083 Alpha' ] );
$ok( str_contains( $rowa, '>' . number_format_i18n( mb_strlen( $plain_a ) ) . '<' ) || str_contains( $rowa, number_format_i18n( mb_strlen( $plain_a ) ) ), 'AC2 chars column = TextState::plain length' );
$ok( str_contains( $rowa, number_format_i18n( count( preg_split( '/\s+/u', $plain_a, -1, PREG_SPLIT_NO_EMPTY ) ) ) ), 'AC2 words column = plain words' );
$none = $render( [ 's' => 'zzzz-no-such-product-zzzz' ] );
$ok( str_contains( $none, 'vx-empty' ), 'AC2 empty result shows the empty state' );
$ru_row = $render( [ 'state' => 'feed', 'tl' => $ruc, 's' => 't083 Alpha' ] );
$ok( str_contains( $ru_row, '>RU<' ), 'AC2 RU twin row shows language RU' );

// ---------------------------------------------------------------- AC3: query budget list view.
$count_q = static function ( array $get ) use ( $render, $wpdb ): int {
	wp_cache_flush_runtime();
	\Vextra\Core\Integrations\Partners\Protovar\TextQuery::reset();
	$n0 = $wpdb->num_queries;
	$render( $get );
	return $wpdb->num_queries - $n0;
};
$q20  = $count_q( [ 'per_page' => '20' ] );
$q100 = $count_q( [ 'per_page' => '100' ] );
$note( "AC3 list queries (render incl. WP term cache): per_page=20 -> $q20, per_page=100 -> $q100" );
$ok( $q20 <= 16 && $q100 <= 16 && abs( $q20 - $q100 ) <= 1, "AC3 list queries constant and <= budget ($q20 / $q100)" );
$src_tab = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Integrations/Partners/Admin/TextsTab.php' );
$ok( ! preg_match( '/wc_get_product|get_post_meta|get_edit_post_link/', $src_tab ), 'AC3 TextsTab has no per-row wc_get_product / get_post_meta' );

// ---------------------------------------------------------------- AC4: bulk.
$sn_other = $snap( [ $a_ua, $d_ua ] );
$r = $bulk->run( 'tier:T3', [ $a_ua, $a_ru, $d_ua ], 1 );
$ok( 3 === $r['changed'] && 'T3' === $meta( $a_ua, '_vx_text_tier' ) && 'T3' === $meta( $a_ru, '_vx_text_tier' ) && 'T3' === $meta( $d_ua, '_vx_text_tier' ), 'AC4 set tier on 3 checked rows' );
$ok( '' === $meta( $b_ua, '_vx_text_tier' ) || 'T1' === $meta( $b_ua, '_vx_text_tier' ), 'AC4 unchecked rows untouched' );
$r = $bulk->run( 'tier:none', [ $a_ua, $a_ru, $d_ua ], 1 );
$ok( '' === $meta( $a_ua, '_vx_text_tier' ) && 3 === $r['changed'], 'AC4 tier none clears the meta' );
// mark reviewed on a UA fixture (feed state, long text, 4 params, pictures 0 -> gate by thresholds stays 0 but state wins).
$r = $bulk->run( 'reviewed', [ $a_ua ], 1 );
$ok( 1 === $r['changed'] && 'reviewed' === $meta( $a_ua, '_vx_desc_source' ) && 1 === (int) $meta( $a_ua, '_vx_text_reviewer' ) && '' !== $meta( $a_ua, '_vx_text_reviewed_at' ), 'AC4 mark reviewed: state reviewed + reviewer = current user + date' );
$ok( '1' === $meta( $a_ua, '_vx_idx' ), 'AC4 mark reviewed: _vx_idx recomputed (approved text -> indexable)' );
$set( $a_ru, $long( 200 ) . ' ru' );
$ru_p = wc_get_product( $a_ru );
$ru_p->update_meta_data( '_vx_ru_untranslated', '1' );
$ru_p->save_meta_data();
$r = $bulk->run( 'reviewed', [ $a_ru ], 1 );
$ok( '0' === $meta( $a_ru, '_vx_ru_untranslated' ) && 'reviewed' === $meta( $a_ru, '_vx_desc_source' ), 'AC4 RU twin: mark reviewed sets _vx_ru_untranslated = 0' );
$set( $d_ru, '<p> &nbsp; </p>' );
$sn_d = $snap( [ $d_ru ] );
$r    = $bulk->run( 'reviewed', [ $d_ru ], 1 );
$ok( 0 === $r['changed'] && 1 === $r['empty'] && $sn_d === $snap( [ $d_ru ] ), 'AC4 empty-text row skipped and reported' );
$page_id = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' ORDER BY ID ASC LIMIT 1" );
$demo_id = (int) $wpdb->get_var( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'product' AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_vx_partner') LIMIT 1" );
$sn_f = $snap( array_filter( [ $page_id, $demo_id ] ) );
$r    = $bulk->run( 'tier:T2', [ $page_id, $demo_id, 999999999 ], 1 );
$ok( 0 === $r['changed'] && 3 === $r['foreign'] && $sn_f === $snap( array_filter( [ $page_id, $demo_id ] ) ), 'AC4 non-Protovar / foreign ids ignored' );
$r = $bulk->run( 'tier:T2', range( 2000000, 2000100 ), 1 );
$ok( 'too_many' === $r['error'] && 0 === $r['changed'], 'AC4 > 100 ids rejected' );
$r = $bulk->run( 'bogus', [ $a_ua ], 1 );
$ok( 'bad_action' === $r['error'], 'AC4 unknown action rejected' );

// ---------------------------------------------------------------- AC5: categories view.
$tab = new TextsTab( $pll );
$cd  = $tab->category_data();
// Independent SQL on the default-language tree.
$sql_none = [];
$terms    = $wpdb->get_results( "SELECT t.term_id, tt.description FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = 'product_cat'", ARRAY_A );
foreach ( $terms as $tr ) {
	$tid = (int) $tr['term_id'];
	if ( '' !== $pll->term_language( $tid ) && $def !== $pll->term_language( $tid ) ) {
		continue;
	}
	$intro = (string) $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->termmeta} WHERE term_id = %d AND meta_key = %s LIMIT 1", $tid, CategoryCatalogFields::META_INTRO ) );
	if ( '' === trim( wp_strip_all_tags( $intro ) ) && '' === trim( wp_strip_all_tags( (string) $tr['description'] ) ) ) {
		$sql_none[] = $tid;
	}
}
$view_none = array_map( static fn( $r ) => $r['id'], array_filter( $cd['rows'], static fn( $r ) => ! $r['ua_text'] ) );
sort( $sql_none );
sort( $view_none );
$ok( $sql_none === $view_none && $cd['ua_none'] === count( $sql_none ), 'AC5 "no text" list = SQL on the demo tree (' . count( $sql_none ) . ')' );
// Fixture categories.
$mkcat = static function ( string $name, string $lang ) use ( $pll, &$made_terms, $ok ): int {
	$r = wp_insert_term( $name, 'product_cat' );
	if ( is_wp_error( $r ) ) {
		$ok( false, 'category create ' . $name . ': ' . $r->get_error_message() );
		return 0;
	}
	$made_terms[] = (int) $r['term_id'];
	$pll->set_term_language( (int) $r['term_id'], $lang );
	return (int) $r['term_id'];
};
$k1    = $mkcat( 't083 Cat Alpha', $def );
$k1r   = $mkcat( 't083 Кат Альфа', $ruc );
$k2    = $mkcat( 't083 Cat Beta', $def );
$k2r   = $mkcat( 't083 Кат Бета', $ruc );
$k3    = $mkcat( 't083 Cat Gamma', $def );
if ( $k1 > 0 && $k1r > 0 && $k2 > 0 && $k2r > 0 && $k3 > 0 ) {
	$pll->save_term_translations(
		[
			$def => $k1,
			$ruc => $k1r,
		]
	);
	$pll->save_term_translations(
		[
			$def => $k2,
			$ruc => $k2r,
		]
	);
	TextQuery::reset();
	$cd = $tab->category_data();
	$in = static fn( array $cd, int $id, string $key = 'ua_text' ): ?bool => array_values( array_filter( array_map( static fn( $r ) => $r['id'] === $id ? $r[ $key ] : null, $cd['rows'] ), static fn( $v ) => null !== $v ) )[0] ?? null;
	$ok( false === $in( $cd, $k1 ) && false === $in( $cd, $k2 ) && false === $in( $cd, $k3 ), 'AC5 fresh fixture categories are in the "no text" list' );
	update_term_meta( $k1, CategoryCatalogFields::META_INTRO, 'Вступний текст категорії для перевірки.' );
	wp_update_term( $k2, 'product_cat', [ 'description' => '<p>Опис категорії.</p>' ] );
	TextQuery::reset();
	$cd = $tab->category_data();
	$ok( true === $in( $cd, $k1 ) && true === $in( $cd, $k2 ) && false === $in( $cd, $k3 ), 'AC5 intro-only / description-only category disappears from "no text"' );
	$ok( false === $in( $cd, $k1, 'ru_text' ) && null !== $in( $cd, $k1, 'ru_on' ), 'AC5 UA has text, RU twin has none -> flagged' );
	$rows_k1 = array_values( array_filter( $cd['rows'], static fn( $r ) => $r['id'] === $k1 ) )[0] ?? [];
	$rows_k3 = array_values( array_filter( $cd['rows'], static fn( $r ) => $r['id'] === $k3 ) )[0] ?? [];
	$ok( ( $rows_k1['twin'] ?? 0 ) === $k1r && 0 === ( $rows_k3['twin'] ?? -1 ), 'AC5 RU twin resolved; missing twin = 0' );
	$h = $render( [ 'view' => 'categories', 'cf' => 'ru_none' ] );
	$ok( str_contains( $h, 't083 Cat Alpha' ) && ! str_contains( $h, 't083 Cat Gamma' ), 'AC5 filter "UA has text, RU twin none" works' );
	$h = $render( [ 'view' => 'categories', 'cf' => 'ru_missing' ] );
	$ok( str_contains( $h, 't083 Cat Gamma' ) && ! str_contains( $h, 't083 Cat Alpha' ), 'AC5 filter "RU twin missing" works' );
	$h = $render( [ 'view' => 'categories', 'cf' => 'ua_none', 'per_page' => '100' ] );
	$ok( str_contains( $h, 't083 Cat Gamma' ) && ! str_contains( $h, 't083 Cat Alpha' ) && ! str_contains( $h, 't083 Cat Beta' ), 'AC5 "no text" view lists only text-less categories' );
	$n0 = $wpdb->num_queries;
	TextQuery::reset();
	$tab->category_data();
	$n1 = $wpdb->num_queries - $n0;
	$note( "AC5 categories view queries: $n1" );
	$ok( $n1 <= 8, 'AC5 constant queries (no N+1)' );
}

// ---------------------------------------------------------------- AC6: export.
$set( $b_ru, '-1 перший рядок тексту, що починається з мінуса для перевірки CSV-ін\'єкції' );
$tmp  = trailingslashit( get_temp_dir() ) . 't083-export-' . wp_generate_password( 6, false ) . '.csv';
$made_files[] = $tmp;
$all  = $q->normalize( [ 's' => 't083' ] );
$out  = fopen( $tmp, 'wb' );
$nrow = $csv->export( $all, $out, 0 );
fclose( $out );
$raw = (string) file_get_contents( $tmp );
$ok( str_starts_with( $raw, "\xEF\xBB\xBF" ), 'AC6 UTF-8 BOM present' );
$ok( str_starts_with( substr( $raw, 3 ), 'id;lang;name;category_path;params;current_text;state;tier;feed_text;rev' ), 'AC6 header exact' );
$fh = fopen( $tmp, 'rb' );
fread( $fh, 3 );
$hdr  = fgetcsv( $fh, 0, ';', '"', '' );
$rows = [];
while ( false !== ( $rr = fgetcsv( $fh, 0, ';', '"', '' ) ) ) {
	if ( array( null ) !== $rr ) {
		$rows[ (int) $rr[0] ] = $rr;
	}
}
fclose( $fh );
$ok( count( $rows ) === $nrow && $nrow === $q->total( $all ), "AC6 exported rows ($nrow) = filter total (all pages, not one page)" );
$ok( isset( $rows[ $c_ua ] ) && str_starts_with( $rows[ $c_ua ][2], "'=HYPERLINK" ), 'AC6 product name =HYPERLINK(...) exported with a leading apostrophe' );
$ok( isset( $rows[ $b_ru ] ) && str_starts_with( $rows[ $b_ru ][5], "'-1" ), 'AC6 text starting with -1 exported with a leading apostrophe' );
$inj = 0;
foreach ( $rows as $rr ) {
	foreach ( $rr as $cell ) {
		if ( '' !== $cell && in_array( $cell[0], [ '=', '+', '@', "\t", "\r" ], true ) ) {
			++$inj;
		}
		if ( '' !== $cell && '-' === $cell[0] ) {
			++$inj;
		}
	}
}
$ok( 0 === $inj, 'AC6 no exported cell starts with = + - @ TAB CR' );
$ok( "'=x" === TextsCsv::cell( '=x' ) && "'-1" === TextsCsv::cell( '-1' ) && "'+1" === TextsCsv::cell( '+1' ) && "'@a" === TextsCsv::cell( '@a' ) && "'\tx" === TextsCsv::cell( "\tx" ) && "'\rx" === TextsCsv::cell( "\rx" ) && 'ok' === TextsCsv::cell( 'ok' ), 'AC6 cell() prefixes every dangerous leader' );
// Round trip of embedded ; " and newlines.
$rt_text = "<p>Рядок; з \"лапками\"</p>\n<p>Другий рядок</p>";
$set( $d_ua, $rt_text );
$out = fopen( $tmp, 'wb' );
$csv->export( $q->normalize( [ 's' => 't083 Delta' ] ), $out, 0 );
fclose( $out );
$fh = fopen( $tmp, 'rb' );
fread( $fh, 3 );
fgetcsv( $fh, 0, ';', '"', '' );
$found = false;
while ( false !== ( $rr = fgetcsv( $fh, 0, ';', '"', '' ) ) ) {
	if ( (int) $rr[0] === $d_ua ) {
		$found = $rr[5] === $rt_text;
	}
}
fclose( $fh );
$ok( $found, 'AC6 embedded ; quotes newlines survive a re-parse' );
$ok( ( $rows[ $a_ru ][1] ?? '' ) === $ruc && ( $rows[ $a_ua ][1] ?? '' ) === $def, 'AC6 UA and RU rows exported with their language' );
$ok( ( $rows[ $a_ua ][9] ?? '' ) === TextsCsv::rev( (string) get_post_field( 'post_content', $a_ua ) ), 'AC6 rev = first 10 chars of the fingerprint' );
$rows_cat = $rows[ $a_ua ][3] ?? '';
$ok( '' !== $rows_cat, 'AC6 category_path filled (' . $rows_cat . ')' );
$ok( '' !== ( $rows[ $a_ua ][4] ?? '' ) && str_contains( (string) $rows[ $a_ua ][4], 'Матеріал: Пластик' ) && str_contains( (string) $rows[ $a_ua ][4], ' | ' ), 'AC6 params "Name: value | Name: value"' );
// CLI export equals admin export for the same filter.
$cli_file = trailingslashit( get_temp_dir() ) . 't083-cli-' . wp_generate_password( 6, false ) . '.csv';
$made_files[] = $cli_file;
$o = fopen( $cli_file, 'wb' );
$csv->export( $q->normalize( [ 's' => 't083', 'state' => 'feed' ] ), $o, 0 );
fclose( $o );
ob_start();
( new TextsCli() )->export( [], [ 'search' => 't083', 'state' => 'feed', 'file' => $cli_file . '.cli' ] );
ob_end_clean();
$made_files[] = $cli_file . '.cli';
$ok( is_file( $cli_file . '.cli' ) && md5_file( $cli_file ) === md5_file( $cli_file . '.cli' ), 'AC6 CLI export = admin export for the same filter' );

// AC3 export: 5 000 raw rows, streaming memory.
$now = current_time( 'mysql' );
$gmt = current_time( 'mysql', true );
$ids_bulk = [];
for ( $i = 1; $i <= 5000; $i += 500 ) {
	$vals = [];
	for ( $j = $i; $j < $i + 500; ++$j ) {
		$vals[] = $wpdb->prepare( '(1,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)', $now, $gmt, 'Опис t083 bulk ' . $j . ' ' . str_repeat( 'слово ', 40 ), 't083-bulk-' . $j, '', 'draft', 'closed', 'closed', 't083-bulk-' . $j, $now, $gmt );
	}
	$ins = $wpdb->query( "INSERT INTO {$wpdb->posts} (post_author,post_date,post_date_gmt,post_content,post_title,post_excerpt,post_status,comment_status,ping_status,post_name,post_modified,post_modified_gmt) VALUES " . implode( ',', $vals ) ); // phpcs:ignore -- fixture rows.
	$ok( false !== $ins, 'AC3 bulk insert batch ' . $i );
}
$ids_bulk = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE 't083-bulk-%' AND post_type = 'post' AND ID > 1" ) );
$ok( 5000 === count( $ids_bulk ), 'AC3 5000 raw rows created' );
if ( 5000 === count( $ids_bulk ) ) {
	$in = implode( ',', $ids_bulk );
	$wpdb->query( "UPDATE {$wpdb->posts} SET post_type = 'product' WHERE ID IN ($in) AND post_title LIKE 't083-bulk-%'" );
	for ( $i = 0; $i < 5000; $i += 1000 ) {
		$vals = [];
		foreach ( array_slice( $ids_bulk, $i, 1000 ) as $id ) {
			$vals[] = $wpdb->prepare( '(%d,%s,%s)', $id, '_vx_partner', 'protovar' );
		}
		$wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id,meta_key,meta_value) VALUES " . implode( ',', $vals ) );
	}
	$f5   = $q->normalize( [ 's' => 't083-bulk' ] );
	$ok( 5000 === $q->total( $f5 ), 'AC3 filter total of the bulk rows = 5000' );
	wp_cache_flush_runtime();
	$m0 = memory_get_usage();
	$n0 = $wpdb->num_queries;
	$o  = fopen( $tmp, 'wb' );
	$nr = $csv->export( $f5, $o, 0 );
	fclose( $o );
	$q_all = $wpdb->num_queries - $n0;
	$peak  = memory_get_peak_usage() - $m0;
	$note( 'AC3 export 5000 rows: queries ' . $q_all . ' (' . round( $q_all / 25, 1 ) . ' per 200-row batch), memory delta ' . round( $peak / 1048576, 1 ) . ' MB, file ' . round( filesize( $tmp ) / 1048576, 1 ) . ' MB' );
	$ok( 5000 === $nr, 'AC3 export streamed all 5000 rows' );
	$ok( $peak < 32 * 1048576, 'AC3 peak memory delta < 32 MB' );
	$ok( $q_all <= 25 * 12, 'AC3 constant queries per batch (<= 12 per 200 rows)' );
	$cnt = 0;
	$fh  = fopen( $tmp, 'rb' );
	fread( $fh, 3 );
	fgetcsv( $fh, 0, ';', '"', '' );
	while ( false !== ( $rr = fgetcsv( $fh, 0, ';', '"', '' ) ) ) {
		$cnt += array( null ) === $rr ? 0 : 1;
	}
	fclose( $fh );
	$ok( 5000 === $cnt, 'AC3 output opens as valid CSV, row count = filter total' );
	// Cleanup of the raw rows by recorded id.
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ($in)" );
	$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ($in) AND post_title LIKE 't083-bulk-%' AND ID > 1" );
	$ok( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE 't083-bulk-%'" ), 'AC3 raw rows deleted by recorded id' );
}

// ---------------------------------------------------------------- Import helpers.
$mkcsv = static function ( array $rows, string $delim = ';', bool $bom = true, string $eol = "\n", array $header = [ 'id', 'lang', 'text', 'rev' ] ) use ( &$made_files ): string {
	$path = trailingslashit( get_temp_dir() ) . 't083-in-' . wp_generate_password( 8, false ) . '.csv';
	$made_files[] = $path;
	$out  = ( $bom ? "\xEF\xBB\xBF" : '' );
	$line = static function ( array $cells ) use ( $delim, $eol ): string {
		$f = fopen( 'php://temp', 'w+' );
		fputcsv( $f, $cells, $delim, '"', '', $eol );
		rewind( $f );
		$s = (string) stream_get_contents( $f );
		fclose( $f );
		return $s;
	};
	$out .= $line( $header );
	foreach ( $rows as $r ) {
		$out .= $line( $r );
	}
	file_put_contents( $path, $out );
	return $path;
};
$scan = static function ( string $path, array $o = [] ) use ( $csv ): array {
	$r = $csv->scan( $path, $o + [ 'user' => 1 ] );
	return is_wp_error( $r ) ? [ 'error' => $r->get_error_code() ] : $r;
};
// Fixtures for import: x = UA ai target (feed), y = approved reviewed (with reviewer), z = RU twin.
[ $x_ua, $x_ru ] = $mk( $offer( 'x', 't083 Xray', $long( 200 ) ) );
[ $y_ua, $y_ru ] = $mk( $offer( 'y', 't083 Yankee', $long( 200 ) ) );
$y_text = 'Унікальний текст товару Yankee про тримач для рушників з нержавіючої сталі та його особливості монтажу на плиткову стіну без свердління.';
$ai( $y_ua, 'reviewed', '', $y_text, 1 );
$new_x = '<p>Новий <strong>текст</strong> для Xray, який написано окремо від фіду, щоб перевірити імпорт CSV та його санітизацію у системі.</p><ul><li>Пункт один</li></ul><script>alert(1)</script><img src=x onerror=alert(1)>';
$new_y = 'Інший текст для Yankee, що має замінити схвалений текст, але лише з дозволом на перезапис в імпорті.';
$long_cell = str_repeat( 'а', 20001 );
$dup_text  = '<p>Дублікат id у файлі.</p>';
$trashed   = $mk( $offer( 'tr', 't083 Trashed', $long( 200 ) ) );
wp_trash_post( $trashed[0] );
$variation = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product_variation' ORDER BY ID ASC LIMIT 1" );
$foreign   = $demo_id;
$mixed     = [
	[ (string) $x_ua, $def, $new_x, '' ],
	[ (string) $y_ua, $def, $new_y, '' ],
	[ (string) $page_id, '', 'Текст для сторінки', '' ],
	[ (string) ( $variation ?: 99999991 ), '', 'Текст для варіації', '' ],
	[ (string) $foreign, '', 'Текст для чужого товару', '' ],
	[ (string) $trashed[0], '', 'Текст для кошика', '' ],
	[ 'abc', '', 'Не число', '' ],
	[ '987654321', '', 'Немає такого', '' ],
	[ (string) $x_ua, $def, $dup_text, '' ],
	[ (string) $a_ua, $ruc, 'Текст з невірною мовою для UA товару', '' ],
	[ (string) $b_ua, $def, '', '' ],
	[ (string) $d_ua, $def, $long_cell, '' ],
];
$ids_touch = array_filter( [ $x_ua, $y_ua, $x_ru, $y_ru, $page_id, $variation, $foreign, $trashed[0], $a_ua, $b_ua, $d_ua ] );
$sn0       = $snap( $ids_touch );
$f_mixed   = $mkcsv( $mixed );
$res       = $scan( $f_mixed );
$sn1       = $snap( $ids_touch );
$ok( $sn0 === $sn1, 'AC7 dry run writes NOTHING (post_content CRC + _vx_* meta snapshot identical)' );
$ok( 1 === $res['counts']['new'] && 0 === $res['counts']['changed'], 'AC7 counts: new = 1 (x), approved y rejected without overwrite' );
$reasons = $res['reasons'];
foreach ( [ 'approved', 'not_product', 'missing', 'not_protovar', 'trashed', 'bad_id', 'duplicate', 'lang_mismatch', 'empty_text', 'too_long' ] as $code ) {
	$ok( isset( $reasons[ $code ] ), "AC8 reject reason present: $code" );
}
$by_id = [];
foreach ( $res['verdicts'] as $v ) {
	$by_id[ $v['line'] ] = $v;
}
$ok( 'rejected' === $by_id[4]['status'] && 'not_product' === $by_id[4]['reason'], 'AC8 page id -> not_product' );
$ok( 'not_product' === $by_id[5]['reason'] || 'missing' === $by_id[5]['reason'], 'AC8 variation id rejected (' . $by_id[5]['reason'] . ')' );
$ok( 'not_protovar' === $by_id[6]['reason'], 'AC8 non-Protovar demo product' );
$ok( 'trashed' === $by_id[7]['reason'], 'AC8 trashed product' );
$ok( 'bad_id' === $by_id[8]['reason'] && 'missing' === $by_id[9]['reason'] && 'duplicate' === $by_id[10]['reason'], 'AC8 non-numeric / nonexistent / duplicate id' );
$ok( 'lang_mismatch' === $by_id[11]['reason'] && 'empty_text' === $by_id[12]['reason'] && 'too_long' === $by_id[13]['reason'], 'AC8 lang mismatch / empty text / > 20 000 chars' );
$ok( 'approved' === $by_id[3]['reason'], 'AC8 approved text without the overwrite checkbox rejected' );
$res_ow = $scan( $f_mixed, [ 'allow' => true ] );
$ok( 1 === $res_ow['counts']['changed'] && ! isset( $res_ow['reasons']['approved'] ), 'AC8 same file with the checkbox accepts the approved row' );
// Formats.
$simple = [ [ (string) $x_ua, '', $new_x, '' ] ];
foreach ( [ [ ';', true, "\n" ], [ ',', true, "\r\n" ], [ "\t", false, "\n" ], [ ';', false, "\r\n" ] ] as [ $dl, $bom, $eol ] ) {
	$r = $scan( $mkcsv( $simple, $dl, $bom, $eol ) );
	$ok( ! isset( $r['error'] ) && 1 === $r['counts']['new'], 'AC7 parses delimiter ' . ( "\t" === $dl ? 'TAB' : $dl ) . ' bom=' . ( $bom ? 'y' : 'n' ) . ' eol=' . ( "\r\n" === $eol ? 'CRLF' : 'LF' ) );
}
$r = $scan( $mkcsv( [ [ (string) $x_ua, $new_x ] ], ';', true, "\n", [ 'id', 'current_text' ] ) );
$ok( ! isset( $r['error'] ) && 1 === $r['counts']['new'], 'AC7 current_text accepted as the text column; lang / rev optional' );
$r = $scan( $mkcsv( [ [ (string) $x_ua, 'x' ] ], ';', true, "\n", [ 'name', 'text' ] ) );
$ok( 'header' === ( $r['error'] ?? '' ), 'AC8 header without id -> refused' );
// Wrong column count -> rejected row, no fatal.
$bad_cols = trailingslashit( get_temp_dir() ) . 't083-cols-' . wp_generate_password( 6, false ) . '.csv';
$made_files[] = $bad_cols;
file_put_contents( $bad_cols, "id;text\n{$x_ua};ok;extra\n{$x_ua}\n" );
$r = $scan( $bad_cols );
$ok( 2 === ( $r['reasons']['columns'] ?? 0 ), 'AC8 wrong column count rejected per row' );

// Stage checks (upload simulation: `uploaded=false` copy mode, admin row limits via $cli=false).
$st = $csv->stage( $f_mixed, 'texts.csv', 1, false, false );
$ok( ! is_wp_error( $st ) && 1 === preg_match( '/^[a-f0-9]{40}$/', $st['token'] ?? '' ), 'AC7 stage returns a random token' );
if ( ! is_wp_error( $st ) ) {
	$s = $csv->staged( $st['token'], 1 );
	$ok( ! is_wp_error( $s ) && 1 === preg_match( '~/vxtexts-[a-f0-9]{32}\.csv$~', $s['path'] ), 'AC7 staged file has a random name (never the client name)' );
	$root = wp_normalize_path( ABSPATH );
	$ok( ! is_wp_error( $s ) && ! str_starts_with( wp_normalize_path( $s['path'] ), $root ) || str_contains( $s['path'], 'vextra-private' ), 'AC7 staged file is outside the web root (or in the denied vextra-private dir): ' . ( is_wp_error( $s ) ? '' : dirname( $s['path'] ) ) );
	if ( DIRECTORY_SEPARATOR !== '\\' && ! is_wp_error( $s ) ) {
		$ok( 0600 === ( fileperms( $s['path'] ) & 0777 ), 'AC7 staged file mode 0600' );
	} else {
		$note( 'AC7 file mode 0600 not testable on Windows (umask/chmod are no-ops); code path sets umask(0077) + chmod 0600' );
	}
	$other = $csv->staged( $st['token'], 999999 );
	$ok( is_wp_error( $other ), 'AC12 token bound to the user: another user refused' );
	$ok( is_wp_error( $csv->staged( '../../etc/passwd', 1 ) ) && is_wp_error( $csv->staged( str_repeat( 'a', 40 ), 1 ) ), 'AC12 traversal / unknown token refused' );
	$csv->discard( $st['token'], 999999 );
	$ok( ! is_wp_error( $csv->staged( $st['token'], 1 ) ), 'AC12 discard by another user does not delete the file' );
	$csv->discard( $st['token'], 1 );
	$ok( is_wp_error( $csv->staged( $st['token'], 1 ) ) && ! is_file( $s['path'] ), 'AC7 file removed after cancel' );
}
// Expired token / deleted file.
$st2 = $csv->stage( $f_mixed, 'texts.csv', 1, false, false );
if ( ! is_wp_error( $st2 ) ) {
	$s2 = $csv->staged( $st2['token'], 1 );
	wp_delete_file( $s2['path'] );
	$ok( is_wp_error( $csv->staged( $st2['token'], 1 ) ), 'AC12 token for a deleted file fails closed' );
	set_transient( TextsCsv::TRANSIENT . $st2['token'], [ 'user' => 1, 'file' => 'vxtexts-' . str_repeat( 'a', 32 ) . '.csv', 'created' => time() - 4000, 'rows' => 1 ], 60 );
	$ok( is_wp_error( $csv->staged( $st2['token'], 1 ) ), 'AC12 expired token fails closed' );
	delete_transient( TextsCsv::TRANSIENT . $st2['token'] );
}
// Wrong types / size / rows.
$php = trailingslashit( get_temp_dir() ) . 't083-evil.php';
$made_files[] = $php;
file_put_contents( $php, "<?php echo 1;\n" );
$e = $csv->stage( $php, 'evil.php', 1, false, false );
$ok( is_wp_error( $e ) && 'ext' === $e->get_error_code(), 'AC8 .php refused (extension)' );
$png = trailingslashit( get_temp_dir() ) . 't083-fake.csv';
$made_files[] = $png;
file_put_contents( $png, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' ) );
$e = $csv->stage( $png, 'fake.csv', 1, false, false );
$ok( is_wp_error( $e ) && 'mime' === $e->get_error_code(), 'AC8 PNG renamed .csv refused (finfo)' );
$big = trailingslashit( get_temp_dir() ) . 't083-big.csv';
$made_files[] = $big;
file_put_contents( $big, "id;text\n" . str_repeat( "1;" . str_repeat( 'x', 1000 ) . "\n", 6000 ) );
add_filter( 'vextra/core/texts/import_max_bytes', static fn() => 1024 );
$e = $csv->stage( $big, 'big.csv', 1, false, false );
remove_all_filters( 'vextra/core/texts/import_max_bytes' );
$ok( is_wp_error( $e ) && 'size' === $e->get_error_code(), 'AC8 oversize refused' );
$many = trailingslashit( get_temp_dir() ) . 't083-many.csv';
$made_files[] = $many;
file_put_contents( $many, "id;text\n" . str_repeat( "1;x\n", 501 ) );
$e = $csv->stage( $many, 'many.csv', 1, false, false );
$ok( is_wp_error( $e ) && 'rows' === $e->get_error_code(), 'AC8 > 500 rows refused in admin' );
$e = $csv->precheck( $many, true );
$ok( ! is_wp_error( $e ) && 501 === $e, 'AC8 same file accepted by the CLI limit (5 000)' );
$e = $csv->stage( $bad_cols, 'cols.csv', 1, false, false );
$ok( ! is_wp_error( $e ), 'AC8 a valid small file stages' );
if ( ! is_wp_error( $e ) ) {
	$csv->discard( $e['token'], 1 );
}
// Purge: a staged file older than 1 hour is purged on the next upload.
$dir = ( new \Vextra\Core\Integrations\Partners\Protovar\Feed() )->private_dir();
$old = $dir . '/vxtexts-' . str_repeat( 'b', 32 ) . '.csv';
file_put_contents( $old, 'id;text' );
touch( $old, time() - 7200 );
$e = $csv->stage( $bad_cols, 'cols.csv', 1, false, false );
$ok( ! is_file( $old ), 'AC7 a > 1 h old staged file is purged on the next upload' );
if ( ! is_wp_error( $e ) ) {
	$csv->discard( $e['token'], 1 );
}
$ok( 0 === count( (array) glob( $dir . '/vxtexts-*.csv' ) ), 'AC7 no staged files left' );
// CLI dry-run import: same counts, nothing changed.
ob_start();
( new TextsCli() )->import( [ $f_mixed ], [ 'dry-run' => true ] );
ob_end_clean();
$cli_res = $csv->scan( $f_mixed, [ 'cli' => true, 'collect' => 'rejected' ] );
$ok( $cli_res['counts']['new'] === $res['counts']['new'] && $cli_res['counts']['rejected'] === $res['counts']['rejected'] && $sn1 === $snap( $ids_touch ), 'AC7 CLI import --dry-run: same counts as the admin preview, nothing changed' );

// ---------------------------------------------------------------- AC9: apply.
$sn_rux = $meta( $x_ru, '_vx_ru_untranslated' );
$resA   = $scan( $mkcsv( [ [ (string) $x_ua, $def, $new_x, '' ] ] ), [ 'apply' => true, 'state' => 'ai_draft' ] );
$px     = wc_get_product( $x_ua );
$dx     = (string) $px->get_description( 'edit' );
$ok( 1 === $resA['counts']['applied'], 'AC9 apply: 1 row applied' );
$ok( ! str_contains( $dx, '<script' ) && ! str_contains( $dx, 'onerror' ) && str_contains( $dx, '<strong>' ) && str_contains( $dx, '<ul>' ) && str_contains( $dx, '<p>' ), 'AC9 text sanitised (script / onerror stripped, p / ul / strong kept)' );
$ok( 'ai_draft' === $meta( $x_ua, '_vx_desc_source' ) && '1' === $meta( $x_ua, '_vx_lock_text' ) && '' === $meta( $x_ua, '_vx_text_reviewer' ) && '' === $meta( $x_ua, '_vx_text_reviewed_at' ), 'AC9 state ai_draft + lock, NO reviewer' );
$ok( $meta( $x_ua, '_vx_thin' ) === ( TextState::thin( $dx ) ? '1' : '' ), 'AC9 _vx_thin recomputed from the new text' );
$ok( $meta( $x_ua, '_vx_idx' ) === ( ProductIndexGate::compute( $x_ua, wc_get_product( $x_ua ) ) ? '1' : '0' ), 'AC9 _vx_idx = gate result' );
$ok( $sn_rux === $meta( $x_ru, '_vx_ru_untranslated' ), 'AC9 RU twin flag unchanged' );
$resB = $scan( $mkcsv( [ [ (string) $x_ua, $def, $new_x, '' ] ] ), [ 'apply' => true, 'state' => 'ai_draft' ] );
$ok( 0 === $resB['counts']['applied'] && 1 === $resB['counts']['unchanged'], 'AC9 idempotent: second apply = all unchanged' );
$resM = $scan( $mkcsv( [ [ (string) $x_ru, $ruc, '<p>Новий текст для RU-пари: ручна версія, що має бути записана як manual без автора перевірки.</p>', '' ] ] ), [ 'apply' => true, 'state' => 'manual' ] );
$ok( 1 === $resM['counts']['applied'] && 'manual' === $meta( $x_ru, '_vx_desc_source' ) && '' === $meta( $x_ru, '_vx_text_reviewer' ) && '1' === $meta( $x_ru, '_vx_ru_untranslated' ), 'AC9 manual: state manual, still no reviewer, RU flag stays 1' );
$ok( '0' === $meta( $x_ru, '_vx_idx' ), 'AC9 RU manual without reviewer: gate stays closed (needs approval)' );
// Survives the sync write path (ProductBuilder::update, the one Sync calls): feed text / price / stock change.
$feed_new = 'Зовсім новий текст від постачальника: ' . $long( 150 );
$upd( $x_ua, $offer( 'x', 't083 Xray NEW', $feed_new, 222.0, false, $params( 3 ) ) );
$upd( $x_ua, $offer( 'x', 't083 Xray NEW', $feed_new, 222.0, false, $params( 3 ) ) );
$px = wc_get_product( $x_ua );
$ok( $dx === (string) $px->get_description( 'edit' ) && 'ai_draft' === $meta( $x_ua, '_vx_desc_source' ), 'AC9 survives sync x2: imported description unchanged, state ai_draft' );
$ok( false !== strpos( $px->get_name(), 'NEW' ) && '222.00' === $meta( $x_ua, '_vx_drop_price' ) && 'outofstock' === $px->get_stock_status(), 'AC9 sync still updates name / price / stock' );
$note( 'feed_text=' . mb_substr( $meta( $x_ua, '_vx_feed_text' ), 0, 80 ) . ' | plan=' . mb_substr( TextState::plain( (string) $builder->plan( $offer( 'x', 't083 Xray NEW', $feed_new, 222.0, false, $params( 3 ) ), $term )['desc'] ), 0, 80 ) );
$ok( $meta( $x_ua, '_vx_feed_text' ) === TextState::plain( (string) $builder->plan( $offer( 'x', 't083 Xray NEW', $feed_new, 222.0, false, $params( 3 ) ), $term )['desc'] ) && str_contains( $meta( $x_ua, '_vx_feed_text' ), 'Зовсім новий текст' ), 'AC9/AC11 _vx_feed_text follows the new feed text while the description is kept' );
$bulk->run( 'reviewed', [ $x_ua ], 1 );
$ok( 'reviewed' === $meta( $x_ua, '_vx_desc_source' ) && (int) $meta( $x_ua, '_vx_text_reviewer' ) > 0, 'AC9 mark reviewed afterwards: reviewer set' );

// ---------------------------------------------------------------- AC10: overlap.
$sh1 = TextOverlap::shingles( 'а1 б2 в3 г4 д5 е6 ж7 з8 и9 к10' );
$ok( 6 === count( $sh1 ), 'AC10 10 words -> 6 shingles of 5 words' );
$t10 = 'раз два три чотири пять шість сім вісім дев ять десять';
$ok( 100 === TextOverlap::percent( TextOverlap::shingles( $t10 ), TextOverlap::shingles( $t10 ) ), 'AC10 identical text = 100 %' );
$ok( 0 === TextOverlap::percent( TextOverlap::shingles( $t10 ), TextOverlap::shingles( 'зовсім інший набір слів без жодного збігу тут' ) ), 'AC10 unrelated = 0 %' );
$ok( array() === TextOverlap::shingles( 'всього чотири слова тут' ), 'AC10 < 5 words -> no shingles ("n/a")' );
$na = TextOverlap::check( 'три слова тут', $x_ua );
$ok( null === $na['pct'], 'AC10 text < 5 words -> pct null (n/a)' );
$two = TextOverlap::percent( TextOverlap::shingles( 'w1 w2 w3 w4 w5 w6 w7 w8 w9 w10 w11 w12 w13 w14' ), TextOverlap::shingles( 'w1 w2 w3 w4 w5 w6 z7 z8 z9 z10 z11' ) ); // 10 shingles, 2 shared.
$ok( 20 === $two && $two <= TextOverlap::threshold(), 'AC10 2 of 10 shingles shared = ' . $two . ' %, below the threshold: no warning' );
// Feed copy: x_ua feed text vs a text copied from it.
TextOverlap::reset();
$feed_plain = (string) $meta( $x_ua, '_vx_feed_text' );
$ov         = TextOverlap::check( $feed_plain, $x_ua, $feed_plain, [], $pll );
$ok( 100 === $ov['pct'] && 'feed' === $ov['src'], 'AC10 text copied from the feed -> ~100 %, closest = feed' );
$ov = TextOverlap::check( 'Цілком оригінальний текст про зовсім інший предмет без жодних запозичень зі сторінки постачальника.', $x_ua, $feed_plain, [], $pll );
$ok( 0 === $ov['pct'], 'AC10 unrelated text 0 %' );
// Sibling in the same category: y_ua is reviewed with own text.
$y_plain = TextState::plain( (string) get_post_field( 'post_content', $y_ua ) );
TextOverlap::reset();
$qn0 = TextOverlap::$sibling_queries;
$ov  = TextOverlap::check( $y_plain, $x_ua, '', [], $pll );
$ov2 = TextOverlap::check( $y_plain, $x_ua, '', [], $pll );
$ok( 'sibling' === $ov['src'] && 100 === $ov['pct'] && str_contains( $ov['name'], 'Yankee' ), 'AC10 text copied from another reviewed product of the category flags it by name (' . $ov['name'] . ')' );
$ok( 1 === TextOverlap::$sibling_queries - $qn0, 'AC10 sibling lookup is ONE query per category per run' );
$ok( TextOverlap::SIBLING_CAP === 200, 'AC10 sibling cap = 200' );
// Same text in two rows of one file flags the second.
TextOverlap::reset();
$same = '<p>Унікальний довгий текст для перевірки збігу двох рядків одного файлу імпорту, який повторюється без змін і має бути виявлений.</p>';
$resO = $scan( $mkcsv( [ [ (string) $b_ua, '', $same, '' ], [ (string) $d_ua, '', $same, '' ] ] ), [ 'allow' => true ] );
$v1   = $resO['verdicts'][0];
$v2   = $resO['verdicts'][1];
$ok( ! in_array( 'overlap', $v1['warnings'], true ) && in_array( 'overlap', $v2['warnings'], true ) && 'file' === ( $v2['overlap']['src'] ?? '' ), 'AC10 same text in two rows of one file: the second is flagged' );
$ok( 'new' === $v2['status'] || 'changed' === $v2['status'], 'AC10 overlap never blocks (row still accepted)' );
// Threshold via filter.
add_filter( 'vextra/core/texts/overlap_threshold', static fn() => 95 );
$ok( 95 === TextOverlap::threshold(), 'AC10 threshold read from the filter' );
remove_all_filters( 'vextra/core/texts/overlap_threshold' );
$ok( 30 === TextOverlap::threshold(), 'AC10 default threshold 30' );
// Box notice.
$box  = new ProductTextBox( $pll );
$refl = new ReflectionMethod( $box, 'overlap_warnings' );
$refl->setAccessible( true );
$pxx = wc_get_product( $x_ua );
$ai( $x_ua, 'ai_draft', '', null );
$pxx = wc_get_product( $x_ua );
$set( $x_ua, $feed_plain ); // State ai_draft with a text copied from the feed.
$pxx = wc_get_product( $x_ua );
TextOverlap::reset();
$w = $refl->invoke( $box, $pxx, $x_ua, 'ai_draft' );
$ok( array() !== array_filter( $w, static fn( $s ) => str_contains( $s, '100' ) ), 'AC10 ProductTextBox notice for ai_draft with feed overlap' );
$ok( array() === $refl->invoke( $box, $pxx, $x_ua, 'feed' ), 'AC10 no overlap notice for state feed' );
$nofeed = wc_get_product( $y_ua );
$nofeed->delete_meta_data( '_vx_feed_text' );
$nofeed->save_meta_data();
$w = $refl->invoke( $box, wc_get_product( $y_ua ), $y_ua, 'reviewed' );
$ok( array() !== array_filter( $w, static fn( $s ) => str_contains( $s, 'не збережено' ) ), 'AC10 protected product without _vx_feed_text: "feed text not stored" notice' );

// ---------------------------------------------------------------- AC11: _vx_feed_text storage + backfill.
$ok( '' !== $meta( $a_ua, '_vx_feed_text' ) && '' !== $meta( $a_ru, '_vx_feed_text' ), 'AC11 UA and RU twin store the plain feed text' );
$ok( '' !== (string) get_post_meta( $v_id, '_vx_feed_text', true ), 'AC11 variable parent stores the plain feed text' );
$ok( ! str_contains( $meta( $a_ua, '_vx_feed_text' ), '<' ), 'AC11 stored feed text has no HTML' );
$lock_before = (string) get_post_field( 'post_content', $b_ua );
$upd( $b_ua, $offer( 'b', 't083 Bravo', 'Нова версія тексту постачальника для Bravo, яку імпортований текст не повинен змінити: ' . $long( 120 ) ) );
$note( 'b feed_text=' . mb_substr( $meta( $b_ua, '_vx_feed_text' ), 0, 80 ) );
$ok( $lock_before === (string) get_post_field( 'post_content', $b_ua ) && str_contains( $meta( $b_ua, '_vx_feed_text' ), 'Нова версія тексту' ), 'AC11 locked / ai_draft product: description kept, feed text follows the feed' );
// Legacy rows: remove the meta from 2 unedited feed fixtures + 1 protected.
$leg1 = wc_get_product( $d_ua );
$set( $d_ua, $long( 200 ) );
$leg1 = wc_get_product( $d_ua );
$leg1->update_meta_data( ProductBuilder::META_SOURCE, 'feed' );
$leg1->update_meta_data( TextState::META_FEED_HASH, TextState::fingerprint( $long( 200 ) ) );
$leg1->delete_meta_data( TextState::META_LOCK_TEXT );
$leg1->delete_meta_data( '_vx_feed_text' );
$leg1->save_meta_data();
$leg2 = wc_get_product( $c_ua );
$leg2->delete_meta_data( '_vx_feed_text' );
$leg2->save_meta_data();
$dry = TextsCli::backfill( true );
$ok( '' === $meta( $d_ua, '_vx_feed_text' ) && $dry['changed'] >= 1, 'AC11 feed-backfill --dry-run writes nothing' );
$real = TextsCli::backfill( false );
$ok( $meta( $d_ua, '_vx_feed_text' ) === TextState::plain( $long( 200 ) ), 'AC11 real run fills the unedited feed product' );
$ok( '' === $meta( $c_ua, '_vx_feed_text' ), 'AC11 reviewed (protected) product is not backfilled' );
$again = TextsCli::backfill( false );
$ok( 0 === $again['changed'], 'AC11 second run changes 0' );

// Local OSPanel Apache occasionally drops a connection or answers 5xx under load (environment, TASK-087 C4): every HTTP call of this script
// is retried ONCE (a connection error or a 5xx; the answers themselves are deterministic and the checked actions are idempotent).
if ( ! function_exists( 'vx83_http' ) ) {
	function vx83_http( string $method, string $url, array $args ) {
		$call = static fn() => 'POST' === $method ? wp_remote_post( $url, $args ) : wp_remote_get( $url, $args );
		$r    = $call();
		if ( is_wp_error( $r ) || (int) wp_remote_retrieve_response_code( $r ) >= 500 ) {
			sleep( 1 );
			$r = $call();
		}
		return $r;
	}
}
// ---------------------------------------------------------------- AC12: admin-post security over HTTP.
$mkuser = static function ( string $role ) use ( &$made_users, $ok ): int {
	$uid = wp_insert_user(
		[
			'user_login' => 't083_' . $role . '_' . wp_generate_password( 6, false ),
			'user_pass'  => wp_generate_password( 24 ),
			'user_email' => 't083' . wp_generate_password( 6, false, false ) . '@example.invalid',
			'role'       => $role,
		]
	);
	if ( is_wp_error( $uid ) || (int) $uid <= 1 ) {
		$ok( false, 'create user ' . $role );
		return 0;
	}
	$made_users[] = (int) $uid;
	return (int) $uid;
};
$u_sub = $mkuser( 'subscriber' );
$u_edt = $mkuser( 'editor' );
$sessions = [];
$http = static function ( int $uid, string $action, array $fields, bool $nonce_ok = true, string $nonce_action = '' ) use ( &$sessions ): array {
	$tokens = WP_Session_Tokens::get_instance( $uid );
	$exp    = time() + 600;
	$tok    = $tokens->create( $exp );
	$sessions[] = [ $uid, $tok ];
	$auth   = wp_generate_auth_cookie( $uid, $exp, 'auth', $tok );
	$logged = wp_generate_auth_cookie( $uid, $exp, 'logged_in', $tok );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $logged;
	wp_set_current_user( $uid );
	$nonce = wp_create_nonce( '' !== $nonce_action ? $nonce_action : $action );
	wp_set_current_user( 1 );
	$_COOKIE = [];
	$body = $fields + [ 'action' => $action ];
	if ( $nonce_ok ) {
		$body['_wpnonce'] = $nonce;
	}
	$r = vx83_http(
		'POST',
		admin_url( 'admin-post.php' ),
		[
			'timeout'     => 60,
			'redirection' => 0,
			'cookies'     => [
				new WP_Http_Cookie( [ 'name' => AUTH_COOKIE, 'value' => $auth ] ),
				new WP_Http_Cookie( [ 'name' => LOGGED_IN_COOKIE, 'value' => $logged ] ),
			],
			'body'        => $body,
		]
	);
	return is_wp_error( $r ) ? [ 0, '', '' ] : [ (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_header( $r, 'location' ), (string) wp_remote_retrieve_body( $r ) ];
};
$sn_http = $snap( [ $a_ua, $b_ua, $x_ua ] );
foreach ( [ 'vextra_pv_texts_bulk', 'vextra_pv_texts_export', 'vextra_pv_texts_upload', 'vextra_pv_texts_apply', 'vextra_pv_texts_cancel' ] as $act ) {
	$fields = [ 'ids' => [ $a_ua, $b_ua ], 'bulk' => 'tier:T3', 't' => str_repeat( 'a', 40 ) ];
	[ $code1 ] = $http( 1, $act, $fields, false );
	$ok( 403 === $code1, "AC12 $act: no nonce -> 403 (got $code1)" );
	[ $code2 ] = $http( 1, $act, $fields, true, 'wrong_action' );
	$ok( 403 === $code2, "AC12 $act: invalid nonce -> 403 (got $code2)" );
	if ( $u_edt > 0 ) {
		[ $code3 ] = $http( $u_edt, $act, $fields );
		$ok( 403 === $code3, "AC12 $act: editor (no manage_woocommerce) -> 403 (got $code3)" );
	}
	if ( $u_sub > 0 ) {
		[ $code4 ] = $http( $u_sub, $act, $fields );
		$ok( 403 === $code4, "AC12 $act: subscriber -> 403 (got $code4)" );
	}
}
$ok( $sn_http === $snap( [ $a_ua, $b_ua, $x_ua ] ), 'AC12 crafted POSTs without nonce / cap changed nothing' );
// Allowed bulk via HTTP (admin): sets tier, redirect carries the notice.
[ $cb, $loc ] = $http( 1, 'vextra_pv_texts_bulk', [ 'ids' => [ $a_ua ], 'bulk' => 'tier:T2', 'rf' => [ 'state' => 'reviewed' ] ] );
$ok( 302 === $cb && str_contains( $loc, 'vx_notice=texts_bulk' ) && str_contains( $loc, 'state=reviewed' ) && 'T2' === $meta( $a_ua, '_vx_text_tier' ), 'AC12/AC4 admin bulk over HTTP: 302 with notice + filters kept, tier set' );
[ $cx, , $bx ] = $http( 1, 'vextra_pv_texts_export', [ 'rf' => [ 'state' => 'feed' ] ] );
$ok( 200 === $cx && str_starts_with( $bx, "\xEF\xBB\xBFid;lang;name;category_path;params;current_text;state;tier;feed_text;rev" ), 'AC6/AC12 admin export over HTTP: 200 CSV with BOM + header' );
// No state change from any GET.
$sn_get = $snap( [ $a_ua, $b_ua, $x_ua ] );
$cookie_admin = static function () use ( &$sessions ): array {
	$tokens = WP_Session_Tokens::get_instance( 1 );
	$exp    = time() + 600;
	$tok    = $tokens->create( $exp );
	$sessions[] = [ 1, $tok ];
	return [
		new WP_Http_Cookie( [ 'name' => AUTH_COOKIE, 'value' => wp_generate_auth_cookie( 1, $exp, 'auth', $tok ) ] ),
		new WP_Http_Cookie( [ 'name' => LOGGED_IN_COOKIE, 'value' => wp_generate_auth_cookie( 1, $exp, 'logged_in', $tok ) ] ),
	];
};
$ck = $cookie_admin();
$dbg0 = file_exists( WP_CONTENT_DIR . '/debug.log' ) ? filesize( WP_CONTENT_DIR . '/debug.log' ) : 0;
foreach ( [ 'products', 'categories', 'import' ] as $view ) {
	foreach ( [ 'state=ai_draft&per_page=500', 'bulk=reviewed&ids[]=' . $a_ua . '&action=vextra_pv_texts_bulk' ] as $qs ) {
		$r = vx83_http( 'GET', admin_url( 'admin.php?page=vextra-protovar&tab=texts&view=' . $view . '&' . $qs ), [ 'cookies' => $ck, 'timeout' => 90, 'redirection' => 0 ] );
		if ( is_wp_error( $r ) ) { // Local OSPanel Apache occasionally resets a connection (environment): one retry.
			$note( '  retry after: ' . $r->get_error_message() );
			$r = vx83_http( 'GET', admin_url( 'admin.php?page=vextra-protovar&tab=texts&view=' . $view . '&' . $qs ), [ 'cookies' => $ck, 'timeout' => 90, 'redirection' => 0 ] );
		}
		$code = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
		$body = is_wp_error( $r ) ? '' : (string) wp_remote_retrieve_body( $r );
		$good = 200 === $code && str_contains( $body, 'vx-seg' ) && 1 !== preg_match( '~<b>(Warning|Notice|Deprecated|Fatal error|Parse error)</b>~', $body );
		$ok( $good, "AC12/AC13 GET tab=texts view=$view -> 200, no PHP notices (code $code)" );
		if ( ! $good && is_wp_error( $r ) ) {
			$note( '  http error: ' . $r->get_error_message() );
		}
		if ( ! $good ) {
			$wp = strpos( $body, 'Warning:' );
			$note( '  warning context: ' . ( false === $wp ? '-' : substr( preg_replace( '/\s+/', ' ', $body ), max( 0, $wp - 120 ), 300 ) ) . ' seg=' . ( str_contains( $body, 'vx-seg' ) ? 'y' : 'n' ) . ' warn=' . ( str_contains( $body, 'Warning:' ) ? 'y' : 'n' ) );
		}
	}
}
$ok( $sn_get === $snap( [ $a_ua, $b_ua, $x_ua ] ), 'AC12 GET never changes state' );
$r = vx83_http( 'GET', admin_url( 'admin.php?page=vextra-protovar&tab=texts&view=import&t=' . str_repeat( 'f', 40 ) ), [ 'cookies' => $ck, 'timeout' => 60 ] );
$ok( str_contains( (string) wp_remote_retrieve_body( $r ), 'vx-notice--error' ), 'AC12 unknown token on the import view -> error notice, no preview' );
// Upload end to end over HTTP (multipart), preview, apply with another user's token refused, then cancel.
$boundary = 'vx83' . wp_generate_password( 12, false );
$csvbody  = "id;text\r\n{$d_ua};" . '"<p>Текст через HTTP-завантаження CSV для перевірки повного циклу імпорту у системі.</p>"' . "\r\n";
$mp       = "--$boundary\r\nContent-Disposition: form-data; name=\"action\"\r\n\r\nvextra_pv_texts_upload\r\n--$boundary\r\nContent-Disposition: form-data; name=\"_wpnonce\"\r\n\r\n%NONCE%\r\n--$boundary\r\nContent-Disposition: form-data; name=\"csv\"; filename=\"../../evil name.csv\"\r\nContent-Type: text/csv\r\n\r\n$csvbody\r\n--$boundary--\r\n";
$tokens   = WP_Session_Tokens::get_instance( 1 );
$exp      = time() + 600;
$tok      = $tokens->create( $exp );
$sessions[] = [ 1, $tok ];
$logged   = wp_generate_auth_cookie( 1, $exp, 'logged_in', $tok );
$_COOKIE[ LOGGED_IN_COOKIE ] = $logged;
$nonce_up = wp_create_nonce( 'vextra_pv_texts_upload' );
$nonce_ap = wp_create_nonce( 'vextra_pv_texts_apply' );
$nonce_ca = wp_create_nonce( 'vextra_pv_texts_cancel' );
$_COOKIE  = [];
$cks      = [
	new WP_Http_Cookie( [ 'name' => AUTH_COOKIE, 'value' => wp_generate_auth_cookie( 1, $exp, 'auth', $tok ) ] ),
	new WP_Http_Cookie( [ 'name' => LOGGED_IN_COOKIE, 'value' => $logged ] ),
];
$r = vx83_http(
		'POST',
	admin_url( 'admin-post.php' ),
	[
		'timeout'     => 60,
		'redirection' => 0,
		'cookies'     => $cks,
		'headers'     => [ 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ],
		'body'        => str_replace( '%NONCE%', $nonce_up, $mp ),
	]
);
$loc = (string) wp_remote_retrieve_header( $r, 'location' );
parse_str( (string) wp_parse_url( $loc, PHP_URL_QUERY ), $qs );
$tok_http = (string) ( $qs['t'] ?? '' );
$ok( 302 === (int) wp_remote_retrieve_response_code( $r ) && 1 === preg_match( '/^[a-f0-9]{40}$/', $tok_http ) && 'texts_staged' === ( $qs['vx_notice'] ?? '' ), 'AC7 HTTP upload: 302 to the import view with a token' );
$tmeta = get_transient( TextsCsv::TRANSIENT . $tok_http );
$ok( is_array( $tmeta ) && 1 === preg_match( '/^vxtexts-[a-f0-9]{32}\.csv$/', (string) $tmeta['file'] ), 'AC12 client file name (../../evil name.csv) never reaches the filesystem: staged under a random name' );
$sn_pre = $snap( [ $d_ua ] );
$r = vx83_http( 'GET', admin_url( 'admin.php?page=vextra-protovar&tab=texts&view=import&t=' . $tok_http ), [ 'cookies' => $cks, 'timeout' => 90 ] );
$body = (string) wp_remote_retrieve_body( $r );
$note( 'preview: code ' . wp_remote_retrieve_response_code( $r ) . ' apply-form=' . ( str_contains( $body, 'vextra_pv_texts_apply' ) ? 'y' : 'n' ) . ' snap-same=' . ( $sn_pre === $snap( [ $d_ua ] ) ? 'y' : 'n' ) . ' err=' . ( preg_match( '~vx-notice--error[^<]*<[^>]*>[^<]*<p>([^<]*)~', $body, $em ) ? $em[1] : '-' ) );
$ok( 200 === (int) wp_remote_retrieve_response_code( $r ) && str_contains( $body, 'vextra_pv_texts_apply' ) && $sn_pre === $snap( [ $d_ua ] ), 'AC7 preview page renders the apply form and writes nothing' );
// Apply with a path-traversal token: ignored.
$tr_http = static function ( string $t, string $nonce ) use ( $cks ): array {
	$r = vx83_http( 'POST', admin_url( 'admin-post.php' ), [ 'timeout' => 60, 'redirection' => 0, 'cookies' => $cks, 'body' => [ 'action' => 'vextra_pv_texts_apply', '_wpnonce' => $nonce, 't' => $t, 'state' => 'ai_draft' ] ] );
	return [ (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_header( $r, 'location' ) ];
};
[ $c1, $l1 ] = $tr_http( '../../' . $tok_http, $nonce_ap );
$ok( 302 === $c1 && str_contains( $l1, 'texts_upload_err' ) && $sn_pre === $snap( [ $d_ua ] ), 'AC12 apply with a traversal token: refused, nothing written' );
[ $c2, $l2 ] = $tr_http( $tok_http, $nonce_ap );
wp_cache_flush_runtime();
$note( "apply over HTTP: code $c2 location $l2" );
$ok( 302 === $c2 && str_contains( $l2, 'texts_applied' ) && str_contains( (string) get_post_field( 'post_content', $d_ua ), 'HTTP-завантаження' ), 'AC9/AC12 apply with the valid token over HTTP writes the row' );
for ( $try = 0; $try < 4; ++$try ) { // Local Apache may reset a connection: retry (the answer itself is deterministic).
	$r = vx83_http( 'GET', admin_url( 'admin.php?page=vextra-protovar&tab=texts&view=import&t=' . $tok_http ), [ 'cookies' => $cks, 'timeout' => 60 ] );
	if ( ! is_wp_error( $r ) && 200 === (int) wp_remote_retrieve_response_code( $r ) ) {
		break;
	}
	sleep( 2 );
}
wp_cache_flush_runtime();
$ok( str_contains( (string) wp_remote_retrieve_body( $r ), 'vx-notice--error' ) && false === get_transient( TextsCsv::TRANSIENT . $tok_http ), 'AC7 staged file + token removed after apply (the web side no longer finds it)' );
$ev = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . \Vextra\Core\Support\Schema::log_table() . " WHERE message LIKE '%імпорт CSV%' AND message NOT LIKE '%HTTP-завантаження%'" );
$ok( $ev >= 1, 'AC12 EventLog line for the apply (counts only, no text)' );
$ev_txt = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . \Vextra\Core\Support\Schema::log_table() . " WHERE message LIKE '%HTTP-завантаження%' OR context LIKE '%HTTP-завантаження%'" );
$ok( 0 === $ev_txt, 'AC12 log lines never carry the text bodies' );
// Destroy the sessions created for the HTTP tests.
foreach ( $sessions as [ $uid, $tk ] ) {
	WP_Session_Tokens::get_instance( $uid )->destroy( $tk );
}

// ---------------------------------------------------------------- AC14 + edge.
$dbg1 = file_exists( WP_CONTENT_DIR . '/debug.log' ) ? filesize( WP_CONTENT_DIR . '/debug.log' ) : 0;
if ( $dbg1 > $dbg0 ) {
	$fh = fopen( WP_CONTENT_DIR . '/debug.log', 'rb' );
	fseek( $fh, $dbg0 );
	$new = (string) fread( $fh, 20000 );
	fclose( $fh );
	$bad = preg_grep( '/PHP (Notice|Warning|Deprecated|Fatal)/', explode( "\n", $new ) );
	$ok( array() === $bad, 'AC14 no new PHP notices / warnings in debug.log during the tab GET requests' . ( array() === $bad ? '' : ': ' . implode( ' | ', array_slice( $bad, 0, 3 ) ) ) );
}
$ok( ! str_contains( $render( [ 's' => '<script>alert(1)</script>' ] ), '<script>alert(1)</script>' ), 'AC12 search value escaped in the output' );
$long_words = $mkcsv( [ [ (string) $d_ua, '', implode( ' ', array_fill( 0, 1000, 'слово' ) ), '' ] ] );
$r          = $scan( $long_words );
$ok( 1 === ( $r['counts']['new'] + $r['counts']['changed'] ), 'Edge: 1 000-word text accepted' );
$r = $scan( $mkcsv( [ [ (string) $d_ua, '', "Емодзі 😀 текст кирилицею и русский текст ёж для краєвих випадків CSV", '' ] ] ) );
$ok( 1 === ( $r['counts']['new'] + $r['counts']['changed'] ), 'Edge: Cyrillic / emoji UTF-8 accepted' );
$r = $scan( $mkcsv( [ [ (string) $d_ua, '', '<p>&nbsp;</p>', '' ] ] ) );
$ok( 'empty_text' === array_key_first( $r['reasons'] ), 'Edge: only tags / NBSP rejected as empty' );
$r = $scan( $mkcsv( [ [ (string) $d_ua, '', "'-1 text starts with dash that was escaped on export okay ok", '' ] ] ), [ 'apply' => true, 'state' => 'ai_draft' ] );
$ok( str_starts_with( trim( wp_strip_all_tags( (string) get_post_field( 'post_content', $d_ua ) ) ), '-1 text' ), 'Edge: export escape \' stripped ONLY before = + - @ on import' );
$r = $scan( $mkcsv( [ [ (string) $d_ua, '', "'Просто лапка на початку тексту, не екранування експорту, залишається у тексті ok", '' ] ], ';', true, "\n" ), [ 'apply' => true, 'state' => 'ai_draft' ] );
$ok( str_starts_with( trim( wp_strip_all_tags( (string) get_post_field( 'post_content', $d_ua ) ) ), "'Просто" ), 'Edge: leading apostrophe kept when not followed by = + - @' );
// Draft / private product listed.
$pd = wc_get_product( $a_ru );
$pd->set_status( 'private' );
ProductSync::guarded( static fn() => $pd->save() );
$ok( in_array( $a_ru, array_map( static fn( $r ) => $r['ID'], $q->page( $q->normalize( [ 's' => 't083 Alpha' ] ), 100, 0 ) ), true ), 'Edge: private product listed' );
// Polylang inactive: the tab renders without language filters.
$tab_nopll = new TextsTab( null );
ob_start();
$old = $_GET;
$_GET = [];
$tab_nopll->render();
$_GET = $old;
$h_nopll = (string) ob_get_clean();
$ok( ! str_contains( $h_nopll, 'name="tl"' ) && ! str_contains( $h_nopll, 'name="ru"' ) && str_contains( $h_nopll, 'vx-txt-counters' ), 'Edge: Polylang absent -> language / RU filters hidden, no fatal' );
$q_nopll = new TextQuery( null );
$ok( $q_nopll->total( $q_nopll->normalize( [] ) ) === $c['total'] + 0 || $q_nopll->total( $q_nopll->normalize( [] ) ) > 0, 'Edge: queries work without Polylang' );

// Edge: primary category = the deepest one; product without a category = none.
if ( $k1 > 0 && $k2 > 0 ) {
	wp_update_term( $k2, 'product_cat', [ 'parent' => $k1 ] );
	TextQuery::reset();
	wp_set_object_terms( $d_ua, [ $k1, $k2 ], 'product_cat' );
	$pt = TextQuery::primary_terms( [ $d_ua, $a_ua ] );
	$ok( $pt[ $d_ua ] === $k2, 'Edge: product in 2 categories -> primary = the deepest' );
	$ok( ( $pt[ $a_ua ] ?? 0 ) > 0 && TextQuery::path( $k2 ) === 't083 Cat Alpha > t083 Cat Beta', 'Edge: category path built from the tree (' . TextQuery::path( $k2 ) . ')' );
	wp_set_object_terms( $d_ua, [], 'product_cat' );
	$pt = TextQuery::primary_terms( [ $d_ua ] );
	$ok( in_array( $pt[ $d_ua ], [ 0, (int) get_option( 'default_product_cat', 0 ) ], true ), 'Edge: product without a category -> none or the Woo default category (Woo re-adds it)' );
}
$cleanup();
// Leftover check.
$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE 't083%' AND post_type IN ('product','post')" );
$ok( 0 === $left, "cleanup: no t083 fixtures left ($left)" );
$left_t = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->terms} WHERE name LIKE 't083%'" );
$ok( 0 === $left_t, 'cleanup: no t083 categories left' );
$left_u = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users} WHERE user_login LIKE 't083%'" );
$ok( 0 === $left_u, 'cleanup: no t083 users left' );
foreach ( [ home_url( '/' ), home_url( '/ru/' ) ] as $u ) {
	$r = vx83_http( 'GET', $u, [ 'timeout' => 60 ] );
	$ok( 200 === (int) wp_remote_retrieve_response_code( $r ), 'storefront ' . $u . ' renders 200' );
}

echo "\n$total checks, $fails failed\n";
exit( $fails > 0 ? 1 : 0 );
