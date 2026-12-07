<?php
/**
 * Order language: stores `_vx_order_lang` on every new order and sends order-bound emails in that language.
 *
 * Hooks (verified in WC 11.3.0): classic checkout `woocommerce_checkout_create_order` ( $order, $data );
 * Store API `woocommerce_store_api_checkout_update_order_meta` ( $order ). In AJAX / REST requests Polylang has no front-end
 * language, so the language comes from the HTTP referer URL (same-host, validated by wp_get_referer()), then the current language.
 *
 * Emails: order-bound `*_notification` triggers are wrapped in `switch_to_locale( order locale )` at priority 1 and
 * `restore_previous_locale()` at priority 999, so admin- and cron-initiated mails use the customer language.
 *
 * Subject + heading (TASK-046): the default texts are re-resolved at send time under the order locale (filters `woocommerce_email_subject_{id}`
 * / `woocommerce_email_heading_{id}`) unless the owner customised them in WooCommerce > Settings > Emails (a customised string is kept as saved).
 * Admin e-mails (new / cancelled / failed order) are addressed to the (Ukrainian) store owner: their trigger is re-registered inside a locale
 * switch to the site default language, so the WHOLE admin mail (subject, heading, body) stays Ukrainian for any order language.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Multilang;

use Vextra\Core\Integrations\Polylang\Polylang;

final class OrderLanguage {

	public const META = '_vx_order_lang';

	/**
	 * Order-bound notification hooks (suffix `_notification` is already included).
	 */
	private const EMAIL_HOOKS = [
		'woocommerce_order_status_pending_to_processing_notification',
		'woocommerce_order_status_pending_to_completed_notification',
		'woocommerce_order_status_pending_to_on-hold_notification',
		'woocommerce_order_status_failed_to_processing_notification',
		'woocommerce_order_status_failed_to_completed_notification',
		'woocommerce_order_status_failed_to_on-hold_notification',
		'woocommerce_order_status_cancelled_to_processing_notification',
		'woocommerce_order_status_cancelled_to_completed_notification',
		'woocommerce_order_status_cancelled_to_on-hold_notification',
		'woocommerce_order_status_on-hold_to_processing_notification',
		'woocommerce_order_status_processing_to_cancelled_notification',
		'woocommerce_order_status_on-hold_to_cancelled_notification',
		'woocommerce_order_status_processing_to_failed_notification',
		'woocommerce_order_status_on-hold_to_failed_notification',
		'woocommerce_order_status_completed_notification',
		'woocommerce_order_status_refunded_notification',
		'woocommerce_order_fully_refunded_notification',
		'woocommerce_order_partially_refunded_notification',
		'woocommerce_new_customer_note_notification',
	];

	/**
	 * E-mail ids whose default subject / heading are re-resolved under the active locale.
	 */
	private const TEXT_EMAIL_IDS = [
		'customer_processing_order',
		'customer_completed_order',
		'customer_on_hold_order',
		'customer_refunded_order',
		'customer_partially_refunded_order',
		'customer_note',
		'customer_failed_order',
		'customer_invoice',
		'new_order',
		'cancelled_order',
		'failed_order',
	];

	/**
	 * Admin-bound e-mail ids (always in the site default language).
	 */
	private const ADMIN_EMAIL_IDS = [ 'new_order', 'cancelled_order', 'failed_order' ];

	/**
	 * Polylang adapter.
	 *
	 * @var Polylang
	 */
	private Polylang $polylang;

	/**
	 * Admin triggers already wrapped (`hook|email id`).
	 *
	 * @var bool[]
	 */
	private array $wrapped = [];

	/**
	 * Whether a locale switch is open per nested notification.
	 *
	 * @var bool[]
	 */
	private array $switched = [];

	/**
	 * Gateway texts replaced per open switch (restored with it).
	 *
	 * @var array<int,array<string,array<string,mixed>>>
	 */
	private array $gateway_stack = [];

	public function __construct( Polylang $polylang ) {
		$this->polylang = $polylang;
	}

	/**
	 * Whether the admin e-mail-log note is being built in the site locale (restored by `end_admin_note()`).
	 *
	 * @var bool
	 */
	private bool $note_switched = false;

	/**
	 * Whether `begin_admin_note()` opened a locale switch (undone by `end_admin_note()`).
	 *
	 * @var bool
	 */
	private bool $note_locale = false;

	public function register(): void {
		// TASK-057 F3: the "Email X sent" order note is admin-facing = the admin (site default) locale, whole note, whatever the order language.
		add_filter( 'woocommerce_email_log_add_order_note', [ $this, 'begin_admin_note' ], 999 );
		add_filter( 'woocommerce_new_order_note_data', [ $this, 'end_admin_note' ], 999 );
		add_action( 'woocommerce_checkout_create_order', [ $this, 'store' ] );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', [ $this, 'store' ] );
		// TASK-055 A2: the Store API checkout request runs in the order language, so payment title, notes and e-mails are created in it.
		add_filter( 'rest_pre_dispatch', [ $this, 'enter_checkout_language' ], 10, 3 );

		foreach ( self::TEXT_EMAIL_IDS as $id ) {
			add_filter( 'woocommerce_email_subject_' . $id, [ $this, 'email_subject' ], 10, 3 );
			add_filter( 'woocommerce_email_heading_' . $id, [ $this, 'email_heading' ], 10, 3 );
			if ( ! in_array( $id, self::ADMIN_EMAIL_IDS, true ) ) {
				add_filter( 'woocommerce_email_additional_content_' . $id, [ $this, 'email_additional_content' ], 10, 3 );
			}
		}
		foreach ( self::EMAIL_HOOKS as $hook ) {
			add_action( $hook, [ $this, 'switch_locale' ], 1 );
			add_action( $hook, [ $this, 'restore_locale' ], 999 );
		}
	}

	/**
	 * Woo builds the e-mail log note (`Email "<title>" sent.`) right after this filter: open the site default locale so the frame is Ukrainian
	 * like the (init-time, Ukrainian) e-mail title instead of a Russian frame around a Ukrainian title.
	 *
	 * @param mixed $enabled Whether the note is added.
	 * @return mixed
	 */
	public function begin_admin_note( $enabled ) {
		if ( true !== $enabled || $this->note_switched ) {
			return $enabled;
		}
		$locale = $this->polylang->locale_of( $this->polylang->default_language() );
		if ( '' === $locale ) {
			return $enabled;
		}
		$this->note_switched = true;
		$this->note_locale   = get_locale() !== $locale && switch_to_locale( $locale );
		// WooCommerce ships no Ukrainian pack for these three strings (they would print in English); Ukrainian site language only.
		if ( 0 === strpos( $locale, 'uk' ) ) {
			add_filter( 'gettext', [ $this, 'note_strings' ], 10, 3 );
		}
		return $enabled;
	}

	/**
	 * Ukrainian text of the e-mail log note strings (only registered while the note is built).
	 *
	 * @param mixed $translation Translated text.
	 * @param mixed $text        Source text.
	 * @param mixed $domain      Text domain.
	 * @return mixed
	 */
	public function note_strings( $translation, $text = '', $domain = '' ) {
		if ( 'woocommerce' !== $domain || ! is_string( $text ) ) {
			return $translation;
		}
		$map = [
			'Email "%s" sent.'                   => 'Лист «%s» надіслано.',
			'Email "%1$s" failed to send: %2$s.' => 'Лист «%1$s» не вдалося надіслати: %2$s.',
			'Email "%s" failed to send.'         => 'Лист «%s» не вдалося надіслати.',
		];
		return $map[ $text ] ?? $translation;
	}

	/**
	 * The note is created: back to the previous locale (no-op unless `begin_admin_note()` switched).
	 *
	 * @param mixed $data Comment data (returned unchanged).
	 * @return mixed
	 */
	public function end_admin_note( $data ) {
		if ( $this->note_switched ) {
			$this->note_switched = false;
			remove_filter( 'gettext', [ $this, 'note_strings' ], 10 );
			if ( $this->note_locale ) {
				restore_previous_locale();
				$this->note_locale = false;
			}
		}
		return $data;
	}

	/**
	 * Save the language on the order (HPOS-safe, meta only).
	 *
	 * @param mixed $order Order being created.
	 */
	public function store( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$lang = $this->detect();
		if ( '' !== $lang ) {
			$order->update_meta_data( self::META, $lang );
		}
	}

	/**
	 * Open the order locale before an email trigger runs.
	 *
	 * @param mixed $payload Order ID, or the args array of the customer-note hook.
	 */
	public function switch_locale( $payload = null ): void {
		$this->wrap_admin_triggers( (string) current_filter() );
		$opened = false;
		$locale = $this->locale_for( $payload );
		$prev   = [];
		if ( '' !== $locale && get_locale() !== $locale ) {
			$opened = (bool) switch_to_locale( $locale );
			if ( $opened ) {
				$prev = $this->localize_gateways();
			}
		}
		$this->switched[]      = $opened;
		$this->gateway_stack[] = $prev;
	}

	/**
	 * Store API checkout (REST, no Polylang front-end language): enter the order language before the order is built.
	 * Language source = the same as `_vx_order_lang` (`detect()`: same-host referer resolved by Polylang to a configured language, never a client value).
	 *
	 * @param mixed $result  Pre-dispatch result (passed through).
	 * @param mixed $server  REST server (unused).
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function enter_checkout_language( $result, $server = null, $request = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( ! $request instanceof \WP_REST_Request || 0 !== strpos( $request->get_route(), '/wc/store/v1/checkout' ) ) {
			return $result;
		}
		$locale = $this->polylang->locale_of( $this->detect() );
		if ( '' === $locale ) {
			return $result;
		}
		if ( get_locale() !== $locale ) {
			switch_to_locale( $locale );
		}
		// Gateway texts are frozen in the site default language at WooCommerce init; something else may already have switched the locale, so compare with that.
		if ( $locale !== $this->polylang->locale_of( $this->polylang->default_language() ) ) {
			$this->localize_gateways();
		}
		return $result;
	}

	/**
	 * Gateway title / description / instructions are read once at WooCommerce init (site language) and frozen on the gateway object.
	 * Re-resolve them under the active locale on a hook-less clone (settings re-read, so a text the owner saved is kept as saved) and
	 * apply them to the live object. Returns the previous values for `restore_gateways()`.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function localize_gateways(): array {
		$prev = [];
		if ( ! function_exists( 'WC' ) || ! WC() || ! method_exists( WC(), 'payment_gateways' ) ) {
			return $prev;
		}
		$gateways = WC()->payment_gateways();
		if ( ! is_object( $gateways ) || ! method_exists( $gateways, 'payment_gateways' ) ) {
			return $prev;
		}
		foreach ( (array) $gateways->payment_gateways() as $id => $gateway ) {
			if ( ! $gateway instanceof \WC_Payment_Gateway || 'yes' !== $gateway->enabled ) {
				continue;
			}
			$fresh              = clone $gateway;
			$fresh->form_fields = [];
			$fresh->settings    = [];
			$fresh->init_form_fields();
			$fresh->init_settings();
			foreach ( [ 'title', 'description', 'instructions' ] as $prop ) {
				if ( ! property_exists( $gateway, $prop ) || ! isset( $fresh->form_fields[ $prop ] ) ) {
					continue;
				}
				$prev[ (string) $id ][ $prop ] = $gateway->$prop;
				$gateway->$prop                = $fresh->get_option( $prop );
			}
		}
		return $prev;
	}

	/**
	 * Put back gateway texts changed by `localize_gateways()`.
	 *
	 * @param array<string,array<string,mixed>> $prev Previous values per gateway id.
	 */
	private function restore_gateways( array $prev ): void {
		if ( [] === $prev || ! function_exists( 'WC' ) || ! WC() ) {
			return;
		}
		foreach ( (array) WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
			foreach ( $prev[ (string) $id ] ?? [] as $prop => $value ) {
				$gateway->$prop = $value;
			}
		}
	}

	/**
	 * Additional content: the Woo default re-resolved in the active locale (text saved by the owner is kept).
	 *
	 * @param mixed $content Formatted content.
	 * @param mixed $order_or_object Order / object (unused).
	 * @param mixed $email   WC_Email.
	 * @return mixed
	 */
	public function email_additional_content( $content, $order_or_object = null, $email = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( $email instanceof \WC_Email && method_exists( $email, 'get_default_additional_content' ) && ! $this->is_customised( $email, 'additional_content' ) ) {
			return $email->format_string( $email->get_default_additional_content() );
		}
		return $content;
	}

	/**
	 * Subject: the Woo default re-resolved in the active locale (a customised subject is kept).
	 *
	 * @param mixed $subject Formatted subject.
	 * @param mixed $order_or_object Order / object (unused).
	 * @param mixed $email   WC_Email.
	 * @return mixed
	 */
	public function email_subject( $subject, $order_or_object = null, $email = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( $email instanceof \WC_Email && ! $this->is_customised( $email, 'subject' ) ) {
			return $email->format_string( $email->get_default_subject() );
		}
		return $subject;
	}

	/**
	 * Heading: the Woo default re-resolved in the active locale (a customised heading is kept).
	 *
	 * @param mixed $heading Formatted heading.
	 * @param mixed $order_or_object Order / object (unused).
	 * @param mixed $email   WC_Email.
	 * @return mixed
	 */
	public function email_heading( $heading, $order_or_object = null, $email = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( $email instanceof \WC_Email && ! $this->is_customised( $email, 'heading' ) ) {
			return $email->format_string( $email->get_default_heading() );
		}
		return $heading;
	}

	/**
	 * Whether the store owner saved their own text for a field. The email object's `get_option()` is not usable for this: it falls back to a
	 * default string translated when the form fields were first built (in whatever language that was), so the stored option is read directly.
	 *
	 * @param \WC_Email $email E-mail.
	 * @param string    $field Field key (`subject` / `heading`).
	 */
	private function is_customised( \WC_Email $email, string $field ): bool {
		$saved = get_option( $email->get_option_key(), [] );
		return is_array( $saved ) && isset( $saved[ $field ] ) && '' !== trim( (string) $saved[ $field ] );
	}

	/**
	 * Re-register the triggers of the admin e-mails of this notification hook inside a switch to the site default locale.
	 * Runs at priority 1 of the hook (WooCommerce has instantiated its mailer by then); idempotent per hook + e-mail.
	 *
	 * @param string $hook Current notification hook.
	 */
	private function wrap_admin_triggers( string $hook ): void {
		if ( '' === $hook || ! function_exists( 'WC' ) || ! WC() || ! method_exists( WC(), 'mailer' ) ) {
			return;
		}
		$default = $this->polylang->locale_of( $this->polylang->default_language() );
		if ( '' === $default ) {
			return;
		}
		foreach ( (array) WC()->mailer()->get_emails() as $email ) {
			if ( ! $email instanceof \WC_Email || ! in_array( $email->id, self::ADMIN_EMAIL_IDS, true ) || isset( $this->wrapped[ $hook . '|' . $email->id ] ) ) {
				continue;
			}
			$priority = has_action( $hook, [ $email, 'trigger' ] );
			if ( false === $priority ) {
				continue;
			}
			$this->wrapped[ $hook . '|' . $email->id ] = true;
			remove_action( $hook, [ $email, 'trigger' ], $priority );
			add_action(
				$hook,
				static function () use ( $email, $default ): void {
					$opened = get_locale() !== $default && (bool) switch_to_locale( $default );
					try {
						$email->trigger( ...func_get_args() );
					} finally {
						if ( $opened ) {
							restore_previous_locale();
						}
					}
				},
				(int) $priority,
				3
			);
		}
	}

	public function restore_locale(): void {
		$prev = array_pop( $this->gateway_stack );
		if ( array_pop( $this->switched ) ) {
			$this->restore_gateways( is_array( $prev ) ? $prev : [] );
			restore_previous_locale();
		}
	}

	/**
	 * Locale of the order referenced by the hook payload ('' when unknown).
	 *
	 * @param mixed $payload Order ID or args array.
	 */
	private function locale_for( $payload ): string {
		if ( is_array( $payload ) ) {
			$payload = $payload['order_id'] ?? 0;
		}
		$order_id = is_numeric( $payload ) ? (int) $payload : 0;
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return '';
		}
		$lang = (string) $order->get_meta( self::META, true );
		return '' === $lang ? '' : $this->polylang->locale_of( sanitize_key( $lang ) );
	}

	/**
	 * Language of the current checkout request.
	 */
	private function detect(): string {
		$lang = $this->polylang->request_language();
		return '' !== $lang ? $lang : $this->polylang->default_language();
	}
}
