# Темы и общие шаблоны

Краткая шпаргалка по папке `themes/`.

## Что здесь лежит

- `default/` — базовая тема. Из неё всегда берутся админка, вход/регистрация, ошибки и
  страницы обслуживания; остальные темы наследуют её шаблоны как fallback.
- `habra/`, `journal/`, `medium/`, `minimal/`, `notebook/` — публичные темы.
- `_shared/` — **не тема** и без `theme.json`. Общие Twig-секции, доступные через
  namespace `@shared`.

Активная тема задаётся настройкой `site.theme`. Если тема удалена или её `theme.json`
некорректен, используется `default`.

## Как выбирается шаблон

`App\Services\Themes\ViewFinder` ищет шаблон по цепочке:

1. активная тема;
2. её родитель из `theme.json` (`parent`), если указан;
3. `themes/default`;
4. `resources/views`, если папка существует.

Поэтому тема переопределяет только нужные файлы. Шаблоны `auth/*`, `admin/*`, `errors/*`
и `maintenance.twig` тема переопределить не может.

## Общие Twig-секции

Если одинаковый блок нужен нескольким темам, выносите его в
`themes/_shared/blog/sections/<имя>.twig` и подключайте через `@shared`:

```twig
{% extends 'layout.twig' %}

{% block content %}
{% include '@shared/blog/sections/archive.twig' %}
{% endblock %}
```

Сейчас в `_shared` лежат:

- `blog/parts/pager.twig` — общий пагинатор;
- `blog/sections/archive.twig`, `author.twig`, `categories.twig`, `category.twig`,
  `contact.twig`, `page.twig`, `search.twig`, `subscribe.twig`, `tag.twig` — общие
  секции страниц, используемые `medium` и `minimal`.

Правила:

- Общая секция не содержит `{% extends %}` и `{% block %}` — только разметку внутри
  блока `content`; каркас и `layout.twig` остаются у темы.
- Внутри общей секции обычные include (`blog/parts/...`) по-прежнему берутся из
  активной темы, затем из `default`.
- Не копируйте секцию в несколько тем: вынесите её в `_shared` и оставьте темам
  короткие обёртки.
- Если меняете общую секцию, проверьте все темы, которые её подключают.

## CSS тем

Общие файлы:

- `public/assets/css/layers.css` — порядок каскадных слоёв;
- `public/assets/css/public-base.css` — общие компоненты и утилиты;
- `public/assets/css/theme-base.css` — общий базовый CSS для `medium` и `minimal`.

Каскад для `medium` и `minimal`: `layers.css` → `public-base.css` → `/theme.css`
(токены) → `theme.css` темы → `theme-base.css` → `medium.css` / `minimal.css` →
`utilities.css`.

Правила:

- Уникальные стили темы держите в `themes/{slug}/assets/{theme}.css`.
- У `medium` и `minimal` общие правила лежат в `public/assets/css/theme-base.css`;
  `minimal.css` содержит только минимальные/уникальные правила. При изменении
  `theme-base.css` проверяйте обе темы.
- Свои правила оборачивайте в `@layer theme { … }`, не используйте `!important`
  для обхода каскада.
- Вендорский CSS храните отдельно: `themes/{slug}/assets/vendor/{имя}/…` и
  подключайте через `theme_asset('vendor/...')`.

## Статика темы

`theme_asset('файл.css')` ищет файл по цепочке: активная тема → родитель →
`themes/default/assets` → `public/assets`. Общие CSS-файлы из `public/assets`
подключайте через `asset()`.

## Проверка изменений

- `composer test:smoke` — HTTP-smoke админки и тем (в том числе рендер shared-секций
  `medium` и `minimal`);
- `composer check` — PHPStan, CS Fixer, unit-тесты и проверки слоёв;
- для шаблонных проверок, читающих исходники тем, учитывайте `@shared`-подключения.

Подробное руководство — `docs/themes.md`.
