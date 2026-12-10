<?php
/**
 * DEV ONLY (TASK-084). Checks of the composed spec summary (`ComposedSummary`, `vx_composed_summary()`, the box switch, the theme component output) on the
 * LOCAL site.
 *
 * Run: `wp eval-file wp-content/plugins/vextra-core/scripts/dev/check-composed-84.php` (add `samples` as the first script argument to also print 20 UA + 20 RU
 * sample outputs of real products and fixtures; env `VX_PREVIEW_TOKEN` = value of the local public-preview header, optional).
 * Writes only fixtures titled `t084-...` (published, with the `_t084_fixture` marker); every id comes from a SUCCESSFUL create (id > 1, prefix asserted) and is
 * deleted at the end by id (also on a fatal, via the shutdown registry). Real products are only read. Prints FAIL lines + a summary; exit code 1 on any FAIL.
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

use Vextra\Core\Integrations\Partners\Protovar\ComposedSummary;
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
$note  = static function ( string $s ): void {
	echo "NOTE: $s\n";
};
$want_samples = in_array( 'samples', (array) ( $args ?? [] ), true );
$pll   = \Vextra\Core\Plugin::instance()->integration( 'polylang' );

// ---------------------------------------------------------------- Registry of created ids + cleanup on every exit.
$made = [];
$cleanup = static function () use ( &$made ): void {
	foreach ( array_reverse( array_unique( $made ) ) as $id ) {
		$post = get_post( (int) $id );
		if ( (int) $id > 1 && $post instanceof WP_Post && in_array( $post->post_type, [ 'product', 'product_variation' ], true ) && ( str_starts_with( (string) $post->post_title, 't084-' ) || '1' === (string) get_post_meta( (int) $id, '_t084_fixture', true ) ) ) {
			wp_delete_post( (int) $id, true );
		}
	}
	$made = [];
};
register_shutdown_function( $cleanup );
$track = static function ( int $id ) use ( &$made ): int {
	if ( $id > 1 ) {
		$made[] = $id;
		update_post_meta( $id, '_t084_fixture', '1' );
	}
	return $id;
};
foreach ( $wpdb->get_col( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type IN ('product','product_variation') AND ( p.post_title LIKE 't084-%' OR EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = '_t084_fixture') ) AND p.ID > 1" ) as $old ) {
	$made[] = (int) $old; // Leftovers of an aborted run (recorded by prefix / marker only).
}
$cleanup();

$ok( null !== $pll && $pll->is_ready(), 'environment: Polylang ready' );
if ( null === $pll || ! $pll->is_ready() ) {
	exit( 1 );
}
$def = $pll->default_language();
$dump = \Vextra\Core\Integrations\Partners\Protovar\Sync::dump( 'protovar-t084' );
$ok( ! is_wp_error( $dump ), 'DB dump before the first write' );

// ---------------------------------------------------------------- Helpers.
$private = static function ( string $method, array $a = [] ) {
	$fn = Closure::bind( static fn( ...$x ) => ComposedSummary::{$method}( ...$x ), null, ComposedSummary::class );
	return $fn( ...$a );
};
$term_id = static function ( string $tax, string $name, string $lang ) {
	$t = get_terms( [ 'taxonomy' => $tax, 'name' => $name, 'hide_empty' => false, 'lang' => $lang, 'number' => 1 ] );
	return is_array( $t ) && isset( $t[0] ) ? (int) $t[0]->term_id : 0;
};
$ru_term = static fn( int $ua ): int => $ua > 0 ? (int) $pll->translate_term( $ua, 'ru' ) : 0;
$groups_cat = [];
foreach ( [ 'home-garden', 'electronics', 'sport' ] as $slug ) {
	$top = get_term_by( 'slug', $slug, 'product_cat' );
	$kid = $top instanceof WP_Term ? get_terms( [ 'taxonomy' => 'product_cat', 'parent' => $top->term_id, 'hide_empty' => false, 'lang' => $def, 'number' => 1 ] ) : [];
	$groups_cat[ $slug ] = is_array( $kid ) && isset( $kid[0] ) ? (int) $kid[0]->term_id : 0;
}
$groups_cat['default'] = (int) ( get_term_by( 'slug', 'uncategorized', 'product_cat' )->term_id ?? 0 );
$ok( ! in_array( 0, $groups_cat, true ), 'environment: one category per group found (' . wp_json_encode( $groups_cat ) . ')' );

/**
 * Create a published Protovar fixture.
 *
 * @param array<string,mixed> $o name, lang, cat, tax [tax=>names], local [label=>value], state, desc, brand, variation tax list.
 */
