<?php
/**
 * Composed summary templates (TASK-084). Data only: a closure, so the literal `__()` strings are evaluated in the CURRENT locale.
 *
 * `groups`    : top-level product category group (UA slug) -> slot-set key -> variants (msgid = Ukrainian; placeholders %1$s, %2$s follow the slots
 *               listed in the key). A group lists only the families it rewrites; every other family falls back to `default`.
 * `positions` : sentence order (1 what it is, 2 made of / size / colour, 3 set / use / brand). The first family of a position whose slots are ALL
 *               present and not used yet is taken; each slot is used once per block.
 * `group_map` : RU category slug -> UA group slug.
 * `local`     : local (free text) attribute label regexes -> slot.
 *
 * APPEND-ONLY after launch: the variant is `crc32( id : family ) % count`, so inserting or reordering variants reshuffles every product.
 * Grammar rule: a feed value stands only after a colon / dash, inside guillemets or as a number + unit, never where agreement is needed.
 * Filter `vextra/composed/templates` (array in / out) can replace everything.
 *
 * @package Vextra\Core
 */

return static function (): array {
	return [
		'groups'    => [
			'default'     => [
				'kind,volume'       => [
					/* translators: 1: type 2: volume */
					__( 'Тип — %1$s, об’єм — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: volume */
					__( 'Вид товару: «%1$s». Місткість — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: volume */
					__( 'Об’єм становить %2$s, тип — %1$s.', 'vextra-core' ),
					/* translators: 1: type 2: volume */
					__( 'Якщо коротко: %1$s, %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: volume */
					__( 'У характеристиках вказано тип — %1$s — та об’єм %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: volume */
					__( 'Об’єм %2$s: %1$s.', 'vextra-core' ),
					/* translators: 1: type 2: volume */
					__( 'Модель на %2$s — %1$s.', 'vextra-core' ),
				],
				'kind,material'     => [
					/* translators: 1: type 2: material */
					__( 'Тип — %1$s, матеріал — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: material */
					__( 'Вид товару: «%1$s». Виготовлено з матеріалу: %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: material */
					__( 'Матеріал — %2$s; тип товару — %1$s.', 'vextra-core' ),
					/* translators: 1: type 2: material */
					__( 'Якщо коротко: %1$s, матеріал — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: material */
					__( 'У характеристиках вказано тип — %1$s — та матеріал: %2$s.', 'vextra-core' ),
				],
				'kind,brand'        => [
					/* translators: 1: type 2: brand */
					__( 'Тип — %1$s, бренд — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: brand */
					__( 'Бренд — %2$s; вид товару: «%1$s».', 'vextra-core' ),
					/* translators: 1: type 2: brand */
					__( 'Торгова марка — %2$s, тип — %1$s.', 'vextra-core' ),
					/* translators: 1: type 2: brand */
					__( 'Якщо коротко: %1$s від бренду %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: brand */
					__( 'У характеристиках вказано тип — %1$s — і бренд %2$s.', 'vextra-core' ),
				],
				'kind,size'         => [
					/* translators: 1: type 2: size */
					__( 'Тип — %1$s, розмір — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: size */
					__( 'Вид товару: «%1$s». Габарити — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: size */
					__( 'Розмір — %2$s; тип — %1$s.', 'vextra-core' ),
					/* translators: 1: type 2: size */
					__( 'Коротко: тип — %1$s, розмір %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: size */
					__( 'У характеристиках вказано тип — %1$s — та розмір %2$s.', 'vextra-core' ),
				],
				'material,volume'   => [
					/* translators: 1: material 2: volume */
					__( 'Матеріал — %1$s, об’єм — %2$s.', 'vextra-core' ),
					/* translators: 1: material 2: volume */
					__( 'Виготовлено з матеріалу: %1$s. Об’єм — %2$s.', 'vextra-core' ),
					/* translators: 1: material 2: volume */
					__( 'Об’єм %2$s, матеріал — %1$s.', 'vextra-core' ),
					/* translators: 1: material 2: volume */
					__( 'Вказано матеріал — %1$s — і місткість %2$s.', 'vextra-core' ),
					/* translators: 1: material 2: volume */
					__( 'Основні параметри: матеріал — %1$s; об’єм — %2$s.', 'vextra-core' ),
				],
				'material,colour'   => [
					/* translators: 1: material 2: colour */
					__( 'Матеріал — %1$s, колір — %2$s.', 'vextra-core' ),
					/* translators: 1: material 2: colour */
					__( 'Колір — %2$s; виготовлено з матеріалу: %1$s.', 'vextra-core' ),
					/* translators: 1: material 2: colour */
					__( 'Основні параметри: матеріал — %1$s; колір — %2$s.', 'vextra-core' ),
					/* translators: 1: material 2: colour */
					__( 'Матеріал: %1$s; колір: %2$s.', 'vextra-core' ),
					/* translators: 1: material 2: colour */
					__( 'Колірне рішення — %2$s, матеріал — %1$s.', 'vextra-core' ),
				],
				'volume,colour'     => [
					/* translators: 1: volume 2: colour */
					__( 'Об’єм — %1$s, колір — %2$s.', 'vextra-core' ),
					/* translators: 1: volume 2: colour */
					__( 'Колір — %2$s; об’єм — %1$s.', 'vextra-core' ),
					/* translators: 1: volume 2: colour */
					__( 'Місткість — %1$s, колірне рішення — %2$s.', 'vextra-core' ),
					/* translators: 1: volume 2: colour */
					__( 'Вказано об’єм %1$s і колір: %2$s.', 'vextra-core' ),
					/* translators: 1: volume 2: colour */
					__( 'Основні параметри: об’єм — %1$s; колір — %2$s.', 'vextra-core' ),
				],
				'size,material'     => [
					/* translators: 1: size 2: material */
					__( 'Розмір — %1$s, матеріал — %2$s.', 'vextra-core' ),
					/* translators: 1: size 2: material */
					__( 'Габарити — %1$s; виготовлено з матеріалу: %2$s.', 'vextra-core' ),
					/* translators: 1: size 2: material */
					__( 'Матеріал — %2$s, розмір — %1$s.', 'vextra-core' ),
					/* translators: 1: size 2: material */
					__( 'Вказано розмір %1$s і матеріал: %2$s.', 'vextra-core' ),
					/* translators: 1: size 2: material */
					__( 'Основні параметри: розмір — %1$s; матеріал — %2$s.', 'vextra-core' ),
				],
				'colour'            => [
					/* translators: 1: colour */
					__( 'Колір — %1$s.', 'vextra-core' ),
					/* translators: 1: colour */
					__( 'Колірне рішення: %1$s.', 'vextra-core' ),
					/* translators: 1: colour */
					__( 'У характеристиках вказано колір: %1$s.', 'vextra-core' ),
					/* translators: 1: colour */
					__( 'Колір товару — %1$s.', 'vextra-core' ),
					/* translators: 1: colour */
					__( 'Колір виробу — %1$s.', 'vextra-core' ),
				],
				'volume'            => [
					/* translators: 1: volume */
					__( 'Об’єм — %1$s.', 'vextra-core' ),
					/* translators: 1: volume */
					__( 'Місткість: %1$s.', 'vextra-core' ),
					/* translators: 1: volume */
					__( 'У характеристиках вказано об’єм: %1$s.', 'vextra-core' ),
					/* translators: 1: volume */
					__( 'Об’єм виробу становить %1$s.', 'vextra-core' ),
					/* translators: 1: volume */
					__( 'Заявлена місткість — %1$s.', 'vextra-core' ),
				],
				'material'          => [
					/* translators: 1: material */
					__( 'Матеріал — %1$s.', 'vextra-core' ),
					/* translators: 1: material */
					__( 'Виготовлено з матеріалу: %1$s.', 'vextra-core' ),
					/* translators: 1: material */
					__( 'У характеристиках вказано матеріал: %1$s.', 'vextra-core' ),
					/* translators: 1: material */
					__( 'Матеріал виробу: %1$s.', 'vextra-core' ),
					/* translators: 1: material */
					__( 'Із чого зроблено: %1$s.', 'vextra-core' ),
				],
				'size'              => [
					/* translators: 1: size */
					__( 'Розмір — %1$s.', 'vextra-core' ),
					/* translators: 1: size */
					__( 'Габарити: %1$s.', 'vextra-core' ),
					/* translators: 1: size */
					__( 'У характеристиках вказано розмір: %1$s.', 'vextra-core' ),
					/* translators: 1: size */
					__( 'Розміри виробу — %1$s.', 'vextra-core' ),
					/* translators: 1: size */
					__( 'Заявлені габарити — %1$s.', 'vextra-core' ),
				],
				'set_count,purpose' => [
					/* translators: 1: set count phrase 2: purpose */
					__( 'У комплекті — %1$s; призначення — %2$s.', 'vextra-core' ),
					/* translators: 1: set count phrase 2: purpose */
					__( 'Комплектація: %1$s. Призначення: %2$s.', 'vextra-core' ),
					/* translators: 1: set count phrase 2: purpose */
					__( 'Призначення — %2$s; у комплекті %1$s.', 'vextra-core' ),
					/* translators: 1: set count phrase 2: purpose */
					__( 'Кількість у комплекті — %1$s, сфера використання: %2$s.', 'vextra-core' ),
					/* translators: 1: set count phrase 2: purpose */
					__( 'Продається набором: %1$s. Використання — %2$s.', 'vextra-core' ),
				],
				'set_count'         => [
					/* translators: 1: set count phrase */
					__( 'У комплекті — %1$s.', 'vextra-core' ),
					/* translators: 1: set count phrase */
					__( 'Комплектація: %1$s.', 'vextra-core' ),
					/* translators: 1: set count phrase */
					__( 'Продається набором: %1$s.', 'vextra-core' ),
					/* translators: 1: set count phrase */
					__( 'Кількість у комплекті: %1$s.', 'vextra-core' ),
					/* translators: 1: set count phrase */
					__( 'В упаковці — %1$s.', 'vextra-core' ),
				],
				'purpose'           => [
					/* translators: 1: purpose */
					__( 'Призначення — %1$s.', 'vextra-core' ),
					/* translators: 1: purpose */
					__( 'Сфера використання: %1$s.', 'vextra-core' ),
					/* translators: 1: purpose */
					__( 'У характеристиках вказано призначення: %1$s.', 'vextra-core' ),
					/* translators: 1: purpose */
					__( 'Використання — %1$s.', 'vextra-core' ),
					/* translators: 1: purpose */
					__( 'За призначенням: %1$s.', 'vextra-core' ),
				],
				'purpose_for'       => [
					/* translators: 1: purpose (after the word for) */
					__( 'Підходить для: %1$s.', 'vextra-core' ),
					/* translators: 1: purpose (after the word for) */
					__( 'Підійде для: %1$s.', 'vextra-core' ),
					/* translators: 1: purpose (after the word for) */
					__( 'Використовується для: %1$s.', 'vextra-core' ),
					/* translators: 1: purpose (after the word for) */
					__( 'Для чого підходить: %1$s.', 'vextra-core' ),
					/* translators: 1: purpose (after the word for) */
					__( 'Де застосовувати: %1$s.', 'vextra-core' ),
				],
				'brand'             => [
					/* translators: 1: brand */
					__( 'Бренд — %1$s.', 'vextra-core' ),
					/* translators: 1: brand */
					__( 'Торгова марка: %1$s.', 'vextra-core' ),
					/* translators: 1: brand */
					__( 'У характеристиках вказано бренд: %1$s.', 'vextra-core' ),
					/* translators: 1: brand */
					__( 'Товар представлено під брендом «%1$s».', 'vextra-core' ),
					/* translators: 1: brand */
					__( 'Марка — %1$s.', 'vextra-core' ),
				],
			],
			'home-garden' => [
				'kind,volume'       => [
					/* translators: 1: type 2: volume */
					__( 'Для дому: %1$s об’ємом %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: volume */
					__( 'Для дому та саду: тип — %1$s, місткість — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: volume */
					__( 'Каталог «Дім і сад»: %1$s, об’єм — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: volume */
					__( 'Товар для дому. Тип — %1$s; об’єм — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: volume */
					__( 'Дім і сад: %1$s, %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: volume */
					__( 'Для домашнього вжитку: %1$s на %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: volume */
					__( 'Побутове: %1$s, %2$s.', 'vextra-core' ),
				],
				'kind,material'     => [
					/* translators: 1: type 2: material */
					__( 'Для дому: %1$s, матеріал — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: material */
					__( 'Дім і сад — %1$s; матеріал: %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: material */
					__( 'Товар для дому. Тип — %1$s; матеріал — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: material */
					__( 'Для дому та саду: %1$s. Матеріал — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: material */
					__( 'Домашній вжиток: %1$s; виготовлено з матеріалу: %2$s.', 'vextra-core' ),
				],
				'material,volume'   => [
					/* translators: 1: material 2: volume */
					__( 'Для дому: матеріал — %1$s, об’єм — %2$s.', 'vextra-core' ),
					/* translators: 1: material 2: volume */
					__( 'Дім і сад: виготовлено з матеріалу — %1$s; місткість %2$s.', 'vextra-core' ),
					/* translators: 1: material 2: volume */
					__( 'Місткість — %2$s; матеріал — %1$s. Для дому та саду.', 'vextra-core' ),
					/* translators: 1: material 2: volume */
					__( 'Товар для дому. Об’єм — %2$s, матеріал — %1$s.', 'vextra-core' ),
					/* translators: 1: material 2: volume */
					__( 'Побутові параметри: об’єм — %2$s; матеріал — %1$s.', 'vextra-core' ),
				],
				'set_count,purpose' => [
					/* translators: 1: set count phrase 2: purpose */
					__( 'Для дому: у комплекті — %1$s; призначення — %2$s.', 'vextra-core' ),
					/* translators: 1: set count phrase 2: purpose */
					__( 'Дім і сад. Комплектація: %1$s; призначення — %2$s.', 'vextra-core' ),
					/* translators: 1: set count phrase 2: purpose */
					__( 'Набір для дому: %1$s. Призначення — %2$s.', 'vextra-core' ),
					/* translators: 1: set count phrase 2: purpose */
					__( 'Призначення — %2$s. Кількість у комплекті: %1$s.', 'vextra-core' ),
					/* translators: 1: set count phrase 2: purpose */
					__( 'Побутове використання: %2$s; у комплекті %1$s.', 'vextra-core' ),
				],
			],
			'electronics' => [
				'kind,brand'      => [
					/* translators: 1: type 2: brand */
					__( 'Електроніка: тип — %1$s, бренд — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: brand */
					__( 'Бренд — %2$s; вид пристрою: «%1$s».', 'vextra-core' ),
					/* translators: 1: type 2: brand */
					__( 'У розділі «Електроніка» — %1$s від бренду %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: brand */
					__( 'Модель бренду %2$s; тип — %1$s.', 'vextra-core' ),
					/* translators: 1: type 2: brand */
					__( 'Пристрої: %1$s, торгова марка — %2$s.', 'vextra-core' ),
				],
				'kind,material'   => [
					/* translators: 1: type 2: material */
					__( 'Електроніка: тип — %1$s, матеріал — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: material */
					__( 'Тип — %1$s; у виготовленні вказано матеріал: %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: material */
					__( 'У розділі «Електроніка» — %1$s; матеріал — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: material */
					__( 'Пристрій типу «%1$s», матеріал — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: material */
					__( 'Матеріал — %2$s; тип пристрою — %1$s.', 'vextra-core' ),
				],
				'material,colour' => [
					/* translators: 1: material 2: colour */
					__( 'Електроніка: матеріал — %1$s, колір — %2$s.', 'vextra-core' ),
					/* translators: 1: material 2: colour */
					__( 'Колір пристрою — %2$s; матеріал — %1$s.', 'vextra-core' ),
					/* translators: 1: material 2: colour */
					__( 'У каталозі «Електроніка» — матеріал %1$s, колір %2$s.', 'vextra-core' ),
					/* translators: 1: material 2: colour */
					__( 'Зовнішній вигляд: колір — %2$s, матеріал — %1$s.', 'vextra-core' ),
					/* translators: 1: material 2: colour */
					__( 'Вказано матеріал — %1$s — і колір %2$s.', 'vextra-core' ),
				],
				'set_count'       => [
					/* translators: 1: set count phrase */
					__( 'Електроніка в комплекті — %1$s.', 'vextra-core' ),
					/* translators: 1: set count phrase */
					__( 'У наборі: %1$s.', 'vextra-core' ),
					/* translators: 1: set count phrase */
					__( 'Постачається в кількості: %1$s.', 'vextra-core' ),
					/* translators: 1: set count phrase */
					__( 'Склад комплекту — %1$s.', 'vextra-core' ),
					/* translators: 1: set count phrase */
					__( 'У коробці — %1$s.', 'vextra-core' ),
				],
			],
			'sport'       => [
				'kind,material'     => [
					/* translators: 1: type 2: material */
					__( 'Для спорту та відпочинку: %1$s, матеріал — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: material */
					__( 'У розділі «Спорт і відпочинок» — %1$s; матеріал: %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: material */
					__( 'Активний відпочинок. Тип — %1$s; матеріал — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: material */
					__( 'Матеріал — %2$s; тип товару для відпочинку — %1$s.', 'vextra-core' ),
					/* translators: 1: type 2: material */
					__( 'Спорт і відпочинок: %1$s, виготовлено з матеріалу — %2$s.', 'vextra-core' ),
				],
				'kind,size'         => [
					/* translators: 1: type 2: size */
					__( 'Для спорту та відпочинку: %1$s, розмір — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: size */
					__( 'У розділі «Спорт і відпочинок» — %1$s; габарити: %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: size */
					__( 'Активний відпочинок. Тип — %1$s; розмір — %2$s.', 'vextra-core' ),
					/* translators: 1: type 2: size */
					__( 'Розмір — %2$s; тип товару для відпочинку — %1$s.', 'vextra-core' ),
					/* translators: 1: type 2: size */
					__( 'Спорт і відпочинок: %1$s, розміри — %2$s.', 'vextra-core' ),
				],
				'material,colour'   => [
					/* translators: 1: material 2: colour */
					__( 'Для відпочинку: матеріал — %1$s, колір — %2$s.', 'vextra-core' ),
					/* translators: 1: material 2: colour */
					__( 'Колір — %2$s; матеріал — %1$s. Спорт і відпочинок.', 'vextra-core' ),
					/* translators: 1: material 2: colour */
					__( 'Спорт і відпочинок: виготовлено з матеріалу — %1$s; колір — %2$s.', 'vextra-core' ),
					/* translators: 1: material 2: colour */
					__( 'Матеріал — %1$s, колір — %2$s. Для активного відпочинку.', 'vextra-core' ),
					/* translators: 1: material 2: colour */
					__( 'Для активного відпочинку: колір — %2$s, матеріал — %1$s.', 'vextra-core' ),
				],
				'set_count,purpose' => [
					/* translators: 1: set count phrase 2: purpose */
					__( 'Для спорту та відпочинку: у комплекті — %1$s; призначення — %2$s.', 'vextra-core' ),
					/* translators: 1: set count phrase 2: purpose */
					__( 'Спорт і відпочинок. Комплектація: %1$s; призначення — %2$s.', 'vextra-core' ),
					/* translators: 1: set count phrase 2: purpose */
					__( 'Призначення — %2$s. У комплекті — %1$s.', 'vextra-core' ),
					/* translators: 1: set count phrase 2: purpose */
					__( 'Для активного відпочинку: %2$s; кількість у комплекті — %1$s.', 'vextra-core' ),
					/* translators: 1: set count phrase 2: purpose */
					__( 'У наборі %1$s; сфера використання — %2$s.', 'vextra-core' ),
				],
			],
		],
		'positions' => [
			1 => [ 'kind,volume', 'kind,material', 'kind,brand', 'kind,size' ],
			2 => [ 'material,volume', 'material,colour', 'volume,colour', 'size,material', 'colour', 'volume', 'material', 'size' ],
			3 => [ 'set_count,purpose', 'set_count', 'purpose', 'purpose_for', 'brand' ],
		],
		'group_map' => [
			'dom-i-sad'      => 'home-garden',
			'elektronika'    => 'electronics',
			'sport-i-otdykh' => 'sport',
		],
		'local'     => [
			'size'      => '/^(розмір|розміри|размер|размеры)(\s*\(?ш\s*[хx×]\s*в\)?)?$/iu',
			'set_count' => '/^(кількість\s+(в|у)\s+(упаковці|наборі|комплекті)|кількість\s+предметів|количество\s+в\s+(упаковке|наборе|комплекте))$/iu',
		],
	];
};
