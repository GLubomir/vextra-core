<?php
/**
 * Admin "Vextra > Protovar" (ADR-009 section 10): tabs Огляд, Націнка, Журнал, Категорії (mapping, TASK-072), Товари (counters + import /
 * sync buttons, TASK-072) + placeholder Замовлення. UA only.
 *
 * Writes go through admin-post.php: capability first (403), then a distinct nonce per action (403), input sanitised, redirect with a
 * notice CODE (never reflected text). Output escaped late. Secrets are never printed: only "підключено ✓" / "не задано".
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Admin;

use Vextra\Core\Integrations\Partners\EventLog;
use Vextra\Core\Integrations\Partners\Protovar\Breaker;
use Vextra\Core\Integrations\Partners\Protovar\CategoryMap;
use Vextra\Core\Integrations\Partners\Protovar\Cli as ProtovarCli;
use Vextra\Core\Integrations\Partners\Protovar\Counters;
use Vextra\Core\Integrations\Partners\Protovar\Images;
use Vextra\Core\Integrations\Partners\Protovar\Mode;
use Vextra\Core\Integrations\Partners\Protovar\ProductBuilder;
use Vextra\Core\Integrations\Partners\Protovar\Protovar;
use Vextra\Core\Integrations\Partners\Protovar\Redactor;
use Vextra\Core\Integrations\Partners\Protovar\Reprice;
use Vextra\Core\Integrations\Partners\Protovar\Sync;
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
		'orders'     => 'Замовлення',
	];
	private const NOTICES  = [
		'checked'       => [ 'success', 'З\'єднання перевірено.' ],
		'breaker_reset' => [ 'success', 'Circuit breaker скинуто.' ],
		'rules_saved'   => [ 'success', 'Націнку збережено.' ],
		'rules_reset'   => [ 'success', 'Повернено стандартні правила націнки.' ],
		'rules_invalid' => [ 'error', 'Націнку не збережено: виправте помилки нижче.' ],
		'map_saved'     => [ 'success', 'Мапінг категорій збережено.' ],
		'map_invalid'   => [ 'error', 'Мапінг не збережено: для імпорту потрібна існуюча українська категорія магазину.' ],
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
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		add_action( 'admin_notices', [ $this, 'breaker_notice' ] );
		add_action( 'admin_post_vextra_pv_check', [ $this, 'handle_check' ] );
		add_action( 'admin_post_vextra_pv_reset_breaker', [ $this, 'handle_reset_breaker' ] );
		add_action( 'admin_post_vextra_pv_save_rules', [ $this, 'handle_save_rules' ] );
		add_action( 'admin_post_vextra_pv_reset_rules', [ $this, 'handle_reset_rules' ] );
		add_action( 'admin_post_vextra_pv_save_map', [ $this, 'handle_save_map' ] );
		add_action( 'admin_post_vextra_pv_import', [ $this, 'handle_import' ] );
		add_action( 'admin_post_vextra_pv_sync_now', [ $this, 'handle_sync_now' ] );
		add_action( 'admin_post_vextra_pv_reprice', [ $this, 'handle_reprice' ] );
		add_action( 'admin_post_vextra_pv_save_mode', [ $this, 'handle_save_mode' ] );
	}

	public function menu(): void {
		$this->hook = (string) add_menu_page( 'Protovar', 'Vextra', self::CAP, self::SLUG, [ $this, 'render' ], 'dashicons-store', 58 );
		add_submenu_page( self::SLUG, 'Protovar', 'Protovar', self::CAP, self::SLUG, [ $this, 'render' ] );
	}

	/**
	 * Page assets: only on this page.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function assets( string $hook_suffix ): void {
		if ( '' === $this->hook || $hook_suffix !== $this->hook ) {
			return;
		}
		$dir = VEXTRA_CORE_DIR . 'assets/admin/';
		$url = plugins_url( 'assets/admin/', VEXTRA_CORE_FILE );
		$css = is_file( $dir . 'protovar.css' ) ? (string) filemtime( $dir . 'protovar.css' ) : VEXTRA_CORE_VERSION;
		$js  = is_file( $dir . 'protovar.js' ) ? (string) filemtime( $dir . 'protovar.js' ) : VEXTRA_CORE_VERSION;
		wp_enqueue_style( 'vextra-protovar', $url . 'protovar.css', [], $css );
		wp_enqueue_script(
			'vextra-protovar',
			$url . 'protovar.js',
			[],
			$js,
			[
				'in_footer' => true,
				'strategy'  => 'defer',
			]
		);
		wp_add_inline_script(
			'vextra-protovar',
			'window.vxPv = ' . wp_json_encode(
				[
					'ajax'   => admin_url( 'admin-ajax.php' ),
					'action' => PricingAjax::ACTION,
					'nonce'  => wp_create_nonce( PricingAjax::ACTION ),
				]
			) . ';',
			'before'
		);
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

	public function handle_save_map(): void {
		$this->guard( 'vextra_pv_save_map' );
		// Nonce checked in guard(); every value sanitised below (ids digits only, term absint, import bool).
		$in   = isset( $_POST['map'] ) && is_array( $_POST['map'] ) ? wp_unslash( $_POST['map'] ) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$rows = [];
		foreach ( (array) $in as $id => $row ) {
			$id = (string) $id;
			if ( ! ctype_digit( $id ) || strlen( $id ) > 12 || ! is_array( $row ) ) {
				continue;
			}
			$rows[ $id ] = [
				'term'   => isset( $row['term'] ) && is_scalar( $row['term'] ) ? absint( $row['term'] ) : 0,
				'import' => ! empty( $row['import'] ),
			];
		}
		$errors = CategoryMap::merge( $rows, $this->partner_names() );
		if ( array() !== $errors ) {
			set_transient( $this->draft_key() . '_map', array_map( 'strval', $errors ), 300 );
			$this->back( 'categories', 'map_invalid' );
		}
		$pll = Plugin::instance()->integration( 'polylang' );
		if ( $pll instanceof Polylang ) {
			( new ProductBuilder( $pll, new Images( $pll ) ) )->ensure_attributes();
		}
		Sync::ensure_scheduled();
		$this->back( 'categories', 'map_saved' );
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
	 * Partner category names (id => name) from the stored feed categories.
	 *
	 * @return array<int,string>
	 */
	private function partner_names(): array {
		$out = [];
		foreach ( $this->partner_categories() as $id => $row ) {
			$out[ (int) $id ] = (string) $row[0];
		}
		return $out;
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
		Sync::store_categories( $cats, [] );
		$opt = get_option( Sync::CATS, [] );
		return is_array( $opt ) && isset( $opt['cats'] ) ? (array) $opt['cats'] : [];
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
	 * @param string $tab    Tab key.
	 * @param string $notice Notice code.
	 */
	private function back( string $tab, string $notice ): never {
		wp_safe_redirect( add_query_arg( 'vx_notice', $notice, $this->tab_url( $tab ) ) );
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

		echo '<div class="wrap vx-pv"><h1>Protovar</h1>';
		if ( isset( self::NOTICES[ $nc ] ) ) {
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( self::NOTICES[ $nc ][0] ), esc_html( self::NOTICES[ $nc ][1] ) );
		}
		echo '<nav class="nav-tab-wrapper">';
		foreach ( self::TABS as $key => $label ) {
			printf( '<a class="nav-tab%1$s" href="%2$s">%3$s</a>', $key === $tab ? ' nav-tab-active' : '', esc_url( $this->tab_url( $key ) ), esc_html( $label ) );
		}
		echo '</nav><div class="vx-pv-body">';

		switch ( $tab ) {
			case 'pricing':
				$this->tab_pricing();
				break;
			case 'log':
				( new LogTable() )->render( $this->tab_url( 'log' ) );
				break;
			case 'categories':
				$this->tab_categories();
				break;
			case 'products':
				$this->tab_products();
				break;
			case 'orders':
				( new OrdersTab() )->render( $this->tab_url( 'orders' ) );
				break;
			default:
				$this->tab_overview();
		}
		echo '</div></div>';
	}

	private function post_form( string $action, string $label, string $css = 'button', string $confirm = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="vx-pv-inline">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action );
		echo '<button type="submit" class="' . esc_attr( $css ) . '"' . ( '' !== $confirm ? ' data-vx-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>' . esc_html( $label ) . '</button></form>';
	}

	private function tab_overview(): void {
		$client = $this->partner->client();
		$yes    = 'підключено ✓';
		$no     = 'не задано';

		echo '<h2>' . esc_html__( 'Конфігурація (wp-config.php)', 'vextra-core' ) . '</h2><table class="widefat striped vx-pv-narrow"><tbody>';
		foreach ( [
			'API_KEY'     => 'Ключ API',
			'FEED_URL'    => 'Фід UA',
			'FEED_URL_RU' => 'Фід RU',
		] as $name => $label ) {
			printf( '<tr><th>%1$s</th><td>%2$s</td></tr>', esc_html( $label ), esc_html( '' !== Protovar::setting( $name ) ? $yes : $no ) );
		}
		echo '</tbody></table>';

		echo '<h2>' . esc_html__( 'З\'єднання', 'vextra-core' ) . '</h2><table class="widefat striped vx-pv-narrow"><tbody>';
		if ( ! $this->partner->is_configured() ) {
			echo '<tr><td>' . esc_html( $no ) . '</td></tr>';
		} else {
			$info = $this->connection();
			if ( is_wp_error( $info ) ) {
				printf( '<tr><th>%1$s</th><td>%2$s</td></tr>', esc_html__( 'Помилка', 'vextra-core' ), esc_html( (string) Redactor::clean( $info->get_error_message() ) ) );
			} else {
				printf( '<tr><th>%1$s</th><td>%2$s</td></tr><tr><th>%3$s</th><td>%4$s</td></tr>', esc_html__( 'Партнер', 'vextra-core' ), esc_html( $info['name'] ), esc_html__( 'Статус', 'vextra-core' ), esc_html( $info['status'] ) );
				foreach ( $info['balance'] as $k => $v ) {
					printf( '<tr><th>%1$s</th><td>%2$s</td></tr>', esc_html( 'Баланс: ' . $k ), esc_html( $v ) );
				}
			}
		}
		echo '</tbody></table><p>';
		if ( $this->partner->is_configured() ) {
			$this->post_form( 'vextra_pv_check', 'Перевірити з\'єднання' );
		}
		echo '</p>';

		$s = $client->breaker()->state();
		echo '<h2>Circuit breaker</h2><p>';
		echo esc_html( $client->breaker()->is_open() ? 'відкрито до ' . wp_date( 'H:i', $s['open_until'] ) : ( $client->breaker()->needs_attention() ? 'очікує пробного виклику' : 'закрито' ) );
		echo esc_html( ' · fails ' . $s['fails'] . '/' . Breaker::THRESHOLD ) . '</p>';
		if ( $client->breaker()->needs_attention() || $s['fails'] > 0 ) {
			$this->post_form( 'vextra_pv_reset_breaker', 'Скинути' );
		}

		echo '<h2>' . esc_html__( 'Фід', 'vextra-core' ) . '</h2>';
		$stats = get_option( ProtovarCli::STATS_OPTION, [] );
		if ( is_array( $stats ) && isset( $stats['at'] ) ) {
			echo '<table class="widefat striped vx-pv-narrow"><tbody>';
			printf( '<tr><th>%1$s</th><td>%2$s</td></tr>', esc_html__( 'Оновлено', 'vextra-core' ), esc_html( wp_date( 'Y-m-d H:i', (int) $stats['at'] ) ) );
			foreach ( [
				'offers_ua'        => 'Товарів UA',
				'offers_ru'        => 'Товарів RU',
				'available'        => 'В наявності',
				'categories_total' => 'Категорій',
				'without_price'    => 'Без ціни',
			] as $k => $label ) {
				if ( isset( $stats[ $k ] ) && is_scalar( $stats[ $k ] ) ) {
					printf( '<tr><th>%1$s</th><td>%2$s</td></tr>', esc_html( $label ), esc_html( (string) $stats[ $k ] ) );
				}
			}
			echo '</tbody></table>';
		} else {
			echo '<p>' . esc_html__( 'Статистики ще немає.', 'vextra-core' ) . '</p>';
		}
		echo '<p class="description">' . esc_html__( 'Оновити:', 'vextra-core' ) . ' <code>wp vextra protovar feed-stats</code></p>';
		$this->sync_times();
	}

	/**
	 * Last / next sync line (stats option + Action Scheduler).
	 */
	private function sync_times(): void {
		$stats = get_option( Sync::STATS, [] );
		$last  = is_array( $stats ) && isset( $stats['last'] ) && is_array( $stats['last'] ) ? $stats['last'] : [];
		$next  = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( Sync::HOOK, [], Sync::GROUP ) : false;
		echo '<p>' . esc_html__( 'Остання синхронізація/імпорт:', 'vextra-core' ) . ' ' . esc_html( isset( $last['finished'] ) ? wp_date( 'Y-m-d H:i', (int) $last['finished'] ) . ' (' . ( 'ok' === ( $last['status'] ?? '' ) ? 'OK' : 'помилка' ) . ')' : '—' );
		echo ' · ' . esc_html__( 'Наступна:', 'vextra-core' ) . ' ' . esc_html( is_int( $next ) && $next > 0 ? wp_date( 'Y-m-d H:i', $next ) : ( true === $next ? 'виконується' : '—' ) ) . '</p>';
	}

	private function tab_categories(): void {
		$cats    = $this->partner_categories();
		$map     = CategoryMap::all();
		$options = $this->category_options();
		$errors  = get_transient( $this->draft_key() . '_map' );
		$errors  = is_array( $errors ) ? $errors : [];
		delete_transient( $this->draft_key() . '_map' );
		$opt = get_option( Sync::CATS, [] );

		echo '<p class="description">' . esc_html__( 'Зіставте категорію партнера з категорією магазину (українською) і позначте «імпортувати». Імпортуються лише позначені категорії.', 'vextra-core' );
		if ( is_array( $opt ) && isset( $opt['at'] ) ) {
			echo ' ' . esc_html( sprintf( 'Дані фіду: %s.', wp_date( 'Y-m-d H:i', (int) $opt['at'] ) ) );
		}
		echo '</p>';
		if ( array() === $cats ) {
			echo '<p>' . esc_html__( 'Категорій партнера ще немає: запустіть', 'vextra-core' ) . ' <code>wp vextra protovar feed-stats</code>.</p>';
			return;
		}
		foreach ( $errors as $id => $msg ) {
			echo '<p class="vx-pv-error">' . esc_html( '#' . $id . ': ' . $msg ) . '</p>';
		}
		echo '<p><label for="vx-pv-cat-search">' . esc_html__( 'Пошук', 'vextra-core' ) . '</label> <input type="search" id="vx-pv-cat-search" class="regular-text" autocomplete="off"> <span id="vx-pv-cat-count" class="description" aria-live="polite"></span></p>';

		// One option list for every row: rows render only their selected option, JS fills the rest on first focus (page stays small).
		echo '<template id="vx-pv-term-options"><option value="">—</option>';
		foreach ( $options as $id => $label ) {
			echo '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</template>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="vx-pv-map" class="vx-pv-form">';
		echo '<input type="hidden" name="action" value="vextra_pv_save_map">';
		wp_nonce_field( 'vextra_pv_save_map' );
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Зберегти', 'vextra-core' ) . '</button></p>';
		echo '<div class="vx-pv-scroll"><table class="widefat striped vx-pv-cats" id="vx-pv-cat-table"><thead><tr><th>ID</th><th>' . esc_html__( 'Категорія партнера', 'vextra-core' ) . '</th><th>' . esc_html__( 'Товарів', 'vextra-core' ) . '</th><th>' . esc_html__( 'Категорія магазину', 'vextra-core' ) . '</th><th>' . esc_html__( 'Імпортувати', 'vextra-core' ) . '</th></tr></thead><tbody>';
		foreach ( $cats as $id => $row ) {
			$id    = (string) $id;
			$name  = (string) ( $row[0] ?? '' );
			$m     = $map[ $id ] ?? null;
			$term  = null === $m ? 0 : (int) $m['term'];
			$label = $term > 0 ? ( $options[ $term ] ?? ( '#' . $term ) ) : '';
			$warn  = null !== $m && '' !== $m['name'] && mb_strtolower( $m['name'], 'UTF-8' ) !== mb_strtolower( $name, 'UTF-8' );
			printf(
				'<tr data-s="%1$s"><td>%2$s</td><td>%3$s%4$s</td><td>%5$s</td><td><select name="map[%2$s][term]" class="vx-pv-term" aria-label="%6$s"><option value="">—</option>%7$s</select></td><td><input type="checkbox" name="map[%2$s][import]" value="1"%8$s aria-label="%9$s"></td></tr>',
				esc_attr( mb_strtolower( $id . ' ' . $name, 'UTF-8' ) ),
				esc_html( $id ),
				esc_html( $name ),
				$warn ? ' <span class="vx-pv-error">' . esc_html( '(збережено для «' . $m['name'] . '»)' ) . '</span>' : '',
				esc_html( (string) (int) ( $row[1] ?? 0 ) ),
				esc_attr( 'Категорія магазину для ' . $name ),
				$term > 0 ? '<option value="' . esc_attr( (string) $term ) . '" selected>' . esc_html( $label ) . '</option>' : '',
				checked( null !== $m && $m['import'], true, false ),
				esc_attr( 'Імпортувати ' . $name )
			);
		}
		echo '</tbody></table></div><p><button type="submit" class="button button-primary">' . esc_html__( 'Зберегти', 'vextra-core' ) . '</button></p></form>';
	}

	private function tab_products(): void {
		$c      = Counters::get();
		$stats  = get_option( Sync::STATS, [] );
		$last   = is_array( $stats ) && isset( $stats['last'] ) && is_array( $stats['last'] ) ? $stats['last'] : [];
		$locked = Sync::locked();

		echo '<table class="widefat striped vx-pv-narrow"><tbody>';
		$rows = [
			'Імпортовано (UA)'                 => $c['imported'],
			'Опубліковано'                     => $c['published'],
			'Оновлено (остання синхронізація)' => (int) ( $last['updated'] ?? 0 ),
			'Немає в наявності'                => $c['outofstock'],
			'Чернетки'                         => $c['drafts'],
			'Помилки (останній запуск)'        => (int) ( $last['error'] ?? 0 ),
			'Короткий опис (< 150 символів)'   => $c['thin'],
			'Зникли з фіду'                    => $c['missing'],
			'Зникли > 90 днів'                 => $c['missing_90'],
		];
		foreach ( $rows as $label => $n ) {
			printf( '<tr><th>%1$s</th><td>%2$s</td></tr>', esc_html( $label ), esc_html( (string) $n ) );
		}
		echo '</tbody></table>';
		$this->sync_times();
		if ( isset( $last['message'] ) && '' !== $last['message'] ) {
			echo '<p class="vx-pv-error">' . esc_html( (string) $last['message'] ) . '</p>';
		}

		echo '<div class="vx-pv-actions">';
		if ( $locked ) {
			echo '<button type="button" class="button button-primary" disabled>' . esc_html__( 'Імпортувати', 'vextra-core' ) . '</button> <button type="button" class="button" disabled>' . esc_html__( 'Оновити зараз', 'vextra-core' ) . '</button> <span class="description">' . esc_html__( 'Триває запуск…', 'vextra-core' ) . '</span>';
		} else {
			$this->post_form( 'vextra_pv_import', 'Імпортувати', 'button button-primary', 'Запустити імпорт зіставлених категорій? Перед записом буде зроблено резервну копію БД.' );
			echo ' ';
			$this->post_form( 'vextra_pv_sync_now', 'Оновити зараз' );
		}
		echo '</div>';

		echo '<h2>' . esc_html__( 'Останні помилки', 'vextra-core' ) . '</h2>';
		$errs = EventLog::query( [ 'level' => 'error' ], 1, 10 );
		if ( array() === $errs['rows'] ) {
			echo '<p>' . esc_html__( 'Помилок немає.', 'vextra-core' ) . '</p>';
		} else {
			echo '<div class="vx-pv-scroll"><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Час', 'vextra-core' ) . '</th><th>' . esc_html__( 'Тип', 'vextra-core' ) . '</th><th>' . esc_html__( 'Повідомлення', 'vextra-core' ) . '</th></tr></thead><tbody>';
			foreach ( $errs['rows'] as $row ) {
				$type = (string) $row['type'];
				$url  = add_query_arg(
					[
						'level' => 'error',
						'type'  => $type,
					],
					$this->tab_url( 'log' )
				);
				printf(
					'<tr><td>%1$s</td><td><a href="%2$s">%3$s</a></td><td>%4$s</td></tr>',
					esc_html( wp_date( 'Y-m-d H:i', (int) strtotime( (string) $row['created_at'] . ' UTC' ) ) ),
					esc_url( $url ),
					esc_html( $type ),
					esc_html( (string) Redactor::clean( (string) $row['message'] ) )
				);
			}
			echo '</tbody></table></div>';
		}
		echo '<p><a href="' . esc_url( add_query_arg( 'level', 'error', $this->tab_url( 'log' ) ) ) . '">' . esc_html__( 'Усі помилки в журналі', 'vextra-core' ) . '</a></p>';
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
	 * UA product_cat terms as `id => path label` (translations excluded).
	 *
	 * @return array<int,string>
	 */
	private function category_options(): array {
		$terms = get_terms(
			[
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
				'lang'       => '',
			]
		);
		if ( ! is_array( $terms ) ) {
			return [];
		}
		$names = [];
		foreach ( $terms as $t ) {
			$names[ $t->term_id ] = $t->name;
		}
		$out = [];
		foreach ( $terms as $t ) {
			if ( \Vextra\Core\Catalog\TermPair::is_translation( (int) $t->term_id ) ) {
				continue;
			}
			$path = [];
			foreach ( array_reverse( get_ancestors( (int) $t->term_id, 'product_cat', 'taxonomy' ) ) as $a ) {
				$path[] = $names[ $a ] ?? '';
			}
			$path[]                   = $t->name;
			$out[ (int) $t->term_id ] = implode( ' › ', $path );
		}
		asort( $out, SORT_NATURAL | SORT_FLAG_CASE );
		return $out;
	}

	private function tab_pricing(): void {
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

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="vx-pv-rules" class="vx-pv-form">';
		echo '<input type="hidden" name="action" value="vextra_pv_save_rules">';
		wp_nonce_field( 'vextra_pv_save_rules' );

		echo '<h2>' . esc_html__( 'Діапазони націнки', 'vextra-core' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Ціна = дроп-ціна + націнка, з вирівнюванням на межах діапазонів, мінімум дроп + 1, округлення вгору до …9.', 'vextra-core' ) . '</p>';
		if ( isset( $errors['tiers'] ) ) {
			echo '<p class="vx-pv-error">' . esc_html( (string) $errors['tiers'] ) . '</p>';
		}
		echo '<div id="vx-pv-tiers" class="vx-pv-rows" data-next="' . esc_attr( (string) count( $tiers ) ) . '">';
		foreach ( array_values( $tiers ) as $i => $row ) {
			$this->tier_row( $i, (array) $row, $errors );
		}
		echo '</div><p><button type="button" class="button" id="vx-pv-add-tier">' . esc_html__( '+ Діапазон', 'vextra-core' ) . '</button></p>';

		echo '<h2>' . esc_html__( 'Націнка за категорією (перекриває діапазони)', 'vextra-core' ) . '</h2>';
		echo '<div id="vx-pv-cats" class="vx-pv-rows" data-next="' . esc_attr( (string) count( $cats ) ) . '">';
		foreach ( array_values( $cats ) as $i => $row ) {
			$this->cat_row( $i, (array) $row, $errors, $options );
		}
		echo '</div><p><button type="button" class="button" id="vx-pv-add-cat">' . esc_html__( '+ Категорія', 'vextra-core' ) . '</button></p>';

		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Зберегти', 'vextra-core' ) . '</button></p></form>';

		// Templates for the JS row builder.
		echo '<template id="vx-pv-tier-tpl">';
		$this->tier_row(
			'__i__',
			[
				'from'  => '',
				'to'    => '',
				'type'  => 'percent',
				'value' => '',
			],
			[]
		);
		echo '</template><template id="vx-pv-cat-tpl">';
		$this->cat_row(
			'__i__',
			[
				'term'  => '',
				'type'  => 'percent',
				'value' => '',
			],
			[],
			$options
		);
		echo '</template>';

		echo '<div class="vx-pv-actions">';
		$this->post_form( 'vextra_pv_reset_rules', 'Повернути стандартні правила', 'button', 'Повернути стандартні правила націнки?' );
		echo ' ';
		$this->post_form( 'vextra_pv_reprice', 'Перерахувати ціни імпортованих товарів', 'button', 'Перерахувати ціни всіх імпортованих товарів за поточними правилами? Перед записом буде зроблено резервну копію БД.' );
		echo ' <span class="description">' . esc_html__( 'Зберегти / скинути правила також запускає перерахунок.', 'vextra-core' ) . '</span></div>';

		echo '<h2>' . esc_html__( 'Перегляд ціни', 'vextra-core' ) . '</h2><div class="vx-pv-preview">';
		echo '<label>' . esc_html__( 'Дроп-ціна, ₴', 'vextra-core' ) . ' <input type="number" min="0.01" step="0.01" id="vx-pv-drop" value="266"></label> ';
		echo '<label>' . esc_html__( 'Категорія (необов\'язково)', 'vextra-core' ) . ' <select id="vx-pv-term"><option value="">—</option>';
		foreach ( $options as $id => $label ) {
			echo '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		echo '<p id="vx-pv-result" aria-live="polite" class="vx-pv-result"></p></div>';

		echo '<h3>' . esc_html__( 'Контрольні ціни (поточний чернетковий набір правил)', 'vextra-core' ) . '</h3><div class="vx-pv-scroll"><table class="widefat striped vx-pv-narrow" id="vx-pv-vectors"><thead><tr><th>' . esc_html__( 'Дроп', 'vextra-core' ) . '</th><th>' . esc_html__( 'Ціна', 'vextra-core' ) . '</th><th>' . esc_html__( 'Націнка', 'vextra-core' ) . '</th></tr></thead><tbody>';
		$view = $rules ?? Rules::load();
		foreach ( PricingAjax::VECTORS as $d ) {
			$r = Engine::price( (float) $d, null, $view );
			if ( ! is_wp_error( $r ) ) {
				printf( '<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td></tr>', esc_html( (string) $d ), esc_html( (string) $r['price'] ), esc_html( (string) $r['markup'] ) );
			}
		}
		echo '</tbody></table></div>';
	}

	private function fmt( float $v ): string {
		return rtrim( rtrim( number_format( $v, 2, '.', '' ), '0' ), '.' );
	}

	/**
	 * Tier row.
	 *
	 * @param int|string           $i      Row index (or the template placeholder).
	 * @param array<string,mixed>  $row    Values.
	 * @param array<string,string> $errors Field errors.
	 */
	private function tier_row( int|string $i, array $row, array $errors ): void {
		$k    = is_int( $i ) ? $i + 1 : 0;
		$type = (string) ( $row['type'] ?? 'percent' );
		echo '<div class="vx-pv-row" data-row="tier">';
		echo '<label>' . esc_html__( 'Від', 'vextra-core' ) . ' <input type="number" step="0.01" min="0" class="vx-from" name="tiers[' . esc_attr( (string) $i ) . '][from]" value="' . esc_attr( (string) ( $row['from'] ?? '' ) ) . '"></label>';
		echo '<label>' . esc_html__( 'До', 'vextra-core' ) . ' <input type="number" step="0.01" min="0" class="vx-to" name="tiers[' . esc_attr( (string) $i ) . '][to]" value="' . esc_attr( (string) ( $row['to'] ?? '' ) ) . '" placeholder="∞"></label>';
		echo '<label>' . esc_html__( 'Тип', 'vextra-core' ) . ' <select name="tiers[' . esc_attr( (string) $i ) . '][type]"><option value="fixed"' . selected( $type, 'fixed', false ) . '>' . esc_html__( '₴ (фіксовано)', 'vextra-core' ) . '</option><option value="percent"' . selected( $type, 'percent', false ) . '>%</option></select></label>';
		echo '<label>' . esc_html__( 'Значення', 'vextra-core' ) . ' <input type="number" step="0.01" min="0" name="tiers[' . esc_attr( (string) $i ) . '][value]" value="' . esc_attr( (string) ( $row['value'] ?? '' ) ) . '"></label>';
		echo '<button type="button" class="button-link-delete vx-pv-remove" aria-label="' . esc_attr__( 'Видалити', 'vextra-core' ) . '">&times;</button>';
		foreach ( [ 'from', 'to', 'type', 'value' ] as $f ) {
			if ( $k > 0 && isset( $errors[ "tiers.$k.$f" ] ) ) {
				echo '<span class="vx-pv-error">' . esc_html( $errors[ "tiers.$k.$f" ] ) . '</span>';
			}
		}
		echo '</div>';
	}

	/**
	 * Cat row.
	 *
	 * @param int|string           $i       Row index (or the template placeholder).
	 * @param array<string,mixed>  $row     Values.
	 * @param array<string,string> $errors  Field errors.
	 * @param array<int,string>    $options Category options.
	 */
	private function cat_row( int|string $i, array $row, array $errors, array $options ): void {
		$term = (string) ( $row['term'] ?? '' );
		$type = (string) ( $row['type'] ?? 'percent' );
		echo '<div class="vx-pv-row" data-row="cat">';
		echo '<label>' . esc_html__( 'Категорія', 'vextra-core' ) . ' <select name="categories[' . esc_attr( (string) $i ) . '][term]"><option value="">—</option>';
		foreach ( $options as $id => $label ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $term, (string) $id, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		echo '<label>' . esc_html__( 'Тип', 'vextra-core' ) . ' <select name="categories[' . esc_attr( (string) $i ) . '][type]"><option value="fixed"' . selected( $type, 'fixed', false ) . '>' . esc_html__( '₴ (фіксовано)', 'vextra-core' ) . '</option><option value="percent"' . selected( $type, 'percent', false ) . '>%</option></select></label>';
		echo '<label>' . esc_html__( 'Значення', 'vextra-core' ) . ' <input type="number" step="0.01" min="0" name="categories[' . esc_attr( (string) $i ) . '][value]" value="' . esc_attr( (string) ( $row['value'] ?? '' ) ) . '"></label>';
		echo '<button type="button" class="button-link-delete vx-pv-remove" aria-label="' . esc_attr__( 'Видалити', 'vextra-core' ) . '">&times;</button>';
		if ( ctype_digit( $term ) ) {
			foreach ( [ 'term', 'type', 'value' ] as $f ) {
				if ( isset( $errors[ "categories.$term.$f" ] ) ) {
					echo '<span class="vx-pv-error">' . esc_html( $errors[ "categories.$term.$f" ] ) . '</span>';
				}
			}
		}
		echo '</div>';
	}
}
