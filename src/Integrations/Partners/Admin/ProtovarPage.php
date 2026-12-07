<?php
/**
 * Admin "Vextra > Protovar" (ADR-009 section 10): tabs Огляд, Націнка, Журнал + placeholders. UA only.
 *
 * Writes go through admin-post.php: capability first (403), then a distinct nonce per action (403), input sanitised, redirect with a
 * notice CODE (never reflected text). Output escaped late. Secrets are never printed: only "підключено ✓" / "не задано".
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Integrations\Partners\Admin;

use Vextra\Core\Integrations\Partners\Protovar\Breaker;
use Vextra\Core\Integrations\Partners\Protovar\Cli as ProtovarCli;
use Vextra\Core\Integrations\Partners\Protovar\Protovar;
use Vextra\Core\Integrations\Partners\Protovar\Redactor;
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
		$this->back( 'pricing', 'rules_saved' );
	}

	public function handle_reset_rules(): void {
		$this->guard( 'vextra_pv_reset_rules' );
		Rules::reset();
		delete_transient( $this->draft_key() );
		$this->back( 'pricing', 'rules_reset' );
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
			case 'products':
				echo '<p>' . esc_html__( 'З\'явиться в TASK-072.', 'vextra-core' ) . '</p>';
				break;
			case 'orders':
				echo '<p>' . esc_html__( 'З\'явиться в TASK-074.', 'vextra-core' ) . '</p>';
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
		echo '<p>' . esc_html__( 'Наступна / остання синхронізація: з\'явиться в TASK-072.', 'vextra-core' ) . '</p>';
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
		echo ' <button type="button" class="button" disabled>' . esc_html__( 'Перерахувати ціни імпортованих товарів', 'vextra-core' ) . '</button> <span class="description">' . esc_html__( 'з\'явиться в TASK-072', 'vextra-core' ) . '</span></div>';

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
