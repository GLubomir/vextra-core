<?php
/**
 * Product edit screen box «Текст товару» (TASK-081): text state, tier, text-only lock. Protovar products only (UA, RU twin, variable parent).
 *
 * Save = own nonce + `edit_product` on the post; autosave, revision, AJAX (quick edit) and requests without the nonce change nothing; state and
 * tier are whitelisted (one invalid value rejects the whole box save, meta unchanged); no state change from any GET. Choosing `reviewed|manual`
 * records reviewer + date (the only human approval the index gate trusts); on an RU twin it also sets `_vx_ru_untranslated` to 0, any other state
 * sets it back to 1 (`UntranslatedRu` stays the single RU switch). Without a state change the save only auto-protects: a text whose fingerprint
 * differs from `_vx_text_feed_hash` while the state is `feed|composed` becomes `manual` + lock, with NO reviewer (not an approval).
 * `_vx_thin` is recomputed from the saved text; `_vx_idx` once at the end (`ProductIndexGate::batch()`).
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Admin;

use Vextra\Core\Admin\Ui;
use Vextra\Core\Integrations\Partners\Protovar\ComposedSummary;
use Vextra\Core\Integrations\Partners\Protovar\ProductBuilder;
use Vextra\Core\Integrations\Partners\Protovar\TextOverlap;
use Vextra\Core\Integrations\Partners\Protovar\TextState;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Seo\ProductIndexGate;

final class ProductTextBox {

	private const ACTION = 'vx_text_box';
	private const NONCE  = 'vx_text_box_nonce';

	/**
	 * Polylang adapter (null = not ready).
	 *
	 * @var Polylang|null
	 */
	private ?Polylang $pll;

	public function __construct( ?Polylang $pll ) {
		$this->pll = $pll;
	}

	public function register(): void {
		add_action( 'add_meta_boxes_product', [ $this, 'add' ] );
		add_action( 'save_post_product', [ $this, 'save' ], 30, 2 ); // After WooCommerce's own save (priority 1).
	}

	/**
	 * State labels (msgid = Ukrainian).
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return [
			'feed'     => __( 'Текст з фіду', 'vextra-core' ),
			'composed' => __( 'Складений з характеристик', 'vextra-core' ),
			'ai_draft' => __( 'Чернетка (ШІ)', 'vextra-core' ),
			'reviewed' => __( 'Перевірено', 'vextra-core' ),
			'manual'   => __( 'Написано вручну', 'vextra-core' ),
		];
	}

	/**
	 * Register the box (Protovar products only).
	 *
	 * @param mixed $post Post.
	 */
	public function add( $post ): void {
		if ( ! $post instanceof \WP_Post || ProductBuilder::PARTNER !== (string) get_post_meta( $post->ID, ProductBuilder::META_PARTNER, true ) ) {
			return;
		}
		add_meta_box( 'vx-text-box', __( 'Текст товару', 'vextra-core' ), [ $this, 'render' ], 'product', 'side', 'default' );
	}

	/**
	 * Render the box.
	 *
	 * @param mixed $post Post.
	 */
	public function render( $post ): void {
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_product', $post->ID ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			return;
		}
		$p = wc_get_product( $post->ID );
		if ( ! $p instanceof \WC_Product ) {
			return;
		}
		$state    = TextState::state( $p );
		$tier     = (string) $p->get_meta( TextState::META_TIER, true );
		$locked   = TextState::is_locked( $p );
		$reviewer = (int) $p->get_meta( TextState::META_REVIEWER, true );
		$at       = (string) $p->get_meta( TextState::META_AT, true );
		$is_ru    = $this->is_ru( $post->ID );
		$idx      = (string) get_post_meta( $post->ID, ProductIndexGate::META, true );

		wp_nonce_field( self::ACTION . ':' . (int) $post->ID, self::NONCE, false );
		echo '<div class="vx-admin vx-protovar-box">';
		echo '<div class="vx-field"><label class="vx-label" for="vx_text_state">' . esc_html__( 'Стан тексту', 'vextra-core' ) . '</label><select id="vx_text_state" name="vx_text_state" class="vx-input">';
		foreach ( self::labels() as $k => $label ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $state, $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></div>';
		echo '<div class="vx-field"><label class="vx-label" for="vx_text_tier">' . esc_html__( 'Рівень', 'vextra-core' ) . '</label><select id="vx_text_tier" name="vx_text_tier" class="vx-input">';
		echo '<option value="">' . esc_html__( 'Без рівня', 'vextra-core' ) . '</option>';
		foreach ( TextState::TIERS as $t ) {
			echo '<option value="' . esc_attr( $t ) . '"' . selected( $tier, $t, false ) . '>' . esc_html( $t ) . '</option>';
		}
		echo '</select></div>';
		echo '<label class="vx-check" for="vx_text_lock"><input type="checkbox" id="vx_text_lock" name="vx_text_lock" value="1"' . checked( $locked, true, false ) . '> <span>' . esc_html__( 'Не оновлювати текст з фіду', 'vextra-core' ) . '</span></label>';

		$this->composed_field( $p );
		$rows = [];
		if ( $reviewer > 0 ) {
			$user   = get_userdata( $reviewer );
			$rows[] = [ __( 'Перевірив', 'vextra-core' ), esc_html( ( $user instanceof \WP_User ? $user->display_name : '#' . $reviewer ) . ( '' !== $at ? ', ' . $at : '' ) ) ];
		}
		$rows[] = [ __( 'Індексація', 'vextra-core' ), '1' === $idx ? Ui::badge( __( 'дозволена', 'vextra-core' ), 'success' ) : Ui::badge( __( 'закрита (noindex)', 'vextra-core' ), 'warning' ) ];
		echo Ui::dl( $rows ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped helper.

		if ( 'manual' === $state && $locked && $reviewer <= 0 ) {
			echo Ui::notice( 'warning', __( 'Захищено автоматично (не перевірено)', 'vextra-core' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped helper.
		}
		foreach ( $this->overlap_warnings( $p, $post->ID, $state ) as $w ) { // TASK-083: render only, never blocks a save.
			echo Ui::notice( 'warning', $w ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped helper.
		}
		foreach ( $this->warnings( $p, $post->ID, $state, $is_ru ) as $w ) {
			echo Ui::notice( 'warning', $w ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped helper.
		}
		echo '<p class="vx-hint">' . esc_html__( 'Індексація товару відкривається лише для перевіреного тексту або за порогами якості. «Перевірено» / «Написано вручну» фіксує вас як автора перевірки.', 'vextra-core' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Composed block switch (TASK-084): auto / always / never + what the block would print now. Render only.
	 *
	 * @param \WC_Product $p Product.
	 */
	private function composed_field( \WC_Product $p ): void {
		$mode = (string) $p->get_meta( ComposedSummary::META, true );
		$mode = in_array( $mode, ComposedSummary::MODES, true ) ? $mode : '';
		$opts = [
			''    => __( 'Авто (лише для короткого тексту)', 'vextra-core' ),
			'on'  => __( 'Завжди показувати', 'vextra-core' ),
			'off' => __( 'Не показувати', 'vextra-core' ),
		];
		echo '<div class="vx-field"><label class="vx-label" for="vx_composed">' . esc_html__( 'Складений блок з характеристик', 'vextra-core' ) . '</label><select id="vx_composed" name="vx_composed" class="vx-input">';
		foreach ( $opts as $k => $label ) {
			echo '<option value="' . esc_attr( (string) $k ) . '"' . selected( $mode, (string) $k, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></div>';
		$shown = ComposedSummary::visible( $p );
		$text  = ComposedSummary::compose( $p );
		echo '<p class="vx-hint">' . esc_html( $shown ? __( 'Блок зараз показується на сторінці товару над описом.', 'vextra-core' ) : __( 'Блок зараз не показується.', 'vextra-core' ) ) . ' ';
		echo esc_html( [] !== $text ? __( 'Складений текст:', 'vextra-core' ) . ' ' . implode( ' ', $text ) : __( 'З наявних характеристик речення не складаються.', 'vextra-core' ) ) . '</p>';
	}
	/**
	 * "Too similar" notices (TASK-083): own texts (state other than `feed`) against the stored feed text and our other texts of the same
	 * category + language. Skipped for state `feed` (the text IS the feed text).
	 *
	 * @param \WC_Product $p     Product.
	 * @param int         $id    Id.
	 * @param string      $state State.
	 * @return string[]
	 */
	private function overlap_warnings( \WC_Product $p, int $id, string $state ): array {
		if ( 'feed' === $state ) {
			return [];
		}
		$plain = TextState::plain( (string) $p->get_description( 'edit' ) );
		$res   = TextOverlap::check( $plain, $id, (string) $p->get_meta( TextState::META_FEED_TEXT, true ), [], $this->pll );
		$out   = [];
		if ( ! $res['feed_known'] ) {
			$out[] = __( 'Текст фіду не збережено: схожість із фідом не перевірено.', 'vextra-core' );
		}
		if ( null !== $res['pct'] && $res['pct'] > TextOverlap::threshold() ) {
			$near = 'feed' === $res['src'] ? __( 'текстом фіду', 'vextra-core' ) : $res['name'];
			/* translators: 1: percent 2: closest match (feed or product name) 3: threshold percent */
			$out[] = sprintf( __( 'Текст збігається на %1$d%% з: %2$s (поріг %3$d%%).', 'vextra-core' ), $res['pct'], $near, TextOverlap::threshold() );
		}
		return $out;
	}

	/**
	 * Non-blocking warnings (RU copy of the UA text, short text on an approved state).
	 *
	 * @param \WC_Product $p     Product.
	 * @param int         $id    Id.
	 * @param string      $state State.
	 * @param bool        $is_ru RU twin.
	 * @return string[]
	 */
	private function warnings( \WC_Product $p, int $id, string $state, bool $is_ru ): array {
		$out  = [];
		$text = (string) $p->get_description( 'edit' );
		if ( $is_ru && null !== $this->pll ) {
			$ua = $this->pll->translate_post( $id, $this->pll->default_language() );
			$u  = $ua > 0 && $ua !== $id ? wc_get_product( $ua ) : null;
			if ( $u instanceof \WC_Product && TextState::fingerprint( (string) $u->get_description( 'edit' ) ) === TextState::fingerprint( $text ) && '' !== TextState::plain( $text ) ) {
				$out[] = __( 'Текст збігається з українським: RU-сторінка буде дублікатом UA.', 'vextra-core' );
			}
		}
		if ( in_array( $state, [ 'reviewed', 'manual' ], true ) && TextState::thin( $text ) ) {
			$out[] = __( 'Текст коротший за 150 символів.', 'vextra-core' );
		}
		return $out;
	}

	/**
	 * Save.
	 *
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    Post.
	 */
	public function save( $post_id, $post = null ): void {
		$post_id = (int) $post_id;
		if ( ! isset( $_POST[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE ] ) ), self::ACTION . ':' . $post_id ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) || wp_doing_ajax() ) {
			return;
		}
		if ( ! current_user_can( 'edit_product', $post_id ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			return;
		}
		$post = $post instanceof \WP_Post ? $post : get_post( $post_id );
		$p    = wc_get_product( $post_id );
		if ( ! $post instanceof \WP_Post || ! $p instanceof \WC_Product || ProductBuilder::PARTNER !== (string) $p->get_meta( ProductBuilder::META_PARTNER, true ) ) {
			return;
		}
		$cur   = TextState::state( $p );
		$state = isset( $_POST['vx_text_state'] ) ? sanitize_key( wp_unslash( (string) $_POST['vx_text_state'] ) ) : $cur;
		$tier  = isset( $_POST['vx_text_tier'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_POST['vx_text_tier'] ) ) ) : (string) $p->get_meta( TextState::META_TIER, true );
		if ( ! in_array( $state, TextState::SOURCES, true ) || ( '' !== $tier && ! in_array( $tier, TextState::TIERS, true ) ) ) {
			return; // Whitelist: nothing changes.
		}
		$lock     = ! empty( $_POST['vx_text_lock'] );
		$composed = null; // null = field not posted, nothing changes.
		if ( isset( $_POST['vx_composed'] ) ) {
			$composed = sanitize_key( wp_unslash( (string) $_POST['vx_composed'] ) );
			if ( '' !== $composed && ! in_array( $composed, ComposedSummary::MODES, true ) ) {
				return; // Whitelist: nothing changes.
			}
		}
		$text = (string) $post->post_content;

		ProductIndexGate::batch(
			$post_id,
			function () use ( $p, $cur, $state, $tier, $lock, $text, $post_id, $composed ): void {
				if ( '' === $tier ) {
					$p->delete_meta_data( TextState::META_TIER );
				} else {
					$p->update_meta_data( TextState::META_TIER, $tier );
				}
				if ( $lock ) {
					$p->update_meta_data( TextState::META_LOCK_TEXT, '1' );
				} else {
					$p->delete_meta_data( TextState::META_LOCK_TEXT );
				}
				$confirm = $state === $cur && in_array( $state, [ 'reviewed', 'manual' ], true ) && (int) $p->get_meta( TextState::META_REVIEWER, true ) <= 0; // Confirm an auto-protected / reviewer-less state (QA S3).
				if ( $state !== $cur || $confirm ) {
					TextState::transition( $p, $state, in_array( $state, [ 'reviewed', 'manual' ], true ) ? get_current_user_id() : null, $this->is_ru( $post_id ) );
				} elseif ( in_array( $state, [ 'feed', 'composed' ], true ) ) {
					$hash = (string) $p->get_meta( TextState::META_FEED_HASH, true );
					if ( '' !== $hash && TextState::fingerprint( $text ) !== $hash ) {
						TextState::protect( $p ); // Edited text: kept, not an approval.
					}
				}
				if ( null !== $composed ) { // Display switch only (TASK-084): never touches the text, the state or the index gate input.
					if ( '' === $composed ) {
						$p->delete_meta_data( ComposedSummary::META );
					} else {
						$p->update_meta_data( ComposedSummary::META, $composed );
					}
				}
				TextState::write_thin( $p, $text );
				$p->save_meta_data();
			}
		);
	}

	/**
	 * RU twin = non-default-language member.
	 *
	 * @param int $id Product id.
	 */
	private function is_ru( int $id ): bool {
		if ( null === $this->pll ) {
			return false;
		}
		$lang = $this->pll->post_language( $id );
		return '' !== $lang && $lang !== $this->pll->default_language();
	}
}
