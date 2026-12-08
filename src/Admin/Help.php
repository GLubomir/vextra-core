<?php
/**
 * Contextual help («Довідка») of the Vextra → Protovar screen: 5 tabs + sidebar. Plain translatable text, no assets.
 * The live-orders text only describes the legitimate switch-on procedure.
 *
 * @package Vextra\Core
 */

declare(strict_types=1);

namespace Vextra\Core\Admin;

final class Help {

	/**
	 * Register the tabs on the current screen (call from `load-{page hook}`).
	 */
	public static function add_tabs(): void {
		$screen = get_current_screen();
		if ( ! $screen instanceof \WP_Screen ) {
			return;
		}
		$tabs = [
			'vx-pv-overview'  => [
				__( 'Огляд і перше налаштування', 'vextra-core' ),
				[
					__( 'Інтеграція з Protovar: з\'єднання, каталог, націнка, замовлення, журнал. Сторінка «Огляд» показує стан одним поглядом.', 'vextra-core' ),
					__( 'Перше налаштування — чотири кроки: ключі та фіди (у wp-config.php), мапінг категорій, діапазони націнки, перший імпорт. Кожен крок показує, що зробити далі.', 'vextra-core' ),
					__( 'Ключі та адреси фідів ніколи не показуються в адмінці — лише «підключено».', 'vextra-core' ),
				],
			],
			'vx-pv-sync'      => [
				__( 'Синхронізація', 'vextra-core' ),
				[
					__( 'Каталог оновлюється за розкладом (Action Scheduler). Блок «Синхронізація каталогу» показує останній і наступний запуск.', 'vextra-core' ),
					__( 'Кнопка «Оновити зараз» ставить запуск у чергу — вона не виконується миттєво. У журналі підсумок: створено, оновлено, без змін, зникли з фіду.', 'vextra-core' ),
				],
			],
			'vx-pv-statuses'  => [
				__( 'Статуси замовлень', 'vextra-core' ),
				[
					__( 'Є два статуси: статус магазину (WooCommerce) і статус у Protovar: new → confirmed → shipped → received.', 'vextra-core' ),
					__( 'refused, returned, cancelled — завершальні статуси. Статуси Protovar оновлюються опитуванням і вебхуками.', 'vextra-core' ),
				],
			],
			'vx-pv-attention' => [
				__( '«Потребує уваги»', 'vextra-core' ),
				[
					__( 'Замовлення не передане партнеру автоматично: не пройшла перевірка перед передачею, змішане замовлення (є товари не від Protovar) або збій API.', 'vextra-core' ),
					__( 'Відкрийте замовлення, перегляньте помилку, виправте дані й натисніть «Повторити» на вкладці «Замовлення» або в блоці замовлення.', 'vextra-core' ),
				],
			],
			'vx-pv-live'      => [
				__( 'Як увімкнути live', 'vextra-core' ),
				[
					__( 'Реальна передача замовлень вмикається свідомо і лише за всіх умов: константа VX_PROTOVAR_LIVE_ORDERS = true у wp-config.php; режим «live» на вкладці «Замовлення»; позначка підтвердження і слово LIVE; двофакторна автентифікація для адміністраторів.', 'vextra-core' ),
					__( 'Спочатку працюйте в режимі dry_run: замовлення лише перевіряються в Protovar, реальних замовлень не створюється.', 'vextra-core' ),
				],
			],
		];
		foreach ( $tabs as $id => $tab ) {
			$content = '';
			foreach ( $tab[1] as $p ) {
				$content .= '<p>' . esc_html( $p ) . '</p>';
			}
			$screen->add_help_tab(
				[
					'id'      => $id,
					'title'   => $tab[0],
					'content' => $content,
				]
			);
		}
		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'Докладніше', 'vextra-core' ) . '</strong></p><p>' . esc_html__( 'Технічний опис модуля: docs/system/modules/protovar.md у репозиторії теми.', 'vextra-core' ) . '</p>'
		);
	}
}