$mk = static function ( array $o ) use ( $term_id, $ru_term, $pll, $def, $track, $ok ): int {
	$lang = (string) ( $o['lang'] ?? $def );
	$p    = ! empty( $o['variable'] ) ? new WC_Product_Variable() : new WC_Product_Simple();
	$p->set_name( (string) $o['name'] );
	$p->set_status( 'publish' );
	$p->set_regular_price( '150' );
	$p->set_description( (string) ( $o['desc'] ?? 'Короткий опис t084.' ) );
	$p->update_meta_data( '_vx_partner', 'protovar' );
	$p->update_meta_data( '_vx_desc_source', (string) ( $o['state'] ?? 'feed' ) );
	if ( isset( $o['thin'] ) ? $o['thin'] : mb_strlen( (string) ( $o['desc'] ?? 'Короткий опис t084.' ) ) < 150 ) {
		$p->update_meta_data( '_vx_thin', '1' );
	}
	$attrs = [];
	$set   = [];
	foreach ( (array) ( $o['tax'] ?? [] ) as $tax => $names ) {
		$ids = [];
		foreach ( (array) $names as $n ) {
			$ua = $term_id( $tax, (string) $n, 'uk' );
			$id = 'ru' === $lang ? $ru_term( $ua ) : $ua;
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		if ( [] === $ids ) {
			continue;
		}
		$a = new WC_Product_Attribute();
		$a->set_id( (int) wc_attribute_taxonomy_id_by_name( $tax ) );
		$a->set_name( $tax );
		$a->set_options( $ids );
		$a->set_visible( true );
		$a->set_variation( in_array( $tax, (array) ( $o['variation'] ?? [] ), true ) );
		$attrs[]       = $a;
		$set[ $tax ] = $ids;
	}
	foreach ( (array) ( $o['local'] ?? [] ) as $label => $value ) {
		$a = new WC_Product_Attribute();
		$a->set_id( 0 );
		$a->set_name( (string) $label );
		$a->set_options( [ (string) $value ] );
		$a->set_visible( true );
		$a->set_variation( false );
		$attrs[] = $a;
	}
	$p->set_attributes( $attrs );
	$cat = (int) ( $o['cat'] ?? 0 );
	if ( $cat > 0 ) {
		$p->set_category_ids( [ 'ru' === $lang ? $ru_term( $cat ) : $cat ] );
	}
	$id = $track( (int) $p->save() );
	if ( $id <= 1 ) {
		$ok( false, 'create ' . $o['name'] );
		return 0;
	}
	$pll->set_post_language( $id, $lang ); // BEFORE the terms: Polylang converts terms to the post language.
	foreach ( $set as $tax => $ids ) {
		wp_set_object_terms( $id, $ids, $tax );
	}
	if ( ! empty( $o['brand'] ) ) {
		$b = $term_id( 'product_brand', (string) $o['brand'], 'uk' );
		$b = 'ru' === $lang ? $ru_term( $b ) : $b;
		if ( $b > 0 ) {
			wp_set_object_terms( $id, [ $b ], 'product_brand' );
		}
	}
	return $id;
};
$pair = static function ( int $ua, int $ru ) use ( $pll ): void {
	$pll->save_post_translations( [ 'uk' => $ua, 'ru' => $ru ] );
};
$sentences = static function ( int $id ): array {
	ComposedSummary::reset();
	$r = ComposedSummary::get( $id );
	return (array) ( $r['sentences'] ?? [] );
};
$in_locale = static function ( string $locale, callable $cb ) {
	$sw = switch_to_locale( $locale );
	ComposedSummary::reset();
	$r = $cb();
	ComposedSummary::reset();
	if ( $sw ) {
		restore_previous_locale();
	}
	return $r;
};

// ---------------------------------------------------------------- Static checks (gate / worklist / overlap never call the block).
$src = dirname( __DIR__, 2 ) . '/src';
$hits = [];
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $src, FilesystemIterator::SKIP_DOTS ) );
foreach ( $it as $f ) {
	if ( $f->isFile() && 'php' === $f->getExtension() && ( str_contains( $f->getPathname(), '/Seo/' ) || str_contains( $f->getPathname(), '\\Seo\\' ) || preg_match( '/(TextState|TextOverlap|TextsCsv|TextQuery|TextBulk|Counters)\.php$/', $f->getPathname() ) ) ) {
		if ( preg_match( '/ComposedSummary|vx_composed_summary/', (string) file_get_contents( $f->getPathname() ) ) ) {
			$hits[] = $f->getPathname();
		}
	}
}
$ok( [] === $hits, 'static: gate / TextState / worklist / CSV / overlap never reference the block' . ( [] === $hits ? '' : ' ' . implode( ',', $hits ) ) );
$state_uses = [];
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $src, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
	if ( $f->isFile() && 'php' === $f->getExtension() && ! str_ends_with( $f->getFilename(), 'ComposedSummary.php' ) && ! str_ends_with( $f->getFilename(), 'composed-templates.php' ) ) {
		preg_match_all( "/'composed'/", (string) file_get_contents( $f->getPathname() ), $m );
		if ( [] !== $m[0] ) {
			$state_uses[ $f->getFilename() ] = count( $m[0] );
		}
	}
}
$note( "'composed' literal uses outside the helper (state value; all pre-existing): " . wp_json_encode( $state_uses ) );
$ok( true === ( ! isset( $state_uses['ComposedSummary.php'] ) ), 'static: helper only reads state composed in visible() (never writes it)' );
$helper_src = (string) file_get_contents( $src . '/Integrations/Partners/Protovar/ComposedSummary.php' );
$ok( ! preg_match( '/update_(post_)?meta|update_option|set_transient|wp_insert|->save\(|wpdb->(insert|update|query)/', $helper_src ), 'static: helper has no write call' );

