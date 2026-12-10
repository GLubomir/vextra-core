<?php
/**
 * DEV ONLY (TASK-081). Checks of the product text lock (sync respects manual / reviewed text) and the PDP index gate on the LOCAL site.
 *
 * Run: `wp eval-file wp-content/plugins/vextra-core/scripts/dev/check-text-lock-81.php`
 * Writes only fixtures titled `t081 ...` (UA simple products + RU twins, one variable parent, one subscriber); every id is recorded from a
 * SUCCESSFUL create (id > 1, prefix asserted) and deleted at the end by id (also on a fatal, via the shutdown registry). Real / demo products
 * are only read. The sync write sites are driven through `ProductBuilder::create()/update()` with crafted offers (no network, no pictures
 * downloaded); picture counts of the gate fixtures reuse existing attachment ids under `ProductSync::guarded()` (no media duplicated).
 * The local public-preview header (`VX_PUBLIC_PREVIEW_TOKEN` constant) is used for the rendered robots / sitemap / hreflang checks.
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

use Vextra\Core\Integrations\Partners\Admin\ProductTextBox;
use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Partners\Protovar\CategoryMap;
use Vextra\Core\Integrations\Partners\Protovar\Images;
use Vextra\Core\Integrations\Partners\Protovar\OfferDto;
use Vextra\Core\Integrations\Partners\Protovar\ProductBuilder;
use Vextra\Core\Integrations\Partners\Protovar\TextState;
use Vextra\Core\Multilang\ProductSync;
use Vextra\Core\Multilang\UntranslatedRu;
use Vextra\Core\Pricing\Rules;
use Vextra\Core\Seo\ProductIndexGate;
use Vextra\Core\Support\Schema;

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
$pll = \Vextra\Core\Plugin::instance()->integration( 'polylang' );

// ---------------------------------------------------------------- Registry of created ids + cleanup on every exit.
$made_posts = [];
$made_users = [];
$cleanup    = static function () use ( &$made_posts, &$made_users ): void {
	foreach ( array_reverse( array_unique( $made_posts ) ) as $id ) {
		$post = get_post( (int) $id );
		if ( (int) $id > 1 && $post instanceof WP_Post && 'product' === $post->post_type && str_starts_with( strtolower( (string) $post->post_title ), 't081' ) ) {
			wp_delete_post( (int) $id, true );
		}
	}
	$made_posts = [];
	foreach ( $made_users as $uid ) {
		$u = get_userdata( (int) $uid );
		if ( (int) $uid > 1 && $u instanceof WP_User && str_starts_with( $u->user_login, 't081' ) ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( (int) $uid );
		}
	}
	$made_users = [];
};
register_shutdown_function( $cleanup );
$track = static function ( int $id ) use ( &$made_posts ): int {
	if ( $id > 1 ) {
		$made_posts[] = $id;
	}
	return $id;
};

// Leftovers of an aborted earlier run (title prefix t081, recorded-by-name only).
foreach ( $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_title LIKE 't081%'" ) as $old ) {
	$made_posts[] = (int) $old;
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
$ok( $term > 0, 'environment: a mapped category with an RU twin exists' );
if ( $term <= 0 ) {
	exit( 1 );
}
$atts = get_posts(
	[
		'post_type'      => 'attachment',
		'post_status'    => 'inherit',
		'posts_per_page' => 3,
		'fields'         => 'ids',
		'post_mime_type' => 'image',
	]
);
$ok( count( $atts ) >= 3, 'environment: 3 existing attachments to reuse as picture ids' );
$rules   = Rules::load();
$builder = new ProductBuilder( $pll, new Images( $pll ) );
$box     = new ProductTextBox( $pll );
$admin   = 1; // Current user for the box saves (only switched, nothing written to it).
wp_set_current_user( $admin );

$long   = static fn( int $n ): string => mb_substr( str_repeat( 'Опис тестового товару t081 для перевірки тексту. ', 12 ), 0, $n );
$params = static function ( int $n ): array {
	$all = [ [ 'Матеріал', 'Пластик' ], [ 'Потужність', '5 Вт' ], [ 'Країна виробник', 'Китай' ], [ 'Живлення', 'USB' ], [ 'Довжина кабелю', '1 м' ] ];
	return array_slice( $all, 0, $n );
};
$offer = static function ( string $id, string $name, string $desc, float $price = 150.0, bool $avail = true, ?array $par = null ) use ( $params ): OfferDto {
	return new OfferDto( $id, $name, $name . ' ru', $price, $avail, '1', [], 'T081-' . $id, '', $desc, $par ?? $params( 4 ) );
};
/**
 * Create UA + RU twin through the real create().
 */
