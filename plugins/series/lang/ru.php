<?php

declare(strict_types=1);

return [
    'name' => 'Серия статей',
    'description' => 'Объединяет записи в цикл: блок «часть 3 из 7» с навигацией, шорткод [series] и страница серии /series/{slug}. Поля серии — в форме записи.',
    'settings_heading_label' => 'Заголовок блока',
    'settings_part_label' => 'Подпись части',
    'settings_part_help' => '{order} — номер части, {total} — сколько всего частей.',
    'settings_prev_label' => 'Ссылка «назад»',
    'settings_next_label' => 'Ссылка «вперёд»',
    'fields_title' => 'Серия статей',
    'fields_existing' => 'Выбрать существующую серию',
    'fields_existing_placeholder' => '— Новая серия или выберите из списка —',
    'fields_existing_hint' => 'При выборе серии название и адрес заполнятся автоматически.',
    'fields_existing_count' => 'в серии: {count}',
    'fields_series_title' => 'Название серии',
    'fields_series_title_placeholder' => 'Например: HLEB2 с нуля',
    'fields_series_title_hint' => 'Пустое поле убирает запись из серии.',
    'fields_series_slug' => 'Адрес серии',
    'fields_series_slug_placeholder' => 'hleb2-s-nulya',
    'fields_series_slug_hint' => 'Одинаковый адрес объединяет записи в один цикл. Пусто — соберётся из названия.',
    'fields_series_order' => 'Номер части',
    'page_intro' => 'Все части цикла — по порядку публикации.',
    'not_found' => 'Серия не найдена',
    'seo_description' => 'Серия «{title}»: {count} записей по порядку.',

    'defaults_heading' => 'Серия',
    'defaults_part' => 'Часть {order} из {total}',
    'defaults_prev' => 'Предыдущая часть',
    'defaults_next' => 'Следующая часть',
];
