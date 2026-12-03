<?php
/**
 * Conflict rules (TASK-028b): detects plugins / plugin settings that collide with a vextra-core feature and either
 * makes the affected module YIELD (`yield`) or only reports it (`warn`, admin notice + `wp vextra compat`).
 *
 * Rule: id, title, module (affected module id), detector (callable: bool|string), action (`yield`|`warn`), blocking (bool),
 * fix_hint, scope (`plugins` = active-plugin list only, runs everywhere; `settings` = reads plugin settings, admin + CLI only).
 * `title` and `fix_hint` may be callables (translated lazily; the text domain is not loaded at `plugins_loaded`).
 * Rules live in ONE list (`rules()`), filter `vextra/core/compat/conflict_rules` adds / changes them. Docs: docs/system/modules/compat.md.
 *
 * Front-end cost: only the `vextra/core/module_enabled` filter runs (yield rules, active-plugin option, no queries).
 * Yield keeps no state: removing the conflicting plugin re-enables the module on the next request.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Compat;

use Vextra\Core\Integrations\RankMath\RankMath;
use Vextra\Core\Integrations\WooCommerce\WooCommerce;
use Vextra\Core\Plugin;
use Vextra\Core\Reviews\Options as ReviewOptions;
use Vextra\Core\Security\TwoFactorPolicy;
use Vextra\Core\Support\Log;

final class Conflicts {

	public const ACTION_YIELD   = 'yield';
	public const ACTION_WARN    = 'warn';
	public const SCOPE_PLUGINS  = 'plugins';
	public const SCOPE_SETTINGS = 'settings';

	/**
	 * Plugin folders (slug) of competing plugins by group. Filter `vextra/core/compat/conflict_rules` can still add rules.
	 */
	public const PLUGINS = [
		'seo'       => [ 'wordpress-seo', 'wordpress-seo-premium', 'all-in-one-seo-pack', 'all-in-one-seo-pack-pro', 'wp-seopress', 'wp-seopress-pro', 'autodescription' ],
		'multilang' => [ 'sitepress-multilingual-cms', 'translatepress-multilingual', 'weglot', 'qtranslate-xt', 'multilingual-press' ],
		'redirect'  => [ 'redirection', 'safe-redirect-manager', 'simple-301-redirects' ],
		'wishlist'  => [ 'yith-woocommerce-wishlist', 'yith-woocommerce-wishlist-premium', 'ti-woocommerce-wishlist', 'ti-woocommerce-wishlist-premium', 'yith-woocommerce-compare', 'yith-woocommerce-compare-premium', 'woocommerce-compare' ], // The last three: compare plugins (TASK-051a; slugs from the task spec, not verified on wordpress.org).
		'security'  => [ 'wordfence', 'better-wp-security', 'all-in-one-wp-security-and-firewall' ],
		'login'     => [ 'limit-login-attempts-reloaded', 'loginizer', 'wps-limit-login', 'login-lockdown', 'wp-cerber' ],
		// Our own choice, `two-factor`, is never a conflict. Slugs verified on wordpress.org (2026-11).
		'twofactor' => [ 'wp-2fa', 'two-factor-authentication', 'miniorange-2-factor-authentication', 'google-authenticator', 'rublon' ],
		// Review / comment plugins that would bring their own submit path next to the policy of the `reviews` module (Akismet is allowed, never a conflict). Slugs verified on wordpress.org (2026-11).
		'reviews'   => [ 'site-reviews', 'customer-reviews-woocommerce', 'wpdiscuz', 'yith-woocommerce-advanced-reviews', 'wp-review' ],
		// Slug / file-name transliteration plugins (vextra-core transliterates per object language). Slugs verified wordpress.org 2026-11.
		'translit'  => [ 'cyr2lat', 'cyr3lat', 'cyr-and-lat', 'rustolat', 'cyrillic-to-latin', 'cyrlitera' ],
		// Asset / cache optimisers that also dequeue, defer or combine scripts (the theme asset policy and the Performance module already do it). Free slugs from wordpress.org, premium folder names from their vendors.
		'perf'      => [ 'autoptimize', 'perfmatters', 'wp-rocket', 'wp-asset-clean-up', 'wp-asset-clean-up-pro', 'litespeed-cache', 'wp-fastest-cache', 'w3-total-cache', 'wp-optimize', 'flying-press', 'fast-velocity-minify', 'nitropack', 'hummingbird-performance', 'sg-cachepress' ],
		// Product filter / facet plugins: the catalog module owns the filters, counts, URLs and indexation rules of the listing. Slugs from wordpress.org (2026-11).
		'filter'    => [ 'woocommerce-products-filter', 'facetwp', 'jet-smart-filters', 'woo-product-filter', 'filter-everything', 'woocommerce-ajax-filters', 'yith-woocommerce-ajax-navigation' ],
		// Related / upsell / frequently-bought-together plugins: the recommend module owns related products, upsells and cross-sells output. Slugs from wordpress.org (2026-11); the Woo extension is a premium folder name.
		'recommend' => [ 'yith-woocommerce-frequently-bought-together', 'yith-woocommerce-related-products', 'woocommerce-product-recommendations', 'woo-related-products-refresh-on-reload', 'wc-frequently-bought-together', 'cartflows-pro', 'wpc-frequently-bought-together', 'wpc-related-products', 'woo-product-recommendations' ],
		// Variation swatch / product gallery / sticky add-to-cart plugins: the product module + theme own the gallery, swatches and buy box. Slugs from wordpress.org (2026-11).
		'pdp'       => [ 'woo-variation-swatches', 'variation-swatches-for-woocommerce', 'woo-variation-gallery', 'yith-woocommerce-color-label-variations', 'yith-woocommerce-color-and-label-variations', 'woo-product-gallery-slider', 'sticky-add-to-cart-for-woocommerce', 'wpc-variations-radio-buttons', 'wpc-variation-swatches', 'wpc-product-gallery', 'woo-variation-swatches-pro' ],
		// Image format converters / optimisers that write or serve WebP / AVIF themselves (they own the formats; the media module yields). `duplicate-image-optimizer-plugin` is NOT here: a duplicate finder, no format conversion known (no wordpress.org listing, behaviour unverified) -> own warn rule. Slugs from wordpress.org.
		'imgformat' => [ 'webp-express', 'webp-converter-for-media', 'imagify', 'shortpixel-image-optimiser', 'ewww-image-optimizer', 'ewww-image-optimizer-cloud', 'optimole-wp', 'wp-smushit', 'wp-smush-pro', 'smush-pro', 'tiny-compress-images', 'robin-image-optimizer', 'sirv' ],
		// Side-cart / checkout-replacement / one-page-checkout plugins: the cart and checkout are WooCommerce blocks restyled by the theme + vextra-core (TASK-045a). Folder names from wordpress.org / the vendors (best effort, 2026-11; extend through the rules filter).
		'cart'      => [ 'fluid-checkout', 'fluid-checkout-pro', 'cartflows', 'cartflows-pro', 'funnel-builder', 'funnel-builder-pro', 'woofunnels-aero-checkout', 'cart-for-woocommerce', 'side-cart-woocommerce', 'woo-side-cart', 'woo-side-cart-premium', 'woocommerce-direct-checkout', 'flux-checkout', 'iconic-woo-flux-checkout', 'woocommerce-one-page-checkout', 'woo-one-page-checkout', 'wc-one-page-checkout', 'checkout-for-woocommerce' ],
		// Cookie-banner / consent plugins: the theme owns the consent banner, the `vextra/consent` API and the `vx_consent` cookie (TASK-058). Slugs from wordpress.org (2026-12), best effort, not exhaustive.
		'cookie'    => [ 'cookie-notice', 'cookie-law-info', 'gdpr-cookie-compliance', 'complianz-gdpr', 'complianz-gdpr-premium', 'cookiebot', 'cookie-script-com', 'real-cookie-banner', 'iubenda-cookie-law-solution', 'borlabs-cookie', 'termly-cookie-consent', 'cookiehub', 'wp-cookie-consent', 'gdpr-cookie-consent' ],
		// Table-of-contents plugins: the theme builds the TOC of `vx-document` pages (TASK-047a). Slugs from wordpress.org (2026-11).
		'toc'       => [ 'easy-table-of-contents', 'luckywp-table-of-contents', 'table-of-contents-plus', 'fixed-toc', 'wp-table-of-contents' ],
		// Favicon / site-icon plugins: the theme prints the icon tags and `/favicon.ico` from `assets/brand` (TASK-049a); they yield. Slugs from wordpress.org (2026-11), not exhaustive.
		'favicon'   => [ 'favicon-by-realfavicongenerator', 'all-in-one-favicon', 'favicon-switcher', 'wp-favicon', 'favicon-rotator', 'ico-favicon' ],
		'turnstile' => [ 'simple-cloudflare-turnstile', 'kitgenix-captcha-for-cloudflare-turnstile', 'wppool-turnstile-captcha-spam-filter', 'hcaptcha-for-forms-and-more' ],
		// Login / registration / profile / social-login plugins: vextra-core `Account` owns the sign-up (verified, no existence oracle) and the account
		// endpoints (TASK-052a). Folder names from wordpress.org (2026-12, best effort; extend through the rules filter).
		'account'   => [ 'theme-my-login', 'ultimate-member', 'wp-user-manager', 'profile-builder', 'userpro', 'paid-memberships-pro', 'login-with-ajax', 'nextend-facebook-connect', 'wordpress-social-login', 'miniorange-login-openid', 'super-socializer', 'social-login-woocommerce', 'woocommerce-social-login', 'user-registration', 'registrationmagic', 'custom-registration-form-builder-with-submission-manager', 'loginpress', 'woo-login-redirect' ],
	];

	/**
	 * Modules that yielded in this request.
	 *
	 * @var string[]
	 */
	private array $yielded = [];

	/**
	 * Hook the module-enabled filter (priority 1). Called by the kernel BEFORE the module loop (module order matters).
	 */
	public function register(): void {
		add_filter( 'vextra/core/module_enabled', [ $this, 'filter_enabled' ], 1, 2 );
	}

	/**
	 * Yield rules: switch the module off while a conflicting plugin is active. Plugin-list detectors only.
	 *
	 * @param mixed $enabled Verdict of the module.
	 * @param mixed $id      Module id.
	 * @return mixed
	 */
	public function filter_enabled( $enabled, $id = '' ) {
		if ( true !== $enabled || ! is_string( $id ) ) {
			return $enabled;
		}
		foreach ( $this->rules() as $rule ) {
			if ( self::ACTION_YIELD !== $rule['action'] || self::SCOPE_PLUGINS !== $rule['scope'] || $id !== $rule['module'] ) {
				continue;
			}
			if ( false === $this->detect( $rule ) ) {
				continue;
			}
			if ( ! in_array( $id, $this->yielded, true ) ) {
				$this->yielded[] = $id;
				Log::warning(
					'Module yields to a conflicting plugin',
					[
						'module' => $id,
						'rule'   => $rule['id'],
					],
					'compat'
				);
			}
			return false;
		}
		return $enabled;
	}

	/**
	 * Module ids that yielded in this request.
	 *
	 * @return string[]
	 */
	public function yielded(): array {
		return $this->yielded;
	}

	/**
	 * Normalised rule list (built-ins + filter).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function rules(): array {
		$rules = [
			[
				'id'       => 'rankmath-post-redirect',
				'title'    => static fn(): string => __( 'Rank Math «Auto Post Redirect» вимкнено: редиректи змінених слагів не створюються', 'vextra-core' ),
				'module'   => 'seo',
				'detector' => fn() => $this->detect_rankmath_post_redirect(),
				'action'   => self::ACTION_WARN,
				'blocking' => true,
				'fix_hint' => static fn(): string => __( 'Rank Math → Загальні налаштування → Редиректи → «Auto Post Redirect» має бути увімкнено (або `wp vextra seo apply-config`).', 'vextra-core' ),
				'scope'    => self::SCOPE_SETTINGS,
			],
			[
				'id'       => 'rankmath-attachment-redirect',
				'title'    => static fn(): string => __( 'Редирект сторінок вкладень Rank Math вимкнено або веде не на головну сайту', 'vextra-core' ),
				'module'   => 'seo',
				'detector' => fn() => $this->detect_rankmath_attachment_redirect(),
				'action'   => self::ACTION_WARN,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Rank Math → Загальні налаштування → Посилання → «Redirect Attachments» увімкнено, адреса за замовчуванням = головна сайту (або `wp vextra seo apply-config`).', 'vextra-core' ),
				'scope'    => self::SCOPE_SETTINGS,
			],
			[
				'id'       => 'rankmath-password-noindex',
				'title'    => static fn(): string => __( 'Rank Math: захищені паролем сторінки й товари не мають noindex', 'vextra-core' ),
				'module'   => 'seo',
				'detector' => fn() => $this->detect_rankmath_password_noindex(),
				'action'   => self::ACTION_WARN,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Rank Math → Titles & Meta → Misc → «Noindex Password-protected Pages» має бути увімкнено (або `wp vextra seo apply-config`): такі товари не рекламуються у списках, а сторінка не має потрапляти в індекс.', 'vextra-core' ),
				'scope'    => self::SCOPE_SETTINGS,
			],
			[
				'id'       => 'duplicate-translit-plugin',
				'title'    => static fn(): string => __( 'Активний плагін транслітерації: модуль seo-urls (слаги й імена файлів) вимкнено', 'vextra-core' ),
				'module'   => 'seo-urls',
				'detector' => fn() => $this->detect_plugins( self::PLUGINS['translit'] ),
				'action'   => self::ACTION_YIELD,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Транслітерацію веде vextra-core з таблицями UA/RU за мовою об’єкта. Деактивуйте плагін, модуль увімкнеться сам.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-seo-plugin',
				'title'    => static fn(): string => __( 'Активний другий SEO-плагін: підтримуваний лише Rank Math', 'vextra-core' ),
				'module'   => 'seo',
				'detector' => fn() => $this->detect_plugins( self::PLUGINS['seo'] ),
				'action'   => self::ACTION_WARN,
				'blocking' => true,
				'fix_hint' => static fn(): string => __( 'Деактивуйте плагін, що дублює Rank Math (title, schema, sitemap, редиректи).', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-multilang-plugin',
				'title'    => static fn(): string => __( 'Активний інший мультимовний плагін: модуль multilang вимкнено', 'vextra-core' ),
				'module'   => 'multilang',
				'detector' => fn() => $this->detect_plugins( self::PLUGINS['multilang'] ),
				'action'   => self::ACTION_YIELD,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Підтримуваний мультимовний плагін — Polylang. Деактивуйте конфліктний плагін, модуль увімкнеться сам.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-redirect-plugin',
				'title'    => static fn(): string => __( 'Активний плагін редиректів поруч із редиректами vextra-core', 'vextra-core' ),
				'module'   => 'seo',
				'detector' => fn() => $this->module_active( 'seo' ) ? $this->detect_plugins( self::PLUGINS['redirect'] ) : false,
				'action'   => self::ACTION_WARN,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Редиректи слагів і термінів веде vextra-core (через Rank Math). Перевірте, що правила не дублюються.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-wishlist-plugin',
				'title'    => static fn(): string => __( 'Активний плагін списку бажань або порівняння поруч із власними списками «Обране» / «Порівняння»', 'vextra-core' ),
				'module'   => 'none',
				'detector' => fn() => $this->detect_plugins( self::PLUGINS['wishlist'] ),
				'action'   => self::ACTION_WARN,
				// Warning by default; blocking only when the detected plugin prints its own buttons on our pages (filter, flipped by the smoke / QA marker scan).
				'blocking' => (bool) apply_filters( 'vextra/compat/list_plugin_prints_buttons', false ),
				'fix_hint' => static fn(): string => __( 'Власні списки «Обране» і «Порівняння» (тема + vextra-core) вже працюють. Вимкніть кнопки плагіна на сторінках товарів і каталогу або деактивуйте плагін: дві пари кнопок і два сховища плутають покупця.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-guard-plugin',
				'title'    => static fn(): string => __( 'Активний плагін безпеки з лімітами запитів поруч із модулем guard', 'vextra-core' ),
				'module'   => 'guard',
				'detector' => fn() => $this->module_active( 'guard' ) ? $this->detect_plugins( self::PLUGINS['security'] ) : false,
				'action'   => self::ACTION_WARN,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Вимкніть у плагіні безпеки ліміти запитів і правила robots.txt, щоб не подвоювати 429/403.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-login-protection-plugin',
				'title'    => static fn(): string => __( 'Активний плагін захисту входу поряд із модулем security (ліміти спроб входу, XML-RPC, версії)', 'vextra-core' ),
				'module'   => 'security',
				'detector' => fn() => $this->module_active( 'security' ) ? $this->detect_plugins( array_merge( self::PLUGINS['login'], self::PLUGINS['security'] ) ) : false,
				'action'   => self::ACTION_WARN,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Задайте VX_SECURITY_LOGIN_IP_LIMIT і VX_SECURITY_LOGIN_USER_LIMIT = 0 у wp-config.php або вимкніть інший плагін, щоб не подвоювати блокування входу.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-2fa-plugin',
				'title'    => static fn(): string => __( 'Активний другий плагін двофакторної автентифікації поряд із «Two Factor»', 'vextra-core' ),
				'module'   => 'security',
				'detector' => fn() => $this->module_active( 'security' ) ? $this->detect_plugins( self::PLUGINS['twofactor'] ) : false,
				'action'   => self::ACTION_WARN,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Залиште один плагін 2FA (підтримуваний: «Two Factor»): два плагіни борються за хуки authenticate / wp_login.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-turnstile-plugin',
				'title'    => static fn(): string => __( 'Активний плагін капчі / Turnstile поряд із вбудованою перевіркою vextra-core', 'vextra-core' ),
				'module'   => 'security',
				'detector' => fn() => $this->module_active( 'security' ) ? $this->detect_plugins( self::PLUGINS['turnstile'] ) : false,
				'action'   => self::ACTION_WARN,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Вимкніть капчу на формах входу в іншому плагіні або деактивуйте його: інакше на формі буде два віджети.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-perf-plugin',
				'title'    => static fn(): string => __( 'Активний плагін оптимізації скриптів / кешу поряд із політикою ресурсів vextra', 'vextra-core' ),
				'module'   => 'performance',
				'detector' => fn() => $this->module_active( 'performance' ) ? $this->detect_plugins( self::PLUGINS['perf'] ) : false,
				'action'   => self::ACTION_WARN,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Тема і vextra-core вже відкладають jQuery, знімають зайві скрипти / стилі WooCommerce та WordPress і пропускають непотрібні блоки. Другий оптимізатор може подвоїти або зламати це: вимкніть у ньому відкладання / видалення скриптів, або вимкніть наш пункт (константа VX_PERF_DISABLED, фільтр vextra/assets/policy).', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-image-format-plugin',
				'title'    => static fn(): string => __( 'Активний плагін конвертації зображень (WebP / AVIF): модуль media вимкнено', 'vextra-core' ),
				'module'   => 'media',
				'detector' => fn() => $this->detect_plugins( self::PLUGINS['imgformat'] ),
				'action'   => self::ACTION_YIELD,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Формати зображень веде інший плагін, vextra-core не втручається (інакше подвійні файли й зламані srcset). Деактивуйте плагін, щоб формати вів vextra-core, або лишіть як є: сайт працює. Після зміни виконайте `wp vextra media regenerate`.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-image-optimizer-plugin',
				'title'    => static fn(): string => __( 'Активний плагін «Duplicate Image Optimizer»: перевірте, що його конвертація форматів вимкнена', 'vextra-core' ),
				'module'   => 'media',
				'detector' => fn() => $this->module_active( 'media' ) ? $this->detect_plugins( [ 'duplicate-image-optimizer-plugin' ] ) : false,
				'action'   => self::ACTION_WARN,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Плагін шукає дублікати зображень; даних про конвертацію форматів немає (сторінки в wordpress.org немає, поведінку не перевірено). Якщо в ньому є «convert to WebP / AVIF», вимкніть її: формати веде vextra-core (модуль media).', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-filter-plugin',
				'title'    => static fn(): string => __( 'Активний плагін фільтрів товарів поруч із фільтрами каталогу vextra-core', 'vextra-core' ),
				'module'   => 'catalog',
				'detector' => fn() => $this->detect_plugins( self::PLUGINS['filter'] ),
				'action'   => self::ACTION_WARN,
				'blocking' => true,
				'fix_hint' => static fn(): string => __( 'Фільтри, лічильники, URL і правила індексації списку товарів веде vextra-core. Другий плагін фільтрів створює власні параметри URL (дублі в індексі) та запити: деактивуйте його.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-pdp-plugin',
				'title'    => static fn(): string => __( 'Активний плагін зразків варіацій / галереї / липкої кнопки: модуль product вимкнено', 'vextra-core' ),
				'module'   => 'product',
				'detector' => fn() => $this->detect_plugins( self::PLUGINS['pdp'] ),
				'action'   => self::ACTION_YIELD,
				'blocking' => true,
				'fix_hint' => static fn(): string => __( 'Галерею, зразки варіацій і блок покупки веде vextra-core + тема. Другий плагін дублює розмітку й скрипти: деактивуйте його, модуль увімкнеться сам; до того працює стандартна сторінка товару WooCommerce.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-recommendation-plugin',
				'title'    => static fn(): string => __( 'Активний плагін схожих / супутніх товарів: модуль recommend вимкнено', 'vextra-core' ),
				'module'   => 'recommend',
				'detector' => fn() => $this->detect_plugins( self::PLUGINS['recommend'] ),
				'action'   => self::ACTION_YIELD,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Схожі товари, апсейли та крос-сейли веде vextra-core (один рушій рекомендацій). Деактивуйте плагін, модуль увімкнеться сам; до того працюють рідні схожі товари WooCommerce.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-cart-plugin',
				'title'    => static fn(): string => __( 'Активний плагін бічного кошика / заміни оформлення замовлення поряд із кошиком і оформленням vextra', 'vextra-core' ),
				'module'   => 'cart',
				'detector' => fn() => $this->detect_plugins( self::PLUGINS['cart'] ),
				'action'   => self::ACTION_WARN,
				'blocking' => true,
				'fix_hint' => static fn(): string => __( 'Кошик і оформлення — блоки WooCommerce, які стилізує тема, а vextra-core веде лічильник кошика, Turnstile, ліміти спроб і правила полів. Бічний кошик / Fluid Checkout / CartFlows / FunnelKit / «Direct Checkout» / Flux Checkout / one-page checkout підміняють ці сторінки й ламають ці правила: деактивуйте плагін.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-cookie-banner-plugin',
				'title'    => static fn(): string => __( 'Активний плагін банера cookie поряд із банером згоди теми (vextra/consent)', 'vextra-core' ),
				'module'   => 'consent',
				'detector' => fn() => $this->detect_plugins( self::PLUGINS['cookie'] ),
				'action'   => self::ACTION_WARN,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Банер згоди, cookie vx_consent і API vextra/consent веде тема. Два банери конфліктують, а скрипти аналітики мають вантажитися лише після згоди з нашого API: вимкніть банер плагіна (або деактивуйте плагін).', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'favicon-manager',
				'title'    => static fn(): string => __( 'Активний плагін фавіконок: теги іконок і /favicon.ico теми вимкнено', 'vextra-core' ),
				'module'   => 'brand-icons',
				'detector' => fn() => $this->detect_plugins( self::PLUGINS['favicon'] ),
				'action'   => self::ACTION_YIELD,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Іконки сайту (SVG, PNG, apple-touch, /favicon.ico) веде тема з файлів assets/brand. Деактивуйте плагін, щоб повернути їх; до того іконки віддає плагін. `wp vextra brand apply` усе одно імпортує медіа.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'duplicate-toc-plugin',
				'title'    => static fn(): string => __( 'Активний плагін змісту сторінки поряд зі змістом теми (сторінки «Документ»)', 'vextra-core' ),
				'module'   => 'seo',
				'detector' => fn() => $this->detect_plugins( self::PLUGINS['toc'] ),
				'action'   => self::ACTION_WARN,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Зміст сторінок «Документ» будує тема (стабільні id заголовків, якорі з редактора мають пріоритет). Easy Table of Contents / LuckyWP / Table of Contents Plus додають другий зміст і свої id: вимкніть автоматичну вставку цих плагінів на сторінках або деактивуйте їх. Блок змісту Rank Math на таких сторінках не використовувати.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'checkout-signup-enabled',
				'title'    => static fn(): string => __( 'Реєстрація акаунта під час оформлення замовлення увімкнена (SEC-071)', 'vextra-core' ),
				'module'   => 'checkout',
				'detector' => fn() => $this->detect_checkout_signup(),
				'action'   => self::ACTION_WARN,
				'blocking' => true,
				'fix_hint' => static fn(): string => __( 'Створення акаунта на оформленні розкриває, чи є e-mail у базі (помилка «e-mail уже зареєстровано»). Виконайте `wp vextra cart apply-config` (WooCommerce → Налаштування → Облікові записи: вимкнути «Дозволити створення акаунта на сторінці оформлення» і на сторінці «Замовлення отримано»).', 'vextra-core' ),
				'scope'    => self::SCOPE_SETTINGS,
			],
			[
				'id'       => 'duplicate-reviews-plugin',
				'title'    => static fn(): string => __( 'Активний плагін відгуків / коментарів поряд із політикою відгуків vextra-core', 'vextra-core' ),
				'module'   => 'reviews',
				'detector' => fn() => $this->module_active( 'reviews' ) ? $this->detect_plugins( self::PLUGINS['reviews'] ) : false,
				'action'   => self::ACTION_WARN,
				'blocking' => true,
				'fix_hint' => static fn(): string => __( 'Політика відгуків (лише покупці, модерація, ліміти) діє попри плагін, але його форма й REST-маршрути можуть її обходити: деактивуйте плагін.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'reviews-policy-overridden',
				'title'    => static fn(): string => __( 'Налаштування коментарів / відгуків не збігаються з політикою vextra-core', 'vextra-core' ),
				'module'   => 'reviews',
				'detector' => fn() => $this->detect_reviews_policy(),
				'action'   => self::ACTION_WARN,
				'blocking' => true,
				'fix_hint' => static fn(): string => __( 'Виконайте `wp vextra reviews reconcile` (значення в БД). Якщо розбіжність лишається, плагін фільтрує опцію через option_* / pre_option_*: вимкніть цей фільтр.', 'vextra-core' ),
				'scope'    => self::SCOPE_SETTINGS,
			],
			[
				'id'       => 'rating-meta-without-reviews',
				'title'    => static fn(): string => __( 'Лічильник відгуків / рейтинг товару без жодного схваленого відгуку (Rank Math друкує AggregateRating)', 'vextra-core' ),
				'module'   => 'reviews',
				'detector' => fn() => $this->detect_phantom_ratings(),
				'action'   => self::ACTION_WARN,
				'blocking' => true,
				'fix_hint' => static fn(): string => __( 'Виконайте `wp vextra reviews recount`. Імпорт постачальника не має писати _wc_review_count / _wc_average_rating / _wc_rating_count.', 'vextra-core' ),
				'scope'    => self::SCOPE_SETTINGS,
			],
			[
				'id'       => 'staff-without-2fa',
				'title'    => static fn(): string => __( 'ЗАПУСК ЗАБЛОКОВАНО: персонал без двофакторної автентифікації', 'vextra-core' ),
				'module'   => 'security',
				'detector' => fn() => $this->detect_staff_without_two_factor(),
				'action'   => self::ACTION_WARN,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Активуйте плагін «Two Factor» і налаштуйте TOTP + резервні коди кожному користувачу з правами керування (профіль → Two-Factor Options). Обов’язково до запуску.', 'vextra-core' ),
				'scope'    => self::SCOPE_SETTINGS,
			],
			[
				'id'       => 'author-archives-enabled',
				'title'    => static fn(): string => __( 'У Rank Math не вимкнено архіви авторів: логін автора може потрапити в індекс', 'vextra-core' ),
				'module'   => 'security',
				'detector' => fn() => $this->detect_author_archives(),
				'action'   => self::ACTION_WARN,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Rank Math → Заголовки та мета → Автори → «Вимкнути архіви авторів» увімкнути.', 'vextra-core' ),
				'scope'    => self::SCOPE_SETTINGS,
			],
			[
				'id'       => 'rankmath-robots-editor',
				'title'    => static fn(): string => __( 'У Rank Math заповнено редактор robots.txt: він замінює базовий текст, у якому guard об’єднує свої правила', 'vextra-core' ),
				'module'   => 'guard',
				'detector' => fn() => $this->detect_rankmath_robots_editor(),
				'action'   => self::ACTION_WARN,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Залиште в редакторі рядок «Sitemap:» або очистіть редактор (Rank Math → Загальні налаштування → Редактор robots.txt).', 'vextra-core' ),
				'scope'    => self::SCOPE_SETTINGS,
			],
			[
				'id'       => 'polylang-cookie',
				'title'    => static fn(): string => __( 'Polylang ставить cookie мови (pll_language): сторінки перестають бути однаковими для всіх і ламають кеш сторінок', 'vextra-core' ),
				'module'   => 'multilang',
				'detector' => static fn() => defined( 'PLL_COOKIE' ) && false === PLL_COOKIE ? false : 'PLL_COOKIE',
				'action'   => self::ACTION_WARN,
				'blocking' => 'production' === wp_get_environment_type(), // Warning locally, blocking in production.
				'fix_hint' => static fn(): string => __( 'Додайте у wp-config.php: define( \'PLL_COOKIE\', false );', 'vextra-core' ),
				'scope'    => self::SCOPE_SETTINGS,
			],
			[
				'id'       => 'duplicate-account-plugin',
				'title'    => static fn(): string => __( 'Активний плагін входу / реєстрації / профілю поруч із кабінетом vextra-core', 'vextra-core' ),
				'module'   => 'account',
				'detector' => fn() => $this->detect_plugins( self::PLUGINS['account'] ),
				'action'   => self::ACTION_WARN,
				// Warning by default; blocking when the plugin prints its own register form on the account page (filter, set by a marker scan / QA).
				'blocking' => (bool) apply_filters( 'vextra/compat/account_plugin_prints_register_form', false ),
				'fix_hint' => static fn(): string => __( 'Реєстрацію з підтвердженням e-mail (без розкриття, чи є адреса в базі), вхід і сторінки кабінету веде vextra-core. Друга форма реєстрації чи соціальний вхід обходять ці правила: деактивуйте плагін або вимкніть його форми.', 'vextra-core' ),
				'scope'    => self::SCOPE_PLUGINS,
			],
			[
				'id'       => 'account-registration-core-open',
				'title'    => static fn(): string => __( 'Відкрита реєстрація WordPress (users_can_register): друга, неперевірена форма реєстрації', 'vextra-core' ),
				'module'   => 'account',
				'detector' => static fn() => '0' !== (string) get_option( 'users_can_register', '0' ) ? 'users_can_register=' . (string) get_option( 'users_can_register', '0' ) : false,
				'action'   => self::ACTION_WARN,
				'blocking' => true,
				'fix_hint' => static fn(): string => __( 'Налаштування → Загальні → «Будь-хто може зареєструватися» вимкнути (або `wp vextra cart apply-config`). Єдина реєстрація — форма кабінету з листом-підтвердженням.', 'vextra-core' ),
				'scope'    => self::SCOPE_SETTINGS,
			],
			[
				'id'       => 'woo-email-verification-linking',
				'title'    => static fn(): string => __( 'Увімкнено підтвердження e-mail WooCommerce: другий шлях прив’язки гостьових замовлень поруч із перевіреним акаунтом vextra-core', 'vextra-core' ),
				'module'   => 'account',
				'detector' => fn() => $this->detect_woo_email_verification(),
				'action'   => self::ACTION_WARN,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Гостьові замовлення прив’язує лише перевірене посилання vextra-core. Виконайте `wp vextra cart apply-config` (лист WooCommerce «Підтвердьте e-mail» вимкнено) і приберіть плагін / код, що знову чіпляє wc_update_new_customer_past_orders до woocommerce_customer_email_verified.', 'vextra-core' ),
				'scope'    => self::SCOPE_SETTINGS,
			],
			[
				'id'       => 'account-settings',
				'title'    => static fn(): string => __( 'Налаштування облікових записів WooCommerce відрізняються від потрібних кабінету', 'vextra-core' ),
				'module'   => 'account',
				'detector' => fn() => $this->detect_account_settings(),
				'action'   => self::ACTION_WARN,
				'blocking' => false,
				'fix_hint' => static fn(): string => __( 'Виконайте `wp vextra cart apply-config` (реєстрація в кабінеті ON, логін і пароль генеруються, створення акаунта на оформленні та «Замовлення отримано» OFF, нагадування про вхід ON).', 'vextra-core' ),
				'scope'    => self::SCOPE_SETTINGS,
			],
		];

		/**
		 * Filters the conflict rules (add own rules, tests).
		 *
		 * @param array<int,array<string,mixed>> $rules Rules (see class docblock).
		 */
		$filtered = apply_filters( 'vextra/core/compat/conflict_rules', $rules );
		$filtered = is_array( $filtered ) ? $filtered : $rules;

		$out = [];
		foreach ( $filtered as $rule ) {
			if ( ! is_array( $rule ) || ! isset( $rule['id'], $rule['detector'] ) || ! is_callable( $rule['detector'] ) ) {
				continue;
			}
			$action = isset( $rule['action'] ) && self::ACTION_YIELD === $rule['action'] ? self::ACTION_YIELD : self::ACTION_WARN;
			$out[]  = [
				'id'       => sanitize_key( (string) $rule['id'] ),
				'title'    => $rule['title'] ?? (string) $rule['id'],
				'module'   => isset( $rule['module'] ) ? sanitize_key( (string) $rule['module'] ) : 'none',
				'detector' => $rule['detector'],
				'action'   => $action,
				'blocking' => ! empty( $rule['blocking'] ),
				'fix_hint' => $rule['fix_hint'] ?? '',
				'scope'    => isset( $rule['scope'] ) && self::SCOPE_SETTINGS === $rule['scope'] ? self::SCOPE_SETTINGS : self::SCOPE_PLUGINS,
			];
		}
		return $out;
	}

	/**
	 * Evaluate every rule (admin / CLI). Settings rules are skipped on the front-end.
	 *
	 * @return array<int,array<string,mixed>> id, title, module, action, blocking, fix_hint, active, detail, yielded.
	 */
	public function evaluate(): array {
		$allow_settings = is_admin() || ( defined( 'WP_CLI' ) && WP_CLI );
		$rows           = [];
		foreach ( $this->rules() as $rule ) {
			if ( self::SCOPE_SETTINGS === $rule['scope'] && ! $allow_settings ) {
				continue;
			}
			$result = $this->detect( $rule );
			$active = false !== $result;
			$rows[] = [
				'id'       => $rule['id'],
				'title'    => $this->text( $rule['title'] ),
				'module'   => $rule['module'],
				'action'   => $rule['action'],
				'blocking' => $rule['blocking'],
				'fix_hint' => $this->text( $rule['fix_hint'] ),
				'active'   => $active,
				'detail'   => is_string( $result ) ? $result : '',
				'yielded'  => $active && self::ACTION_YIELD === $rule['action'] && in_array( $rule['module'], Plugin::instance()->yielded(), true ),
			];
		}
		return $rows;
	}

	/**
	 * Close a message with a full stop so message and hint read as separate sentences.
	 *
	 * @param string $text Message part.
	 */
	public static function sentence( string $text ): string {
		$text = rtrim( trim( $text ), ' 	' );
		if ( '' === $text ) {
			return '';
		}
		return 1 === preg_match( '/[.!?…]$/u', $text ) ? $text : $text . '.';
	}

	/**
	 * Active blocking conflicts.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function blocking(): array {
		return array_values(
			array_filter(
				$this->evaluate(),
				static fn( array $row ): bool => $row['active'] && $row['blocking']
			)
		);
	}

	/**
	 * Active plugin files (site + network) after filter `vextra/core/compat/active_plugins` (tests simulate a plugin here).
	 *
	 * @return string[]
	 */
	public function active_plugins(): array {
		$list = (array) get_option( 'active_plugins', [] );
		if ( is_multisite() ) {
			$list = array_merge( $list, array_keys( (array) get_site_option( 'active_sitewide_plugins', [] ) ) );
		}

		/**
		 * Filters the active plugin list used by conflict detection (default: site + network active plugins).
		 *
		 * @param string[] $list Plugin files like `wordpress-seo/wp-seo.php`.
		 */
		$filtered = apply_filters( 'vextra/core/compat/active_plugins', $list );
		return is_array( $filtered ) ? array_values( array_filter( $filtered, 'is_string' ) ) : array_values( array_filter( $list, 'is_string' ) );
	}

	/**
	 * Run a detector; any Throwable counts as "no conflict".
	 *
	 * @param array<string,mixed> $rule Normalised rule.
	 * @return false|string False = no conflict; string = detail ('' when none).
	 */
	private function detect( array $rule ) {
		try {
			$result = ( $rule['detector'] )();
		} catch ( \Throwable $e ) {
			return false;
		}
		if ( is_string( $result ) ) {
			return $result;
		}
		return $result ? '' : false;
	}

	/**
	 * Resolve a string-or-callable text.
	 *
	 * @param mixed $text String or callable returning a string.
	 */
	private function text( $text ): string {
		if ( is_callable( $text ) ) {
			$text = $text();
		}
		return is_scalar( $text ) ? (string) $text : '';
	}

	/**
	 * SEC-071: Woo lets a guest create an account at checkout or on the thank-you page (the "e-mail already registered" answer is an enumeration oracle).
	 *
	 * @return string|false The option names that are on, or false.
	 */
	private function detect_checkout_signup() {
		$on = [];
		// Woo's own defaults when the option row is absent: sign-up at checkout no, account offer on the thank-you page YES.
		foreach ( [
			'woocommerce_enable_signup_and_login_from_checkout' => 'no',
			'woocommerce_enable_delayed_account_creation' => 'yes',
		] as $name => $default ) {
			if ( 'yes' === (string) get_option( $name, $default ) ) {
				$on[] = $name;
			}
		}
		return array() === $on ? false : implode( ', ', $on );
	}

	/**
	 * TASK-052a: Woo account options that differ from the Account baseline (`Account\Cli::BASELINE`), only while the module runs.
	 *
	 * @return string|false Option names that differ, or false.
	 */
	private function detect_account_settings() {
		if ( ! $this->module_active( 'account' ) ) {
			return false;
		}
		$diff = [];
		foreach ( \Vextra\Core\Account\Cli::BASELINE as $name => $want ) {
			if ( (string) get_option( $name, '' ) !== $want ) {
				$diff[] = $name;
			}
		}
		return array() === $diff ? false : implode( ', ', $diff );
	}

	/**
	 * TASK-052a round 3: Woo 11 customer e-mail verification re-enabled (its mail setting not `no`) or its order-linking callback hooked again.
	 *
	 * @return string|false What is on, or false.
	 */
	private function detect_woo_email_verification() {
		$woo = Plugin::instance()->integration( 'woocommerce' );
		if ( ! $woo instanceof WooCommerce || ! $woo->is_available() || ! $this->module_active( 'account' ) ) {
			return false;
		}
		$on       = [];
		$settings = get_option( WooCommerce::EMAIL_VERIFICATION_OPTION, [] );
		if ( 'no' !== ( is_array( $settings ) && isset( $settings['enabled'] ) ? (string) $settings['enabled'] : 'yes' ) ) {
			$on[] = WooCommerce::EMAIL_VERIFICATION_OPTION . '[enabled]';
		}
		if ( $woo->email_verification_links_orders() ) {
			$on[] = 'woocommerce_customer_email_verified -> wc_update_new_customer_past_orders';
		}
		return array() === $on ? false : implode( ', ', $on );
	}

	/**
	 * Matching active plugin folders.
	 *
	 * @param string[] $slugs Plugin folder slugs.
	 * @return false|string Comma-separated matched slugs, false when none.
	 */
	private function detect_plugins( array $slugs ) {
		$found = [];
		foreach ( $this->active_plugins() as $file ) {
			$slug = str_contains( $file, '/' ) ? (string) strtok( $file, '/' ) : preg_replace( '/\.php$/', '', $file );
			if ( in_array( $slug, $slugs, true ) ) {
				$found[] = $slug;
			}
		}
		return array() === $found ? false : implode( ', ', array_unique( $found ) );
	}

	/**
	 * Our module runs (enabled and not yielded). Admin / CLI only callers.
	 *
	 * @param string $id Module id.
	 */
	private function module_active( string $id ): bool {
		$modules = Plugin::instance()->modules();
		return isset( $modules[ $id ] ) && $modules[ $id ]->is_enabled() && ! in_array( $id, $this->yielded, true );
	}

	/**
	 * R1 (ADR-011): Rank Math owns the redirect of an edited post/page/product/term; the setting must be ON.
	 */
	private function detect_rankmath_post_redirect(): bool {
		$rank = Plugin::instance()->integration( 'rankmath' );
		if ( ! $rank instanceof RankMath || ! $rank->is_available() || ! $this->module_active( 'seo' ) ) {
			return false;
		}
		return ! $this->is_on( $rank->setting( 'general.redirections_post_redirect', 'off' ) );
	}

	/**
	 * Password-protected posts / products are `noindex` (their URL stays reachable, but must not enter the index).
	 */
	private function detect_rankmath_password_noindex(): bool {
		$rank = Plugin::instance()->integration( 'rankmath' );
		if ( ! $rank instanceof RankMath || ! $rank->is_available() || ! $this->module_active( 'seo' ) ) {
			return false;
		}
		return ! $this->is_on( $rank->setting( 'titles.noindex_password_protected', 'off' ) );
	}

	/**
	 * Attachment pages must 301 to the parent (setting ON) and orphans to the site home (never a copied local host).
	 *
	 * @return false|string The offending value.
	 */
	private function detect_rankmath_attachment_redirect() {
		$rank = Plugin::instance()->integration( 'rankmath' );
		if ( ! $rank instanceof RankMath || ! $rank->is_available() || ! $this->module_active( 'seo' ) ) {
			return false;
		}
		if ( ! $this->is_on( $rank->setting( 'general.attachment_redirect_urls', 'off' ) ) ) {
			return 'attachment_redirect_urls = off';
		}
		$default = $rank->setting( 'general.attachment_redirect_default', '' );
		$default = is_string( $default ) ? trim( $default ) : '';
		if ( ! self::same_home( $default, home_url( '/' ) ) ) {
			return 'attachment_redirect_default = ' . ( '' === $default ? '(empty)' : $default );
		}
		return false;
	}

	/**
	 * Same site home: scheme, host (case-insensitive) and trailing slash are ignored; a path must match.
	 *
	 * @param string $a URL.
	 * @param string $b URL.
	 */
	public static function same_home( string $a, string $b ): bool {
		$norm = static function ( string $url ): string {
			$parts = wp_parse_url( trim( $url ) );
			if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
				return '';
			}
			return strtolower( (string) $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . '/' . trim( (string) ( $parts['path'] ?? '' ), '/' );
		};
		$x    = $norm( $a );
		return '' !== $x && $x === $norm( $b );
	}

	/**
	 * Rank Math "on" value.
	 *
	 * @param mixed $value Setting value.
	 */
	private function is_on( $value ): bool {
		return true === $value || in_array( (string) $value, [ 'on', '1', 'yes' ], true );
	}

	/**
	 * Staff 2FA launch gate: Two Factor is not active, or staff accounts have no second factor (detail = logins).
	 *
	 * @return false|string
	 */
	private function detect_staff_without_two_factor() {
		if ( ! $this->module_active( 'security' ) ) {
			return false;
		}
		$staff = TwoFactorPolicy::staff_without_two_factor();
		if ( null === $staff ) {
			return __( 'плагін «Two Factor» не активний', 'vextra-core' );
		}
		if ( array() === $staff ) {
			return false;
		}
		return implode( ', ', array_slice( $staff, 0, 10 ) ) . ( count( $staff ) > 10 ? '…' : '' );
	}

	/**
	 * Reviews policy: a stored option differs from the policy or something filters the effective value away (detail = option names).
	 *
	 * @return false|string
	 */
	private function detect_reviews_policy() {
		if ( ! $this->module_active( 'reviews' ) ) {
			return false;
		}
		$bad = array_unique( array_merge( array_keys( ReviewOptions::drift() ), array_keys( ReviewOptions::overridden() ) ) );
		return array() === $bad ? false : implode( ', ', array_slice( $bad, 0, 10 ) ) . ( count( $bad ) > 10 ? '…' : '' );
	}

	/**
	 * Products whose rating counter says reviews exist while no approved review does (SEO: phantom AggregateRating).
	 *
	 * @return string|false
	 */
	private function detect_phantom_ratings() {
		$woo = Plugin::instance()->integration( 'woocommerce' );
		if ( ! $this->module_active( 'reviews' ) || ! $woo instanceof WooCommerce ) {
			return false;
		}
		$ids = $woo->products_with_phantom_ratings( 20 );
		return array() === $ids ? false : '#' . implode( ', #', $ids );
	}

	/**
	 * Author archives are on in Rank Math while the Security module answers 404 for them (a login slug can still reach the index).
	 */
	private function detect_author_archives(): bool {
		$rank = Plugin::instance()->integration( 'rankmath' );
		if ( ! $rank instanceof RankMath || ! $rank->is_available() || ! $this->module_active( 'security' ) ) {
			return false;
		}
		$value = $rank->setting( 'titles.disable_author_archives', 'off' );
		return ! ( true === $value || in_array( (string) $value, [ 'on', '1', 'yes' ], true ) );
	}

	/**
	 * R7: Rank Math robots.txt editor content replaces the text the Guard rules are merged into.
	 */
	private function detect_rankmath_robots_editor(): bool {
		$rank = Plugin::instance()->integration( 'rankmath' );
		if ( ! $rank instanceof RankMath || ! $rank->is_available() || ! $this->module_active( 'guard' ) ) {
			return false;
		}
		$value = $rank->setting( 'general.robots_txt_content', '' );
		return is_string( $value ) && '' !== trim( $value );
	}
}