$mk = static function ( OfferDto $o ) use ( $builder, $term, $rules, $track, $pll, $ok ): array {
	$plan = $builder->plan( $o, $term );
	$r    = $builder->create( $o, $term, $plan, $rules );
	if ( is_wp_error( $r ) ) {
		$ok( false, 'create ' . $o->id . ': ' . $r->get_error_message() );
		return [ 0, 0 ];
	}
	$ua = $track( (int) $r['id'] );
	$ru = $track( (int) $r['ru'] );
	return [ $ua, $ru ];
};
$upd = static function ( int $ua, OfferDto $o ) use ( $builder, $term, $rules ): array {
	$p = wc_get_product( $ua );
	return $builder->update( $p, $o, $term, $builder->plan( $o, $term ), $rules );
};
$meta = static fn( int $id, string $k ): string => (string) get_post_meta( $id, $k, true );
$box_save = static function ( int $id, array $post, ?int $user = null ) use ( $box ): void {
	$prev = get_current_user_id();
	if ( null !== $user ) {
		wp_set_current_user( $user );
	}
	$_POST = array_merge( [ 'vx_text_box_nonce' => wp_create_nonce( 'vx_text_box:' . $id ) ], $post );
	$box->save( $id, get_post( $id ) );
	$_POST = [];
	wp_set_current_user( $prev );
};
$set_content = static function ( int $id, string $html ): void {
	wp_update_post(
		[
			'ID'           => $id,
			'post_content' => $html,
		]
	);
};
$publish = static function ( int ...$ids ): void {
	foreach ( $ids as $id ) {
		$p = wc_get_product( $id );
		if ( $p instanceof WC_Product ) {
			$p->set_status( 'publish' );
			ProductSync::guarded( static fn() => $p->save() );
		}
	}
};
$pictures = static function ( int $id, int $n ) use ( $atts ): void {
	$p = wc_get_product( $id );
	$p->set_image_id( $n >= 1 ? $atts[0] : 0 );
	$p->set_gallery_image_ids( $n >= 2 ? array_slice( $atts, 1, $n - 1 ) : [] );
	ProductSync::guarded( static fn() => $p->save() );
};
$preview = static function ( string $url ): array {
	$h = defined( 'VX_PUBLIC_PREVIEW_TOKEN' ) && is_string( VX_PUBLIC_PREVIEW_TOKEN ) ? [ 'X-VX-Public-Preview' => VX_PUBLIC_PREVIEW_TOKEN ] : [];
	$r = wp_remote_get(
		$url,
		[
			'headers'     => $h,
			'timeout'     => 40,
			'redirection' => 0,
		]
	);
	return is_wp_error( $r ) ? [ 0, '' ] : [ (int) wp_remote_retrieve_response_code( $r ), (string) wp_remote_retrieve_body( $r ) ];
};
$robots = static function ( string $html ): string {
	preg_match_all( '~<meta name="robots" content="([^"]*)"~i', $html, $m );
	return count( $m[1] ) > 1 ? 'DUPLICATE:' . implode( '|', $m[1] ) : ( $m[1][0] ?? '' );
};
$sitemap = static function () use ( $preview ): string {
	[ , $idx ] = $preview( home_url( '/sitemap_index.xml' ) );
	preg_match_all( '~<loc>([^<]*product-sitemap[^<]*)</loc>~', $idx, $m );
	$all = '';
	foreach ( $m[1] as $loc ) {
		$all .= $preview( html_entity_decode( $loc ) )[1];
	}
	return $all;
};

// ---------------------------------------------------------------- U: fingerprint / thin units.
$a = '<p>Привіт,&nbsp;світе!</p><p>Другий   абзац</p>';
$b = "Привіт, світе!\n\nДругий абзац<br>";
$c = "<p>Привіт,\u{00A0}світе!</p>\n<p>Другий абзац</p>";
$ok( TextState::fingerprint( $a ) === TextState::fingerprint( $b ) && TextState::fingerprint( $b ) === TextState::fingerprint( $c ), 'S1 fingerprint ignores markup / entities / NBSP / whitespace (editor round trip)' );
$ok( TextState::fingerprint( $a ) !== TextState::fingerprint( $a . 'x' ), 'S1 fingerprint sees a real text change' );
$ok( 0 === TextState::plain_length( '<p>&nbsp; </p><br>' ) && 0 === TextState::plain_length( "\u{00A0}" ) && TextState::thin( '<p> </p>' ), 'Edge: only tags / NBSP = 0 chars = thin' );
$ok( ! TextState::thin( str_repeat( 'я', 150 ) ) && TextState::thin( str_repeat( 'я', 149 ) ), 'AC5 thin boundary 150' );
$ok( ! TextState::thin( str_repeat( 'я', 20000 ) ), 'Edge: very long text not thin' );