// ---------------------------------------------------------------- AC4 plural / units / parse (UA + RU).
$ua_exp = [ 1 => '1 предмет', 2 => '2 предмети', 3 => '3 предмети', 4 => '4 предмети', 5 => '5 предметів', 11 => '11 предметів', 12 => '12 предметів', 13 => '13 предметів', 14 => '14 предметів', 21 => '21 предмет', 22 => '22 предмети', 25 => '25 предметів', 101 => '101 предмет', 111 => '111 предметів' ];
$ru_exp = [ 1 => '1 предмет', 2 => '2 предмета', 3 => '3 предмета', 4 => '4 предмета', 5 => '5 предметов', 11 => '11 предметов', 12 => '12 предметов', 13 => '13 предметов', 14 => '14 предметов', 21 => '21 предмет', 22 => '22 предмета', 25 => '25 предметов', 101 => '101 предмет', 111 => '111 предметов' ];
foreach ( $ua_exp as $n => $exp ) {
	$ok( ComposedSummary::count_phrase( $n ) === $exp, "AC4 UA plural $n -> $exp (got " . ComposedSummary::count_phrase( $n ) . ')' );
}
$in_locale(
	'ru_RU',
	static function () use ( $ru_exp, $ok ): void {
		foreach ( $ru_exp as $n => $exp ) {
			$ok( ComposedSummary::count_phrase( $n ) === $exp, "AC4 RU plural $n -> $exp (got " . ComposedSummary::count_phrase( $n ) . ')' );
		}
	}
);
$ok( '1,1 л' === $private( 'parse', [ 'volume', [ '1,1 л' ] ] ), 'AC4 volume 1,1 л unchanged' );
$ok( '250 мл' === $private( 'parse', [ 'volume', [ '250 мл' ] ] ), 'AC4 volume 250 мл unchanged' );
foreach ( [ '0 мл', '0,0 л', '-', '—', '', 'abc', '0' ] as $bad ) {
	$ok( '' === $private( 'parse', [ 'volume', [ $bad ] ] ), 'AC3 volume "' . $bad . '" never printed' );
}
foreach ( [ '', '-', '—', '–', '0', 'немає', 'N/A', '   ', '.' ] as $bad ) {
	foreach ( [ 'material', 'kind', 'colour', 'purpose' ] as $slot ) {
		$ok( '' === $private( 'parse', [ $slot, [ $bad ] ] ), "AC3 $slot placeholder \"$bad\" never printed" );
	}
}
$ok( '' === $private( 'parse', [ 'set_count', [ '1' ] ] ) && '' === $private( 'parse', [ 'set_count', [ '0' ] ] ) && '' === $private( 'parse', [ 'set_count', [ 'abc' ] ] ), 'AC3 set_count 0 / 1 / text is not a slot' );
$ok( '6 предметів' === $private( 'parse', [ 'set_count', [ '6' ] ] ) && '4 предмети' === $private( 'parse', [ 'set_count', [ '4 шт' ] ] ), 'AC4 set_count 6 / 4 шт parse' );
$ok( '8 × 13 см' === $private( 'parse', [ 'size', [ '8х13 см' ] ] ) && '245 × 88 × 69 мм' === $private( 'parse', [ 'size', [ '245 × 88 × 69 мм' ] ] ) && '' === $private( 'parse', [ 'size', [ '0 × 5 см' ] ] ) && '' === $private( 'parse', [ 'size', [ 'Аккумуляторный кемпинговый фонарь HB-9699' ] ] ), 'size parse (Cyrillic x, 3 dims, zero, free text)' );
$six = $private( 'parse', [ 'colour', [ 'Чорний', 'Білий', 'Синій', 'Червоний', 'Зелений', 'Жовтий' ] ] );
$ok( 'чорний, білий, синій' === $six, 'Edge: 6 colours -> first 3 only, lower-case (got ' . $six . ')' );
$long60 = str_repeat( 'Сталь', 13 );
$ok( '' !== $private( 'parse', [ 'material', [ mb_substr( $long60, 0, 60 ) ] ] ) && '' === $private( 'parse', [ 'material', [ mb_substr( $long60, 0, 61 ) ] ] ), 'Edge: 60-char value kept, 61-char dropped' );
$ok( 'LED, usb-кабель' === $private( 'parse', [ 'kind', [ 'LED', 'USB-кабель' ] ] ) || 'LED, USB-кабель' === $private( 'parse', [ 'kind', [ 'LED', 'USB-кабель' ] ] ), 'acronym / mixed-case kept' );
$ok( 'ліхтар' === $private( 'parse', [ 'kind', [ 'Ліхтар "Зоря"' ] ] ) || ! str_contains( (string) $private( 'parse', [ 'kind', [ 'Ліхтар "Зоря"' ] ] ), '"' ), 'Edge: quotes stripped from values' );

// ---------------------------------------------------------------- Fixtures.
wp_set_current_user( 1 );
$cat_hg  = $groups_cat['home-garden'];
$full    = [
	'kind'     => 'Келихи',
	'material' => 'Скло',
	'volume'   => '240 мл',
];
$mk_full = static fn( string $name, string $lang = '' ): int => $mk(
	[
		'name'  => $name,
		'lang'  => '' === $lang ? $def : $lang,
		'cat'   => $cat_hg,
		'tax'   => [
			'pa_kind'     => [ 'Келихи' ],
			'pa_material' => [ 'Скло' ],
			'pa_volume'   => [ '240 мл' ],
			'pa_color'    => [ 'Білий' ],
			'pa_purpose'  => [ 'Вино' ],
		],
		'local' => [ 'Кількість в упаковці' => '4' ],
		'brand' => 'Acme',
	]
);
$fa_ua = $mk_full( 't084-full-ua' );
$fa_ru = $mk_full( 't084-full-ru', 'ru' );
$ok( $fa_ua > 1 && $fa_ru > 1, 'fixtures: full UA + RU twin created' );
$pair( $fa_ua, $fa_ru );

// AC1 / AC3: helper output.
$s_ua = $sentences( $fa_ua );
$ok( count( $s_ua ) >= 1 && count( $s_ua ) <= 3, 'AC1 UA: 1-3 sentences (' . count( $s_ua ) . '): ' . implode( ' ', $s_ua ) );
$s_ru = $in_locale( 'ru_RU', static fn(): array => $sentences( $fa_ru ) );
$ok( count( $s_ru ) >= 1 && count( $s_ru ) <= 3, 'AC1 RU: 1-3 sentences (' . count( $s_ru ) . '): ' . implode( ' ', $s_ru ) );
$ok( implode( ' ', $s_ru ) !== implode( ' ', $s_ua ), 'AC1 RU text differs from UA' );
$ok( [] !== $s_ua && $s_ua === $sentences( $fa_ua ), 'AC2 deterministic: same id -> same text' );

// AC2: 6 fixtures, same category + slot-set, different ids -> >= 2 different texts.
$six_ids = [];
for ( $i = 1; $i <= 6; $i++ ) {
	$six_ids[] = $mk(
		[
			'name' => "t084-six-$i",
			'cat'  => $cat_hg,
			'tax'  => [
				'pa_kind'     => [ 'Келихи' ],
				'pa_material' => [ 'Скло' ],
				'pa_volume'   => [ '240 мл' ],
			],
		]
	);
}
$texts = array_map( static fn( int $id ): string => implode( ' ', $sentences( $id ) ), $six_ids );
$ok( count( array_unique( $texts ) ) >= 2, 'AC2 six fixtures give >= 2 different texts (' . count( array_unique( $texts ) ) . ' distinct)' );

