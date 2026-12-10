<?php
/**
 * Apply / undo / swap duplicate decisions (TASK-085, SEO decision a: loser = draft + one 301 to the winner, same language).
 *
 * Apply: live re-validation of the winner and every loser (published UA Protovar simple, not duplicate / merged / parent; Rank Math
 * Redirections ON; a loser whose RU twin is published needs a PUBLISHED RU twin of the winner — RU never redirects to UA; the winner URL
 * must not itself be a redirect source = no chain / loop). Then, per set (atomic: every loser or none): UA loser + RU twin -> `draft`
 * FIRST (Rank Math's auto post redirect only watches publish -> publish), slug freed to `<slug>-dup-<id>`, dup meta written (see DupReview),
 * then ONE 301 per old URL through `Merger::redirect()` (re-points redirects that pointed at the old URL, single hop). Any failure rolls
 * back statuses, slugs, meta, the redirects written and the re-pointed rows. The loser KEEPS `_vx_partner_id` / SKU: sync keeps its price
 * and stock, never publishes it (ProductBuilder::gate()), Grouper treats its offer as placed.
 * Undo: refuses when the original slug is taken meanwhile (never `-2`); deletes only the 301 rows whose source is the loser's old path
 * (UA + RU), restores slug + group state, publishes only when the publish gate passes (else draft + reason). Rows that earlier pointed at
 * the loser and were re-pointed to the winner stay at the winner.
 * Swap: undo of the new winner + apply with the old winner as loser in one operation; the other losers are re-pointed directly to the
 * new winner (no loser -> old winner -> new winner chain). retarget(): winner (or the parent it was merged into) changed its slug ->
 * loser rows re-pointed to the current URL. Nothing is deleted or trashed here.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Protovar;

use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Integrations\RankMath\RankMath;
use Vextra\Core\Multilang\ProductSync;
use Vextra\Core\Plugin;

final class DupApplier {

	public const DUMP_LABEL = 'protovar-dups';

	/**
	 * A TRASHED old winner replaced by a promoted loser (TASK-087 C5): path of its former URL / id of the winner its 301 points at.
	 * `retarget()` follows the winner's slug changes, `on_untrash()` removes the 301 when the old winner comes back.
	 */
	public const META_T_FROM = '_vx_dup_t_from';
	public const META_T_TO   = '_vx_dup_t_to';

	/**
	 * Polylang adapter.
	 *
	 * @var Polylang
	 */
	private Polylang $pll;

	/**
	 * Rank Math adapter (null = absent).
	 *
	 * @var RankMath|null
	 */
	private ?RankMath $rm;

	/**
	 * Merger (redirect writer).
	 *
	 * @var Merger
	 */
	private Merger $merger;

	/**
	 * Redirect writer `fn( string $old_url, string $dest_url ): bool` (default Merger::redirect; the check script injects a failing stub).
	 *
	 * @var callable
	 */
	private $redirect;

	/**
	 * Constructor.
	 *
	 * @param Polylang|null $pll      Polylang adapter.
	 * @param RankMath|null $rm       Rank Math adapter.
	 * @param callable|null $redirect Redirect writer override (tests).
	 * @param bool          $auto     Resolve the Rank Math adapter when none is given.
	 */
	public function __construct( ?Polylang $pll = null, ?RankMath $rm = null, ?callable $redirect = null, bool $auto = true ) {
		if ( null === $pll ) {
			$p   = Plugin::instance()->integration( 'polylang' );
			$pll = $p instanceof Polylang ? $p : new Polylang();
		}
		$this->pll = $pll;
		if ( null === $rm && $auto ) {
			$r  = Plugin::instance()->integration( 'rankmath' );
			$rm = $r instanceof RankMath ? $r : null;
		}
		$this->rm       = $rm;
		$this->merger   = new Merger( $pll, $rm, false );
		$this->redirect = $redirect ?? [ $this->merger, 'redirect' ];
	}

	/**
	 * Hook: a winner / parent slug change re-points the loser 301s (no chain through Rank Math's auto redirect).
	 */
	public function register(): void {
		add_action( 'post_updated', [ $this, 'on_post_updated' ], 25, 3 );
		add_action( 'untrashed_post', [ $this, 'on_untrash' ] );
	}

	/**
	 * An old winner leaves the trash: its own URL is live again, so the 301 written for it by a swap is removed.
	 *
	 * @param mixed $post_id Post id.
	 */
	public function on_untrash( $post_id ): void {
		$post_id = (int) $post_id;
		$from    = $post_id > 1 ? (string) get_post_meta( $post_id, self::META_T_FROM, true ) : '';
		if ( '' === $from ) {
			return;
		}
		if ( null !== $this->rm ) {
			foreach ( $this->rm->find_redirects_from( $from ) as $row ) {
				$this->rm->delete_redirect( (int) $row['id'] );
			}
			$this->rm->invalidate_sitemap( 'product' );
		}
		delete_post_meta( $post_id, self::META_T_FROM );
		delete_post_meta( $post_id, self::META_T_TO );
	}

	/**
	 * Post updated.
	 *
	 * @param mixed $post_id Post id.
	 * @param mixed $after   After.
	 * @param mixed $before  Before.
	 */
	public function on_post_updated( $post_id, $after = null, $before = null ): void {
		if ( ! $after instanceof \WP_Post || ! $before instanceof \WP_Post || 'product' !== $after->post_type || $after->post_name === $before->post_name || 'publish' !== $after->post_status ) {
			return;
		}
		$this->retarget( (int) $post_id );
	}

	/**
	 * Redirections module usable.
	 */
	public function redirections_ok(): bool {
		return null !== $this->rm && $this->rm->redirections_available();
	}

	/**
	 * Loser 301s whose target resolves to $post_id (the winner itself, or a parent the winner was merged into) -> current URL.
	 *
	 * @param int $post_id Product (any language).
	 * @return int Rows re-pointed / confirmed.
	 */
	public function retarget( int $post_id ): int {
		global $wpdb;
		$targets = [ $post_id ];
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = %s", ProductBuilder::META_MERGED, (string) $post_id ) ) as $merged ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$targets[] = (int) $merged;
		}
		$in     = implode( ',', array_map( 'intval', $targets ) );
		$losers = (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value IN ({$in})", DupReview::META_OF ) ); // phpcs:ignore WordPress.DB
		$olds   = (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value IN ({$in})", self::META_T_TO ) ); // phpcs:ignore WordPress.DB
		if ( ( array() === $losers && array() === $olds ) || ! $this->redirections_ok() ) {
			return 0;
		}
		$dest = (string) get_permalink( $post_id );
		$n    = 0;
		foreach ( $olds as $oid ) {
			$from = (string) get_post_meta( (int) $oid, self::META_T_FROM, true );
			if ( '' !== $from && call_user_func( $this->redirect, home_url( '/' . $from . '/' ), $dest ) ) {
				++$n;
			}
		}
		foreach ( $losers as $lid ) {
			$from = (string) get_post_meta( (int) $lid, DupReview::META_FROM, true );
			if ( '' !== $from && call_user_func( $this->redirect, home_url( '/' . $from . '/' ), $dest ) ) {
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Apply a stored set: posted winner must be a member, losers = the other members (re-read from the stored list).
	 *
	 * @param string $key    Set key.
	 * @param int    $winner UA winner id.
	 * @param string $user   Login (audit).
	 * @param bool   $dry    Plan only.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function apply_set( string $key, int $winner, string $user, bool $dry = false ): array|\WP_Error {
		$set = DupReview::valid_key( $key ) ? ( DupReview::stored()['sets'][ $key ] ?? null ) : null;
		if ( ! is_array( $set ) ) {
			return new \WP_Error( 'vx_pv_dup_unknown', 'Невідомий набір дублів (оновіть список).' );
		}
		if ( ! empty( $set['big'] ) ) {
			return new \WP_Error( 'vx_pv_dup_big', 'Набір більший за ' . DupFinder::MAX_SET . ' товарів: потребує перегляду вручну.' );
		}
		$members = array_map( 'intval', array_keys( (array) $set['members'] ) );
		if ( ! in_array( $winner, $members, true ) ) {
			return new \WP_Error( 'vx_pv_dup_winner', 'Переможець не належить до набору.' );
		}
		foreach ( (array) $set['members'] as $id => $m ) {
			$want = ProductBuilder::PARTNER . ':' . (string) $m['offer'];
			if ( (string) get_post_meta( (int) $id, ProductBuilder::META_ID, true ) !== $want ) {
				return new \WP_Error( 'vx_pv_dup_stale', 'Дані набору застаріли: натисніть «Оновити».' );
			}
		}
		$losers = array_values( array_diff( $members, [ $winner ] ) );
		$res    = $this->apply( $winner, $losers, $user, $dry );
		if ( ! $dry && ! is_wp_error( $res ) ) {
			DupReview::forget( $key );
		}
		return $res;
	}

	/**
	 * Apply: losers -> drafts + 301 to the winner (atomic).
	 *
	 * @param int    $winner UA winner.
	 * @param int[]  $losers UA losers.
	 * @param string $user   Login.
	 * @param bool   $dry    Plan only.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function apply( int $winner, array $losers, string $user, bool $dry = false ): array|\WP_Error {
		$plan = $this->plan( $winner, $losers );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( $dry ) {
			return $plan + [ 'dry' => true ];
		}
		$records = [];
		foreach ( $plan['items'] as $it ) {
			$records[] = $this->free( (int) $it['ua'], $winner, (string) $plan['offer'], $user, true );
			if ( (int) $it['ru'] > 1 ) {
				$records[] = $this->free( (int) $it['ru'], (int) $plan['winner_ru'], (string) $plan['offer'], $user, false );
			}
		}
		$written = [];
		$repoint = [];
		foreach ( $records as $rec ) {
			if ( '' === $rec['url'] ) {
				continue;
			}
			$dest = $rec['ua'] ? (string) $plan['dest'] : (string) $plan['dest_ru'];
			foreach ( null !== $this->rm ? $this->rm->find_redirects_to( $rec['url'] ) : [] as $row ) {
				$repoint[ (int) $row['id'] ] = $rec['url'];
			}
			$ok = '' !== $dest && (bool) call_user_func( $this->redirect, $rec['url'], $dest );
			if ( ! $ok ) {
				$this->rollback( $records, $written, $repoint );
				$msg = sprintf( 'Дублі не застосовано (переможець #%d): не вдалося записати 301 для %s — усе повернено.', $winner, Merger::path( $rec['url'] ) );
				EventLog::add( 'error', 'import', $msg, [ 'product' => $winner ] );
				return new \WP_Error( 'vx_pv_dup_redirect', $msg );
			}
			$written[] = Merger::path( $rec['url'] );
		}
		DupReview::reset();
		if ( null !== $this->rm ) {
			$this->rm->invalidate_sitemap( 'product' );
		}
		EventLog::add( 'info', 'import', sprintf( 'Дублі застосовано (%s): %d товар(ів) -> чернетки + 301 на #%d «%s», перенаправлень %d.', $user, count( $plan['items'] ), $winner, get_the_title( $winner ), count( $written ) ), [ 'product' => $winner ] );
		if ( ! empty( $plan['gate_warn'] ) ) {
			EventLog::add( 'warning', 'import', sprintf( 'Дублі: переможець #%d не проходить індекс-гейт (noindex), а один із дублів проходив — товар може випасти з пошуку. Перевірте текст переможця.', $winner ), [ 'product' => $winner ] );
		}
		return [
			'winner'    => $winner,
			'losers'    => array_map( static fn( array $i ): int => (int) $i['ua'], $plan['items'] ),
			'redirects' => count( $written ),
			'items'     => $plan['items'],
		];
	}

	/**
	 * Live validation + the planned actions (used by dry runs and as apply()'s precheck).
	 *
	 * @param int   $winner UA winner.
	 * @param int[] $losers UA losers.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function plan( int $winner, array $losers ): array|\WP_Error {
		$losers = array_values( array_unique( array_filter( array_map( 'intval', $losers ), static fn( int $i ): bool => $i > 1 ) ) );
		if ( array() === $losers || count( $losers ) >= DupFinder::MAX_SET ) {
			return new \WP_Error( 'vx_pv_dup_losers', 'Немає дублів для застосування або їх забагато.' );
		}
		if ( in_array( $winner, $losers, true ) ) {
			return new \WP_Error( 'vx_pv_dup_self', 'Переможець не може бути дублем самого себе.' );
		}
		if ( ! $this->redirections_ok() ) {
			return new \WP_Error( 'vx_pv_no_redirections', 'Модуль «Перенаправлення» Rank Math вимкнено: дублі не застосовано.' );
		}
		$err = $this->check_ua( $winner, 'переможець' );
		if ( null !== $err ) {
			return $err;
		}
		$wru    = $this->twin( $winner );
		$wru_ok = $wru > 1 && 'publish' === get_post_status( $wru );
		$dest   = (string) get_permalink( $winner );
		$destru = $wru_ok ? (string) get_permalink( $wru ) : '';
		foreach ( array_filter( [ $dest, $destru ] ) as $d ) {
			if ( array() !== $this->rm->find_redirects_from( Merger::path( $d ) ) ) {
				return new \WP_Error( 'vx_pv_dup_loop', 'Адреса переможця сама має перенаправлення (' . Merger::path( $d ) . '): ланцюжок / петля, дублі не застосовано.' );
			}
		}
		$items = [];
		$gate  = false;
		foreach ( $losers as $l ) {
			$err = $this->check_ua( $l, 'дубль' );
			if ( null !== $err ) {
				return $err;
			}
			$ru     = $this->twin( $l );
			$ru_pub = $ru > 1 && 'publish' === get_post_status( $ru );
			if ( $ru_pub && ! $wru_ok ) {
				return new \WP_Error( 'vx_pv_dup_ru', sprintf( 'RU-версія дубля #%d опублікована, а RU-версія переможця — ні: RU не перенаправляється на UA, набір не застосовано.', $l ) );
			}
			$gate    = $gate || '1' === (string) get_post_meta( $l, \Vextra\Core\Seo\ProductIndexGate::META, true );
			$items[] = [
				'ua'      => $l,
				'ru'      => $ru,
				'ua_from' => Merger::path( (string) get_permalink( $l ) ),
				'ua_to'   => Merger::path( $dest ),
				'ru_from' => $ru_pub ? Merger::path( (string) get_permalink( $ru ) ) : '',
				'ru_to'   => $ru_pub ? Merger::path( $destru ) : '',
			];
		}
		return [
			'winner'    => $winner,
			'winner_ru' => $wru_ok ? $wru : 0,
			'offer'     => substr( (string) get_post_meta( $winner, ProductBuilder::META_ID, true ), strlen( ProductBuilder::PARTNER . ':' ) ),
			'dest'      => $dest,
			'dest_ru'   => $destru,
			'items'     => $items,
			'gate_warn' => $gate && '1' !== (string) get_post_meta( $winner, \Vextra\Core\Seo\ProductIndexGate::META, true ),
		];
	}

	/**
	 * A live UA candidate: published simple Protovar product, not duplicate / merged / parent, default language.
	 *
	 * @param int    $id    Id.
	 * @param string $label Role for the message.
	 */
	private function check_ua( int $id, string $label ): ?\WP_Error {
		$p = $id > 1 ? wc_get_product( $id ) : null;
		if ( ! $p instanceof \WC_Product_Simple || 'publish' !== $p->get_status( 'edit' ) ) {
			return new \WP_Error( 'vx_pv_dup_stale', sprintf( 'Товар #%d (%s) не опублікований або не простий товар: дані застаріли.', $id, $label ) );
		}
		if ( ! str_starts_with( (string) $p->get_meta( ProductBuilder::META_ID, true ), ProductBuilder::PARTNER . ':' ) ) {
			return new \WP_Error( 'vx_pv_dup_foreign', sprintf( 'Товар #%d (%s) не є товаром Protovar (або це RU-версія).', $id, $label ) );
		}
		if ( in_array( (string) $p->get_meta( ProductBuilder::META_GROUP_ST, true ), [ DupReview::STATE, 'merged', 'parent' ], true ) ) {
			return new \WP_Error( 'vx_pv_dup_stale', sprintf( 'Товар #%d (%s) уже дубль або об\'єднаний.', $id, $label ) );
		}
		$lang = $this->pll->post_language( $id );
		if ( '' !== $lang && $lang !== $this->pll->default_language() ) {
			return new \WP_Error( 'vx_pv_dup_foreign', sprintf( 'Товар #%d — не українська версія.', $id ) );
		}
		return null;
	}

	/**
	 * RU twin id (0 = none).
	 *
	 * @param int $id UA id.
	 */
	private function twin( int $id ): int {
		$ru = $this->pll->translate_post( $id, 'ru' );
		return $ru > 1 && $ru !== $id ? $ru : 0;
	}

	/**
	 * Draft + freed slug + dup meta of one product. Returns its rollback record.
	 *
	 * @param int    $pid    Product.
	 * @param int    $dest   Winner of the same language (0 = none, RU without published winner twin).
	 * @param string $offer  Winner offer id.
	 * @param string $user   Login.
	 * @param bool   $ua     UA product.
	 * @return array<string,mixed>
	 */
	private function free( int $pid, int $dest, string $offer, string $user, bool $ua ): array {
		$p   = wc_get_product( $pid );
		$rec = [
			'id'     => $pid,
			'ua'     => $ua,
			'status' => $p instanceof \WC_Product ? $p->get_status( 'edit' ) : '',
			'slug'   => $p instanceof \WC_Product ? (string) $p->get_slug( 'edit' ) : '',
			'state'  => $p instanceof \WC_Product ? (string) $p->get_meta( ProductBuilder::META_GROUP_ST, true ) : '',
			'draft'  => $p instanceof \WC_Product ? (string) $p->get_meta( ProductBuilder::META_DRAFT, true ) : '',
			'url'    => $p instanceof \WC_Product && 'publish' === $p->get_status( 'edit' ) ? (string) get_permalink( $pid ) : '',
		];
		if ( ! $p instanceof \WC_Product ) {
			return $rec;
		}
		ProductSync::guarded(
			static function () use ( $p, $rec, $dest, $offer, $user ): void {
				$p->set_status( 'draft' );
				$p->update_meta_data( DupReview::META_PREV, $rec['state'] );
				$p->update_meta_data( ProductBuilder::META_GROUP_ST, DupReview::STATE );
				if ( $dest > 1 ) {
					$p->update_meta_data( DupReview::META_OF, $dest );
				}
				$p->update_meta_data( DupReview::META_OF_PARTNER, $offer );
				$p->update_meta_data( DupReview::META_AT, time() );
				$p->update_meta_data( DupReview::META_BY, mb_substr( sanitize_user( $user, true ), 0, 60 ) );
				if ( '' !== $rec['url'] ) {
					$p->update_meta_data( DupReview::META_FROM, Merger::path( (string) $rec['url'] ) );
				}
				$p->delete_meta_data( ProductBuilder::META_DRAFT );
				$p->save(); // publish -> draft: not watched by Rank Math auto redirects.
				if ( '' !== $rec['slug'] && ! str_contains( $rec['slug'], '-dup-' ) ) {
					$p->set_slug( $rec['slug'] . '-dup-' . $p->get_id() );
					$p->save(); // draft -> draft.
				}
			}
		);
		return $rec;
	}

	/**
	 * Undo free() for every record + remove the redirects written + restore re-pointed rows.
	 *
	 * @param array<int,array<string,mixed>> $records Records.
	 * @param string[]                       $written Sources written.
	 * @param array<int,string>              $repoint Redirect id => old destination URL.
	 */
	private function rollback( array $records, array $written, array $repoint ): void {
		if ( null !== $this->rm ) {
			foreach ( $written as $src ) {
				foreach ( $this->rm->find_redirects_from( $src ) as $row ) {
					$this->rm->delete_redirect( (int) $row['id'] );
				}
			}
			foreach ( $repoint as $rid => $url ) {
				$this->rm->update_redirect_destination( (int) $rid, $url );
			}
		}
		foreach ( array_reverse( $records ) as $rec ) {
			$p = wc_get_product( (int) $rec['id'] );
			if ( ! $p instanceof \WC_Product ) {
				continue;
			}
			ProductSync::guarded(
				static function () use ( $p, $rec ): void {
					$p->set_slug( (string) $rec['slug'] );
					self::clear_meta( $p, (string) $rec['state'] );
					if ( '' !== (string) $rec['draft'] ) {
						$p->update_meta_data( ProductBuilder::META_DRAFT, (string) $rec['draft'] );
					}
					$p->save(); // Slug back while still a draft.
					$p->set_status( (string) $rec['status'] );
					$p->save();
				}
			);
		}
		DupReview::reset();
	}

	/**
	 * Remove dup meta, restore the group state.
	 *
	 * @param \WC_Product $p     Product.
	 * @param string      $state State before ('' = none).
	 */
	private static function clear_meta( \WC_Product $p, string $state ): void {
		foreach ( [ DupReview::META_OF, DupReview::META_OF_PARTNER, DupReview::META_AT, DupReview::META_BY, DupReview::META_FROM, DupReview::META_PREV ] as $k ) {
			$p->delete_meta_data( $k );
		}
		if ( '' === $state || DupReview::STATE === $state ) {
			$p->delete_meta_data( ProductBuilder::META_GROUP_ST );
		} else {
			$p->update_meta_data( ProductBuilder::META_GROUP_ST, $state );
		}
	}

	/**
	 * Original slug of a freed one.
	 *
	 * @param string $slug Slug.
	 * @param int    $id   Id.
	 */
	public static function original_slug( string $slug, int $id ): string {
		$suffix = '-dup-' . $id;
		return str_ends_with( $slug, $suffix ) ? substr( $slug, 0, -strlen( $suffix ) ) : $slug;
	}

	/**
	 * Undo one UA loser (+ RU twin).
	 *
	 * @param int    $loser UA loser.
	 * @param string $user  Login.
	 * @param bool   $dry   Plan only.
	 * @param bool   $log   Write the Журнал line + invalidate (false inside swap()).
	 * @return array<string,mixed>|\WP_Error
	 */
	public function undo( int $loser, string $user, bool $dry = false, bool $log = true ): array|\WP_Error {
		$p = $loser > 1 ? wc_get_product( $loser ) : null;
		if ( ! $p instanceof \WC_Product_Simple || ! DupReview::is_loser( $p ) || ! str_starts_with( (string) $p->get_meta( ProductBuilder::META_ID, true ), ProductBuilder::PARTNER . ':' ) ) {
			return new \WP_Error( 'vx_pv_dup_not_loser', sprintf( 'Товар #%d не є застосованим дублем (UA).', $loser ) );
		}
		$ids = array_filter( [ $loser, $this->twin( $loser ) ] );
		$out = [];
		foreach ( $ids as $id ) {
			$q = wc_get_product( $id );
			if ( ! $q instanceof \WC_Product ) {
				continue;
			}
			$slug = self::original_slug( (string) $q->get_slug( 'edit' ), $id );
			if ( wp_unique_post_slug( $slug, $id, 'publish', 'product', 0 ) !== $slug ) {
				return new \WP_Error( 'vx_pv_dup_slug', sprintf( 'Адресу «%s» (#%d) уже зайнято іншим записом: повернення скасовано (без «-2»). Змініть адресу того запису або залиште дубль.', $slug, $id ) );
			}
			$out[] = [
				'id'   => $id,
				'from' => (string) $q->get_meta( DupReview::META_FROM, true ),
				'slug' => $slug,
				'ua'   => $id === $loser,
			];
		}
		if ( $dry ) {
			return [
				'dry'   => true,
				'items' => $out,
			];
		}
		$removed = 0;
		$status  = 'draft';
		foreach ( $out as $it ) {
			if ( '' !== $it['from'] && null !== $this->rm ) {
				foreach ( $this->rm->find_redirects_from( $it['from'] ) as $row ) {
					$removed += $this->rm->delete_redirect( (int) $row['id'] ) ? 1 : 0;
				}
			}
			$q = wc_get_product( $it['id'] );
			if ( ! $q instanceof \WC_Product ) {
				continue;
			}
			$prev     = (string) $q->get_meta( DupReview::META_PREV, true );
			$was_live = '' !== $it['from'];
			$builder  = ( new Importer() )->builder();
			$offer    = substr( (string) $q->get_meta( ProductBuilder::META_ID, true ), strlen( ProductBuilder::PARTNER . ':' ) );
			ProductSync::guarded(
				static function () use ( $q, $it, $prev, $was_live, $builder, $offer, &$status ): void {
					self::clear_meta( $q, $prev );
					$q->set_slug( (string) $it['slug'] );
					$q->save(); // Still a draft: slug kept as given.
					if ( $it['ua'] ) {
						$status = $was_live ? $builder->gate( $q, [], $offer ) : 'draft';
					} else {
						$q->set_status( 'publish' === $status && $was_live ? 'publish' : 'draft' );
					}
					$q->save();
				}
			);
		}
		DupReview::reset();
		if ( $log ) {
			if ( null !== $this->rm ) {
				$this->rm->invalidate_sitemap( 'product' );
			}
			EventLog::add( 'info', 'import', sprintf( 'Дубль #%d повернуто (%s): статус %s, видалено 301: %d.', $loser, sanitize_user( $user, true ), $status, $removed ), [ 'product' => $loser ] );
		}
		return [
			'loser'   => $loser,
			'status'  => $status,
			'removed' => $removed,
			'items'   => $out,
		];
	}

	/**
	 * Winner no longer live: missing / trashed, or unpublished without being merged into a live parent (the «trashed» / «target» alerts).
	 *
	 * @param int $winner UA winner.
	 */
	public static function winner_dead( int $winner ): bool {
		$st = (string) get_post_status( $winner );
		if ( '' === $st || 'trash' === $st ) {
			return true;
		}
		if ( 'publish' === $st ) {
			return false;
		}
		$parent = (int) get_post_meta( $winner, ProductBuilder::META_MERGED, true );
		return $parent <= 1 || 'publish' !== get_post_status( $parent );
	}

	/**
	 * Re-pick after a dead winner (trashed / unpublished): the loser `$promote` is restored and becomes the winner; every other loser
	 * (UA + RU) and every row that pointed at the dead winner's URL is re-pointed straight to it (single hop). The dead winner itself
	 * gets no redirect (restoring it from the trash brings its own URL back) and is not turned into a loser.
	 *
	 * @param int    $old     Dead UA winner.
	 * @param int    $promote UA loser to promote.
	 * @param int[]  $others  Other UA losers of $old.
	 * @param string $user    Login.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function repick( int $old, int $promote, array $others, string $user ): array|\WP_Error {
		$dead_urls = [];
		foreach ( array_filter( [ $promote, $this->twin( $promote ) ] ) as $pid ) {
			$from = (string) get_post_meta( $pid, DupReview::META_FROM, true );
			$rows = '' !== $from && null !== $this->rm ? $this->rm->find_redirects_from( $from ) : [];
			if ( array() !== $rows ) {
				$dead_urls[ $pid === $promote ? 'ua' : 'ru' ] = (string) $rows[0]['url_to']; // The URL the losers point at = the dead winner's.
			}
		}
		$u = $this->undo( $promote, $user, false, false );
		if ( is_wp_error( $u ) ) {
			return $u;
		}
		if ( 'publish' !== get_post_status( $promote ) ) {
			EventLog::add( 'error', 'import', sprintf( 'Дублі: #%d не опубліковано під час зміни недоступного переможця #%d (%s) — залишено чернеткою з причиною.', $promote, $old, (string) get_post_meta( $promote, ProductBuilder::META_DRAFT, true ) ), [ 'product' => $promote ] );
			return new \WP_Error( 'vx_pv_dup_swap_gate', sprintf( 'Товар #%d не опубліковано: перевірте його у вкладці «Товари».', $promote ) );
		}
		$new_ru = $this->twin( $promote );
		$dest   = [
			'ua' => (string) get_permalink( $promote ),
			'ru' => $new_ru > 1 && 'publish' === get_post_status( $new_ru ) ? (string) get_permalink( $new_ru ) : '',
		];
		$offer  = substr( (string) get_post_meta( $promote, ProductBuilder::META_ID, true ), strlen( ProductBuilder::PARTNER . ':' ) );
		$moved  = 0;
		$moved += $this->redirect_trashed_winner( $old, $dead_urls, $dest, $promote, $new_ru );
		foreach ( $dead_urls as $lang => $url ) {
			if ( '' === $dest[ $lang ] || null === $this->rm ) {
				continue;
			}
			foreach ( $this->rm->find_redirects_to( $url ) as $row ) {
				$moved += $this->rm->update_redirect_destination( (int) $row['id'], $dest[ $lang ] ) ? 1 : 0; // No chain through the dead URL.
			}
		}
		foreach ( $others as $l ) {
			foreach ( array_filter( [ $l, $this->twin( $l ) ] ) as $pid ) {
				$lang = $pid === $l ? 'ua' : 'ru';
				$to   = 'ua' === $lang ? $promote : $new_ru;
				if ( $to > 1 ) {
					update_post_meta( $pid, DupReview::META_OF, $to ); // phpcs:ignore WordPress.DB.SlowDBQuery -- one row per loser.
				}
				update_post_meta( $pid, DupReview::META_OF_PARTNER, $offer ); // phpcs:ignore WordPress.DB.SlowDBQuery
				$from = (string) get_post_meta( $pid, DupReview::META_FROM, true );
				if ( '' !== $from && '' !== $dest[ $lang ] && call_user_func( $this->redirect, home_url( '/' . $from . '/' ), $dest[ $lang ] ) ) {
					++$moved;
				}
			}
		}
		DupReview::reset();
		if ( null !== $this->rm ) {
			$this->rm->invalidate_sitemap( 'product' );
		}
		$alerts = DupReview::alerts();
		if ( isset( $alerts[ $old ] ) ) {
			unset( $alerts[ $old ] );
			update_option( DupReview::ALERTS, $alerts, false );
		}
		EventLog::add( 'info', 'import', sprintf( 'Дублі: недоступного переможця #%d замінено на #%d (%s), інших дублів %d, перенаправлень оновлено %d.', $old, $promote, sanitize_user( $user, true ), count( $others ), $moved ), [ 'product' => $promote ] );
		return [
			'old'    => $old,
			'new'    => $promote,
			'others' => $others,
			'moved'  => $moved,
			'dead'   => true,
		];
	}

	/**
	 * C5: the old winner is TRASHED -> its former URL (UA + RU, each to the same-language new winner) gets ONE 301 through the same writer as every
	 * other duplicate redirect (single hop: rows that pointed at the dead URL are re-pointed by repick() right after). Never from a URL that is
	 * live: an old-winner version that is not trashed / missing is skipped. Marked on the old winner so untrash removes it.
	 *
	 * @param int                  $old       Old UA winner.
	 * @param array<string,string> $dead_urls Former URL of the old winner per language (what the losers pointed at).
	 * @param array<string,string> $dest      New winner URL per language.
	 * @param int                  $promote   New UA winner.
	 * @param int                  $new_ru    New RU winner (0 = none).
	 * @return int Redirects written.
	 */
	private function redirect_trashed_winner( int $old, array $dead_urls, array $dest, int $promote, int $new_ru ): int {
		if ( 'trash' !== get_post_status( $old ) ) {
			return 0;
		}
		$n = 0;
		foreach ( [
			'ua' => [ $old, $promote ],
			'ru' => [ $this->twin( $old ), $new_ru ],
		] as $lang => [ $oid, $nid ] ) {
			$url = (string) ( $dead_urls[ $lang ] ?? '' );
			if ( $oid <= 1 || $nid <= 1 || '' === $url || '' === ( $dest[ $lang ] ?? '' ) || 'trash' !== get_post_status( $oid ) ) {
				continue;
			}
			$abs  = 0 === strpos( $url, 'http' ) ? $url : home_url( '/' . ltrim( $url, '/' ) );
			$path = Merger::path( $abs );
			if ( '' !== $path && call_user_func( $this->redirect, $abs, $dest[ $lang ] ) ) {
				update_post_meta( $oid, self::META_T_FROM, $path ); // phpcs:ignore WordPress.DB.SlowDBQuery -- one row per old winner.
				update_post_meta( $oid, self::META_T_TO, $nid ); // phpcs:ignore WordPress.DB.SlowDBQuery
				++$n;
			}
		}
		return $n;
	}

	/**
	 * Swap: the loser `$promote` becomes the winner of its set; the old winner and the other losers 301 to it (single hop).
	 *
	 * @param int    $old     Current UA winner.
	 * @param int    $promote UA loser to promote.
	 * @param string $user Login.
	 * @param bool   $dry  Plan only.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function swap( int $old, int $promote, string $user, bool $dry = false ): array|\WP_Error {
		$n = $promote > 1 ? wc_get_product( $promote ) : null;
		if ( ! $n instanceof \WC_Product_Simple || ! DupReview::is_loser( $n ) || (int) $n->get_meta( DupReview::META_OF, true ) !== $old ) {
			return new \WP_Error( 'vx_pv_dup_swap', sprintf( 'Товар #%d не є дублем переможця #%d.', $promote, $old ) );
		}
		if ( ! $this->redirections_ok() ) {
			return new \WP_Error( 'vx_pv_no_redirections', 'Модуль «Перенаправлення» Rank Math вимкнено: зміну переможця скасовано.' );
		}
		$err  = $this->check_ua( $old, 'переможець' );
		$dead = null !== $err && self::winner_dead( $old );
		if ( null !== $err && ! $dead ) {
			return $err;
		}
		if ( '' === (string) $n->get_sku( 'edit' ) || (float) $n->get_regular_price( 'edit' ) <= 0 || ! $n->get_image_id( 'edit' ) ) {
			return new \WP_Error( 'vx_pv_dup_swap_gate', sprintf( 'Товар #%d не пройде публікацію (SKU / ціна / фото): зміну переможця скасовано.', $promote ) );
		}
		$others = [];
		foreach ( DupReview::applied()[ $old ] ?? [] as $l ) {
			if ( (int) $l['id'] !== $promote ) {
				$others[] = (int) $l['id'];
			}
		}
		$check = $this->undo( $promote, $user, true, false );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		if ( $dead ) {
			$ru_back = '' !== (string) get_post_meta( $this->twin( $promote ), DupReview::META_FROM, true ); // RU twin of the new winner comes back.
			foreach ( $others as $l ) {
				if ( ! $ru_back && '' !== (string) get_post_meta( $this->twin( $l ), DupReview::META_FROM, true ) ) {
					return new \WP_Error( 'vx_pv_dup_ru', sprintf( 'RU-версія дубля #%d має 301, а RU-версія нового переможця #%d не буде опублікована: RU не перенаправляється на UA.', $l, $promote ) );
				}
			}
		}
		if ( $dry ) {
			return [
				'dry'    => true,
				'old'    => $old,
				'new'    => $promote,
				'others' => $others,
				'undo'   => $check['items'],
				'dead'   => $dead,
			];
		}
		if ( $dead ) {
			return $this->repick( $old, $promote, $others, $user );
		}
		$u = $this->undo( $promote, $user, false, false );
		if ( is_wp_error( $u ) || 'publish' !== get_post_status( $promote ) ) {
			if ( ! is_wp_error( $u ) ) {
				$this->apply( $old, [ $promote ], $user ); // Restore: the new winner did not publish.
			}
			return is_wp_error( $u ) ? $u : new \WP_Error( 'vx_pv_dup_swap_gate', sprintf( 'Товар #%d не опубліковано: зміну переможця скасовано, усе повернено.', $promote ) );
		}
		$a = $this->apply( $promote, [ $old ], $user );
		if ( is_wp_error( $a ) ) {
			$this->apply( $old, [ $promote ], $user ); // Back to the previous decision.
			return $a;
		}
		$new_ru = $this->twin( $promote );
		$dest   = (string) get_permalink( $promote );
		$destru = $new_ru > 1 && 'publish' === get_post_status( $new_ru ) ? (string) get_permalink( $new_ru ) : '';
		$moved  = 0;
		foreach ( $others as $l ) {
			foreach ( array_filter( [ $l, $this->twin( $l ) ] ) as $pid ) {
				$ua   = $pid === $l;
				$to   = $ua ? $promote : $new_ru;
				$from = (string) get_post_meta( $pid, DupReview::META_FROM, true );
				if ( $to > 1 ) {
					update_post_meta( $pid, DupReview::META_OF, $to ); // phpcs:ignore WordPress.DB.SlowDBQuery -- one row per loser.
				}
				update_post_meta( $pid, DupReview::META_OF_PARTNER, substr( (string) get_post_meta( $promote, ProductBuilder::META_ID, true ), strlen( ProductBuilder::PARTNER . ':' ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
				$d = $ua ? $dest : $destru;
				if ( '' !== $from && '' !== $d && call_user_func( $this->redirect, home_url( '/' . $from . '/' ), $d ) ) {
					++$moved;
				}
			}
		}
		if ( null !== $this->rm ) {
			$this->rm->invalidate_sitemap( 'product' );
		}
		$alerts = DupReview::alerts();
		if ( isset( $alerts[ $old ] ) ) {
			unset( $alerts[ $old ] );
			update_option( DupReview::ALERTS, $alerts, false );
		}
		EventLog::add( 'info', 'import', sprintf( 'Дублі: переможця змінено (%s) #%d -> #%d, інші дублі (%d) перенаправлено напряму: %d.', sanitize_user( $user, true ), $old, $promote, count( $others ), $moved ), [ 'product' => $promote ] );
		return [
			'old'    => $old,
			'new'    => $promote,
			'others' => $others,
			'moved'  => $moved,
		];
	}
}