// ---------------------------------------------------------------- S1: AC1 / AC1b / AC5 — admin edit kept by sync.
$o1            = $offer( 't081a', 't081 Alpha', $long( 200 ) );
[ $a_ua, $a_ru ] = $mk( $o1 );
$ok( $a_ua > 1 && $a_ru > 1, 'S1 UA + RU twin created' );
$pa = wc_get_product( $a_ua );
$ok( 'feed' === $meta( $a_ua, '_vx_desc_source' ) && '' !== $meta( $a_ua, '_vx_text_feed_hash' ) && '' === $meta( $a_ua, '_vx_thin' ), 'S1 created: state feed, hash set, not thin (200 chars)' );
$ok( TextState::fingerprint( $pa->get_description() ) === $meta( $a_ua, '_vx_text_feed_hash' ), 'S1 hash = fingerprint of the saved text' );
$ok( 'feed' === $meta( $a_ru, '_vx_desc_source' ) && '' !== $meta( $a_ru, '_vx_text_feed_hash' ) && '' === $meta( $a_ru, '_vx_thin' ), 'S1 RU twin own state / hash / thin' );
// AC1b: open + Update an unchanged product (editor round trip of the markup) = no flip.
$round = '<p>' . str_replace( ' ', '&nbsp;', TextState::plain( $pa->get_description() ) ) . '</p>' . "
";
$set_content( $a_ua, $round );
$box_save( $a_ua, [ 'vx_text_state' => 'feed', 'vx_text_tier' => '' ] );
$ok( 'feed' === $meta( $a_ua, '_vx_desc_source' ) && '' === $meta( $a_ua, '_vx_lock_text' ), 'AC1b unchanged text through the classic editor: state stays feed, no lock' );
// Edit through the admin box save: text 60 chars.
$set_content( $a_ua, 'Ручний текст товару, написаний власником магазину, 60 символів.' );
$box_save( $a_ua, [ 'vx_text_state' => 'feed', 'vx_text_tier' => '' ] );
$ok( 'manual' === $meta( $a_ua, '_vx_desc_source' ) && '1' === $meta( $a_ua, '_vx_lock_text' ), 'AC1 admin edit -> manual + lock' );
$ok( '' === $meta( $a_ua, '_vx_text_reviewer' ) && '' === $meta( $a_ua, '_vx_text_reviewed_at' ), 'S2 auto-protect sets NO reviewer / date' );
$ok( '1' === $meta( $a_ua, '_vx_thin' ), 'AC5 admin edit to 60 chars -> thin' );
$manual_a = wc_get_product( $a_ua )->get_description();
$o1b      = $offer( 't081a', 't081 Alpha NEW', $long( 300 ) . ' нова версія', 210.0, false, $params( 5 ) );
$r1       = $upd( $a_ua, $o1b );
$r2       = $upd( $a_ua, $o1b );
$pa       = wc_get_product( $a_ua );
$ok( $manual_a === $pa->get_description(), 'AC1 sync x2: manual description unchanged' );
$ok( in_array( 'content', $r1['changed'], true ) && false !== strpos( $pa->get_name(), 'NEW' ), 'AC1 sync still updates the name (content block runs)' );
$ok( 'outofstock' === $pa->get_stock_status(), 'AC1 sync still updates stock' );
$ok( '210.00' === $meta( $a_ua, '_vx_drop_price' ) && (string) $pa->get_regular_price() !== '', 'AC1 sync still updates drop price / price' );
$ok( 5 === count( $pa->get_attributes() ), 'AC1 sync still updates attributes (4 -> 5)' );
$ok( array() === $r2['changed'], 'AC1 second sync run changes nothing' );
$ok( '1' === $meta( $a_ua, '_vx_thin' ), 'AC1 _vx_thin stays from the saved manual text (not the feed text)' );
// Admin edit to 200 chars -> not thin.
$set_content( $a_ua, $long( 200 ) . ' ручна правка' );
$box_save( $a_ua, [ 'vx_text_state' => 'manual', 'vx_text_tier' => '' ] );
$ok( '' === $meta( $a_ua, '_vx_thin' ), 'AC5 admin edit to 200 chars -> not thin' );
$ok( 'manual' === $meta( $a_ua, '_vx_desc_source' ), 'S2 manual stays manual after an edit' );
$box_save( $a_ua, [ 'vx_text_state' => 'manual', 'vx_text_tier' => '' ] );
$ok( (int) $meta( $a_ua, '_vx_text_reviewer' ) > 0 && '' !== $meta( $a_ua, '_vx_text_reviewed_at' ) && '1' === $meta( $a_ua, '_vx_idx' ), 'QA-S3 choosing manual again confirms the auto-protected text: reviewer/at set, idx recomputed (state wins)' );