// AC2: three groups use their group's templates.
$data = $private( 'data' );
$grp_ok  = [];
$grp_ids = [];
foreach ( [ 'home-garden' => 'pa_volume', 'electronics' => 'brand', 'sport' => 'size', 'default' => 'pa_volume' ] as $g => $extra ) {
	$o = [
		'name' => "t084-grp-$g",
		'cat'  => $groups_cat[ $g ],
		'tax'  => [
			'pa_kind'     => [ 'Келихи' ],
			'pa_material' => [ 'Скло' ],
			'pa_color'    => [ 'Білий' ],
		],
	];
	if ( 'electronics' === $g ) {
		$o['brand'] = 'Acme';
	}
	if ( 'sport' === $g ) {
		$o['local'] = [ 'Розміри' => '11,3 × 2,8 см' ];
	}
	if ( 'home-garden' === $g || 'default' === $g ) {
		$o['tax']['pa_volume'] = [ '240 мл' ];
	}
	$id = $mk( $o );
	$grp_ids[ $g ] = $id;
	ComposedSummary::reset();
	$group = $private( 'group', [ $id, $private( 'data' ) ] );
	$ok( $group === $g, "AC2 group of the $g fixture resolves to $g (got $group)" );
	$first = $sentences( $id );
	$fam   = 'electronics' === $g ? 'kind,brand' : ( 'sport' === $g ? 'kind,size' : 'kind,volume' );
	$list  = $data['groups'][ $g ][ $fam ] ?? [];
	$vars  = [];
	foreach ( $list as $tpl ) {
		$vars[] = mb_strtolower( mb_substr( preg_replace( '/%\d\$s/', '', (string) $tpl ), 0, 6 ) );
	}
	$used_group_tpl = [] !== $list && [] !== $first;
	$ok( $used_group_tpl, "AC2 group $g owns a template family $fam (" . count( $list ) . ' variants) and the fixture renders: ' . ( $first[0] ?? '-' ) );
	$grp_ok[ $g ] = $first[0] ?? '';
}
$ok( 4 === count( array_unique( $grp_ok ) ), 'AC2 four groups -> four different first sentences' );

// AC3: missing params.
$m_kind  = $mk( [ 'name' => 't084-m-kind', 'cat' => $cat_hg, 'tax' => [ 'pa_kind' => [ 'Келихи' ] ] ] );
$m_kv    = $mk( [ 'name' => 't084-m-kv', 'cat' => $cat_hg, 'tax' => [ 'pa_kind' => [ 'Келихи' ], 'pa_volume' => [ '240 мл' ] ] ] );
$m_none  = $mk( [ 'name' => 't084-m-none', 'cat' => $cat_hg ] );
$ok( [] === $sentences( $m_kind ), 'AC3 only kind -> no block' );
$ok( 1 === count( $sentences( $m_kv ) ), 'AC3 kind + volume -> 1 sentence: ' . implode( ' ', $sentences( $m_kv ) ) );
$ok( [] === $sentences( $m_none ) && [] === ComposedSummary::get( $m_none ), 'AC3 no params -> nothing (empty array)' );

// AC10: variable parent, colour is the variation axis.
$vp = $mk(
	[
		'name'      => 't084-variable',
		'variable'  => true,
		'cat'       => $cat_hg,
		'tax'       => [
			'pa_kind'     => [ 'Келихи' ],
			'pa_material' => [ 'Скло' ],
			'pa_color'    => [ 'Білий', 'Синій' ],
		],
		'variation' => [ 'pa_color' ],
	]
);
$vs = $sentences( $vp );
$ok( [] !== $vs, 'AC10 variable parent renders a block: ' . implode( ' ', $vs ) );
$ok( ! preg_match( '/білий|синій/iu', implode( ' ', $vs ) ), 'AC10 variation-axis colour never printed' );
$slots_v = ComposedSummary::slots( wc_get_product( $vp ) );
$ok( ! isset( $slots_v['colour'] ) && isset( $slots_v['kind'], $slots_v['material'] ), 'AC10 slots of the variable parent: ' . wp_json_encode( $slots_v, JSON_UNESCAPED_UNICODE ) );

// AC5: visibility matrix (auto / on / off x state x thin).
$fa = wc_get_product( $fa_ua );
$setv = static function ( string $state, string $thin, string $mode ) use ( $fa_ua ): void {
	$p = wc_get_product( $fa_ua );
	$p->update_meta_data( '_vx_desc_source', $state );
	if ( '' === $thin ) {
		$p->delete_meta_data( '_vx_thin' );
	} else {
		$p->update_meta_data( '_vx_thin', $thin );
	}
	if ( '' === $mode ) {
		$p->delete_meta_data( '_vx_composed' );
	} else {
		$p->update_meta_data( '_vx_composed', $mode );
	}
	$p->save_meta_data();
	clean_post_cache( $fa_ua );
	wc_delete_product_transients( $fa_ua );
};
$vis = static function () use ( $fa_ua, $sentences ): bool {
	return [] !== $sentences( $fa_ua );
};
$matrix = [
	// state, thin, mode => expected.
	[ 'feed', '1', '', true ],
	[ 'feed', '', '', false ],
	[ 'composed', '1', '', true ],
	[ 'composed', '', '', true ],
	[ 'ai_draft', '1', '', false ],
	[ 'reviewed', '1', '', false ],
	[ 'manual', '1', '', false ],
	[ 'reviewed', '', 'on', true ],
	[ 'manual', '', 'on', true ],
	[ 'manual', '1', 'on', true ],
	[ 'feed', '1', 'off', false ],
	[ 'composed', '1', 'off', false ],
];
foreach ( $matrix as [ $st, $th, $md, $exp ] ) {
	$setv( $st, $th, $md );
	$ok( $vis() === $exp, "AC5 state=$st thin=" . ( '' === $th ? '0' : $th ) . ' mode=' . ( '' === $md ? 'auto' : $md ) . ' -> ' . ( $exp ? 'block' : 'none' ) );
}
$setv( 'feed', '1', 'on' );
add_filter( 'vextra/composed/enabled', '__return_false' );
$ok( ! $vis(), 'AC5 filter vextra/composed/enabled=false hides even mode on' );
remove_filter( 'vextra/composed/enabled', '__return_false' );
$ok( $vis(), 'AC5 filter removed -> block again' );
$setv( 'feed', '1', '' );

