<?php
/**
 * Admin "Vextra > Protovar" (ADR-009 section 10): tabs Огляд, Націнка, Журнал, Категорії (mapping, TASK-072), Товари (counters + import /
 * sync buttons, TASK-072; card «Публікація нових товарів» with the daily cap form, TASK-082) + Замовлення. UA source strings, RU through
 * `vextra-core-ru_RU` where wrapped in __().
 *
 * Writes go through admin-post.php: capability first (403), then a distinct nonce per action (403), input sanitised, redirect with a
 * notice CODE (never reflected text). Output escaped late. Secrets are never printed: only "підключено ✓" / "не задано".
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Admin;

use Vextra\Core\Admin\Help;
use Vextra\Core\Admin\Ui;
use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Partners\Protovar\Breaker;
use Vextra\Core\Integrations\Partners\Protovar\CategoryMap;
use Vextra\Core\Integrations\Partners\Protovar\CategoryMapper;
use Vextra\Core\Integrations\Partners\Protovar\Cli as ProtovarCli;
use Vextra\Core\Integrations\Partners\Protovar\Counters;
use Vextra\Core\Integrations\Partners\Protovar\DupReview;
use Vextra\Core\Integrations\Partners\Protovar\GroupReview;
use Vextra\Core\Integrations\Partners\Protovar\Grouper;
use Vextra\Core\Integrations\Partners\Protovar\Mode;
use Vextra\Core\Integrations\Partners\Protovar\NewQueue;
use Vextra\Core\Integrations\Partners\Protovar\Protovar;
use Vextra\Core\Integrations\Partners\Protovar\Redactor;
use Vextra\Core\Integrations\Partners\Protovar\Reprice;
use Vextra\Core\Integrations\Partners\Protovar\Sync;
use Vextra\Core\Integrations\Partners\Protovar\TextBulk;
use Vextra\Core\Integrations\Partners\Protovar\TextQuery;
use Vextra\Core\Integrations\Partners\Protovar\TextsCsv;
use Vextra\Core\Integrations\Polylang\Polylang;
use Vextra\Core\Plugin;
use Vextra\Core\Pricing\Engine;
use Vextra\Core\Pricing\Rules;

final class ProtovarPage {

	public const SLUG = 'vextra-protovar';

	private const CAP      = 'manage_woocommerce';
	private const OVERVIEW = 'vx_core_pv_overview';
	private const TABS     = [
		'overview'   => 'Огляд',
		'pricing'    => 'Націнка',
		'log'        => 'Журнал',
		'categories' => 'Категорії',
		'products'   => 'Товари',
		'groups'     => 'Можливі групи',
		'duplicates' => 'Дублікати',
		'texts'      => 'Тексти',
		'orders'     => 'Замовлення',
	];
	private const NOTICES  = [
		'checked'       => [ 'success', 'З\'єднання перевірено.' ],
		'breaker_reset' => [ 'success', 'Circuit breaker скинуто.' ],
		'rules_saved'   => [ 'success', 'Націнку збережено.' ],
		'rules_reset'   => [ 'success', 'Повернено стандартні правила націнки.' ],
		'rules_invalid' => [ 'error', 'Націнку не збережено: виправте помилки нижче.' ],
		'map_saved'     => [ 'success', 'Мапінг категорій збережено.' ],
		'map_invalid'   => [ 'error', 'Мапінг не збережено: виправте помилки нижче. Для імпорту потрібна існуюча українська категорія магазину.' ],
		'map_moved'     => [ 'success', 'Мапінг перенесено на нову категорію партнера. Стару не зіставлено.' ],
		'map_confirmed' => [ 'success', 'Мапінг підтверджено: це та сама категорія.' ],
		'map_unmapped'  => [ 'success', 'Зіставлення знято.' ],
		'map_stale'     => [ 'warning', 'Дані застаріли або дію вже виконано: нічого не змінено. Перегляньте список нижче.' ],
		'import_queued' => [ 'success', 'Імпорт поставлено в чергу (Action Scheduler). Перед першим записом буде зроблено резервну копію БД.' ],
		'sync_queued'   => [ 'success', 'Синхронізацію поставлено в чергу.' ],
		'busy'          => [ 'warning', 'Зараз триває інший запуск — спробуйте пізніше.' ],
		'already'       => [ 'warning', 'Запуск уже в черзі.' ],
		'unavailable'   => [ 'error', 'Action Scheduler недоступний.' ],
		'reprice'       => [ 'success', 'Перерахунок цін імпортованих товарів поставлено в чергу (з резервною копією БД).' ],
		'mode_saved'    => [ 'success', 'Режим пересилання замовлень збережено.' ],
		'mode_invalid'  => [ 'error', 'Невідомий режим.' ],
		'live_blocked'  => [ 'error', 'Live заблоковано: у wp-config.php не задано VX_PROTOVAR_LIVE_ORDERS = true. Режим не змінено.' ],
		'live_noack'    => [ 'error', 'Live не увімкнено: поставте позначку і введіть слово підтвердження.' ],
		'group_merged'  => [ 'success', 'Групу об\'єднано в один товар з варіаціями; старі адреси переспрямовано (301).' ],
		'group_failed'  => [ 'error', 'Групу не об\'єднано: подробиці в Журналі.' ],
		'group_stale'   => [ 'warning', 'Дані групи застаріли: натисніть «Оновити» і спробуйте ще раз.' ],
		'group_ignored' => [ 'success', 'Групу більше не буде запропоновано (список «Ігноровані»).' ],
		'group_restore' => [ 'success', 'Групу повернуто до списку.' ],
		'groups_queued' => [ 'success', 'Оновлення списку груп поставлено в чергу.' ],
	];

	/**
	 * Adapter.
	 *
	 * @var Protovar
	 */
	private Protovar $partner;

	/**
	 * Page hook suffix.
	 *
	 * @var string
	 */
	private string $hook = '';

	public function __construct( Protovar $partner ) {
		$this->partner = $partner;
	}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_notices', [ $this, 'breaker_notice' ] );
		add_action( 'admin_post_vextra_pv_check', [ $this, 'handle_check' ] );
		add_action( 'admin_post_vextra_pv_reset_breaker', [ $this, 'handle_reset_breaker' ] );
		add_action( 'admin_post_vextra_pv_save_rules', [ $this, 'handle_save_rules' ] );
		add_action( 'admin_post_vextra_pv_reset_rules', [ $this, 'handle_reset_rules' ] );
		add_action( 'admin_post_vextra_pv_save_map', [ $this, 'handle_save_map' ] );
		add_action( 'admin_post_vextra_pv_map_move', [ $this, 'handle_map_move' ] );
		add_action( 'admin_post_vextra_pv_map_confirm', [ $this, 'handle_map_confirm' ] );
		add_action( 'admin_post_vextra_pv_import', [ $this, 'handle_import' ] );
		add_action( 'admin_post_vextra_pv_sync_now', [ $this, 'handle_sync_now' ] );
		add_action( 'admin_post_vextra_pv_reprice', [ $this, 'handle_reprice' ] );
		add_action( 'admin_post_vextra_pv_save_mode', [ $this, 'handle_save_mode' ] );
		add_action( 'admin_post_vextra_pv_group_merge', [ $this, 'handle_group_merge' ] );
		add_action( 'admin_post_vextra_pv_group_ignore', [ $this, 'handle_group_ignore' ] );
		add_action( 'admin_post_vextra_pv_group_restore', [ $this, 'handle_group_restore' ] );
		add_action( 'admin_post_vextra_pv_groups_refresh', [ $this, 'handle_groups_refresh' ] );
		add_action( 'admin_post_vextra_pv_save_cap', [ $this, 'handle_save_cap' ] );
		add_action( 'admin_post_vextra_pv_texts_bulk', [ $this, 'handle_texts_bulk' ] );
		add_action( 'admin_post_vextra_pv_texts_export', [ $this, 'handle_texts_export' ] );
		add_action( 'admin_post_vextra_pv_texts_upload', [ $this, 'handle_texts_upload' ] );
		add_action( 'admin_post_vextra_pv_texts_apply', [ $this, 'handle_texts_apply' ] );
		add_action( 'admin_post_vextra_pv_texts_cancel', [ $this, 'handle_texts_cancel' ] );
		( new DuplicatesTab() )->register(); // TASK-085: «Дублікати» admin-post handlers.
	}

	public function menu(): void {
		$this->hook = (string) add_menu_page( 'Protovar', 'Vextra', self::CAP, self::SLUG, [ $this, 'render' ], 'dashicons-store', 58 );
		add_submenu_page( self::SLUG, 'Protovar', 'Protovar', self::CAP, self::SLUG, [ $this, 'render' ] );
		if ( '' !== $this->hook ) {
			add_action( 'load-' . $this->hook, [ Help::class, 'add_tabs' ] );
		}
	}

	/**
	 * Persistent notice while the breaker is open (all admin screens, managers only).
	 */
	public function breaker_notice(): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			return;
		}
		$breaker = new Breaker();
		if ( ! $breaker->needs_attention() ) {
			return;
		}
		$s    = $breaker->state();
		$when = $breaker->is_open() ? 'до ' . wp_date( 'H:i', $s['open_until'] ) : 'очікує пробного виклику';
		printf(
			'<div class="notice notice-error"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html( 'Protovar: виклики призупинено (' . $when . ') через повторні помилки.' ),
			esc_url( $this->tab_url( 'overview' ) ),
			esc_html__( 'Відкрити огляд', 'vextra-core' )
		);
	}

	/**
	 * Forwarding mode (TASK-074). `live` is refused server-side without the wp-config constant and without checkbox + typed word.
	 */
	public function handle_save_mode(): void {
		$this->guard( 'vextra_pv_save_mode' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
		$ack  = isset( $_POST['live_ack'] ) && '1' === sanitize_key( wp_unslash( $_POST['live_ack'] ) );
		$word = isset( $_POST['live_word'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['live_word'] ) ) ) : '';
		// phpcs:enable
		$res   = Mode::save( $mode, $ack && OrdersTab::CONFIRM_WORD === $word, get_current_user_id() );
		$codes = [
			'saved'            => 'mode_saved',
			'invalid'          => 'mode_invalid',
			'live_blocked'     => 'live_blocked',
			'live_unconfirmed' => 'live_noack',
		];
		$this->back( 'orders', $codes[ $res ] ?? 'mode_invalid' );
	}

	public function handle_check(): void {
		$this->guard( 'vextra_pv_check' );
		delete_transient( self::OVERVIEW );
		$this->back( 'overview', 'checked' );
	}

	public function handle_reset_breaker(): void {
		$this->guard( 'vextra_pv_reset_breaker' );
		$this->partner->client()->breaker()->reset();
		delete_transient( self::OVERVIEW );
		$this->back( 'overview', 'breaker_reset' );
	}

	public function handle_save_rules(): void {
		$this->guard( 'vextra_pv_save_rules' );
		// Nonce checked in guard(); values sanitised by Rules::sanitize_payload().
		$tiers_in = isset( $_POST['tiers'] ) ? (array) wp_unslash( $_POST['tiers'] ) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$cats_in  = isset( $_POST['categories'] ) ? (array) wp_unslash( $_POST['categories'] ) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$payload  = Rules::sanitize_payload(
			[
				'tiers'      => $tiers_in,
				'categories' => $cats_in,
			]
		);
		$res      = Rules::validate( $payload );
		if ( null === $res['rules'] ) {
			set_transient(
				$this->draft_key(),
				[
					'payload' => $payload,
					'errors'  => $res['errors'],
				],
				300
			);
			$this->back( 'pricing', 'rules_invalid' );
		}
		$res['rules']->save();
		delete_transient( $this->draft_key() );
		Reprice::enqueue();
		$this->back( 'pricing', 'rules_saved' );
	}

	public function handle_reset_rules(): void {
		$this->guard( 'vextra_pv_reset_rules' );
		Rules::reset();
		delete_transient( $this->draft_key() );
		Reprice::enqueue();
		$this->back( 'pricing', 'rules_reset' );
	}

	public function handle_reprice(): void {
		$this->guard( 'vextra_pv_reprice' );
		$res = Reprice::enqueue();
		$this->back( 'pricing', 'unavailable' === $res ? 'unavailable' : 'reprice' );
	}

	/**
	 * Save the changed rows of the Категорії tab: ONE field `changes` = JSON `{ "<partner id>": { "term": int, "import": 0|1 } }`.
	 * Capability + nonce first; size / count capped (400); everything else is validated by CategoryMapper::apply().
	 */
	public function handle_save_map(): void {
		$this->guard( 'vextra_pv_save_map' );
		// Nonce checked in guard(); the JSON is decoded, capped and every value cast below.
		$raw = isset( $_POST['changes'] ) && is_string( $_POST['changes'] ) ? wp_unslash( $_POST['changes'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( '' === $raw || strlen( $raw ) > 65536 ) {
			wp_die( esc_html__( 'Некоректні дані.', 'vextra-core' ), '', [ 'response' => 400 ] );
		}
		$in = json_decode( $raw, true );
		if ( ! is_array( $in ) || count( $in ) > CategoryMapper::MAX_CHANGES ) {
			wp_die( esc_html__( 'Некоректні дані.', 'vextra-core' ), '', [ 'response' => 400 ] );
		}
		$changes = [];
		foreach ( $in as $id => $row ) {
			$id = (string) $id;
			if ( ! ctype_digit( $id ) || strlen( $id ) > 12 || ! is_array( $row ) ) {
				continue;
			}
			$changes[ $id ] = [
				'term'   => isset( $row['term'] ) && is_scalar( $row['term'] ) ? absint( $row['term'] ) : 0,
				'import' => ! empty( $row['import'] ),
			];
		}
		$res = CategoryMapper::apply( $changes );
		if ( array() !== $res['errors'] ) {
			$names = CategoryMapper::names();
			$out   = [];
			foreach ( $res['errors'] as $id => $msg ) {
				$out[ $id ] = '«' . ( $names[ (int) $id ] ?? '' ) . '»: ' . $msg;
			}
			set_transient( $this->draft_key() . '_map', $out, 300 );
			$this->back( 'categories', 'map_invalid' );
		}
		$this->back( 'categories', 'map_saved', [ 'vx_ign' => $res['ignored'] ] );
	}

	/**
	 * «Перенести мапінг»: posted `old` / `new` are only candidates; CategoryMapper::move() re-detects the alert server-side.
	 */
	public function handle_map_move(): void {
		$this->guard( 'vextra_pv_map_move' );
		$old = isset( $_POST['old'] ) ? absint( wp_unslash( $_POST['old'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce in guard().
		$new = isset( $_POST['new'] ) ? absint( wp_unslash( $_POST['new'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$err = CategoryMapper::move( $old, $new, $this->login() );
		$this->back( 'categories', null === $err ? 'map_moved' : 'map_stale' );
	}

	/**
	 * «Це та сама категорія» (re-stamp the name) or `mode=unmap` («Зняти зіставлення»).
	 */
	public function handle_map_confirm(): void {
		$this->guard( 'vextra_pv_map_confirm' );
		$id   = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce in guard().
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'confirm'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( 'unmap' === $mode ) {
			$err = CategoryMapper::unmap( $id );
			$this->back( 'categories', null === $err ? 'map_unmapped' : 'map_stale' );
		}
		$err = CategoryMapper::confirm( $id, $this->login() );
		$this->back( 'categories', null === $err ? 'map_confirmed' : 'map_stale' );
	}

	private function login(): string {
		$u = wp_get_current_user();
		return sanitize_user( (string) $u->user_login, true );
	}

	/**
	 * «Об'єднати» (TASK-077): capability + nonce first, then the posted key must be a mergeable, not ignored row of the CURRENT stored
	 * list (posted offer ids are never read); offers come from the private group file and must match the row.
	 */
	public function handle_group_merge(): void {
		$this->guard( 'vextra_pv_group_merge' );
		$key = $this->group_key( false );
		$row = GroupReview::stored()['groups'][ $key ];
		if ( empty( $row['mergeable'] ) ) {
			wp_die( esc_html__( 'Цю групу не можна об\'єднати.', 'vextra-core' ), '', [ 'response' => 403 ] );
		}
		$offers = GroupReview::offers_for( $key );
		if ( null === $offers ) {
			$this->back( 'groups', 'group_stale' );
		}
		$res = GroupReview::merge_key( $key, $offers );
		$this->back( 'groups', is_wp_error( $res ) ? ( 'vx_pv_locked' === $res->get_error_code() ? 'busy' : 'group_failed' ) : 'group_merged' );
	}

	public function handle_group_ignore(): void {
		$this->guard( 'vextra_pv_group_ignore' );
		GroupReview::decide( $this->group_key( false ), 'ignore' );
		$this->back( 'groups', 'group_ignored' );
	}

	public function handle_group_restore(): void {
		$this->guard( 'vextra_pv_group_restore' );
		GroupReview::decide( $this->group_key( true ), '' );
		$this->back( 'groups', 'group_restore' );
	}

	public function handle_groups_refresh(): void {
		$this->guard( 'vextra_pv_groups_refresh' );
		$res = GroupReview::enqueue();
		$this->back( 'groups', 'queued' === $res ? 'groups_queued' : $res );
	}

	/**
	 * Posted group key, validated: `[a-f0-9]{32}` AND present in the stored list (ignored rows only when $ignored, open rows otherwise).
	 * Anything else = 403.
	 *
	 * @param bool $ignored Expect an ignored row.
	 */
	private function group_key( bool $ignored ): string {
		$key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$row = Grouper::valid_key( $key ) ? ( GroupReview::stored()['groups'][ $key ] ?? null ) : null;
		$is  = 'ignore' === ( GroupReview::decisions()[ $key ] ?? '' );
		if ( ! is_array( $row ) || $is !== $ignored ) {
			wp_die( esc_html__( 'Невідома група.', 'vextra-core' ), '', [ 'response' => 403 ] );
		}
		return $key;
	}

	/**
	 * «Ліміт на добу» (TASK-082): capability + nonce first; integer 0..5000 (above 5000 clamped, negative / non-integer refused, nothing
	 * stored); redirect with a notice code. Autoloaded option (read by every run and the Товари tab).
	 */
	public function handle_save_cap(): void {
		$this->guard( 'vextra_pv_save_cap' );
		$raw = isset( $_POST['cap'] ) && is_string( $_POST['cap'] ) ? sanitize_text_field( wp_unslash( $_POST['cap'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce in guard().
		$res = NewQueue::parse_cap( $raw );
		if ( null === $res ) {
			$this->back( 'products', 'cap_invalid' );
		}
		$old = NewQueue::stored_cap();
		update_option( NewQueue::OPTION_CAP, $res[0], true );
		if ( $old !== $res[0] ) {
			EventLog::add( 'info', 'import', sprintf( 'Ліміт нових товарів на добу змінено: %d -> %d (%s).', $old, $res[0], $this->login() ) );
		}
		$this->back( 'products', $res[1] ? 'cap_clamped' : 'cap_saved' );
	}

	/**
	 * Notice texts of the cap form (translated; the older NOTICES table is UA only).
	 *
	 * @param string $code Notice code.
	 */
	private function cap_notice( string $code ): string {
		switch ( $code ) {
			case 'cap_saved':
				return Ui::notice( 'success', __( 'Ліміт нових товарів на добу збережено.', 'vextra-core' ) );
			case 'cap_clamped':
				/* translators: %d: maximum daily cap */
				return Ui::notice( 'warning', sprintf( __( 'Значення більше за максимум: збережено %d.', 'vextra-core' ), NewQueue::MAX_CAP ) );
			case 'cap_invalid':
				/* translators: %d: maximum daily cap */
				return Ui::notice( 'error', sprintf( __( 'Ліміт не збережено: введіть ціле число від 0 до %d.', 'vextra-core' ), NewQueue::MAX_CAP ) );
		}
		return '';
	}

	public function handle_import(): void {
		$this->guard( 'vextra_pv_import' );
		$res = Sync::enqueue_import();
		$this->back( 'products', 'queued' === $res ? 'import_queued' : $res );
	}

	public function handle_sync_now(): void {
		$this->guard( 'vextra_pv_sync_now' );
		$res = Sync::enqueue_now();
		$this->back( 'products', 'queued' === $res ? 'sync_queued' : $res );
	}

	/**
	 * Partner categories: id => [name, offers] from option `vextra_pv_feed_categories` (written by every import / sync / feed-stats),
	 * else one feed read (names only, stored for next time).
	 *
	 * @return array<string,array{0:string,1:int}>
	 */
	private function partner_categories(): array {
		$opt = get_option( Sync::CATS, [] );
		if ( is_array( $opt ) && isset( $opt['cats'] ) && is_array( $opt['cats'] ) && array() !== $opt['cats'] ) {
			return $opt['cats'];
		}
		$feed = $this->partner->feed();
		if ( ! $feed->is_configured() ) {
			return [];
		}
		$cats = $feed->categories();
		if ( is_wp_error( $cats ) ) {
			return [];
		}
		Sync::store_categories( $cats, [], $feed->category_parents() );
		$opt = get_option( Sync::CATS, [] );
		return is_array( $opt ) && isset( $opt['cats'] ) ? (array) $opt['cats'] : [];
	}

	/**
	 * Polylang adapter when ready.
	 */
	private function pll(): ?Polylang {
		$p = Plugin::instance()->integration( 'polylang' );
		return $p instanceof Polylang && $p->is_ready() ? $p : null;
	}

	/**
	 * Redirect to the «Тексти» tab with a notice code (+ int / key args).
	 *
	 * @param string              $view   View.
	 * @param string              $notice Notice code.
	 * @param array<string,mixed> $args   Query args (ints are cast, strings are url-encoded; callers pre-sanitise).
	 */
	private function back_texts( string $view, string $notice, array $args = [] ): never {
		$out = [
			'page'      => self::SLUG,
			'tab'       => 'texts',
			'view'      => $view,
			'vx_notice' => $notice,
		];
		foreach ( $args as $k => $v ) {
			if ( '' === $v || ( is_int( $v ) && 0 === $v && ! in_array( $k, [ 'n', 'm', 'e', 'x' ], true ) ) ) {
				continue;
			}
			$out[ (string) $k ] = is_int( $v ) ? absint( $v ) : rawurlencode( (string) $v );
		}
		wp_safe_redirect( add_query_arg( $out, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Filters carried by the bulk / export forms (`rf[...]`), whitelisted.
	 *
	 * @return array{0:array<string,mixed>,1:int,2:array<string,mixed>} Filters, per page, query args.
	 */
	private function posted_filters(): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		$rf  = isset( $_POST['rf'] ) && is_array( $_POST['rf'] ) ? wp_unslash( $_POST['rf'] ) : [];
		$rf  = array_map( static fn( $v ): string => is_scalar( $v ) ? (string) $v : '', $rf );
		$f   = ( new TextQuery( $this->pll() ) )->normalize( $rf );
		$per = TextQuery::per_page( $rf['per_page'] ?? '' );
		return [ $f, $per, TextsTab::filter_args( $f, $per ) ];
	}

	/**
	 * Bulk action of the worklist (TASK-083): capability + nonce first; max 100 ids; ids re-checked as Protovar products server-side.
	 */
	public function handle_texts_bulk(): void {
		$this->guard( 'vextra_pv_texts_bulk' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		$ids = isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ? array_map( 'absint', array_filter( wp_unslash( $_POST['ids'] ), 'is_scalar' ) ) : [];
		$act = isset( $_POST['bulk'] ) && is_scalar( $_POST['bulk'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['bulk'] ) ) : '';
		// phpcs:enable
		[ , , $args ] = $this->posted_filters();
		$res          = ( new TextBulk( $this->pll() ) )->run( $act, $ids, get_current_user_id() );
		if ( '' !== $res['error'] ) {
			$this->back_texts( 'products', 'texts_' . $res['error'], $args );
		}
		$this->back_texts(
			'products',
			'texts_bulk',
			$args + [
				'n' => (int) $res['changed'],
				'm' => (int) $res['skipped'] + (int) $res['foreign'],
				'e' => (int) $res['empty'],
				'x' => (int) $res['foreign'],
			]
		);
	}

	/**
	 * CSV export of the CURRENT filter (all pages), streamed in keyset batches; admin cap 20 000 rows.
	 */
	public function handle_texts_export(): void {
		$this->guard( 'vextra_pv_texts_export' );
		[ $f ] = $this->posted_filters();
		/**
		 * Maximum rows of one admin CSV export.
		 *
		 * @param int $max Default 20 000.
		 */
		$max = max( 1, (int) apply_filters( 'vextra/core/texts/export_max', 20000 ) );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		nocache_headers();
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="vextra-texts-' . gmdate( 'Ymd-His' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$n   = ( new TextsCsv( $this->pll() ) )->export( $f, $out, $max, true );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		EventLog::add( 'info', 'system', sprintf( 'Тексти: експорт CSV (користувач #%1$d): %2$d рядків.', get_current_user_id(), $n ) );
		exit;
	}

	/**
	 * Step 1: upload + staging (extension, finfo MIME, size, rows, header); nothing is written to products.
	 */
	public function handle_texts_upload(): void {
		$this->guard( 'vextra_pv_texts_upload' );
		$file = isset( $_FILES['csv'] ) && is_array( $_FILES['csv'] ) ? $_FILES['csv'] : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce in guard(); only tmp_name / name / error are read and validated by TextsCsv::stage().
		if ( ! isset( $file['tmp_name'], $file['name'] ) || is_array( $file['tmp_name'] ) || UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) ) {
			$this->back_texts( 'import', 'texts_upload_err', [ 'code' => 'upload' ] );
		}
		$res = ( new TextsCsv( $this->pll() ) )->stage( (string) $file['tmp_name'], (string) $file['name'], get_current_user_id(), true );
		if ( is_wp_error( $res ) ) {
			$this->back_texts( 'import', 'texts_upload_err', [ 'code' => sanitize_key( $res->get_error_code() ) ] );
		}
		$this->back_texts( 'import', 'texts_staged', [ 't' => $res['token'] ] );
	}

	/**
	 * Step 3: apply. Token + user + file re-validated; every row re-validated against the current database; the staged file is deleted.
	 */
	public function handle_texts_apply(): void {
		$this->guard( 'vextra_pv_texts_apply' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
		$token = isset( $_POST['t'] ) && is_scalar( $_POST['t'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['t'] ) ) : '';
		$state = isset( $_POST['state'] ) && is_scalar( $_POST['state'] ) ? sanitize_key( wp_unslash( (string) $_POST['state'] ) ) : 'ai_draft';
		$allow = isset( $_POST['allow'] ) && '1' === (string) wp_unslash( $_POST['allow'] );
		// phpcs:enable
		$state = in_array( $state, [ 'ai_draft', 'manual' ], true ) ? $state : 'ai_draft';
		$user  = get_current_user_id();
		$csv   = new TextsCsv( $this->pll() );
		$s     = $csv->staged( $token, $user );
		if ( is_wp_error( $s ) ) {
			$this->back_texts( 'import', 'texts_upload_err', [ 'code' => 'token' ] );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$res = $csv->scan(
			$s['path'],
			[
				'state'      => $state,
				'allow'      => $allow,
				'apply'      => true,
				'user'       => $user,
				'collect'    => 'none',
				'time_limit' => 25,
			]
		);
		$csv->discard( $token, $user ); // The file never outlives the apply (also when it stopped on the time guard).
		if ( is_wp_error( $res ) ) {
			$this->back_texts( 'import', 'texts_upload_err', [ 'code' => sanitize_key( $res->get_error_code() ) ] );
		}
		TextsCsv::log_apply( $user, $res );
		set_transient(
			'vx_pv_txt_res_' . $user,
			[
				'applied'   => (int) $res['counts']['applied'],
				'skipped'   => (int) $res['counts']['rejected'] + (int) $res['counts']['unchanged'],
				'unchanged' => (int) $res['counts']['unchanged'],
				'reasons'   => $res['reasons'],
				'stopped'   => (bool) $res['stopped'],
			],
			300
		);
		$this->back_texts( 'import', 'texts_applied', [ 'done' => 1 ] );
	}

	/**
	 * Cancel: delete the staged file and its token.
	 */
	public function handle_texts_cancel(): void {
		$this->guard( 'vextra_pv_texts_cancel' );
		$token = isset( $_POST['t'] ) && is_scalar( $_POST['t'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['t'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce in guard().
		( new TextsCsv( $this->pll() ) )->discard( $token, get_current_user_id() );
		$this->back_texts( 'import', 'texts_cancelled' );
	}

	/**
	 * Notice texts of the «Тексти» tab (translated).
	 *
	 * @param string $code Notice code.
	 */
	private function texts_notice( string $code ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only counters / codes of the redirect (ints cast, codes resolved by label()).
		$n   = isset( $_GET['n'] ) ? absint( $_GET['n'] ) : 0;
		$m   = isset( $_GET['m'] ) ? absint( $_GET['m'] ) : 0;
		$e   = isset( $_GET['e'] ) ? absint( $_GET['e'] ) : 0;
		$x   = isset( $_GET['x'] ) ? absint( $_GET['x'] ) : 0;
		$err = isset( $_GET['code'] ) ? sanitize_key( wp_unslash( (string) $_GET['code'] ) ) : '';
		// phpcs:enable
		switch ( $code ) {
			case 'texts_bulk':
				$why = [];
				if ( $e > 0 ) {
					/* translators: %d: rows */
					$why[] = sprintf( __( 'порожній текст: %d', 'vextra-core' ), $e );
				}
				if ( $x > 0 ) {
					/* translators: %d: rows */
					$why[] = sprintf( __( 'не товар Protovar або немає прав: %d', 'vextra-core' ), $x );
				}
				/* translators: 1: changed 2: skipped 3: reasons */
				return Ui::notice( $n > 0 ? 'success' : 'warning', sprintf( __( 'Змінено: %1$d, пропущено: %2$d%3$s.', 'vextra-core' ), $n, $m, array() !== $why ? ' (' . implode( '; ', $why ) . ')' : '' ) );
			case 'texts_none':
				return Ui::notice( 'warning', __( 'Нічого не вибрано.', 'vextra-core' ) );
			case 'texts_too_many':
				/* translators: %d: max rows */
				return Ui::notice( 'error', sprintf( __( 'Вибрано забагато рядків (максимум %d за раз). Нічого не змінено.', 'vextra-core' ), TextBulk::MAX_IDS ) );
			case 'texts_bad_action':
				return Ui::notice( 'warning', __( 'Оберіть дію зі списку.', 'vextra-core' ) );
			case 'texts_upload_err':
				return Ui::notice( 'error', __( 'Файл не прийнято: ', 'vextra-core' ) . TextsCsv::label( $err ) );
			case 'texts_staged':
				return Ui::notice( 'success', __( 'Файл перевірено. Нічого ще не записано: перегляньте результат нижче.', 'vextra-core' ) );
			case 'texts_applied':
				return Ui::notice( 'success', __( 'Імпорт виконано.', 'vextra-core' ) );
			case 'texts_cancelled':
				return Ui::notice( 'success', __( 'Імпорт скасовано, файл видалено.', 'vextra-core' ) );
		}
		return '';
	}

	private function guard( string $action ): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			wp_die( esc_html__( 'Недостатньо прав.', 'vextra-core' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( $action ); // 403 on failure.
	}

	/**
	 * Back.
	 *
	 * @param string            $tab    Tab key.
	 * @param string            $notice Notice code.
	 * @param array<string,int> $args Extra integer query args.
	 */
	private function back( string $tab, string $notice, array $args = [] ): never {
		wp_safe_redirect( add_query_arg( [ 'vx_notice' => $notice ] + array_map( 'absint', $args ), $this->tab_url( $tab ) ) );
		exit;
	}

	private function draft_key(): string {
		return 'vx_core_pv_draft_' . get_current_user_id();
	}

	private function tab_url( string $tab ): string {
		return add_query_arg(
			[
				'page' => self::SLUG,
				'tab'  => $tab,
			],
			admin_url( 'admin.php' )
		);
	}

	public function render(): void {
		if ( ! current_user_can( self::CAP ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown
			wp_die( esc_html__( 'Недостатньо прав.', 'vextra-core' ), '', [ 'response' => 403 ] );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only, allow-listed.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		$tab = isset( self::TABS[ $tab ] ) ? $tab : 'overview';
		$nc  = isset( $_GET['vx_notice'] ) ? sanitize_key( wp_unslash( $_GET['vx_notice'] ) ) : '';
		// phpcs:enable
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui helpers / form_html() / row builders return HTML escaped at build time.

		$flash = isset( self::NOTICES[ $nc ] ) ? Ui::notice( self::NOTICES[ $nc ][0], self::NOTICES[ $nc ][1] ) : ( str_starts_with( $nc, 'texts_' ) ? $this->texts_notice( $nc ) : ( str_starts_with( $nc, 'dup_' ) ? DuplicatesTab::notice( $nc ) : $this->cap_notice( $nc ) ) );
		$flash = $this->dup_alert_notice() . $flash; // TASK-085: «потребує уваги» on every Protovar tab.

		echo '<div class="wrap"><div class="vx-wrap">';
		$tabs               = self::TABS;
		$tabs['texts']      = __( 'Тексти', 'vextra-core' );
		$tabs['duplicates'] = __( 'Дублікати', 'vextra-core' );
		echo Ui::tabs( $tabs, $tab, fn( string $key ): string => $this->tab_url( $key ), __( 'Розділи Protovar', 'vextra-core' ) );
		echo '<hr class="wp-header-end"><main class="vx-page">';

		switch ( $tab ) {
			case 'overview':
				$this->tab_overview( $flash );
				break;
			case 'pricing':
				$this->tab_pricing( $flash );
				break;
			default:
				$heads = [
					'log'        => [ 'Журнал подій', 'Усе, що робила інтеграція: запити до API, імпорт фіду, синхронізація, передача замовлень, вебхуки. Починайте з рівня «помилка» — це події, що потребують дії. Записи зберігаються 30 днів.' ],
					'categories' => [ 'Категорії партнера', 'Знайдіть категорії партнера, зіставте їх з категоріями магазину (українською) і позначте ті, що треба імпортувати. Імпортуються лише позначені категорії.' ],
					'products'   => [ 'Товари партнера', 'Скільки товарів імпортовано, коли була остання синхронізація і що пішло не так. Звідси запускається імпорт та оновлення цін і наявності.' ],
					'groups'     => [ 'Можливі групи', 'Схожі пропозиції партнера (той самий товар у різних кольорах чи розмірах). Чисті групи об\'єднуються в товар з варіаціями автоматично; тут — сумнівні: об\'єднайте їх або позначте «Не групувати».' ],
					'duplicates' => [ __( 'Дублікати', 'vextra-core' ), __( 'Той самий товар, який партнер продає під кількома номерами. Оберіть переможця: інші стануть чернетками з перенаправленням 301 на нього (українська -> українська, російська -> російська). Дію можна повернути.', 'vextra-core' ) ],
					'texts'      => [ __( 'Тексти товарів', 'vextra-core' ), __( 'Скільки текстів з фіду, чернеток і перевірених, які сторінки відкриті для індексації. Звідси експортуються й імпортуються тексти (CSV).', 'vextra-core' ) ],
					'orders'     => [ 'Замовлення партнера', 'Замовлення з товарами Protovar: чи передано їх партнеру, статус у Protovar і ТТН. Замовлення «Потребує уваги» не передані автоматично — їх треба переглянути.' ],
				];
				$badge = 'orders' === $tab ? Ui::badge( Ui::mode_label( Mode::get() ), 'dry_run' === Mode::get() ? 'warning' : ( 'live' === Mode::get() ? 'danger' : 'neutral' ) ) : '';
				echo Ui::header( $heads[ $tab ][0], $heads[ $tab ][1], $badge ) . $flash;
				if ( 'log' === $tab ) {
					( new LogTable() )->render( $this->tab_url( 'log' ) );
				} elseif ( 'categories' === $tab ) {
					$this->tab_categories();
				} elseif ( 'products' === $tab ) {
					$this->tab_products();
				} elseif ( 'groups' === $tab ) {
					( new GroupsTab() )->render( $this->tab_url( 'groups' ) );
				} elseif ( 'duplicates' === $tab ) {
					( new DuplicatesTab() )->render( $this->tab_url( 'duplicates' ) );
				} elseif ( 'texts' === $tab ) {
					( new TextsTab( $this->pll() ) )->render();
				} else {
					( new OrdersTab() )->render( $this->tab_url( 'orders' ) );
				}
		}
		echo '</main></div></div>';
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * «Потребує уваги» (TASK-085): one option read; a notice with a link to the «Дублікати» attention view.
	 */
	private function dup_alert_notice(): string {
		$n = count( DupReview::active_alerts() );
		if ( 0 === $n ) {
			return '';
		}
		$url = add_query_arg( 'view', 'attention', $this->tab_url( 'duplicates' ) );
		return '<div class="vx-notice vx-notice--warning" role="status"><span aria-hidden="true">!</span><p>' . esc_html( sprintf( /* translators: %d: sets */ _n( 'Дублікати: %d набір потребує уваги (переможець недоступний або немає в наявності).', 'Дублікати: %d наборів потребують уваги (переможець недоступний або немає в наявності).', $n, 'vextra-core' ), $n ) ) . ' <a class="vx-link" href="' . esc_url( $url ) . '">' . esc_html__( 'Переглянути', 'vextra-core' ) . '</a></p></div>';
	}

	/**
	 * POST form (nonce + `admin-post.php` action) as HTML.
	 *
	 * @param string $action  admin-post action (also the nonce action).
	 * @param string $label   Button text.
	 * @param string $css     Button classes.
	 * @param string $confirm Optional confirm() text.
	 * @param string $aria    Optional accessible name of the button.
	 */
	private function form_html( string $action, string $label, string $css = 'button', string $confirm = '', string $aria = '' ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="vx-inline-form">'
			. '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">'
			. wp_nonce_field( $action, '_wpnonce', true, false )
			. '<button type="submit" class="' . esc_attr( $css ) . '"' . ( '' !== $confirm ? ' data-vx-confirm="' . esc_attr( $confirm ) . '"' : '' ) . ( '' !== $aria ? ' aria-label="' . esc_attr( $aria ) . '"' : '' ) . '>' . esc_html( $label ) . '</button></form>';
	}

	private function post_form( string $action, string $label, string $css = 'button', string $confirm = '' ): void {
		echo $this->form_html( $action, $label, $css, $confirm ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in form_html().
	}

	/**
	 * Огляд.
	 *
	 * @param string $flash Flash notice HTML.
	 */
	private function tab_overview( string $flash ): void {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui helpers / form_html() / row builders return HTML escaped at build time.
		$breaker    = $this->partner->client()->breaker();
		$bs         = $breaker->state();
		$configured = $this->partner->is_configured();
		$info       = $configured ? $this->connection() : null;
		$counters   = Counters::get();
		$stats      = get_option( ProtovarCli::STATS_OPTION, [] );
		$stats      = is_array( $stats ) ? $stats : [];
		$btn        = 'vx-btn vx-btn--secondary vx-btn--sm';

		if ( ! $configured ) {
			$status = Ui::badge( __( 'Не підключено', 'vextra-core' ), 'warning' );
		} elseif ( is_wp_error( $info ) ) {
			$status = Ui::badge( __( 'Помилка з\'єднання', 'vextra-core' ), 'danger', '✕' );
		} else {
			$status = Ui::badge( __( 'Підключено', 'vextra-core' ), 'success' );
		}
		echo Ui::header(
			'Protovar — ' . __( 'огляд', 'vextra-core' ),
			__( 'Стан інтеграції з партнером Protovar: чи працює з\'єднання, коли востаннє оновлювався каталог і чи є замовлення, що потребують вашої уваги. Налаштування — у вкладках вище.', 'vextra-core' ),
			$status
		) . $flash;

		$widgets = [];

		// 1. Connection + breaker.
		if ( ! $configured ) {
			$val = Ui::badge( __( 'Не підключено', 'vextra-core' ), 'neutral' );
			$sub = __( 'Задайте ключ API і фіди в wp-config.php (VX_PROTOVAR_*).', 'vextra-core' );
		} elseif ( is_wp_error( $info ) ) {
			$val = Ui::badge( __( 'Помилка', 'vextra-core' ), 'danger', '✕' );
			$sub = (string) Redactor::clean( $info->get_error_message() );
		} else {
			$active = 'active' === strtolower( $info['status'] );
			$val    = Ui::badge( $active ? __( 'Активний', 'vextra-core' ) : $info['status'], $active ? 'success' : 'info' );
			$sub    = __( 'Партнер:', 'vextra-core' ) . ' ' . $info['name'];
		}
		if ( $breaker->is_open() ) {
			/* translators: %s: time */
			$bt = Ui::badge( sprintf( __( 'Призупинено до %s', 'vextra-core' ), wp_date( 'H:i', (int) $bs['open_until'] ) ), 'danger' );
		} elseif ( $breaker->needs_attention() ) {
			$bt = Ui::badge( __( 'Очікує пробного виклику', 'vextra-core' ), 'warning' );
		} else {
			$bt = Ui::badge( __( 'Працює', 'vextra-core' ), 'success' );
		}
		$act = '<div class="vx-stat__sub">' . esc_html__( 'Захист від збоїв API', 'vextra-core' ) . ' '
			. Ui::tooltip( __( 'Захист від збоїв API', 'vextra-core' ), __( 'Circuit breaker: після 5 помилок поспіль виклики до Protovar тимчасово призупиняються, щоб не перевантажувати API. Після паузи робиться пробний виклик; «Скинути» знімає паузу вручну.', 'vextra-core' ) )
			. '<br>' . $bt . ' ' . esc_html( sprintf( 'збоїв %d/%d', (int) $bs['fails'], Breaker::THRESHOLD ) ) . '</div><div class="vx-row">';
		if ( $configured ) {
			$act .= $this->form_html( 'vextra_pv_check', 'Перевірити з\'єднання', $btn );
		}
		if ( $breaker->needs_attention() || (int) $bs['fails'] > 0 ) {
			$act .= $this->form_html( 'vextra_pv_reset_breaker', 'Скинути збої', $btn . ' vx-btn--danger', '', 'Скинути лічильник збоїв (circuit breaker)' );
		}
		$act      .= '</div>';
		$widgets[] = Ui::stat( __( 'З\'єднання', 'vextra-core' ), __( 'Перевірка ключа API на стороні Protovar. Показує статус акаунта партнера.', 'vextra-core' ), $val, $sub, $act );

		// 2. Balance.
		$bal_labels = [
			'pending' => 'очікує',
			'deposit' => 'депозит',
			'earned'  => 'зароблено',
		];
		if ( is_array( $info ) && isset( $info['balance']['available'] ) ) {
			$val  = esc_html( $info['balance']['available'] ) . ' <span class="vx-stat__sub">' . esc_html__( 'доступно', 'vextra-core' ) . '</span>';
			$part = [];
			foreach ( $bal_labels as $k => $l ) {
				if ( isset( $info['balance'][ $k ] ) ) {
					$part[] = $l . ' ' . $info['balance'][ $k ];
				}
			}
			$sub = implode( ' · ', $part );
		} else {
			$val = '—';
			$sub = __( 'Дані з\'являться після підключення.', 'vextra-core' );
		}
		$widgets[] = Ui::stat( __( 'Баланс', 'vextra-core' ), __( 'Суми з акаунта партнера: доступно, очікує, депозит, зароблено. Валюта — як повертає API.', 'vextra-core' ), $val, $sub );

		// 3. Orders needing attention (existing OrdersTab query).
		$att       = function_exists( 'wc_get_orders' ) ? (int) ( new OrdersTab() )->query( 'attention', 1, 1 )->total : 0;
		$val       = esc_html( (string) $att ) . ' ' . ( $att > 0 ? Ui::badge( __( 'Потребує уваги', 'vextra-core' ), 'danger' ) : Ui::badge( __( 'Усе гаразд', 'vextra-core' ), 'neutral', '✓' ) );
		$sub       = $att > 0 ? __( 'Ці замовлення не передано партнеру — потрібна ваша дія.', 'vextra-core' ) : __( 'Немає замовлень, що чекають на дію.', 'vextra-core' );
		$act       = '<a class="vx-link" href="' . esc_url( add_query_arg( 'view', 'attention', $this->tab_url( 'orders' ) ) ) . '">' . esc_html__( 'Відкрити замовлення', 'vextra-core' ) . '</a>';
		$widgets[] = Ui::stat( __( 'Замовлення «Потребує уваги»', 'vextra-core' ), __( 'Замовлення, які не вдалося передати партнеру автоматично: помилка перевірки, недостатньо даних, збій API. Нічого не відправлено — потрібна ваша дія.', 'vextra-core' ), $val, $sub, $act );

		// 4. Sync.
		$si = $this->sync_info();
		if ( null !== $si['last'] ) {
			$val = esc_html( wp_date( 'd.m H:i', $si['last'] ) ) . ' ' . ( $si['ok'] ? Ui::badge( 'ОК', 'success' ) : Ui::badge( __( 'Помилка', 'vextra-core' ), 'danger', '✕' ) );
		} else {
			$val = Ui::badge( __( 'Ще не було', 'vextra-core' ), 'neutral' );
		}
		$sub       = __( 'наступна:', 'vextra-core' ) . ' ' . ( is_int( $si['next'] ) && $si['next'] > 0 ? wp_date( 'd.m H:i', $si['next'] ) : ( true === $si['next'] ? __( 'виконується', 'vextra-core' ) : '—' ) );
		$act       = Sync::locked()
			? '<button type="button" class="' . esc_attr( $btn ) . '" disabled>' . esc_html__( 'Триває запуск…', 'vextra-core' ) . '</button>'
			: $this->form_html( 'vextra_pv_sync_now', 'Оновити зараз', $btn );
		$widgets[] = Ui::stat( __( 'Синхронізація каталогу', 'vextra-core' ), __( 'Коли востаннє оновлювалися ціни та наявність з фіду партнера і коли заплановано наступний запуск (Action Scheduler).', 'vextra-core' ), $val, $sub, $act );

		// 5. Products.
		$sub = __( 'імпортовано (UA)', 'vextra-core' );
		if ( isset( $stats['offers_ua'], $stats['available'] ) && is_numeric( $stats['offers_ua'] ) && is_numeric( $stats['available'] ) ) {
			$sub .= ' · ' . sprintf( 'у фіді %s, з них в наявності %s', number_format_i18n( (int) $stats['offers_ua'] ), number_format_i18n( (int) $stats['available'] ) );
		}
		$widgets[] = Ui::stat( __( 'Товари', 'vextra-core' ), __( 'Скільки товарів партнера імпортовано у ваш магазин (UA) і скільки їх у фіді.', 'vextra-core' ), esc_html( number_format_i18n( $counters['imported'] ) ), $sub );

		// 6. Order mode.
		$mode_labels = [
			'off'     => 'Вимкнено: нічого не передається',
			'dry_run' => 'Тестовий режим: лише перевірка, реальних замовлень немає',
			'live'    => 'Live: реальні замовлення',
		];
		$mode        = Mode::get();
		if ( ! Mode::constant_on() ) {
			$badge  = Ui::badge( __( 'Live заблоковано', 'vextra-core' ), 'warning' );
			$reason = __( 'Не задано VX_PROTOVAR_LIVE_ORDERS у wp-config.php.', 'vextra-core' );
		} elseif ( ! Mode::confirmed() ) {
			$badge  = Ui::badge( __( 'Live заблоковано', 'vextra-core' ), 'warning' );
			$reason = __( 'Немає підтвердження адміністратора.', 'vextra-core' );
		} else {
			$badge  = 'live' === $mode ? Ui::badge( __( 'Live увімкнено', 'vextra-core' ), 'danger' ) : Ui::badge( __( 'Live дозволено', 'vextra-core' ), 'info' );
			$reason = '';
		}
		$act       = '<a class="vx-link" href="' . esc_url( $this->tab_url( 'orders' ) ) . '">' . esc_html__( 'Змінити режим', 'vextra-core' ) . '</a>';
		$widgets[] = Ui::stat(
			__( 'Режим замовлень', 'vextra-core' ),
			__( 'off — нічого не передається; dry_run — лише перевірка в Protovar; live — реальні замовлення.', 'vextra-core' ),
			'<code class="vx-code">' . esc_html( $mode ) . '</code> ' . $badge,
			trim( ( $mode_labels[ $mode ] ?? '' ) . '. ' . $reason ),
			$act
		);

		echo '<div class="vx-grid vx-grid--stats">' . implode( '', $widgets ) . '</div>';

		// First setup.
		$cat_ok = false;
		foreach ( CategoryMap::all() as $row ) {
			if ( ! empty( $row['import'] ) ) {
				$cat_ok = true;
				break;
			}
		}
		$keys_ok  = '' !== Protovar::setting( 'API_KEY' ) && '' !== Protovar::setting( 'FEED_URL' ) && '' !== Protovar::setting( 'FEED_URL_RU' );
		$rules_ok = is_array( get_option( Rules::OPTION, null ) );
		$imp_ok   = $counters['imported'] > 0;
		$steps    = [
			[
				'title'      => 'Ключі та фіди',
				'text'       => $keys_ok ? 'Ключ API, фід UA і фід RU підключено' : 'Задайте VX_PROTOVAR_* у wp-config.php',
				'done'       => $keys_ok,
				'link'       => '#vx-pv-config',
				'link_label' => $keys_ok ? 'Перевірити' : 'Як налаштувати',
			],
			[
				'title'      => 'Категорії',
				'text'       => $cat_ok ? 'Категорії партнера зіставлено з магазином' : 'Зіставте категорії партнера з категоріями магазину',
				'done'       => $cat_ok,
				'link'       => $this->tab_url( 'categories' ),
				'link_label' => $cat_ok ? 'Змінити' : 'Зіставити',
			],
			[
				'title'      => 'Націнка',
				'text'       => $rules_ok ? sprintf( 'Діапазони націнки збережено (%d)', count( Rules::load()->tiers() ) ) : 'Збережіть діапазони — без цього ціни не розраховуються',
				'done'       => $rules_ok,
				'link'       => $this->tab_url( 'pricing' ),
				'link_label' => $rules_ok ? 'Змінити' : 'Налаштувати',
			],
			[
				'title'      => 'Перший імпорт',
				'text'       => $imp_ok ? sprintf( '%s товарів імпортовано', number_format_i18n( $counters['imported'] ) ) : ( $keys_ok && $cat_ok && $rules_ok ? 'Запустіть імпорт на вкладці «Товари»' : 'Стане доступним після кроків 1–3' ),
				'done'       => $imp_ok,
				'link'       => $this->tab_url( 'products' ),
				'link_label' => $imp_ok ? 'Переглянути' : 'Імпортувати',
			],
		];
		$all_done = $keys_ok && $cat_ok && $rules_ok && $imp_ok;
		if ( $all_done ) {
			echo Ui::card(
				__( 'Перше налаштування', 'vextra-core' ),
				Ui::badge( __( 'Налаштування завершено', 'vextra-core' ), 'success' ) . '<div id="vx-pv-steps" hidden>' . Ui::steps( $steps ) . '</div>',
				__( 'Чотири кроки до першого імпорту. Усі виконані — блок згорнуто.', 'vextra-core' ),
				'<button type="button" class="vx-btn vx-btn--ghost vx-btn--sm" data-vx-toggle="vx-pv-steps" aria-expanded="false" aria-controls="vx-pv-steps" data-vx-label-open="Сховати кроки" data-vx-label-closed="Показати кроки">Показати кроки</button>'
			);
		} else {
			echo Ui::card( __( 'Перше налаштування', 'vextra-core' ), Ui::steps( $steps ), __( 'Чотири кроки до першого імпорту. Поточний крок виділено.', 'vextra-core' ) );
		}

		// Configuration + feed.
		$rows = [];
		foreach ( [
			'API_KEY'     => [ 'Ключ API', 'Задається в wp-config.php. Значення ніколи не показується в адмінці.' ],
			'FEED_URL'    => [ 'Фід UA', '' ],
			'FEED_URL_RU' => [ 'Фід RU', '' ],
		] as $name => $def ) {
			$set    = '' !== Protovar::setting( $name );
			$rows[] = [ $def[0], $set ? Ui::badge( 'підключено', 'success' ) : Ui::badge( 'не задано', 'neutral' ), $def[1] ];
		}
		$conf = Ui::card(
			__( 'Конфігурація', 'vextra-core' ),
			Ui::dl( $rows ) . Ui::field_hint( __( 'Значення ключів і адрес фідів не показуються. Змінюються в wp-config.php.', 'vextra-core' ) ),
			__( 'Секрети зберігаються у wp-config.php (VX_PROTOVAR_*), не в базі даних.', 'vextra-core' )
		);
		if ( isset( $stats['at'] ) ) {
			$frows = [ [ 'Оновлено', esc_html( wp_date( 'Y-m-d H:i', (int) $stats['at'] ) ) ] ];
			foreach ( [
				'offers_ua'        => [ 'Товарів UA', '' ],
				'offers_ru'        => [ 'Товарів RU', '' ],
				'available'        => [ 'В наявності', '' ],
				'categories_total' => [ 'Категорій', '' ],
				'without_price'    => [ 'Без ціни', 'Позиції фіду без ціни не імпортуються.' ],
			] as $k => $def ) {
				if ( isset( $stats[ $k ] ) && is_scalar( $stats[ $k ] ) ) {
					$frows[] = [ $def[0], esc_html( is_numeric( $stats[ $k ] ) ? number_format_i18n( (int) $stats[ $k ] ) : (string) $stats[ $k ] ), $def[1] ];
				}
			}
			$fbody = Ui::dl( $frows );
		} else {
			$fbody = Ui::empty_state( __( 'Статистики фіду ще немає', 'vextra-core' ), __( 'Запустіть команду нижче — після цього тут з\'являться кількість товарів, наявність і категорії.', 'vextra-core' ) );
		}
		$feed = Ui::card( __( 'Фід партнера', 'vextra-core' ), $fbody . '<p class="vx-hint">' . esc_html__( 'Оновити статистику:', 'vextra-core' ) . ' <code class="vx-code">wp vextra protovar feed-stats</code></p>' );
		echo '<div class="vx-grid vx-grid--2"><div id="vx-pv-config">' . $conf . '</div>' . $feed . '</div>';
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Last / next sync (stats option + Action Scheduler).
	 *
	 * @return array{last:?int,ok:bool,next:int|bool}
	 */
	private function sync_info(): array {
		$stats = get_option( Sync::STATS, [] );
		$last  = is_array( $stats ) && isset( $stats['last'] ) && is_array( $stats['last'] ) ? $stats['last'] : [];
		$next  = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( Sync::HOOK, [], Sync::GROUP ) : false;
		return [
			'last' => isset( $last['finished'] ) ? (int) $last['finished'] : null,
			'ok'   => 'ok' === ( $last['status'] ?? '' ),
			'next' => is_int( $next ) || true === $next ? $next : false,
		];
	}

	private function tab_categories(): void {
		$this->partner_categories(); // Seeds the stored feed categories on the very first visit.
		( new CategoriesTab() )->render( $this->tab_url( 'categories' ), $this->draft_errors() );
	}

	/**
	 * One-shot per-row errors of the last failed save.
	 *
	 * @return array<string,string>
	 */
	private function draft_errors(): array {
		$errors = get_transient( $this->draft_key() . '_map' );
		delete_transient( $this->draft_key() . '_map' );
		return is_array( $errors ) ? array_map( 'strval', $errors ) : [];
	}

	private function tab_products(): void {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui helpers and local builders return escaped HTML.
		$c      = Counters::get();
		$stats  = get_option( Sync::STATS, [] );
		$last   = is_array( $stats ) && isset( $stats['last'] ) && is_array( $stats['last'] ) ? $stats['last'] : [];
		$locked = Sync::locked();
		$si     = $this->sync_info();
		$n      = static fn( int $v ): string => esc_html( number_format_i18n( $v ) );

		$catalog = Ui::dl(
			[
				[ 'Імпортовано (UA)', $n( $c['imported'] ) ],
				[ 'Опубліковано', $n( $c['published'] ) ],
				[ 'Немає в наявності', $n( $c['outofstock'] ) ],
				[ 'Чернетки', $n( $c['drafts'] ) ],
				[ 'Короткий опис (< 150 символів)', $n( $c['thin'] ), 'Товари, у яких опис з фіду коротший за 150 символів: їх варто доповнити вручну.' ],
				[ 'Зникли з фіду', $n( $c['missing'] ), 'Товар зник із фіду партнера: його позначено «немає в наявності», але не видалено.' ],
				[ 'Зникли > 90 днів', $n( $c['missing_90'] ) ],
			]
		);

		$run = Ui::dl(
			[
				[ 'Остання синхронізація/імпорт', null !== $si['last'] ? esc_html( wp_date( 'd.m.Y H:i', $si['last'] ) ) . ' ' . ( $si['ok'] ? Ui::badge( 'ОК', 'success' ) : Ui::badge( 'помилка', 'danger', '✕' ) ) : '—' ],
				[ 'Наступна', esc_html( is_int( $si['next'] ) && $si['next'] > 0 ? wp_date( 'd.m.Y H:i', $si['next'] ) : ( true === $si['next'] ? 'виконується' : '—' ) ) ],
				[ 'Оновлено (остання синхронізація)', $n( (int) ( $last['updated'] ?? 0 ) ) ],
				[ 'Помилки (останній запуск)', $n( (int) ( $last['error'] ?? 0 ) ) ],
			]
		);
		if ( isset( $last['message'] ) && '' !== $last['message'] ) {
			$run .= Ui::notice( 'error', (string) $last['message'] );
		}
		if ( $locked ) {
			$run .= '<div class="vx-row"><button type="button" class="vx-btn vx-btn--primary" disabled>' . esc_html__( 'Імпортувати', 'vextra-core' ) . '</button><button type="button" class="vx-btn vx-btn--secondary" disabled>' . esc_html__( 'Оновити зараз', 'vextra-core' ) . '</button><span class="vx-hint">' . esc_html__( 'Триває запуск…', 'vextra-core' ) . '</span></div>';
		} else {
			$run .= '<div class="vx-row">' . $this->form_html( 'vextra_pv_import', 'Імпортувати', 'vx-btn vx-btn--primary', 'Запустити імпорт зіставлених категорій? Перед записом буде зроблено резервну копію БД.' )
				. $this->form_html( 'vextra_pv_sync_now', 'Оновити зараз', 'vx-btn vx-btn--secondary' ) . '</div>';
		}
		$g     = Counters::groups();
		$group = Ui::dl(
			[
				[ 'Товари з варіаціями', $n( $g['parents'] ), 'Чисті групи пропозицій (той самий товар у кількох кольорах / розмірах), об\'єднані в один товар.' ],
				[ 'Варіації', $n( $g['variations'] ) ],
				[ 'Об\'єднані товари (чернетки, 301)', $n( $g['merged'] ), 'Колишні окремі товари групи: чернетки, їхні адреси переспрямовано на товар з варіаціями. Не видаляються.' ],
				[ 'Сумнівні групи', '<a class="vx-link" href="' . esc_url( $this->tab_url( 'groups' ) ) . '">' . $n( $g['doubtful'] ) . '</a>' ],
				[ 'Ігноровані групи', $n( $g['ignored'] ) ],
				[ __( 'Дублікати (чернетки, 301)', 'vextra-core' ), '<a class="vx-link" href="' . esc_url( $this->tab_url( 'duplicates' ) ) . '">' . $n( $c['duplicates'] ) . '</a>', __( 'Той самий товар під іншим номером партнера: чернетка з 301 на обраний товар. Синхронізація оновлює ціну й наявність, але ніколи не публікує.', 'vextra-core' ) ],
			]
		);
		echo '<div class="vx-grid vx-grid--2">' . Ui::card( __( 'Каталог', 'vextra-core' ), $catalog ) . Ui::card( __( 'Синхронізація та імпорт', 'vextra-core' ), $run, __( 'Імпорт додає товари зіставлених категорій; «Оновити зараз» оновлює ціни й наявність. Обидві дії виконуються в черзі.', 'vextra-core' ) ) . '</div>';
		echo $this->pace_card( $n ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped helpers.
		echo Ui::card( __( 'Групування (варіації)', 'vextra-core' ), $group ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped helpers.

		$errs = EventLog::query( [ 'level' => 'error' ], 1, 10 );
		if ( array() === $errs['rows'] ) {
			$eb = Ui::empty_state( __( 'Помилок немає', 'vextra-core' ), __( 'Останні помилки імпорту та синхронізації з\'являться тут.', 'vextra-core' ) );
		} else {
			$t = '<table class="vx-table"><thead><tr><th scope="col">' . esc_html__( 'Час', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Тип', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Повідомлення', 'vextra-core' ) . '</th></tr></thead><tbody>';
			foreach ( $errs['rows'] as $row ) {
				$type = (string) $row['type'];
				$url  = add_query_arg(
					[
						'level' => 'error',
						'type'  => $type,
					],
					$this->tab_url( 'log' )
				);
				$t   .= '<tr><td class="vx-mono">' . esc_html( wp_date( 'd.m.Y H:i', (int) strtotime( (string) $row['created_at'] . ' UTC' ) ) ) . '</td><td><a class="vx-link" href="' . esc_url( $url ) . '">' . esc_html( Ui::type_label( $type ) ) . '</a></td><td class="vx-msg">' . esc_html( (string) Redactor::clean( (string) $row['message'] ) ) . '</td></tr>';
			}
			$eb = Ui::tablewrap( __( 'Останні помилки', 'vextra-core' ), $t . '</tbody></table>' );
		}
		$eb .= '<p><a class="vx-link" href="' . esc_url( add_query_arg( 'level', 'error', $this->tab_url( 'log' ) ) ) . '">' . esc_html__( 'Усі помилки в журналі', 'vextra-core' ) . '</a></p>';
		echo Ui::card( __( 'Останні помилки', 'vextra-core' ), $eb );
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Card «Публікація нових товарів» (TASK-082): SQL day count vs cap, queue snapshot of the last real run (the admin never reads the
	 * feed), estimated days, read-only chunk, cap form. Queries: one COUNT + the snapshot option (the cap option is autoloaded).
	 *
	 * @param callable $n Number formatter (escaped).
	 */
	private function pace_card( callable $n ): string {
		$cap    = NewQueue::cap();
		$stored = NewQueue::stored_cap();
		$chunk  = NewQueue::chunk();
		$made   = NewQueue::created_today();
		$snap   = NewQueue::snapshot();
		$queued = null === $snap ? 0 : $snap['queued_offers'];
		$days   = NewQueue::days( $queued, $cap );
		/* translators: %s: date and time of the last run */
		$qlabel = null === $snap ? __( 'У черзі', 'vextra-core' ) : sprintf( __( 'У черзі (станом на %s)', 'vextra-core' ), wp_date( 'd.m.Y H:i', $snap['at'] ) );
		$dl     = Ui::dl(
			[
				[ __( 'Створено сьогодні', 'vextra-core' ), $n( $made ) . ' / ' . $n( $cap ), __( 'Нові пропозиції партнера (товар або варіація разом з RU-копією), створені сьогодні за часом сайту.', 'vextra-core' ) ],
				[ $qlabel, null === $snap ? '—' : $n( $queued ), __( 'Нові пропозиції, що чекають на створення після останнього запуску імпорту або синхронізації.', 'vextra-core' ) ],
				[ __( 'Орієнтовно днів', 'vextra-core' ), null === $days ? '—' : $n( $days ) ],
				[ __( 'Ліміт за запуск', 'vextra-core' ), $n( $chunk ), __( 'Скільки нових товарів створює один запуск. Змінюється лише в коді (фільтр).', 'vextra-core' ) ],
			]
		);
		if ( 0 === $cap ) {
			$dl = Ui::notice( 'warning', __( 'Створення нових товарів призупинено (ліміт на добу 0). Ціни й наявність оновлюються як завжди.', 'vextra-core' ) ) . $dl;
		}
		$form = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="vx-form vx-form--col">'
			. '<input type="hidden" name="action" value="vextra_pv_save_cap">' . wp_nonce_field( 'vextra_pv_save_cap', '_wpnonce', true, false )
			. '<div class="vx-field"><label class="vx-label" for="vx-pv-cap">' . esc_html__( 'Ліміт на добу', 'vextra-core' ) . '</label>'
			. '<input class="vx-input vx-input--sm" type="number" id="vx-pv-cap" name="cap" min="0" max="' . esc_attr( (string) NewQueue::MAX_CAP ) . '" step="1" inputmode="numeric" required value="' . esc_attr( (string) $stored ) . '" aria-describedby="vx-pv-cap-hint"></div>'
			/* translators: %d: maximum daily cap */
			. '<p class="vx-hint" id="vx-pv-cap-hint">' . esc_html( sprintf( __( 'Від 0 до %d нових пропозицій на добу; 0 — призупинити створення нових товарів. Значення може змінити фільтр у коді.', 'vextra-core' ), NewQueue::MAX_CAP ) ) . '</p>'
			/* translators: %d: effective daily cap */
			. ( $cap !== $stored ? Ui::field_hint( sprintf( __( 'Зараз діє %d (змінено фільтром).', 'vextra-core' ), $cap ) ) : '' )
			. '<div><button type="submit" class="vx-btn vx-btn--primary">' . esc_html__( 'Зберегти', 'vextra-core' ) . '</button></div></form>';
		/* translators: %d: new products per run */
		$tip = sprintf( __( 'Нові товари партнера з\'являються поступово: не більше ліміту на добу і %d за один запуск. Оновлення вже створених товарів не обмежуються.', 'vextra-core' ), $chunk );
		return Ui::card( __( 'Публікація нових товарів', 'vextra-core' ), '<div class="vx-cols">' . $dl . $form . '</div>', $tip );
	}

	/**
	 * Name / status / balance. One API round (me + balance) per 60 s; only successes are cached.
	 *
	 * @return array{name:string,status:string,balance:array<string,string>}|\WP_Error
	 */
	private function connection(): array|\WP_Error {
		$cached = get_transient( self::OVERVIEW );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$me = $this->partner->ping();
		if ( is_wp_error( $me ) ) {
			return $me;
		}
		$balance = [];
		$bal     = $this->partner->client()->balance();
		if ( ! is_wp_error( $bal ) ) {
			foreach ( [ 'available', 'pending', 'deposit', 'earned' ] as $k ) {
				if ( isset( $bal[ $k ] ) && is_scalar( $bal[ $k ] ) ) {
					$balance[ $k ] = (string) $bal[ $k ];
				}
			}
		}
		$out = [
			'name'    => $me['name'],
			'status'  => $me['status'],
			'balance' => $balance,
		];
		set_transient( self::OVERVIEW, $out, 60 );
		return $out;
	}

	/**
	 * UA product_cat terms as `id => path label` (translations excluded): one implementation in CategoryMapper.
	 *
	 * @return array<int,string>
	 */
	private function category_options(): array {
		return CategoryMapper::term_labels();
	}

	/**
	 * Націнка.
	 *
	 * @param string $flash Flash notice HTML.
	 */
	private function tab_pricing( string $flash ): void {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Ui helpers / form_html() / row builders return HTML escaped at build time.
		$draft  = get_transient( $this->draft_key() );
		$errors = [];
		if ( is_array( $draft ) && isset( $draft['payload'], $draft['errors'] ) ) {
			$errors = (array) $draft['errors'];
			$tiers  = (array) ( $draft['payload']['tiers'] ?? [] );
			$cats   = (array) ( $draft['payload']['categories'] ?? [] );
			delete_transient( $this->draft_key() );
			$rules = null;
		} else {
			$rules = Rules::load();
			$tiers = [];
			foreach ( $rules->tiers() as $t ) {
				$tiers[] = [
					'from'  => $this->fmt( $t['from'] ),
					'to'    => null === $t['to'] ? '' : $this->fmt( $t['to'] ),
					'type'  => $t['type'],
					'value' => $this->fmt( $t['value'] ),
				];
			}
			$cats = [];
			foreach ( $rules->categories() as $id => $o ) {
				$cats[] = [
					'term'  => (string) $id,
					'type'  => $o['type'],
					'value' => $this->fmt( $o['value'] ),
				];
			}
		}
		$options = $this->category_options();

		echo Ui::header(
			__( 'Націнка', 'vextra-core' ),
			__( 'Правила, за якими до дроп-ціни партнера додається ваша націнка: з вирівнюванням на межах діапазонів, мінімум дроп + 1 ₴, округлення вгору до …9.', 'vextra-core' ),
			Ui::badge( sprintf( '%d діапазонів', count( $tiers ) ), 'info' )
		) . $flash;

		// Tier table.
		$th_tip = static fn( string $l, string $t ): string => esc_html( $l ) . ' ' . Ui::tooltip( $l, $t );
		$body   = '';
		if ( isset( $errors['tiers'] ) ) {
			$body .= '<p class="vx-error">' . esc_html( (string) $errors['tiers'] ) . '</p>';
		}
		$body .= '<div class="vx-tablewrap" tabindex="0" role="region" aria-label="' . esc_attr__( 'Діапазони націнки', 'vextra-core' ) . '"><table class="vx-table vx-table--form vx-table--tiers"><thead><tr><th scope="col">№</th>'
			. '<th scope="col">' . $th_tip( 'Від, ₴', 'Початок діапазону дроп-ціни. Дорівнює «До» попереднього діапазону, змінювати не потрібно.' ) . '</th>'
			. '<th scope="col">' . $th_tip( 'До, ₴', 'Верхня межа дроп-ціни (не включно). Останній діапазон — без межі.' ) . '</th>'
			. '<th scope="col">' . $th_tip( 'Тип', '₴ — фіксована сума до дроп-ціни; % — відсоток від дроп-ціни.' ) . '</th>'
			. '<th scope="col">' . $th_tip( 'Значення', 'Скільки додати: сума в гривнях або відсоток залежно від типу.' ) . '</th>'
			. '<th scope="col"><span class="vx-sr">' . esc_html__( 'Дії', 'vextra-core' ) . '</span></th></tr></thead>'
			. '<tbody id="vx-pv-tiers" class="vx-tbl-rows" data-next="' . esc_attr( (string) count( $tiers ) ) . '">';
		foreach ( array_values( $tiers ) as $i => $row ) {
			$body .= $this->tier_row( $i, (array) $row, $errors );
		}
		$body     .= '</tbody></table></div><p class="vx-row"><button type="button" class="vx-btn vx-btn--secondary vx-btn--sm" id="vx-pv-add-tier">' . esc_html__( '+ Діапазон', 'vextra-core' ) . '</button>'
			. '<span class="vx-hint">' . esc_html( sprintf( 'Максимум %d діапазонів.', Rules::MAX_TIERS ) ) . '</span></p>';
		$tier_card = Ui::card( __( 'Діапазони націнки', 'vextra-core' ), $body, __( 'Діапазони йдуть без розривів: «Від» береться з попереднього «До».', 'vextra-core' ) );

		// Category rules.
		$has  = array() !== $cats;
		$body = '<div id="vx-pv-cats-wrap"' . ( $has ? '' : ' hidden' ) . '><div class="vx-tablewrap" tabindex="0" role="region" aria-label="' . esc_attr__( 'Націнка за категорією', 'vextra-core' ) . '"><table class="vx-table vx-table--form vx-table--cats"><thead><tr>'
			. '<th scope="col">' . esc_html__( 'Категорія', 'vextra-core' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Тип', 'vextra-core' ) . '</th>'
			. '<th scope="col">' . esc_html__( 'Значення', 'vextra-core' ) . '</th>'
			. '<th scope="col"><span class="vx-sr">' . esc_html__( 'Дії', 'vextra-core' ) . '</span></th></tr></thead>'
			. '<tbody id="vx-pv-cats" class="vx-tbl-rows" data-next="' . esc_attr( (string) count( $cats ) ) . '">';
		foreach ( array_values( $cats ) as $i => $row ) {
			$body .= $this->cat_row( $i, (array) $row, $errors, $options );
		}
		$body    .= '</tbody></table></div></div>'
			. Ui::empty_state( __( 'Окремих правил для категорій немає', 'vextra-core' ), __( 'Правило категорії перекриває діапазони для всіх товарів цієї категорії та її підкатегорій.', 'vextra-core' ), '', 'vx-pv-cats-empty', $has )
			. '<p class="vx-row"><button type="button" class="vx-btn vx-btn--secondary vx-btn--sm" id="vx-pv-add-cat">' . esc_html__( '+ Категорія', 'vextra-core' ) . '</button></p>';
		$cat_card = Ui::card( __( 'Націнка за категорією', 'vextra-core' ), $body, __( 'Пріоритет: правило товару → правило категорії → діапазони.', 'vextra-core' ) );

		// Calculator.
		$calc = '<div class="vx-field"><label class="vx-label" for="vx-pv-drop">' . esc_html__( 'Дроп-ціна, ₴', 'vextra-core' ) . '</label><input class="vx-input" type="number" min="0.01" step="0.01" id="vx-pv-drop" value="300" inputmode="decimal"></div>'
			. '<div class="vx-field"><span class="vx-label"><label for="vx-pv-term">' . esc_html__( 'Категорія (необов\'язково)', 'vextra-core' ) . '</label>' . Ui::tooltip( __( 'Категорія', 'vextra-core' ), __( 'Підставте категорію, щоб побачити ціну з урахуванням її правила.', 'vextra-core' ) ) . '</span><select class="vx-input" id="vx-pv-term"><option value="">—</option>';
		foreach ( $options as $id => $label ) {
			$calc .= '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $label ) . '</option>';
		}
		$calc .= '</select></div><div class="vx-result" id="vx-pv-result" aria-live="polite"><div class="vx-result__eq"><span data-r="eq"></span></div><div class="vx-result__price" data-r="price"></div><div class="vx-result__meta" data-r="meta"></div></div>';

		echo '<div class="vx-grid vx-grid--split">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="vx-pv-rules" class="vx-stack">';
		echo '<input type="hidden" name="action" value="vextra_pv_save_rules">';
		wp_nonce_field( 'vextra_pv_save_rules' );
		echo $tier_card . $cat_card . '</form>';
		echo '<aside class="vx-stack vx-sticky" aria-label="' . esc_attr__( 'Перегляд ціни', 'vextra-core' ) . '">' . Ui::card( __( 'Перегляд ціни', 'vextra-core' ), $calc, __( 'Розрахунок робить той самий рушій, що й для товарів, за поточними (ще не збереженими) значеннями форми.', 'vextra-core' ) ) . '</aside></div>';

		// Templates for the JS row builder.
		echo '<template id="vx-pv-tier-tpl">' . $this->tier_row(
			'__i__',
			[
				'from'  => '',
				'to'    => '',
				'type'  => 'percent',
				'value' => '',
			],
			[]
		) . '</template><template id="vx-pv-cat-tpl">' . $this->cat_row(
			'__i__',
			[
				'term'  => '',
				'type'  => 'percent',
				'value' => '',
			],
			[],
			$options
		) . '</template>';

		// Control prices (current saved rules or the draft shown above).
		$vec  = '<div class="vx-tablewrap" tabindex="0" role="region" aria-label="' . esc_attr__( 'Контрольні ціни', 'vextra-core' ) . '"><table class="vx-table" id="vx-pv-vectors"><thead><tr><th scope="col">' . esc_html__( 'Дроп, ₴', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Ціна, ₴', 'vextra-core' ) . '</th><th scope="col">' . esc_html__( 'Націнка, ₴', 'vextra-core' ) . '</th></tr></thead><tbody>';
		$view = $rules ?? Rules::load();
		foreach ( PricingAjax::VECTORS as $d ) {
			$r = Engine::price( (float) $d, null, $view );
			if ( ! is_wp_error( $r ) ) {
				$vec .= '<tr><td>' . esc_html( (string) $d ) . '</td><td><strong>' . esc_html( (string) $r['price'] ) . '</strong></td><td>' . esc_html( (string) $r['markup'] ) . '</td></tr>';
			}
		}
		$vec .= '</tbody></table></div>';
		echo Ui::card( __( 'Контрольні ціни', 'vextra-core' ), $vec, __( 'Контрольні точки показують, що ціна не «стрибає» на межах діапазонів (вирівнювання).', 'vextra-core' ) );

		// Sticky action bar: save belongs to the rules form (form attribute), reset / reprice are their own POST forms.
		echo '<div class="vx-actionbar" role="group" aria-label="' . esc_attr__( 'Дії з правилами', 'vextra-core' ) . '">'
			. '<button type="submit" form="vx-pv-rules" class="vx-btn vx-btn--primary">' . esc_html__( 'Зберегти', 'vextra-core' ) . '</button>'
			. $this->form_html( 'vextra_pv_reset_rules', 'Повернути стандартні правила', 'vx-btn vx-btn--secondary', 'Повернути стандартні правила націнки?' )
			. $this->form_html( 'vextra_pv_reprice', 'Перерахувати ціни імпортованих товарів', 'vx-btn vx-btn--secondary', 'Перерахувати ціни всіх імпортованих товарів за поточними правилами? Перед записом буде зроблено резервну копію БД.' )
			. '<span class="vx-hint">' . esc_html__( 'Зберегти / скинути правила також запускає перерахунок.', 'vextra-core' ) . '</span></div>';
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	private function fmt( float $v ): string {
		return rtrim( rtrim( number_format( $v, 2, '.', '' ), '0' ), '.' );
	}

	/**
	 * Tier row (table row).
	 *
	 * @param int|string           $i      Row index (or the template placeholder).
	 * @param array<string,mixed>  $row    Values.
	 * @param array<string,string> $errors Field errors.
	 */
	private function tier_row( int|string $i, array $row, array $errors ): string {
		$k    = is_int( $i ) ? $i + 1 : 0;
		$n    = esc_attr( (string) $i );
		$type = (string) ( $row['type'] ?? 'percent' );
		$err  = static function ( string $f ) use ( $errors, $k ): string {
			return $k > 0 && isset( $errors[ "tiers.$k.$f" ] ) ? '<span class="vx-error">' . esc_html( $errors[ "tiers.$k.$f" ] ) . '</span>' : '';
		};
		$sel  = '<select class="vx-input" name="tiers[' . $n . '][type]" aria-label="' . esc_attr__( 'Тип', 'vextra-core' ) . '"><option value="fixed"' . selected( $type, 'fixed', false ) . '>' . esc_html__( '₴ (фіксовано)', 'vextra-core' ) . '</option><option value="percent"' . selected( $type, 'percent', false ) . '>%</option></select>';
		return '<tr class="vx-pv-row" data-row="tier"><td class="vx-rown">' . ( $k > 0 ? esc_html( (string) $k ) : '' ) . '</td>'
			. '<td><input type="number" step="0.01" min="0" class="vx-input vx-from" name="tiers[' . $n . '][from]" value="' . esc_attr( (string) ( $row['from'] ?? '' ) ) . '" aria-label="' . esc_attr__( 'Від', 'vextra-core' ) . '">' . $err( 'from' ) . '</td>'
			. '<td><input type="number" step="0.01" min="0" class="vx-input vx-to" name="tiers[' . $n . '][to]" value="' . esc_attr( (string) ( $row['to'] ?? '' ) ) . '" placeholder="∞" aria-label="' . esc_attr__( 'До', 'vextra-core' ) . '">' . $err( 'to' ) . '</td>'
			. '<td>' . $sel . $err( 'type' ) . '</td>'
			. '<td><input type="number" step="0.01" min="0" class="vx-input" name="tiers[' . $n . '][value]" value="' . esc_attr( (string) ( $row['value'] ?? '' ) ) . '" aria-label="' . esc_attr__( 'Значення', 'vextra-core' ) . '">' . $err( 'value' ) . '</td>'
			. '<td class="vx-td-act"><button type="button" class="vx-iconbtn vx-pv-remove" data-label="' . esc_attr__( 'Видалити діапазон', 'vextra-core' ) . '" aria-label="' . esc_attr( __( 'Видалити діапазон', 'vextra-core' ) . ( $k > 0 ? ' ' . $k : '' ) ) . '">✕</button></td></tr>';
	}

	/**
	 * Category-rule row (table row).
	 *
	 * @param int|string           $i       Row index (or the template placeholder).
	 * @param array<string,mixed>  $row     Values.
	 * @param array<string,string> $errors  Field errors.
	 * @param array<int,string>    $options Category options.
	 */
	private function cat_row( int|string $i, array $row, array $errors, array $options ): string {
		$term = (string) ( $row['term'] ?? '' );
		$type = (string) ( $row['type'] ?? 'percent' );
		$n    = esc_attr( (string) $i );
		$err  = static function ( string $f ) use ( $errors, $term ): string {
			return ctype_digit( $term ) && isset( $errors[ "categories.$term.$f" ] ) ? '<span class="vx-error">' . esc_html( $errors[ "categories.$term.$f" ] ) . '</span>' : '';
		};
		$out  = '<tr class="vx-pv-row" data-row="cat"><td><select class="vx-input" name="categories[' . $n . '][term]" aria-label="' . esc_attr__( 'Категорія', 'vextra-core' ) . '"><option value="">—</option>';
		foreach ( $options as $id => $label ) {
			$out .= '<option value="' . esc_attr( (string) $id ) . '"' . selected( $term, (string) $id, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$out .= '</select>' . $err( 'term' ) . '</td>'
			. '<td><select class="vx-input" name="categories[' . $n . '][type]" aria-label="' . esc_attr__( 'Тип', 'vextra-core' ) . '"><option value="fixed"' . selected( $type, 'fixed', false ) . '>' . esc_html__( '₴ (фіксовано)', 'vextra-core' ) . '</option><option value="percent"' . selected( $type, 'percent', false ) . '>%</option></select>' . $err( 'type' ) . '</td>'
			. '<td><input type="number" step="0.01" min="0" class="vx-input" name="categories[' . $n . '][value]" value="' . esc_attr( (string) ( $row['value'] ?? '' ) ) . '" aria-label="' . esc_attr__( 'Значення', 'vextra-core' ) . '">' . $err( 'value' ) . '</td>'
			. '<td class="vx-td-act"><button type="button" class="vx-iconbtn vx-pv-remove" aria-label="' . esc_attr__( 'Видалити правило категорії', 'vextra-core' ) . '">✕</button></td></tr>';
		return $out;
	}
}