// ---------------------------------------------------------------- S2: AC2 — edit by a non-admin path, write-time guard.
$log_t = Schema::log_table();
$log0  = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM {$log_t}" );
[ $b_ua, $b_ru ] = $mk( $offer( 't081b', 't081 Bravo', $long( 200 ) ) );
$set_content( $b_ua, 'Текст змінено через wp_update_post, не через адмінку.' );
$ok( 'feed' === $meta( $b_ua, '_vx_desc_source' ), 'AC2 direct edit does not itself change the state' );
$kept = wc_get_product( $b_ua )->get_description();
$upd( $b_ua, $offer( 't081b', 't081 Bravo', $long( 260 ) . ' v2', 150.0, true, $params( 4 ) ) );
$upd( $b_ua, $offer( 't081b', 't081 Bravo', $long( 260 ) . ' v3' ) );
$ok( $kept === wc_get_product( $b_ua )->get_description() && 'manual' === $meta( $b_ua, '_vx_desc_source' ) && '1' === $meta( $b_ua, '_vx_lock_text' ), 'AC2 sync keeps text, flips to manual + lock' );
$ok( 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$log_t} WHERE id > %d AND message LIKE %s", $log0, '%змінено поза фідом%' ) ), 'AC2 flip logged once in EventLog' );

// ---------------------------------------------------------------- S3: AC3 — untouched feed product follows feed; lock_content freezes all.
[ $c_ua, $c_ru ] = $mk( $offer( 't081c', 't081 Charlie', $long( 200 ) ) );
$h0 = $meta( $c_ua, '_vx_text_feed_hash' );
$upd( $c_ua, $offer( 't081c', 't081 Charlie', 'Коротший новий опис.' ) );
$pc = wc_get_product( $c_ua );
$ok( false !== strpos( $pc->get_description(), 'Коротший новий опис' ), 'AC3 untouched feed product: description follows the feed' );
$ok( $h0 !== $meta( $c_ua, '_vx_text_feed_hash' ) && '1' === $meta( $c_ua, '_vx_thin' ) && 'feed' === $meta( $c_ua, '_vx_desc_source' ), 'AC3 hash + thin updated, state feed' );
$ok( false !== strpos( wc_get_product( $c_ru )->get_description(), 'Коротший новий опис' ) && '1' === $meta( $c_ru, '_vx_thin' ), 'AC3/AC5 RU twin follows, thin from its own text' );
[ $d_ua ] = $mk( $offer( 't081d', 't081 Delta', $long( 200 ) ) );
$pd = wc_get_product( $d_ua );
$pd->update_meta_data( '_vx_lock_content', '1' );
$pd->save_meta_data();
$upd( $d_ua, $offer( 't081d', 't081 Delta CHANGED', 'Інший опис', 150.0, true, $params( 5 ) ) );
$pd = wc_get_product( $d_ua );
$ok( false === strpos( $pd->get_name(), 'CHANGED' ) && false !== strpos( $pd->get_description(), 'Опис тестового' ) && 4 === count( $pd->get_attributes() ), 'AC3 _vx_lock_content freezes name / text / attributes' );

// ---------------------------------------------------------------- S4: AC4 — RU twin own state; both directions.
[ $e_ua, $e_ru ] = $mk( $offer( 't081e', 't081 Echo', $long( 200 ) ) );
$set_content( $e_ru, 'Ручний російський текст товара, написанный владельцем магазина вручную.' );
$box_save( $e_ru, [ 'vx_text_state' => 'feed', 'vx_text_tier' => '' ] );
$ok( 'manual' === $meta( $e_ru, '_vx_desc_source' ) && '1' === $meta( $e_ru, '_vx_lock_text' ) && 'feed' === $meta( $e_ua, '_vx_desc_source' ), 'AC4 RU edit -> RU manual, UA stays feed' );
$ru_kept = wc_get_product( $e_ru )->get_description();
$upd( $e_ua, $offer( 't081e', 't081 Echo', $long( 250 ) . ' нова' ) );
$ok( $ru_kept === wc_get_product( $e_ru )->get_description() && false !== strpos( wc_get_product( $e_ua )->get_description(), 'нова' ), 'AC4 sync: RU text kept while UA follows the feed' );
[ $f_ua, $f_ru ] = $mk( $offer( 't081f', 't081 Foxtrot', $long( 200 ) ) );
$set_content( $f_ua, 'Ручний український текст.' );
$box_save( $f_ua, [ 'vx_text_state' => 'feed', 'vx_text_tier' => '' ] );
$upd( $f_ua, $offer( 't081f', 't081 Foxtrot', $long( 250 ) . ' нова' ) );
$ok( 'Ручний український текст.' === trim( wp_strip_all_tags( wc_get_product( $f_ua )->get_description() ) ) && false !== strpos( wc_get_product( $f_ru )->get_description(), 'нова' ) && 'feed' === $meta( $f_ru, '_vx_desc_source' ), 'AC4 reverse: UA manual kept, RU (feed) follows the RU-twin rule' );
// Variable parent + its RU twin: the shared helper on real variable objects.
$vp = new WC_Product_Variable();
$vp->set_name( 't081 Variable' );
$vp->set_status( 'draft' );
$vp->update_meta_data( '_vx_partner', 'protovar' );
TextState::apply_feed_text( $vp, $long( 200 ) );
$v_id = $track( (int) $vp->save() );
$ok( $v_id > 1, 'AC4 variable parent fixture created' );
if ( $v_id > 1 ) {
	$vp = wc_get_product( $v_id );
	$ok( 'feed' === TextState::state( $vp ) && '' !== $meta( $v_id, '_vx_text_feed_hash' ), 'AC4 variable parent: state feed + hash' );
	$set_content( $v_id, 'Ручний текст батьківського товару.' );
	$vp = wc_get_product( $v_id );
	$ok( false === TextState::apply_feed_text( $vp, $long( 300 ) ) && TextState::is_locked( $vp ) && 'manual' === TextState::state( $vp ), 'AC4 variable parent: edited text kept + auto-protected' );
	$vp->save();
	$vp2 = new WC_Product_Variable();
	$vp2->set_name( 't081 Variable 2' );
	$vp2->set_status( 'draft' );
	$vp2->update_meta_data( '_vx_partner', 'protovar' );
	TextState::apply_feed_text( $vp2, $long( 200 ) );
	$v2 = $track( (int) $vp2->save() );
	$vp2 = wc_get_product( $v2 );
	$ok( true === TextState::apply_feed_text( $vp2, 'Новий текст з фіду.' ) && 'Новий текст з фіду.' === trim( wp_strip_all_tags( $vp2->get_description( 'edit' ) ) ) && '1' === (string) $vp2->get_meta( '_vx_thin' ), 'AC4 variable parent untouched: follows the feed, thin recomputed' );
}
$vsrc = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Integrations/Partners/Protovar/VariableBuilder.php' );
$ok( 3 === substr_count( $vsrc, 'TextState::apply_feed_text(' ), 'AC4 VariableBuilder: parent_content + refresh_parent twin + create_twin use the helper' );
$ok( false === strpos( $vsrc, "set_description( (string) \$plan['desc'] )" ), 'AC4 VariableBuilder: no direct set_description left' );
$psrc = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Integrations/Partners/Protovar/ProductBuilder.php' );
$ok( 3 === substr_count( $psrc, 'TextState::apply_feed_text(' ) && false === strpos( $psrc, 'set_description(' ), 'AC4 ProductBuilder: content + create_twin + update_twin use the helper' );