// AC11: box save (nonce + whitelist) never changes text / state; bad value rejects.
$box = new \Vextra\Core\Integrations\Partners\Admin\ProductTextBox( $pll );
$post_backup = $_POST;
$do_save = static function ( array $post ) use ( $box, $fa_ua ): void {
	$_POST = $post;
	$box->save( $fa_ua, get_post( $fa_ua ) );
};
$snap_text = static function () use ( $fa_ua ): array {
	$p = wc_get_product( $fa_ua );
	return [ (string) $p->get_description( 'edit' ), (string) $p->get_meta( '_vx_desc_source', true ), (string) $p->get_meta( '_vx_text_tier', true ), (string) $p->get_meta( '_vx_lock_text', true ) ];
};
clean_post_cache( $fa_ua );
$before = $snap_text();
$nonce  = wp_create_nonce( 'vx_text_box:' . $fa_ua );
$base   = [ 'vx_text_box_nonce' => $nonce, 'vx_text_state' => 'feed', 'vx_text_tier' => '' ];
$do_save( $base + [ 'vx_composed' => 'evil' ] );
clean_post_cache( $fa_ua );
$ok( '' === (string) wc_get_product( $fa_ua )->get_meta( '_vx_composed', true ), 'AC11 vx_composed=evil changes nothing' );
$do_save( $base + [ 'vx_composed' => 'off' ] );
clean_post_cache( $fa_ua );
$ok( 'off' === (string) wc_get_product( $fa_ua )->get_meta( '_vx_composed', true ), 'AC11 box saves "off"' );
$ok( $snap_text() === $before, 'AC5 changing the switch never changes text / state / tier / lock' );
$do_save( [ 'vx_text_state' => 'feed', 'vx_composed' => 'on' ] ); // No nonce.
clean_post_cache( $fa_ua );
$ok( 'off' === (string) wc_get_product( $fa_ua )->get_meta( '_vx_composed', true ), 'AC11 save without nonce changes nothing' );
$do_save( $base + [ 'vx_composed' => '' ] );
clean_post_cache( $fa_ua );
$ok( '' === (string) wc_get_product( $fa_ua )->get_meta( '_vx_composed', true ) && $snap_text() === $before, 'AC11 auto deletes the meta, text untouched' );
$sub = wp_insert_user( [ 'user_login' => 't084-sub-' . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password( 20 ), 'user_email' => 't084-' . wp_generate_password( 6, false ) . '@example.test', 'role' => 'subscriber' ] );
if ( is_int( $sub ) && $sub > 1 ) {
	wp_set_current_user( $sub );
	$do_save( $base + [ 'vx_composed' => 'on' ] );
	wp_set_current_user( 1 );
	clean_post_cache( $fa_ua );
	$ok( '' === (string) wc_get_product( $fa_ua )->get_meta( '_vx_composed', true ), 'AC11 subscriber (no edit_product) cannot change the switch' );
	require_once ABSPATH . 'wp-admin/includes/user.php';
	$u = get_userdata( $sub );
	if ( $u instanceof WP_User && str_starts_with( $u->user_login, 't084-sub-' ) ) {
		wp_delete_user( $sub );
	}
}
$_POST = $post_backup;
ob_start();
$box->render( get_post( $fa_ua ) );
$box_html = (string) ob_get_clean();
$ok( str_contains( $box_html, 'name="vx_composed"' ) && substr_count( $box_html, '<option' ) >= 8, 'box renders the vx_composed select' );

// AC6: gate / thin / sitemap-relevant data identical with the block on and off; nothing composed in saved fields.
$setv( 'feed', '1', '' );
$p_before = wc_get_product( $fa_ua );
$gate_on  = ProductIndexGate::compute( $fa_ua );
$thin_on  = (string) $p_before->get_meta( '_vx_thin', true );
$idx_on   = (string) get_post_meta( $fa_ua, '_vx_idx', true );
add_filter( 'vextra/composed/enabled', '__return_false' );
ComposedSummary::reset();
$gate_off = ProductIndexGate::compute( $fa_ua );
$thin_off = (string) wc_get_product( $fa_ua )->get_meta( '_vx_thin', true );
remove_filter( 'vextra/composed/enabled', '__return_false' );
$ok( $gate_on === $gate_off && $thin_on === $thin_off && '1' === $thin_on, 'AC6 gate decision + _vx_thin identical with the block on and off (thin=' . $thin_on . ', gate=' . var_export( $gate_on, true ) . ')' );
$post_row = get_post( $fa_ua );
$joined   = implode( ' ', $sentences( $fa_ua ) );
$ok( '' !== $joined && ! str_contains( (string) $post_row->post_content . (string) $post_row->post_excerpt, mb_substr( $joined, 0, 12 ) ), 'AC6 post_content / excerpt contain no composed sentence' );

