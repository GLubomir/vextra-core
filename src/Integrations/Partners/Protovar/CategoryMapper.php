<?php
/**
 * Partner category mapping service (TASK-078): the ONE implementation behind the admin «Категорії» tab and `wp vextra protovar map`.
 * Builds the tree rows, applies bulk changes, detects partner renumbering and moves / confirms / unmaps a mapping.
 * `CategoryMap` stays the storage + validation layer.
 *
 * Renumbering guard: the partner once moved a category to another id (188 -> 187). A mapped id whose feed name no longer equals the
 * saved name is an ALERT; nothing is ever moved silently: the owner (or CLI) confirms. While an alert is open the importer skips the
 * category (`Sync::name_ok`) and `apply()` refuses every change except a pure unmap.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Catalog\TermPair;
use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Plugin;

final class CategoryMapper {

	public const ALERTS_OPTION = 'vextra_pv_map_alerts';
	public const MAX_CHANGES   = 600;
	public const SEP           = ' › ';
	private const MAX_DEPTH    = 10;

	/**
	 * Our terms of this request (see terms()).
	 *
	 * @var array<int,array{name:string,path:string,depth:int}>|null
	 */
	private static ?array $terms = null;

	/**
	 * Case-insensitive name key: trimmed, inner whitespace collapsed.
	 *
	 * @param string $name Name.
	 */
	public static function norm( string $name ): string {
		return mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $name ) ), 'UTF-8' );
	}

	/**
	 * The one name comparison (shared with `Sync::name_ok`).
	 *
	 * @param string $a Name.
	 * @param string $b Name.
	 */
	public static function same_name( string $a, string $b ): bool {
		return self::norm( $a ) === self::norm( $b );
	}

	/**
	 * Stored feed categories: id => [name, offers, parent].
	 *
	 * @return array{at:int,cats:array<int,array{0:string,1:int,2:int}>}
	 */
	public static function feed(): array {
		$opt  = get_option( Sync::CATS, [] );
		$cats = [];
		foreach ( is_array( $opt ) && isset( $opt['cats'] ) && is_array( $opt['cats'] ) ? $opt['cats'] : [] as $id => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$cats[ (int) $id ] = [ (string) ( $row[0] ?? '' ), (int) ( $row[1] ?? 0 ), (int) ( $row[2] ?? 0 ) ];
		}
		return [
			'at'   => is_array( $opt ) ? (int) ( $opt['at'] ?? 0 ) : 0,
			'cats' => $cats,
		];
	}

	/**
	 * Partner names: id => name.
	 *
	 * @return array<int,string>
	 */
	public static function names(): array {
		$out = [];
		foreach ( self::feed()['cats'] as $id => $row ) {
			$out[ $id ] = $row[0];
		}
		return $out;
	}

	/**
	 * Our UA `product_cat` terms (ONE `get_terms`, ancestors resolved in memory, RU twins excluded): id => name, path, depth.
	 * Sorted by path.
	 *
	 * @return array<int,array{name:string,path:string,depth:int}>
	 */
	public static function terms(): array {
		if ( null !== self::$terms ) {
			return self::$terms;
		}
		$list = get_terms(
			[
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'lang'       => '',
			]
		);
		$out  = [];
		if ( is_array( $list ) ) {
			$by = [];
			foreach ( $list as $t ) {
				$by[ (int) $t->term_id ] = $t;
			}
			$pll = Plugin::instance()->integration( 'polylang' );
			if ( $pll instanceof Polylang ) {
				$pll->prime_terms( array_keys( $by ) ); // One query for the language of every term.
			}
			foreach ( $by as $id => $t ) {
				if ( TermPair::is_translation( $id ) ) {
					continue;
				}
				$names = [ $t->name ];
				$depth = 0;
				$p     = (int) $t->parent;
				while ( $p > 0 && isset( $by[ $p ] ) && $depth < self::MAX_DEPTH ) {
					array_unshift( $names, $by[ $p ]->name );
					$p = (int) $by[ $p ]->parent;
					++$depth;
				}
				$out[ $id ] = [
					'name'  => (string) $t->name,
					'path'  => implode( self::SEP, $names ),
					'depth' => $depth,
				];
			}
			uasort( $out, static fn( array $a, array $b ): int => strnatcasecmp( $a['path'], $b['path'] ) );
		}
		self::$terms = $out;
		return $out;
	}

	/**
	 * `id => "path label"` for the pricing screen.
	 *
	 * @return array<int,string>
	 */
	public static function term_labels(): array {
		$out = [];
		foreach ( self::terms() as $id => $t ) {
			$out[ $id ] = $t['path'];
		}
		return $out;
	}

	/**
	 * Renumbering alerts (pure): mapped ids with a saved name that the feed no longer carries under that id.
	 * kind `moved` = exactly one other category has the saved name; `gone` = none; `ambiguous` = several.
	 *
	 * @param array<string,array{term:int,import:bool,name:string}> $map  Saved map.
	 * @param array<int,string>                                     $cats Feed names: id => name.
	 * @return array<string,array{old:int,new:int,saved_name:string,now_name:string,kind:string,candidates:int[],missing:bool}> Keyed by old id.
	 */
	public static function renumber_alerts( array $map, array $cats ): array {
		$by_name = [];
		foreach ( $cats as $id => $name ) {
			$by_name[ self::norm( (string) $name ) ][] = (int) $id;
		}
		$out = [];
		foreach ( $map as $old => $row ) {
			$saved = (string) $row['name'];
			if ( '' === $saved ) {
				continue;
			}
			$now = $cats[ (int) $old ] ?? null;
			if ( null !== $now && self::same_name( $saved, (string) $now ) ) {
				continue;
			}
			$cand                 = array_values( array_diff( $by_name[ self::norm( $saved ) ] ?? [], [ (int) $old ] ) );
			$kind                 = 1 === count( $cand ) ? 'moved' : ( array() === $cand ? 'gone' : 'ambiguous' );
			$out[ (string) $old ] = [
				'old'        => (int) $old,
				'new'        => 'moved' === $kind ? $cand[0] : 0,
				'saved_name' => $saved,
				'now_name'   => null === $now ? '' : (string) $now,
				'kind'       => $kind,
				'candidates' => $cand,
				'missing'    => null === $now,
			];
		}
		return $out;
	}

	/**
	 * Current alerts (saved map vs stored feed names).
	 *
	 * @return array<string,array{old:int,new:int,saved_name:string,now_name:string,kind:string,candidates:int[],missing:bool}>
	 */
	public static function alerts(): array {
		$names = self::names();
		return array() === $names ? [] : self::renumber_alerts( CategoryMap::all(), $names );
	}

	/**
	 * Rows of the tree, depth-first (siblings by name; unknown parents / cycles become roots).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function rows(): array {
		$cats   = self::feed()['cats'];
		$map    = CategoryMap::all();
		$terms  = self::terms();
		$alerts = self::alerts();

		$children = [];
		foreach ( $cats as $id => $row ) {
			$parent                = isset( $cats[ $row[2] ] ) && $row[2] !== $id ? $row[2] : 0;
			$children[ $parent ][] = $id;
		}
		foreach ( $children as $p => $ids ) {
			usort( $ids, static fn( int $a, int $b ): int => strnatcasecmp( $cats[ $a ][0], $cats[ $b ][0] ) );
			$children[ $p ] = $ids;
		}

		$sub = [];
		$sum = static function ( int $id, int $guard ) use ( &$sum, &$sub, $children, $cats ): int {
			$n = $cats[ $id ][1];
			if ( $guard < 20 ) {
				foreach ( $children[ $id ] ?? [] as $c ) {
					$n += $sum( $c, $guard + 1 );
				}
			}
			$sub[ $id ] = $n;
			return $n;
		};

		$rows = [];
		$seen = [];
		$walk = static function ( int $id, int $depth, array $path ) use ( &$walk, &$rows, &$seen, $children, $cats, $map, $terms, $alerts, &$sub, &$sum ): void {
			if ( isset( $seen[ $id ] ) ) {
				return;
			}
			$seen[ $id ] = true;
			$path[]      = $cats[ $id ][0];
			$m           = $map[ (string) $id ] ?? null;
			$term        = null === $m ? 0 : $m['term'];
			$gone        = $term > 0 && ! isset( $terms[ $term ] );
			$alert       = $alerts[ (string) $id ] ?? null;
			$sum( $id, 0 );
			$rows[] = [
				'id'             => $id,
				'name'           => $cats[ $id ][0],
				'parent'         => $cats[ $id ][2],
				'depth'          => min( $depth, self::MAX_DEPTH ),
				'path'           => implode( self::SEP, $path ),
				'offers'         => $cats[ $id ][1],
				'subtree_offers' => $sub[ $id ] ?? $cats[ $id ][1],
				'has_children'   => isset( $children[ $id ] ),
				'term'           => $gone ? 0 : $term,
				'term_gone'      => $gone,
				'term_path'      => $term > 0 && ! $gone ? $terms[ $term ]['path'] : '',
				'import'         => null !== $m && $m['import'] && ! $gone,
				'saved_name'     => null === $m ? '' : $m['name'],
				'status'         => null !== $alert ? 'renumbered' : ( $term > 0 && ! $gone ? 'ok' : 'unmapped' ),
				'alert'          => $alert,
			];
			foreach ( $children[ $id ] ?? [] as $c ) {
				$walk( $c, $depth + 1, $path );
			}
		};
		foreach ( $children[0] ?? [] as $root ) {
			$walk( $root, 0, [] );
		}
		foreach ( array_keys( $cats ) as $id ) { // Cycles: anything not reached becomes a root.
			if ( ! isset( $seen[ $id ] ) ) {
				$walk( $id, 0, [] );
			}
		}
		return $rows;
	}

	/**
	 * Counters for the header.
	 *
	 * @param array<int,array<string,mixed>> $rows Rows from rows().
	 * @return array{total:int,mapped:int,import:int,offers_mapped:int,offers_total:int,attention:int}
	 */
	public static function summary( array $rows ): array {
		$s = [
			'total'         => count( $rows ),
			'mapped'        => 0,
			'import'        => 0,
			'offers_mapped' => 0,
			'offers_total'  => 0,
			'attention'     => 0,
		];
		foreach ( $rows as $r ) {
			$s['offers_total'] += (int) $r['offers'];
			if ( 'renumbered' === $r['status'] ) {
				++$s['attention'];
			}
			if ( (int) $r['term'] > 0 ) {
				++$s['mapped'];
				$s['offers_mapped'] += (int) $r['offers'];
				if ( $r['import'] ) {
					++$s['import'];
				}
			}
		}
		return $s;
	}

	/**
	 * Apply bulk changes (all-or-nothing). Only rows whose term or import really changed are written, and only those get the current
	 * partner name stamped, so a save never re-blesses a renumbered mapping. Rows with an open alert accept a pure unmap only.
	 *
	 * @param array<string,array{term:int,import:bool}> $changes Partner id => wanted state.
	 * @return array{saved:int,ignored:int,errors:array<string,string>,created_attributes:string[]}
	 */
	public static function apply( array $changes ): array {
		$names   = self::names();
		$map     = CategoryMap::all();
		$alerts  = self::renumber_alerts( $map, $names );
		$rows    = [];
		$stamp   = [];
		$errors  = [];
		$ignored = 0;
		foreach ( $changes as $id => $want ) {
			$id = (string) $id;
			if ( ! ctype_digit( $id ) || strlen( $id ) > 12 ) {
				++$ignored;
				continue;
			}
			if ( ! isset( $names[ (int) $id ] ) && ! isset( $map[ $id ] ) ) {
				++$ignored;
				continue;
			}
			$term   = absint( $want['term'] ?? 0 );
			$import = ! empty( $want['import'] );
			$cur    = $map[ $id ] ?? null;
			if ( isset( $alerts[ $id ] ) && ( $term > 0 || $import ) ) {
				$errors[ $id ] = 'Спочатку перенесіть або підтвердіть мапінг (партнер змінив номер категорії).';
				continue;
			}
			if ( null === $cur ? ( 0 === $term && ! $import ) : ( $cur['term'] === $term && $cur['import'] === $import ) ) {
				continue; // Unchanged: keep the saved row (and its name) untouched.
			}
			$rows[ $id ] = [
				'term'   => $term,
				'import' => $import,
			];
			if ( isset( $names[ (int) $id ] ) ) {
				$stamp[ (int) $id ] = $names[ (int) $id ];
			}
		}
		$res = [
			'saved'              => 0,
			'ignored'            => $ignored,
			'errors'             => $errors,
			'created_attributes' => [],
		];
		if ( array() !== $errors ) {
			return $res;
		}
		if ( array() !== $rows ) {
			$res['errors'] = CategoryMap::merge( $rows, $stamp );
			if ( array() !== $res['errors'] ) {
				return $res;
			}
			$res['saved']              = count( $rows );
			$res['created_attributes'] = self::after_save();
		}
		return $res;
	}

	/**
	 * Side effects of a saved mapping (no import is started): product attributes exist, the 2-hourly sync is scheduled.
	 *
	 * @return string[] Created attribute names.
	 */
	private static function after_save(): array {
		$created = [];
		$pll     = Plugin::instance()->integration( 'polylang' );
		if ( $pll instanceof Polylang ) {
			$created = ( new ProductBuilder( $pll, new Images( $pll ) ) )->ensure_attributes();
		}
		Sync::ensure_scheduled();
		return $created;
	}

	/**
	 * Unmap one category (term 0, import off). Allowed while an alert is open.
	 *
	 * @param int $id Partner id.
	 * @return string|null Error text.
	 */
	public static function unmap( int $id ): ?string {
		if ( ! isset( CategoryMap::all()[ (string) $id ] ) ) {
			return 'Мапінгу цієї категорії немає.';
		}
		$res = self::apply(
			[
				(string) $id => [
					'term'   => 0,
					'import' => false,
				],
			]
		);
		return array() === $res['errors'] ? null : (string) reset( $res['errors'] );
	}

	/**
	 * «Перенести мапінг»: the alert `old -> new` must be a CURRENT `moved` alert (posted ids are never trusted); `new` must be free.
	 *
	 * @param int    $old  Old partner id.
	 * @param int    $to  New partner id.
	 * @param string $user Login for the log.
	 * @return string|null Error text (null = moved).
	 */
	public static function move( int $old, int $to, string $user = '' ): ?string {
		$names  = self::names();
		$map    = CategoryMap::all();
		$alerts = self::renumber_alerts( $map, $names );
		$a      = $alerts[ (string) $old ] ?? null;
		if ( null === $a || 'moved' !== $a['kind'] || $a['new'] !== $to || ! isset( $names[ $to ] ) ) {
			return 'Дані застаріли: ця перенумерація вже не актуальна.';
		}
		if ( isset( $map[ (string) $to ] ) ) {
			return 'Нова категорія вже зіставлена: перенесення скасовано, щоб нічого не перезаписати.';
		}
		$row = $map[ (string) $old ];
		unset( $map[ (string) $old ] );
		$map[ (string) $to ] = [
			'term'   => $row['term'],
			'import' => $row['import'],
			'name'   => mb_substr( sanitize_text_field( $names[ $to ] ), 0, 200 ),
		];
		CategoryMap::save( $map );
		self::drop_alert_signatures();
		EventLog::add( 'info', 'import', sanitize_text_field( sprintf( 'Мапінг перенесено #%d -> #%d («%s») користувачем %s', $old, $to, $names[ $to ], '' !== $user ? $user : 'CLI' ) ) );
		return null;
	}

	/**
	 * «Це та сама категорія»: re-stamp the saved name with the current feed name of the SAME id (no move).
	 *
	 * @param int    $id   Partner id.
	 * @param string $user Login for the log.
	 * @return string|null Error text.
	 */
	public static function confirm( int $id, string $user = '' ): ?string {
		$names = self::names();
		$map   = CategoryMap::all();
		if ( ! isset( self::renumber_alerts( $map, $names )[ (string) $id ] ) || ! isset( $names[ $id ] ) ) {
			return 'Дані застаріли або категорії немає у фіді.';
		}
		$map[ (string) $id ]['name'] = mb_substr( sanitize_text_field( $names[ $id ] ), 0, 200 );
		CategoryMap::save( $map );
		self::drop_alert_signatures();
		EventLog::add( 'info', 'import', sanitize_text_field( sprintf( 'Мапінг #%d підтверджено як ту саму категорію («%s») користувачем %s', $id, $names[ $id ], '' !== $user ? $user : 'CLI' ) ) );
		return null;
	}

	/**
	 * One `warning` Журнал row per NEW alert signature (kept in an option; dropped when the alert is resolved). Never alters the map.
	 */
	public static function log_renumber_alerts(): void {
		$alerts = self::alerts();
		$prev   = get_option( self::ALERTS_OPTION, [] );
		$prev   = is_array( $prev ) ? $prev : [];
		$now    = [];
		foreach ( $alerts as $a ) {
			$sig         = self::signature( $a );
			$now[ $sig ] = 1;
			if ( isset( $prev[ $sig ] ) ) {
				continue;
			}
			$msg = 'moved' === $a['kind']
				? sprintf( 'Партнер змінив номер категорії: «%s» тепер #%d (було #%d). Мапінг не змінено — підтвердіть у вкладці «Категорії».', $a['saved_name'], $a['new'], $a['old'] )
				: sprintf( 'Категорію партнера #%d («%s») змінено або прибрано з фіду (%s). Перевірте мапінг у вкладці «Категорії».', $a['old'], $a['saved_name'], 'gone' === $a['kind'] ? 'такої назви більше немає' : 'назва є у кількох категоріях' );
			EventLog::add( 'warning', 'import', sanitize_text_field( $msg ) );
		}
		if ( array_keys( $now ) !== array_keys( $prev ) ) {
			update_option( self::ALERTS_OPTION, $now, false );
		}
	}

	/**
	 * Report for the CLI: one row per saved mapping with status ok|renumbered|missing, current feed name and the move target.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function report(): array {
		$names  = self::names();
		$alerts = self::renumber_alerts( CategoryMap::all(), $names );
		$out    = [];
		foreach ( CategoryMap::all() as $id => $row ) {
			$t     = get_term( $row['term'], 'product_cat' );
			$a     = $alerts[ $id ] ?? null;
			$out[] = [
				'partner'   => $id,
				'name'      => $row['name'],
				'term'      => $row['term'],
				'term_name' => $t instanceof \WP_Term ? $t->name : '?',
				'import'    => $row['import'] ? 'yes' : 'no',
				'status'    => null === $a ? 'ok' : ( $a['missing'] ? 'missing' : 'renumbered' ),
				'now_name'  => $names[ (int) $id ] ?? '',
				'move_to'   => null !== $a && 'moved' === $a['kind'] ? (string) $a['new'] : ( null !== $a && array() !== $a['candidates'] ? implode( ',', $a['candidates'] ) . '?' : '' ),
			];
		}
		return $out;
	}

	/**
	 * Drop logged signatures of alerts that no longer exist (resolved by the owner); still open alerts stay logged once.
	 */
	private static function drop_alert_signatures(): void {
		$prev = get_option( self::ALERTS_OPTION, [] );
		$prev = is_array( $prev ) ? $prev : [];
		$keep = [];
		foreach ( self::alerts() as $a ) {
			$sig = self::signature( $a );
			if ( isset( $prev[ $sig ] ) ) {
				$keep[ $sig ] = 1;
			}
		}
		update_option( self::ALERTS_OPTION, $keep, false );
	}

	/**
	 * Alert signature.
	 *
	 * @param array<string,mixed> $a Alert.
	 */
	private static function signature( array $a ): string {
		return md5( $a['old'] . ':' . implode( ',', $a['candidates'] ) . ':' . $a['kind'] );
	}
}