// ---------------------------------------------------------------- S5: AC9 — box security.
[ $s_ua ] = $mk( $offer( 't081s', 't081 Sierra', $long( 200 ) ) );
$sub = wp_insert_user(
	[
		'user_login' => 't081_sub_' . wp_generate_password( 6, false ),
		'user_pass'  => wp_generate_password( 20 ),
		'user_email' => 't081' . wp_generate_password( 6, false, false ) . '@example.invalid',
		'role'       => 'subscriber',
	]
);
if ( ! is_wp_error( $sub ) && (int) $sub > 1 ) {
	$made_users[] = (int) $sub;
}
$snap = static fn( int $id ): string => wp_json_encode( [ $meta( $id, '_vx_desc_source' ), $meta( $id, '_vx_lock_text' ), $meta( $id, '_vx_text_tier' ), $meta( $id, '_vx_text_reviewer' ) ] );
$s0   = $snap( $s_ua );
$_POST = [ 'vx_text_state' => 'reviewed', 'vx_text_tier' => 'T0' ]; // No nonce.
$box->save( $s_ua, get_post( $s_ua ) );
$_POST = [];
$ok( $s0 === $snap( $s_ua ), 'AC9 no nonce: nothing changes' );
$_POST = [ 'vx_text_box_nonce' => 'bogus', 'vx_text_state' => 'reviewed' ];
$box->save( $s_ua, get_post( $s_ua ) );
$_POST = [];
$ok( $s0 === $snap( $s_ua ), 'AC9 invalid nonce: nothing changes' );
if ( ! is_wp_error( $sub ) ) {
	$box_save( $s_ua, [ 'vx_text_state' => 'reviewed', 'vx_text_tier' => 'T0' ], (int) $sub );
	$ok( $s0 === $snap( $s_ua ), 'AC9 user without edit_product: nothing changes' );
}
$box_save( $s_ua, [ 'vx_text_state' => 'bogus', 'vx_text_tier' => 'T0' ] );
$ok( $s0 === $snap( $s_ua ), 'AC9 invalid state rejected, meta unchanged' );
$box_save( $s_ua, [ 'vx_text_state' => 'reviewed', 'vx_text_tier' => 'T9' ] );
$ok( $s0 === $snap( $s_ua ), 'AC9 invalid tier rejected, meta unchanged' );
$sbox = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Integrations/Partners/Admin/ProductTextBox.php' );
$ok( 1 === preg_match( '/wp_verify_nonce/', $sbox ) && 1 === preg_match( "/current_user_can\( 'edit_product'/", $sbox ) && 0 === preg_match( '/\$_(GET|REQUEST)/', $sbox ), 'AC9 code: nonce + cap, no GET / REQUEST use' );