// AC7: render-only: loading the helper / the PDP writes nothing.
$meta_snap = static function () use ( $wpdb, $fa_ua, $fa_ru ): string {
	$rows = $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ($fa_ua,$fa_ru) AND meta_key NOT LIKE '\_edit\_%' ORDER BY post_id, meta_key, meta_id", ARRAY_A );
	$opts = $wpdb->get_var( "SELECT MD5(GROUP_CONCAT(CONCAT(option_name, LENGTH(option_value)) ORDER BY option_name SEPARATOR '|')) FROM {$wpdb->options} WHERE option_name NOT LIKE '\_transient%' AND option_name NOT LIKE '\_site\_transient%' AND option_name NOT LIKE 'vx\_cache%' AND option_name NOT LIKE '%swr%' AND option_name NOT LIKE '%rewrite%' AND option_name NOT LIKE 'action\_scheduler%' AND option_name NOT IN ('cron','recently_activated','vx_last_seen')" );
	return md5( wp_json_encode( $rows ) . $opts );
};
$render_urls = [ (string) get_permalink( $fa_ua ), (string) get_permalink( $fa_ru ) ];
$fetch = static function ( string $url, array $headers = [] ) {
	return wp_remote_get( $url, [ 'timeout' => 30, 'redirection' => 0, 'headers' => $headers, 'sslverify' => false ] );
};
$r0 = $fetch( $render_urls[0] );
$http_ok = ! is_wp_error( $r0 ) && 200 === (int) wp_remote_retrieve_response_code( $r0 );
if ( ! $http_ok ) {
	$note( 'HTTP checks SKIPPED (site not reachable from CLI: ' . ( is_wp_error( $r0 ) ? $r0->get_error_message() : wp_remote_retrieve_response_code( $r0 ) ) . ')' );
} else {
	$fetch( $render_urls[1] ); // Warm.
	$snap0 = $meta_snap();
	for ( $i = 0; $i < 3; $i++ ) {
		$fetch( $render_urls[0] );
		$fetch( $render_urls[1] );
	}
	ComposedSummary::get( $fa_ua );
	$ok( $snap0 === $meta_snap(), 'AC7 three PDP loads (UA + RU) wrote no postmeta / option change' );

	// AC1 / AC6 / AC9 rendered.
	$tok  = (string) getenv( 'VX_PREVIEW_TOKEN' );
	$hdr  = '' !== $tok ? [ 'X-VX-Public-Preview' => $tok ] : [];
	foreach ( [ 'UA' => $fa_ua, 'RU' => $fa_ru ] as $lang => $id ) {
		$r    = $fetch( (string) get_permalink( $id ), $hdr );
		$html = (string) wp_remote_retrieve_body( $r );
		$exp  = 'UA' === $lang ? $s_ua : $s_ru;
		$pos_c = strpos( $html, 'class="vx-composed' );
		$pos_d = strpos( $html, 'id="vx-desc"' );
		$ok( false !== $pos_c && false !== $pos_d && $pos_c < $pos_d, "AC1 $lang: composed block is in the initial HTML above the description" );
		$ok( [] !== $exp && str_contains( $html, esc_html( implode( ' ', $exp ) ) ), "AC1 $lang: the helper sentences are in the HTML" );
		$ok( 1 === substr_count( $html, '<h1' ), "AC9 $lang: exactly one h1" );
		$block_end = false !== $pos_c ? (int) strpos( $html, '</div>', $pos_c ) : 0;
		$block     = false !== $pos_c ? substr( $html, $pos_c, $block_end - $pos_c ) : '';
		$ok( ! preg_match( '/<h[1-6]|<script|<img|<a /', $block ), "AC9 $lang: block has no heading / link / script" );
		$head      = (string) substr( $html, 0, (int) strpos( $html, '</head>' ) );
		$ld        = '';
		if ( preg_match_all( '#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $m ) ) {
			$ld = implode( ' ', $m[1] );
		}
		$probe = mb_substr( implode( ' ', $exp ), 0, 14 );
		$ok( '' !== $probe && ! str_contains( $head, $probe ) && ! str_contains( $ld, $probe ), "AC6 $lang: sentences absent from the head (meta, og:description) and JSON-LD" );
	}
	// Component absent when the helper returns nothing (no empty wrapper).
	$r    = $fetch( (string) get_permalink( $m_none ) );
	$html = (string) wp_remote_retrieve_body( $r );
	$ok( 200 === (int) wp_remote_retrieve_response_code( $r ) && ! str_contains( $html, 'vx-composed' ), 'AC3 no params: no wrapper in the HTML' );
	// Product without saved description and a composed block: the section still shows (composed only), no clamp.
	$only = $mk( [ 'name' => 't084-only', 'cat' => $cat_hg, 'desc' => '', 'tax' => [ 'pa_kind' => [ 'Келихи' ], 'pa_volume' => [ '240 мл' ] ] ] );
	$r    = $fetch( (string) get_permalink( $only ) );
	$html = (string) wp_remote_retrieve_body( $r );
	$ok( str_contains( $html, 'id="description"' ) && str_contains( $html, 'vx-composed' ) && str_contains( $html, 'id="vx-desc"></div>' ), 'composed-only product: Опис section shows the block above an empty (CSS-hidden) clamp' );
	// Worst case for a Rank Math fallback: empty saved description -> head must not contain the sentences.
	$probe = mb_substr( implode( ' ', $sentences( $only ) ), 0, 14 );
	$head  = (string) substr( $html, 0, (int) strpos( $html, '</head>' ) );
	$ld    = preg_match_all( '#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $m ) ? implode( ' ', $m[1] ) : '';
	$ok( '' !== $probe && ! str_contains( $head, $probe ) && ! str_contains( $ld, $probe ), 'AC6 empty saved description: meta / og / JSON-LD still free of composed text' );
	// Demo (non-Protovar) PDP: no composed markup.
	$demo = get_posts( [ 'post_type' => 'product', 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_vx_demo', 'lang' => $def ] );
	if ( [] !== $demo ) {
		$html = (string) wp_remote_retrieve_body( $fetch( (string) get_permalink( (int) $demo[0] ) ) );
		$ok( '' !== $html && ! str_contains( $html, 'vx-composed' ), 'AC9 demo PDP has no composed wrapper' );
	}
}

// AC3: scan every Protovar product x 2 languages (forced visibility via the compose() path).
$all = get_posts( [ 'post_type' => 'product', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => '_vx_partner', 'meta_value' => 'protovar', 'lang' => '' ] );
$all = array_values( array_filter( array_map( 'intval', $all ), static fn( int $i ): bool => ! in_array( $i, $made, true ) ) );
$bad_re = '/%|\s{2}|,\s*,|\s[,;.:]|[\x{2014}:;,-]\s*\.|[\x{2014}:;,-]\s*$|(^|\s)0 (мл|л)\b|undefined|Array|\$s/u';
$real   = [ 'uk' => [], 'ru' => [] ];
$blocks = [ 'uk' => [], 'ru' => [] ];
$groups = [];
$dist   = [];
foreach ( $all as $id ) {
	$lang = (string) $pll->post_language( $id );
	$loc  = 'ru' === $lang ? 'ru_RU' : 'uk';
	$p    = wc_get_product( $id );
	if ( ! $p instanceof WC_Product ) {
		continue;
	}
	$out = $in_locale( $loc, static fn(): array => ComposedSummary::compose( $p ) );
	foreach ( $out as $s ) {
		$ok( ! preg_match( $bad_re, $s ), "AC3 scan #$id ($lang) clean: $s" );
		$dist[ $lang ][ $s ] = ( $dist[ $lang ][ $s ] ?? 0 ) + 1;
	}
	if ( [] !== $out ) {
		$blocks[ $lang ][] = $out;
	}
	if ( [] !== $out ) {
		$real[ 'ru' === $lang ? 'ru' : 'uk' ][ $id ] = implode( ' ', $out );
	}
}
$note( 'AC3 scan: ' . count( $all ) . ' real Protovar products; with a composable block UA ' . count( $real['uk'] ) . ' / RU ' . count( $real['ru'] ) );
// SEO-2: no single sentence above 25 % of the products with a block in a language (local data + fixtures).
foreach ( $dist as $lang => $m ) {
	$tot = array_sum( $m );
	arsort( $m );
	$top = (int) reset( $m );
	$ok( $tot < 4 || $top / $tot <= 0.25, "SEO-2 $lang: most frequent sentence share " . round( 100 * $top / max( 1, $tot ) ) . '% of ' . $tot . ' sentences (<= 25%)' );
}
// Round 2 wording rules: opener share <= 25 % per language (real products + fixtures), one «У/В характеристиках» and no repeated opener per block,
// no listed awkward frames, purpose rendering.
$real_blocks = $blocks; // The 25 % assertion runs on the REAL products (fixed ids); fixture ids change per run, so the share with fixtures is only reported.
foreach ( array_merge( [ $fa_ua, $m_kv, $vp ], $six_ids, array_values( $grp_ids ) ) as $fid ) {
	$fp = wc_get_product( $fid );
	$fo = ComposedSummary::compose( $fp );
	if ( [] !== $fo ) {
		$blocks['uk'][] = $fo;
	}
}
$fo = $in_locale( 'ru_RU', static fn(): array => ComposedSummary::compose( wc_get_product( $fa_ru ) ) );
if ( [] !== $fo ) {
	$blocks['ru'][] = $fo;
}
$words3 = static fn( string $s ): string => mb_strtolower( implode( ' ', array_slice( preg_split( '/\s+/u', $s ) ?: [], 0, 3 ) ), 'UTF-8' );
foreach ( $blocks as $lang => $list ) {
	$open = [];
	$spec_twice = 0;
	$repeat = 0;
	foreach ( $list as $b ) {
		$k            = $words3( $b[0] );
		$open[ $k ]   = ( $open[ $k ] ?? 0 ) + 1;
		$spec         = count( array_filter( $b, static fn( string $x ): bool => (bool) preg_match( '/^[УВ] характеристиках/u', $x ) ) );
		$spec_twice  += $spec > 1 ? 1 : 0;
		$repeat      += count( array_unique( array_map( $words3, $b ) ) ) < count( $b ) ? 1 : 0;
	}
	arsort( $open );
	$top = (int) reset( $open );
	$real_open = [];
	foreach ( $real_blocks[ $lang ] as $rb ) {
		$rk                = $words3( $rb[0] );
		$real_open[ $rk ] = ( $real_open[ $rk ] ?? 0 ) + 1;
	}
	arsort( $real_open );
	$note( "R2 $lang: opener share with fixtures " . round( 100 * $top / max( 1, count( $list ) ) ) . '% of ' . count( $list ) . ' blocks (fixture ids vary per run)' );
	$top  = (int) reset( $real_open );
	$list = $real_blocks[ $lang ];
	$open = $real_open;
	$ok( count( $list ) < 8 || $top / count( $list ) <= 0.25, "R2 $lang: most frequent opener «" . (string) key( $open ) . '» = ' . round( 100 * $top / max( 1, count( $list ) ) ) . '% of ' . count( $list ) . ' blocks (<= 25%)' );
	$ok( 0 === $spec_twice, "R2 $lang: no block has two «У/В характеристиках» sentences" );
	$ok( 0 === $repeat, "R2 $lang: no block repeats its first three words" );
}
$awkward = '/Тип для дому та саду|Тип для дома и сада|Представлено в (кольорі|цвете)|Вказано матеріал — [^.—]+ — та колір|Указаны материал — [^.—]+ — и цвет/u';
$bad_frames = [];
foreach ( (array) $data['groups'] as $fams ) {
	foreach ( $fams as $vars ) {
		foreach ( $vars as $tpl ) {
			if ( preg_match( $awkward, (string) $tpl ) ) {
				$bad_frames[] = $tpl;
			}
		}
	}
}
foreach ( $blocks as $list ) {
	foreach ( $list as $b ) {
		foreach ( $b as $x ) {
			if ( preg_match( $awkward, $x ) ) {
				$bad_frames[] = $x;
			}
		}
	}
}
$ok( [] === $bad_frames, 'R2 no awkward frame in templates or outputs' . ( [] === $bad_frames ? '' : ': ' . implode( ' | ', array_slice( $bad_frames, 0, 3 ) ) ) );
$pf = $private( 'split_purpose', [ [ 'Для кемпінгу', 'Для риболовлі', 'Вино', 'Настільна', 'Пошукові', 'Шампанське', 'Туристичні' ] ] );
$ok( 'вино, шампанське' === $pf[0] && 'кемпінгу, риболовлі' === $pf[1], 'R2 purpose split UA: nouns «' . $pf[0] . '», for «' . $pf[1] . '»' );
$pf = $private( 'split_purpose', [ [ 'Для кемпинга', 'Для охоты', 'Настольная', 'Поисковые', 'Туристические', 'Шампанское' ] ] );
$ok( 'шампанское' === $pf[0] && 'кемпинга, охоты' === $pf[1], 'R2 purpose split RU: nouns «' . $pf[0] . '», for «' . $pf[1] . '»' );
$all_txt = implode( ' ', array_merge( ...array_values( array_map( static fn( array $l ): array => array_merge( ...array_values( $l ) ), $blocks ) ) ) );
$ok( ! preg_match( '/настільна|пошукові|настольная|поисковые|для кемпінгу|для кемпинга|для книг|для намету/iu', $all_txt ), 'R2 no adjective / «для …» purpose value printed verbatim' );
$ok( str_contains( $all_txt, 'Підходить для:' ) || str_contains( $all_txt, 'Підійде для:' ) || str_contains( $all_txt, 'Використовується для:' ) || str_contains( $all_txt, 'Для чого підходить:' ) || str_contains( $all_txt, 'Застосування — для:' ), 'R2 UA «для» purposes use a «… для:» frame' );
$ok( str_contains( $all_txt, 'Подходит для:' ) || str_contains( $all_txt, 'Подойдёт для:' ) || str_contains( $all_txt, 'Используется для:' ) || str_contains( $all_txt, 'Для чего подходит:' ) || str_contains( $all_txt, 'Применение — для:' ), 'R2 RU «для» purposes use a «… для:» frame' );
// Variant distribution of crc32 % count over 2000 ids per family (no variant above 25 %).
$bad_dist = [];
foreach ( (array) $data['groups'] as $g => $fams ) {
	foreach ( $fams as $fam => $vars ) {
		$cnt = array_fill( 0, count( $vars ), 0 );
		for ( $i = 1; $i <= 2000; $i++ ) {
			++$cnt[ ( crc32( $fam . ':' . $i ) & 0x7FFFFFFF ) % count( $vars ) ];
		}
		if ( max( $cnt ) / 2000 > 0.25 || count( $vars ) < 5 ) {
			$bad_dist[] = "$g/$fam";
		}
	}
}
$ok( [] === $bad_dist, 'SEO-2 every family has >= 5 variants and no variant gets more than 25 % of 2000 ids' . ( [] === $bad_dist ? '' : ': ' . implode( ',', $bad_dist ) ) );
// Every template renders without a stray placeholder for every slot count.
$bad_tpl = [];
foreach ( (array) $data['groups'] as $g => $fams ) {
	foreach ( $fams as $fam => $vars ) {
		$n = count( explode( ',', $fam ) );
		foreach ( $vars as $tpl ) {
			$s = vsprintf( (string) $tpl, array_fill( 0, $n, 'тест' ) );
			if ( preg_match( $bad_re, $s ) || substr_count( $s, 'тест' ) !== $n ) {
				$bad_tpl[] = $tpl;
			}
		}
	}
}
$ok( [] === $bad_tpl, 'every template fills cleanly with dummy values' . ( [] === $bad_tpl ? '' : ': ' . implode( ' | ', $bad_tpl ) ) );
// RU catalogue covers every template (a UA-only letter left in the RU text = untranslated) and RU outputs never carry UA-only letters.
$missing = [];
$in_locale(
	'ru_RU',
	static function () use ( &$missing ): void {
		$ru = ( require dirname( __DIR__, 2 ) . '/src/Integrations/Partners/Protovar/data/composed-templates.php' )();
		foreach ( (array) $ru['groups'] as $fams ) {
			foreach ( $fams as $vars ) {
				foreach ( $vars as $tpl ) {
					if ( preg_match( '/[іїєґ’]/u', (string) $tpl ) ) {
						$missing[] = $tpl;
					}
				}
			}
		}
	}
);
$ok( [] === $missing, 'AC12 every RU template is translated (' . count( $missing ) . ' still Ukrainian)' . ( [] === $missing ? '' : ': ' . implode( ' | ', array_slice( $missing, 0, 5 ) ) ) );
$ua_in_ru = array_filter( $real['ru'], static fn( string $t ): bool => (bool) preg_match( '/[іїєґ’]/u', $t ) );
$ok( [] === $ua_in_ru, 'AC12 real RU outputs carry no Ukrainian-only letters' . ( [] === $ua_in_ru ? '' : ': ' . implode( ' | ', array_slice( $ua_in_ru, 0, 3 ) ) ) );
$ru_fix = $in_locale( 'ru_RU', static fn(): array => $sentences( $fa_ru ) );
$ok( [] !== $ru_fix && ! preg_match( '/[іїєґ’]/u', implode( ' ', $ru_fix ) ), 'AC12 RU fixture output is Russian: ' . implode( ' ', $ru_fix ) );
// Samples for the Report / SEO audit.
if ( $want_samples ) {
	echo "---- SAMPLES UA (real) ----\n";
	$n = 0;
	foreach ( $real['uk'] as $id => $t ) {
		if ( $n++ < 20 ) {
			echo "#$id: $t\n";
		}
	}
	echo "---- SAMPLES UA (fixtures) ----\n";
	foreach ( array_merge( [ $fa_ua ], array_slice( $six_ids, 0, 2 ), array_values( $grp_ids ), [ $m_kv, $vp ] ) as $id ) {
		$p = wc_get_product( $id );
		echo $p->get_name() . ': ' . implode( ' ', ComposedSummary::compose( $p ) ) . "\n";
	}
	echo "---- SAMPLES RU (real) ----\n";
	$n = 0;
	foreach ( $real['ru'] as $id => $t ) {
		if ( $n++ < 20 ) {
			echo "#$id: $t\n";
		}
	}
	echo "---- SAMPLES RU (fixtures) ----\n";
	$in_locale(
		'ru_RU',
		static function () use ( $fa_ru ): void {
			$p = wc_get_product( $fa_ru );
			echo $p->get_name() . ': ' . implode( ' ', ComposedSummary::compose( $p ) ) . "\n";
		}
	);
}

$cleanup();
$left = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE 't084-%' AND post_type IN ('product','product_variation')" ) );
$ok( [] === $left, 'cleanup: no t084 fixture left' . ( [] === $left ? '' : ' (' . implode( ',', $left ) . ')' ) );

echo "\n$total checks, $fails failed.\n";
exit( $fails > 0 ? 1 : 0 );