// ---------------------------------------------------------------- S6: AC6 gate matrix (predicate + rendered).
$mkg = static function ( string $id, int $chars, int $np, int $npics, string $extra = '' ) use ( $mk, $offer, $long, $params, $publish, $pictures ): array {
	[ $ua, $ru ] = $mk( $offer( $id, 't081 Gate ' . $id, $long( $chars ), 150.0, true, $params( $np ) ) );
	$pictures( $ua, $npics );
	$publish( $ua, $ru );
	return [ $ua, $ru ];
};
[ $ga ] = $mkg( 'ga', 220, 4, 3 );
[ $gb ] = $mkg( 'gb', 60, 4, 3 );
[ $gc ] = $mkg( 'gc', 220, 2, 3 );
[ $gd ] = $mkg( 'gd', 220, 4, 1 );
[ $ge ] = $mkg( 'ge', 220, 4, 3 );
[ $gf ] = $mkg( 'gf', 220, 4, 3 );
[ $gg ] = $mkg( 'gg', 220, 4, 3 );
[ $gh, $gh_ru ] = $mkg( 'gh', 220, 4, 3 );
$ok( 4 <= ProductIndexGate::params( wc_get_product( $ga ) ), 'AC6 fixture ga has >= 4 usable params' );
$ok( 2 === ProductIndexGate::params( wc_get_product( $gc ) ), 'AC6 fixture gc has exactly 2 usable params' );
$ok( 1 === ProductIndexGate::pictures( wc_get_product( $gd ) ) && 3 === ProductIndexGate::pictures( wc_get_product( $ga ) ), 'AC6 picture counts (featured + gallery)' );
// (e) tier T1; (f) manual 40 chars via the box; (g) out of stock.
$pe = wc_get_product( $ge );
$pe->update_meta_data( '_vx_text_tier', 'T1' );
$pe->save();
$set_content( $gf, 'Ручний текст на сорок символів, ок.' );
$box_save( $gf, [ 'vx_text_state' => 'manual', 'vx_text_tier' => '' ] );
$pg = wc_get_product( $gg );
$pg->set_stock_status( 'outofstock' );
ProductSync::guarded( static fn() => $pg->save() );
$idx = static fn( int $id ): string => $meta( $id, '_vx_idx' );
$ok( '1' === $idx( $ga ), 'AC6a stored _vx_idx = 1' );
$ok( '0' === $idx( $gb ) && '0' === $idx( $gc ) && '0' === $idx( $gd ), 'AC6b/c/d stored _vx_idx = 0 (thin / 2 params / 1 picture)' );
$ok( '0' === $idx( $ge ), 'AC6e T1 feed text -> 0' );
$ok( '1' === $idx( $gf ) && 'manual' === $meta( $gf, '_vx_desc_source' ) && (int) $meta( $gf, '_vx_text_reviewer' ) > 0, 'AC6f box manual with a short text -> 1 (state wins, reviewer set)' );
$ok( '1' === $idx( $gg ), 'AC6g out of stock still indexable' );
$urls = [];
foreach ( [ 'ga', 'gb', 'gc', 'gd', 'ge', 'gf', 'gg' ] as $k ) {
	$urls[ $k ] = (string) get_permalink( ${$k} );
}
$map = [
	'ga' => 'index',
	'gb' => 'noindex',
	'gc' => 'noindex',
	'gd' => 'noindex',
	'ge' => 'noindex',
	'gf' => 'index',
	'gg' => 'index',
];
$sm = $sitemap();
foreach ( $map as $k => $want ) {
	[ $code, $html ] = $preview( $urls[ $k ] );
	$rb              = $robots( $html );
	$slug            = (string) get_post_field( 'post_name', ${$k} );
	$ok( 200 === $code, "AC6 $k PDP 200" );
	$ok( 'index' === $want ? ( false === strpos( $rb, 'noindex' ) && '' !== $rb && 0 !== strpos( $rb, 'DUPLICATE' ) ) : ( 0 === strpos( $rb, 'noindex' ) && false !== strpos( $rb, 'follow' ) ), "AC6 $k robots '$rb' expected $want" );
	$ok( ( 'index' === $want ) === ( false !== strpos( $sm, '/' . $slug . '/' ) ), "AC6 $k sitemap presence = $want" );
	$ok( 1 === preg_match( '~<link rel="canonical" href="' . preg_quote( $urls[ $k ], '~' ) . '"~', $html ) || 'index' !== $want, "AC6 $k canonical is self" );
}
// (e) promotion within one request cycle.
$box_save( $ge, [ 'vx_text_state' => 'reviewed', 'vx_text_tier' => 'T1' ] );
$ok( '1' === $idx( $ge ), 'AC6e reviewed -> _vx_idx 1' );
[ , $html ] = $preview( $urls['ge'] );
$ok( false === strpos( $robots( $html ), 'noindex' ) && false !== strpos( $sitemap(), '/' . get_post_field( 'post_name', $ge ) . '/' ), 'AC6e reviewed: index + sitemap right after the state save (sitemap invalidated)' );
// (h) RU twin rules + hreflang.
$hc    = static fn( string $html ): int => preg_match_all( '~<link rel="alternate"[^>]*hreflang="~i', $html );
$ru_of = static fn( int $ua ): int => (int) $pll->translate_post( $ua, 'ru' );
$ok( $gh_ru > 1 && $ru_of( $gh ) === $gh_ru, 'AC6h RU twin linked' );
$ok( '1' === $idx( $gh ) && '0' === $idx( $gh_ru ), 'AC6h RU twin feed/flag 1 -> 0 while UA is 1' );
[ , $html_ua ] = $preview( (string) get_permalink( $gh ) );
[ , $html_ru ] = $preview( (string) get_permalink( $gh_ru ) );
$ok( 0 === $hc( $html_ua ) && 0 === $hc( $html_ru ), 'AC6h no hreflang on either member (RU noindex)' );
$ok( 0 === strpos( $robots( $html_ru ), 'noindex' ) && false === strpos( $sitemap(), '/' . get_post_field( 'post_name', $gh_ru ) . '/' ), 'AC6h RU noindex + not in sitemap' );
// RU reviewed while UA fails the gate.
[ $gi, $gi_ru ] = $mkg( 'gi', 60, 4, 3 );
$box_save( $gi_ru, [ 'vx_text_state' => 'reviewed', 'vx_text_tier' => '' ] );
$ok( '0' === $meta( $gi, '_vx_idx' ) && '0' === $idx( $gi_ru ) && '0' === $meta( $gi_ru, '_vx_ru_untranslated' ), 'AC6h RU reviewed + UA gate-failing -> RU 0 (flag lifted)' );
[ , $html_ru ] = $preview( (string) get_permalink( $gi_ru ) );
[ , $html_ua ] = $preview( (string) get_permalink( $gi ) );
$ok( 0 === strpos( $robots( $html_ru ), 'noindex' ) && 0 === $hc( $html_ru ) && 0 === $hc( $html_ua ), 'AC6h RU reviewed + UA failing: noindex, no hreflang' );
// RU reviewed + UA passing.
$box_save( $gh_ru, [ 'vx_text_state' => 'reviewed', 'vx_text_tier' => '' ] );
$ok( '1' === $idx( $gh_ru ) && '0' === $meta( $gh_ru, '_vx_ru_untranslated' ), 'AC6h RU reviewed + UA passing -> RU 1, flag 0' );
UntranslatedRu::is_untranslated( $gh_ru );
[ , $html_ua ] = $preview( (string) get_permalink( $gh ) );
[ , $html_ru ] = $preview( (string) get_permalink( $gh_ru ) );
$langs = static function ( string $html ): array {
	preg_match_all( '~<link rel="alternate"[^>]*hreflang="([^"]+)"~i', $html, $m );
	sort( $m[1] );
	return $m[1];
};
$ok( false === strpos( $robots( $html_ru ), 'noindex' ) && false !== strpos( $sitemap(), '/' . get_post_field( 'post_name', $gh_ru ) . '/' ), 'AC6h RU reviewed + UA passing: RU index + in sitemap' );
$ok( [ 'ru-UA', 'uk', 'x-default' ] === $langs( $html_ua ) && [ 'ru-UA', 'uk', 'x-default' ] === $langs( $html_ru ), 'AC6h hreflang uk/ru-UA/x-default on both members (' . implode( ',', $langs( $html_ua ) ) . ')' );
// RU back to feed -> flag 1, noindex.
$box_save( $gh_ru, [ 'vx_text_state' => 'feed', 'vx_text_tier' => '' ] );
$ok( '1' === $meta( $gh_ru, '_vx_ru_untranslated' ) && '0' === $idx( $gh_ru ), 'AC6h RU back to feed: flag 1, idx 0' );
// S6/S2 warnings on RU twin equal to UA text: rendered box.
$p_ru = get_post( $gh_ru );
ob_start();
$box->render( $p_ru );
$box_html = (string) ob_get_clean();
$ok( false !== strpos( $box_html, 'vx_text_state' ) && false !== strpos( $box_html, 'vx_text_lock' ), 'AC10 box renders state / lock fields' );
// S2 gate: auto-protected manual WITHOUT reviewer is gated by thresholds.
$ok( '0' === $meta( $b_ua, '_vx_idx' ) || '' === $meta( $b_ua, '_vx_idx' ), 'S2 auto-protected manual (no reviewer, short text) is not indexable' );
// (i) non-Protovar demo products unchanged (read only).
$demos = array_map( 'intval', $wpdb->get_col( "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = '_vx_demo' LEFT JOIN {$wpdb->postmeta} v ON v.post_id = p.ID AND v.meta_key = '_vx_partner' WHERE p.post_type = 'product' AND p.post_status = 'publish' AND v.meta_id IS NULL ORDER BY p.ID LIMIT 12" ) );
$ok( count( $demos ) > 0, 'AC6i demo products found' );
$sm_all = $sitemap();
$shown  = 0;
foreach ( $demos as $demo ) {
	$ok( ProductIndexGate::is_indexable( $demo ) && '' === $meta( $demo, '_vx_idx' ), "AC6i demo #$demo: predicate true, no _vx_idx written" );
	[ $code, $html ] = $preview( (string) get_permalink( $demo ) );
	$rb              = $robots( $html );
	if ( 200 === $code && '' !== $rb && false === strpos( $rb, 'noindex' ) ) {
		++$shown;
		$ok( 0 !== strpos( $rb, 'DUPLICATE' ), "AC6i demo #$demo single robots meta" );
		$ok( false !== strpos( $sm_all, '/' . get_post_field( 'post_name', $demo ) . '/' ), "AC6i demo #$demo in the sitemap" );
	}
}
$ok( $shown > 0, 'AC6i at least one demo product renders index' );

// ---------------------------------------------------------------- S7: AC7 fail closed + thresholds filter.
$ok( true === ProductIndexGate::is_indexable( $ga ), 'AC7 baseline: ga indexable' );
delete_post_meta( $ga, '_vx_idx' ); // Force the live path.
$boom = static function () {
	throw new RuntimeException( 'forced' );
};
add_filter( 'vextra/core/seo/product_gate_thresholds', $boom );
$ref = new ReflectionProperty( ProductIndexGate::class, 'memo' );
$ref->setAccessible( true );
$ref->setValue( null, [] );
$ok( false === ProductIndexGate::is_indexable( $ga ), 'AC7 exception in the predicate -> false (fails closed)' );
$gate_probe = new ProductIndexGate( $pll, \Vextra\Core\Plugin::instance()->integration( 'rankmath' ) );
global $wp_query;
$wp_query = new WP_Query( [ 'p' => $ga, 'post_type' => 'product' ] ); // The request-side robots filter, exception forced in this process.
$wp_query->the_post();
$res = $gate_probe->robots( [ 'index' => 'index', 'follow' => 'follow' ] );
$ok( is_singular( 'product' ) && 'noindex' === ( $res['index'] ?? '' ) && 'follow' === ( $res['follow'] ?? '' ), 'AC7 robots filter adds noindex, follow when the predicate throws' );
wp_reset_postdata();
remove_filter( 'vextra/core/seo/product_gate_thresholds', $boom );
$ref->setValue( null, [] );
$ok( true === ProductIndexGate::is_indexable( $ga ) && '' === $meta( $ga, '_vx_idx' ), 'AC7 live fallback computes true and does not store from a read' );
$loose = static fn( array $t ): array => array_merge( $t, [ 'min_chars' => 10 ] );
add_filter( 'vextra/core/seo/product_gate_thresholds', $loose );
$ok( true === ProductIndexGate::compute( $gb ), 'AC7 threshold filter: min_chars 10 lets the 60-char text pass' );
remove_filter( 'vextra/core/seo/product_gate_thresholds', $loose );
$ok( false === ProductIndexGate::compute( $gb ), 'AC7 default thresholds restored: fails again' );
ProductIndexGate::refresh( $ga );
$sm = $sitemap();
$ok( '1' === $idx( $ga ), 'AC7 refresh stores 1' );
// S3: missing _vx_idx -> excluded from the sitemap (fail closed).
delete_post_meta( $ga, '_vx_idx' );
$ref2 = new ReflectionProperty( ProductIndexGate::class, 'excluded' );
$ref2->setAccessible( true );
$ref2->setValue( null, null );
\Vextra\Core\Plugin::instance()->integration( 'rankmath' )->invalidate_sitemap( 'product' );
$ok( false === strpos( $sitemap(), '/' . get_post_field( 'post_name', $ga ) . '/' ), 'S3 Protovar product without _vx_idx is not in the sitemap' );
ProductIndexGate::refresh( $ga );

// AC9 autosave (last: the constant stays defined for the rest of the process).
define( 'DOING_AUTOSAVE', true );
$s1 = $snap( $s_ua );
$box_save( $s_ua, [ 'vx_text_state' => 'reviewed', 'vx_text_tier' => 'T0' ] );
$ok( $s1 === $snap( $s_ua ), 'AC9 autosave: nothing changes' );

// ---------------------------------------------------------------- Leftover check (cleanup runs again via the registry).
$cleanup();
$left = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'product' AND post_title LIKE 't081%'" );
$ok( 0 === $left, 'cleanup: no t081 product left' );
$ok( 200 === $preview( home_url( '/' ) )[0] && 200 === $preview( home_url( '/ru/' ) )[0], 'cleanup: / and /ru/ still render' );

echo "\n" . ( $total - $fails ) . "/$total checks passed" . ( $fails > 0 ? ", $fails FAILED" : '' ) . "\n";
exit( $fails > 0 ? 1 : 0 );
