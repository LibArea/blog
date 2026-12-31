# Темы

Тема — это папка в `themes/` с шаблонами Twig, манифестом `theme.json` и своей статикой.
Движок ищет шаблон сначала в активной теме, потом в `themes/default`, поэтому новая тема
может переопределить только то, что ей действительно нужно.

Краткая шпаргалка по папке и общим секциям — [`themes/README.md`](../themes/README.md).

- Активная тема хранится в настройке `site.theme` (`settings.setting_key`).
- Переключение — «Админка → Оформление»: там же установка из ZIP, удаление, акцент, шрифт, ширина и шапка.
- Если тема удалена или её манифест битый, движок молча возвращается к `default`.
- Админка, вход, регистрация, восстановление пароля и страницы ошибок всегда берутся из
  `themes/default`: тема отвечает только за публичную часть.

## Структура папки

```
themes/journal/
├── theme.json                 — манифест (обязателен, иначе тема не видна)
├── layout.twig                — общий каркас: <head>, шапка, подвал, блоки
├── index.twig                 — главная страница (лента)
├── blog/
│   ├── post.twig              — запись: текст, теги, «Читайте также», комментарии
│   ├── page.twig              — постоянная страница
│   ├── search.twig            — результаты поиска
│   ├── archive.twig           — архив за месяц
│   ├── category.twig          — категория
│   ├── tag.twig               — тег
│   ├── categories.twig        — список категорий
│   └── parts/
│       ├── list.twig          — карточка/строка записи в лентах
│       ├── comment-actions.twig — кнопки «Изменить»/«Удалить» и форма правки
│       └── reactions.twig     — лайки и реакции
└── assets/                    — статика темы (CSS, картинки, шрифты)
    ├── theme.css
    └── preview.png            — по желанию: превью для настроек
```

Имя папки = slug темы в `site.theme` и в `/theme-asset`.

Стороннюю статику темы (вендорский CSS, шрифты, библиотеки) держите в
`assets/vendor/{название}/` и не смешивайте с собственным `theme.css`:
например, в `notebook` так лежит `assets/vendor/twentyeleven/base.css` с лицензией
и README. Подключение — через `theme_asset('vendor/twentyeleven/base.css')`.

## Общие Twig-секции и CSS

`themes/_shared/` — не тема (у неё нет `theme.json`), а набор общих Twig-секций с
namespace `@shared`. Если одинаковый блок нужен нескольким темам, вынесите его в
`themes/_shared/blog/sections/<имя>.twig` и подключите из темы:

```twig
{% extends 'layout.twig' %}

{% block content %}
{% include '@shared/blog/sections/archive.twig' %}
{% endblock %}
```

Секция содержит только разметку внутри `content`, без `{% extends %}` и `{% block %}`;
каркас и `layout.twig` остаются у темы. Обычные include внутри неё (`blog/parts/...`)
по-прежнему ищутся в активной теме, затем в `default`.

Сейчас общие секции `contact`, `subscribe`, `page`, `archive`, `author`, `categories`,
`category`, `search`, `tag` используют темы `medium` и `minimal`. При изменении общей
секции проверяйте все темы, которые её подключают.

Для CSS у `medium` и `minimal` есть общий базовый файл
`public/assets/css/theme-base.css`: он подключается после `theme.css` темы и до
`medium.css` / `minimal.css`. Уникальные правила остаются в CSS конкретной темы; при
изменении общего файла проверяйте обе темы через smoke-тест.

## Базовый шаблон для плагинов

По умолчанию страницы плагинов расширяют `layout.twig` и используют общую шапку
и подвал активной темы. Все темы поддерживают единый контракт параметров:
`hide_sidebar => true` скрывает боковую колонку и добавляет обёртке контента
класс `page-shell--single`, а `wide_content => true` даёт рабочую область
шириной до 1280px через класс `page-shell--wide` (правило лежит в
`public/assets/css/public-base.css`, слой `components`, поэтому перекрывает
ограничения ширины конкретной темы). Темы при этом сохраняют свои классы
(`m-wrap`, `h-wrap--wide`, `j-shell` и т. п.).
Для автономной полноэкранной страницы без шапки, сайдбара и подвала темы в
`themes/default/layout-bare.twig` лежит минимальный HTML-каркас: плагин подключает
его через `{% extends 'layout-bare.twig' %}` и заполняет блоки `head`, `content`,
`scripts` (и при необходимости `body_class`); доступны хуки `head.end` и `footer.end`.
Активная тема может переопределить `layout-bare.twig`, если ей нужен свой каркас.

## Хуки в шаблонах темы

Публичная тема обязана оставлять точки расширения для плагинов (подробнее —
`docs/plugins.md`):

- в `layout.twig`: `do_action('header.start')`, `do_action('header.actions')`,
  `do_action('header.end')`, `do_action('footer.links')`, `do_action('head.end')`,
  `do_action('footer.end')`; меню строится через `menu_items()`, к которому уже применён
  фильтр `nav.items`;
- в карточке записи (`index.twig`/`parts/list.twig`/`parts/cards.twig`/`parts/entry.twig`):
  `do_action('entry.card.before', post)` и `do_action('entry.card.after', post)`;
- в шапке страницы-списка (главная, категория, тег, архив, поиск, категории, автор):
  `do_action('listing.header.before', context)` и `do_action('listing.header.after', context)`.
  Для пустой главной ленты вызывается `do_action('listing.empty', context)`; если плагин вернул HTML, он заменяет стандартное «Записей пока нет».

Меню пользователя и колокольчик уведомлений подключаются общими партиалами
`blog/parts/user-menu.twig` и `blog/parts/notifications-bell.twig`, а их поведение
обеспечивает `public/assets/js/theme.js` (открытие/закрытие, Escape, клик мимо).
Если у темы собственная тёмная схема, как у `notebook`, поставьте на `<html>`
атрибут `data-own-theme`: тогда `theme.js` не будет менять `data-theme`/`data-bs-theme`
и переключать цвета за тему. Ссылку RSS в подвале выводите последней, после
`do_action('footer.links')`, чтобы она оставалась самой правой.

## theme.json

```json
{
    "name": "Газета",
    "slug": "journal",
    "version": "1.0.0",
    "author": "Evgeny Konchik",
    "description": "Плотная двухколоночная тема с лентой и боковой колонкой.",
    "templates": ["layout", "index", "post", "search", "archive", "category", "tag", "categories"],
    "preview": "assets/preview.png",
    "parent": "default",
    "tokens": {
        "accent": "#b3541e",
        "bg": "#ffffff",
        "text": "#1c1b18",
        "muted": "#6b6660",
        "border": "#e3ddd3",
        "radius": "3px",
        "font": "Georgia, \"PT Serif\", serif",
        "width": "1080px"
    }
}
```

| Поле | Обязательно | Что это |
|---|---|---|
| `name` | да | Название в админке |
| `version` | нет | Показывается рядом с названием как `v1.0.0` |
| `author` | нет | Автор темы; в этом проекте указывается `Evgeny Konchik` |
| `description` | нет | Короткое описание в карточке темы |
| `templates` | нет | Список переопределённых шаблонов, справочно |
| `preview` | нет | Путь к картинке относительно папки темы |
| `parent` | нет | Тема-родитель: шаблоны и статика наследуются |
| `tokens` | нет | Дизайн-токены: `accent`, `bg`, `text`, `muted`, `border`, `radius`, `font`, `width` |

### Дочерние темы

Тема может наследовать другую: `"parent": "default"` в манифесте. Поиск идёт по цепочке
дочерняя → родитель → … → `default`, поэтому в дочерней теме достаточно положить только
изменённые шаблоны и статику. Цепочку считает `ThemeManager::chain()`, циклические ссылки
отбрасываются при разборе манифеста.

Дочернюю тему нельзя удалить, пока от неё наследуются другие: сначала удалите дочерние.
Базовую тему и активную удалить тоже нельзя.

### Дизайн-токены

`tokens` в `theme.json` — значения по умолчанию для CSS-переменных темы. Движок проверяет
ключи и формат значений (цвета `#hex` / `rgb()` / `hsl()`, размеры `px|rem|em|%`, шрифт —
только буквы, цифры, запятые и кавычки) и отдаёт их отдельным файлом по адресу `/theme.css`
(ссылка `?v={{ theme_css_version() }}` в layout темы), а не инлайн-стилем — так работает строгая
CSP без `'unsafe-inline'`:

```css
--theme-accent: #b3541e;
--theme-bg: #ffffff;
--theme-radius: 3px;
```

Настройка «Акцент» из админки (`design.accent`) задаёт `--m-accent-base` и имеет приоритет
над токеном `accent`. Остальные токены — запасной вариант для новых тем: старые темы их не
используют, поэтому включение токенов ничего не ломает.

`slug` из манифеста не используется: slug — это имя каталога. Если `preview` не задан,
движок ищет `preview.svg`, `preview.png`, `preview.jpg`, `preview.webp`, `screenshot.png`,
`screenshot.jpg` в корне темы. Превью отдаётся по `/admin/theme-preview/{slug}`.

### Логотипы

Логотип сайта — настройка `site.logo`, логотип категории — `taxonomies.logo_path`.
Оба хранятся как путь к картинке и выводятся через `image_path()`; тема сама
решает размер и место. `default`, `habra`, `notebook` и `minimal` показывают логотип
сайта в шапке, а логотипы категорий — в списке `/categories` и в заголовке категории.
`minimal` берёт логотип сайта, а если он не задан — аватар владельца (`owner_avatar()`).
Логотип категории должен быть не меньше 96×96 px: меньшие файлы админка
отклоняет, иначе они растягиваются и выглядят размытыми. Старые маленькие
логотипы выводятся в натуральную величину, без апскейла. Если логотип не задан,
остаётся текстовая ссылка.

Если в настройках аналитики выбрана страница политики, темы выводят ссылку на
неё в подвале.

### Возможности темы (`supports`)

Не всякая настройка оформления имеет смысл в любой теме: у `default` нет сайдбара,
у `habra` и `journal` — своих шрифтов и ширины колонки. Поэтому тема объявляет,
что она умеет:

```json
"supports": {
    "accent": true,
    "font": false,
    "width": false,
    "header": false,
    "masthead": true,
    "greeting": true,
    "cover": true,
    "progress": true,
    "sidebar": true
}
```

Ключи: `accent`, `font`, `width`, `header`, `masthead`, `greeting`, `cover`,
`progress`, `sidebar`. Если ключ не указан, берётся значение по умолчанию:
всё `true`, кроме `sidebar` — он `false`. Тема без манифеста сайдбар не получает.

Правила:

- форма «Оформление» в админке показывает только поддерживаемые поля активной темы;
  скрытые поля не сохраняются и не затирают значения других тем;
- шаблон проверяет возможность сам: `{% if theme_supports('sidebar') and setting('design.show_sidebar', '1') == '1' %}`;
- кнопка «Сбросить оформление» удаляет настройки `design.*`, и возвращаются значения
  по умолчанию из `Settings::DEFAULTS`;
- при смене темы значения `design.*` остаются в базе: вернулись на прежнюю тему —
  настройки снова действуют.
## Как выбирается шаблон

`App\Services\Themes\ViewFinder` собирает цепочку из трёх корней:

1. `themes/{active}/` — активная тема;
2. `themes/default/` — базовая тема и вся админка;
3. `resources/views/` — если эта папка есть в проекте.

Имя шаблона в контроллере задаётся относительно корня: `blog/post` → `blog/post.twig`.
Поэтому запись рендерится как `themes/{active}/blog/post.twig`, а если его нет — как
`themes/default/blog/post.twig`. То же для `include` и `extends`: `{% extends 'layout.twig' %}`
всегда подставит `layout.twig` из активной темы, а `{% include 'blog/parts/reactions.twig' %}`,
которого в теме нет, возьмётся из `default`.

Значит, минимальная тема может состоять из `layout.twig` и `index.twig`, но обычно
переопределяют `index.twig`, `blog/post.twig`, `blog/search.twig`, `blog/archive.twig`,
`blog/category.twig`, `blog/tag.twig`, `blog/categories.twig` и `blog/parts/list.twig`.
Шаблоны `blog/page.twig` можно не трогать — он придёт из базовой темы. А `auth/*`,
`admin/*`, `errors/*` и `maintenance.twig` тема переопределить не может: загрузчик всегда берёт
их из `themes/default` (`App\Services\Themes\ThemeTemplatePolicy`). Иначе сломанная или чужая
тема ломала бы вход и админку.

## Лейаут

`layout.twig` — единственный обязательный шаблон: его расширяют все страницы темы.

```twig
{% extends 'layout.twig' %}

{% block content %}
    ...
{% endblock %}
```

Доступные блоки:

| Блок | Где | Назначение |
|---|---|---|
| `vendor_head` | после `public-base.css`, до стилей темы | Внешние библиотеки страницы (Bootstrap на входе/регистрации) |
| `head` | внутри `<head>`, после стилей темы и `utilities.css` | Метатеги и стили плагинов/конкретной страницы |
| `content` | внутри `<main>` | Основное содержимое страницы |
| `scripts` | после общих скриптов | Подключение JS конкретной страницы |

Порядок стилей во всех темах одинаковый: `layers.css` → `public-base.css` →
`vendor_head` → `/theme.css` (токены) → `theme.css` темы → CSS конкретной темы →
`utilities.css` → `head`. У `medium` и `minimal` перед CSS конкретной темы
подключается общий `public/assets/css/theme-base.css`. Плагины подключают свои стили
в `head`.

Файлы разложены по каскадным слоям `@layer tokens, base, vendor, theme, components,
shared, utilities, plugins, overrides` (порядок объявляет `layers.css`). Слой `vendor`
нужен для Bootstrap и библиотек, `theme` — для CSS тем, `components` — для общих
компонентов, `shared` — для компонентов, которые должны перекрывать Bootstrap и тему,
`overrides` — для печати и `prefers-reduced-motion`; поэтому каскад не зависит от
специфичности и `!important`.

Собственный CSS темы оборачивайте в `@layer theme { … }`: тогда его правила
предсказуемо перекрывают `base` и `vendor`, но уступают `components`, `shared`,
`utilities` и `overrides` независимо от специфичности селекторов. Не используйте
`!important` и обходы специфичности (`html:root:root` и т. п.): для точечных правок
общих компонентов предназначен слой `shared`, для служебных переопределений (печать,
`prefers-reduced-motion`) — `overrides`. Вендорские файлы храните отдельно в
`assets/vendor/{название}/` и подключайте через `theme_asset()`, не смешивая с
собственным CSS; стили плагинов кладите в `assets/` плагина и подключайте через
`plugin_asset()` или хук `head.end`.

Админка, вход, страницы ошибок и `maintenance.twig` строятся на Bootstrap и лежат в
`themes/default/auth/layout.twig`; активная тема на них не влияет. Публичные страницы
Bootstrap не подключают — только `css/public-base.css` с парой утилит (`.d-none`) и
стили темы.

Тема «Газета» добавляет свои блоки: `layout` — двухколоночный каркас страницы,
`sidebar` — содержимое боковой колонки. Они нужны только её шаблонам.

Переменные, доступные в лейауте на каждой странице: `title`, `seo` (массив `title`,
`description`, `image`), `current_locale`, `content_locale`, `content_locale_intl`,
`auth()`, `menu_items()`, `setting()`.
В записи дополнительно есть `post`, поэтому лейаут сам строит Open Graph и JSON-LD.

## Переменные по страницам

### Главная (`index.twig`)

| Переменная | Содержимое |
|---|---|
| `posts` | Массив записей |
| `categories` | Категории для навигации |
| `pager` | `page`, `last_page`, `total` |
| `title` | Название сайта |

Поля записи в лентах (`EntryContent::decorate`): `id`, `slug`, `title`, `excerpt`,
`card_excerpt`, `cover_image`, `cover_path`, `published_at`, `category_name`,
`category_slug`, `reading`, `comments_count`, `is_pinned`, `author_name`,
`co_authors` (массив `id`, `username`, `role`).

### Запись (`blog/post.twig`)

| Переменная | Содержимое |
|---|---|
| `post` | Запись: `id`, `title`, `slug`, `published_at`, `updated_at`, `cover_path`, `excerpt`, `reading`, `is_pinned`, `comments_closed`, `author_name`, `co_authors`, `category_name`, `category_slug` |
| `post_title` | Заголовок без SEO-подмены |
| `language_links` | Список опубликованных переводов для переключателя языка: `locale`, `label`, `url`, `current` (пустой, если перевод один или переводы выключены) |
| `content_html` | HTML содержимого из `content_json` (уже очищенный, выводить `\|raw`) |
| `toc` | Заголовки для оглавления |
| `tags` | Метки записи |
| `related` | Похожие записи (те же поля, что в ленте) |
| `comments` | Плоский список или дерево — зависит от `comments_flat` |
| `comments_flat` | `true`, если включён плоский режим |
| `comments_sort` | Порядок комментариев: `new` (новые сверху) или `best` (по сумме реакций); задаётся `?comments=best` |
| `comments_can_reply` | Может ли текущий посетитель отвечать |
| `comments_count` | Число опубликованных комментариев |
| `comments_enabled`, `comments_closed`, `comments_guests`, `comments_moderation` | Настройки обсуждения |
| `comments_reactions`, `reaction_mode`, `reaction_kinds`, `comment_reaction_kinds` | Реакции: `reaction_*` — для поста, `comment_reaction_kinds` — для комментариев |
| `comments_max_depth` | Максимальная глубина ответов (1–5) |

### Страница (`blog/page.twig`), поиск, архив, категория, тег

| Шаблон | Переменные |
|---|---|
| `blog/page` | `page`, `content_html`, `language_links` |
| `blog/search` | `query`, `results`, `pager` |
| `blog/archive` | `posts`, `months`, `year`, `month` |
| `blog/category` | `posts`, `category`, `pager` |
| `blog/tag` | `posts`, `tag`, `pager` |
| `blog/categories` | `categories` |

## Twig-функции и фильтры

| Функция | Назначение |
|---|---|
| `setting(key, default)` | Значение из `settings`, например `setting('site.name')` |
| `config(key, default)` | Параметр из `config/` HLEB |
| `app_name()` | Название сайта |
| `content_url(path, locale)` | Путь контента с языковым префиксом (для текущего или указанного языка) |
| `content_route(name, params, method, locale)` | Именованный маршрут контента с учётом языка |
| `content_locale()` | Текущий язык контента |
| `asset(path)` | Файл из `public/assets` |
| `theme_asset(path)` | Файл из `themes/{active}/assets` с версией по `filemtime` |
| `asset_version(path)` | Метка версии для `?v=` |
| `image_path(path, width)` | Путь к варианту картинки (480/1024/1600) |
| `image_srcset(path)` | Готовый `srcset` |
| `image_size(path, width)` | `{width, height}` варианта — для атрибутов `width`/`height` |
| `date_locale(value, style)` (фильтр и функция) | Локализованная дата: `short`, `short_time`, `time`, `long`, `long_time`, `month_year` |
| `categories_list()` | Категории (кэшируется на запрос) |
| `first_page()` | Самая ранняя опубликованная страница — для блока «Разделы» |
| `archive_months()` | Месяцы архива с количеством записей |
| `latest_comments(limit)` | Последние опубликованные комментарии |
| `menu_items()` | Пункты меню из админки |
| `auth()` | Сервис авторизации: `auth().check()`, `auth().user()` |
| `__('key')`, `t('key')` | Перевод строки интерфейса |
| `n('key', count)` | Перевод с числом |
| `csrf_token()` | Текущий CSRF-токен |
| `get_flash(key)` | Сообщение после редиректа (`comment_success`, `comment_error`) |
| `captcha_enabled(form)`, `captcha_widget(form)` | Капча для формы |
| `privacy_page()` | Опубликованная страница политики или `null` |
| `consent_needed()` | Нужен ли баннер согласия на cookies (для ссылки «Настройки cookies» в подвале) |
| `absolute_url(path)`, `current_url()` | Абсолютные адреса |
| `do_action('hook', ...)` | Точка расширения плагинов |
| фильтр `highlight` | Подсветка поискового запроса |
| фильтр `json_script` | Безопасная вставка JSON |

## Статика темы

Свои файлы тема держит в `themes/{slug}/assets` и подключает через `theme_asset()`:

```twig
<link rel="stylesheet" href="{{ theme_asset('theme.css') }}">
<img src="{{ theme_asset('logo.svg') }}" alt="">
```

Функция отдаёт `/theme-asset?s={slug}&f={path}&v={filemtime}` и ищет файл по цепочке:
активная тема → `themes/default/assets` → `public/assets`. Поэтому тема наследует базовые
стили: `theme_asset('theme.css')` в «Газете» отдаст файл из `default`, а не потребует копию.
Контроллер `ThemeAssetController` проверяет, что путь лежит внутри папки одной из
установленных тем. Общие скрипты (`theme.js`, `confirm.js`, `reactions.js`, `comments.js`)
подключаются через `asset()`.

### Общие стили блока изображения

Настройки блока `image` из редактора — «Растянуть», «С рамкой», «С фоном» — оформляются один
раз в `public/assets/css/public-base.css` (слой `components`): `.image-block.image-stretched`,
`.image-block.image-bordered img`, `.image-block.image-background`. Селекторы не привязаны к
обёртке контента темы (`.m-content`, `.h-content`, `.article-content`, `.entry-content` и
т.п.), поэтому работают в любой теме. Темы не должны дублировать эти правила у себя; ширина
растяжения задаётся формулой `min(960px, calc(100vw - 32px))`, центрирование — `margin-left`.

## Готовые компоненты

### Реакции

`blog/parts/reactions.twig` — лайки и набор реакций. Ожидает переменные:

```twig
{% include 'blog/parts/reactions.twig' with {
    'reactions_type': 'comment',
    'reactions_id': c.id,
    'reactions_counts': c.reaction_counts|default({}),
    'reactions_actor': c.reaction_actor|default(null),
    'reactions_kinds': reaction_kinds|default(['like']),
    'reactions_enabled': true
} only %}
```

Базовые стили кнопок реакций (`.m-reactions`, `.m-reaction`, `:hover`, `.is-active`,
`.m-reaction-emoji`, `.m-reaction-count` и компактные `.m-comment .m-reaction`) лежат в
`public/assets/css/public-base.css` в слое `base`; тема может переопределить их в своём CSS
(слой `theme`), как это делает `notebook`.

### Кнопка «Наверх»

`blog/parts/back-to-top.twig` — плавающая кнопка возврата к началу статьи. Тема подключает её
на странице записи: `{% include 'blog/parts/back-to-top.twig' %}`. Кнопка видна только на
широких экранах (`@media (min-width: 1280px)`), появляется после прокрутки и плавно
прокручивает страницу вверх с учётом `prefers-reduced-motion`; поведение и класс
`back-to-top` описаны в `public/assets/js/theme.js` и `public/assets/css/public-base.css`.
Своя тема может переопределить партиал с тем же именем.

### Комментарии

Весь блок обсуждения (заголовок, сообщения, список, форма) лежит в
`themes/default/blog/parts/comments.twig`. И `default`, и `journal` подключают его одним
`{% include 'blog/parts/comments.twig' %}` — отдельной копии в теме больше нет. «Хабра»
рисует список по-своему, но кнопки действий и форму правки берёт из того же
`comment-actions.twig`.

```twig
{% for c in comments %}
    <li class="m-comment" id="comment-{{ c.id }}">
        ...
        <div class="m-comment-body">{{ c.content|e('html') }}</div>
        {% include 'blog/parts/comment-actions.twig' with {'c': c} only %}
    </li>
{% endfor %}
```

Партиал есть в `themes/default/blog/parts/comment-actions.twig` (классы `m-`) и в
`themes/habra/blog/parts/comment-actions.twig` (классы `h-`). Тема с другими классами
может положить свой файл с тем же именем — движок возьмёт его первым.

Поля комментария, которые отдаёт сервер:

| Поле | Значение |
|---|---|
| `id` | Идентификатор (он же якорь `#comment-{id}`) |
| `content` | Текст, выводить через `\|e('html')` |
| `created_at` | Дата публикации |
| `edited_at` | Дата правки или `null`; если есть — показывайте «изменено» |
| `status` | `approved`, `pending`, `spam` |
| `user_name` | Имя авторизованного автора |
| `author_name` | Имя гостя |
| `avatar_path` | Аватар авторизованного автора |
| `parent_id` | Родительский комментарий |
| `children` | Вложенные ответы (в древовидном режиме) |
| `can_edit` | Сервер разрешает правку текущему посетителю |
| `can_delete` | Сервер разрешает удаление |
| `can_moderate` | Посетитель — модератор или админ |
| `is_author` | Посетитель — автор комментария |
| `reaction_counts`, `reaction_actor` | Реакции, если включены |
| `score` | Сумма реакций комментария (для сортировки «Лучшие») |
| `thread_root_id` | Корневой комментарий ветки |
| `can_subscribe` | Можно ли показать кнопку подписки на ветку (древовидный режим + вход) |
| `viewer_subscribed` | Текущий посетитель уже следит за веткой |

Права считает `App\Services\Comments\CommentPolicy`, тема только показывает кнопки —
проверять права в шаблоне не нужно и нельзя: решение всё равно принимает сервер.

| Кто | Правит | Удаляет |
|---|---|---|
| Гость (без аккаунта) | Нет | Нет |
| Автор в первые 15 минут | Да | Да, если нет ответов |
| Автор позже 15 минут | Нет | Нет |
| Модератор, админ | Всегда | Всегда, ответы не мешают |
| Удалённый комментарий | Нет | Нет |

Адреса действий (нужен CSRF-токен в поле `csrf`):

- `POST /comment/{id}/edit` — поле `content`, статус модерации не меняется;
- `POST /comment/{id}/delete` — мягкое удаление, строка остаётся в базе;
- `POST /comment/{id}/subscribe` — подписаться на ветку комментария или отписаться.

Адреса возвращают на `/{slug}#comment-{id}` и кладут сообщение в `comment_success`
или `comment_error`. Инлайн-форму открывает `public/assets/js/comments.js` по атрибуту
`data-comment-edit="{id}"`, отменяет — `data-comment-edit-cancel`. Подтверждение удаления
делает `confirm.js` по атрибуту `data-confirm` на форме. Тот же `comments.js` обслуживает
свёртывание веток: кнопка `[data-comment-collapse="{id}"]` сворачивает список
`#comment-children-{id}` и запоминает состояние в `localStorage`; при переходе по
якорю к вложенному ответу ветки-предки раскрываются автоматически.

Если тема не подключает `comments.js`, кнопка «Изменить» ничего не сделает, а удаление
продолжит работать: форма удаления — обычный POST.

`comments.js` также отвечает за переход по якорю `#comment-{id}` после правки: он измеряет
закреплённые сверху панели (`position: sticky` или `fixed` у `header`, `nav`, `body > *`)
и прокручивает так, чтобы комментарий не оказался под шапкой. Поэтому тема может держать
шапку липкой без дополнительных правил; для случая с отключённым JS стоит задать
`scroll-margin-top` у элемента комментария.

Настройки обсуждения: `comments.mode` (`threaded` или `flat`), `comments.max_depth`,
`comments.min_length`, `comments.enabled`, `comments.guests_allowed`, `comments.moderation`.

Режим реакций задаётся отдельно для постов и комментариев: `reactions.posts_mode` и
`reactions.comments_mode` со значениями `off`, `likes`, `reactions`. Виды эмодзи — общий
список `reactions.kinds`; тема получает готовые массивы в `reaction_kinds` (пост) и
`comment_reaction_kinds` (комментарии). Старые ключи `reactions.posts`, `reactions.comments`
и `reactions.mode` движок продолжает читать, если новых значений нет.

## Своя тема: минимальный набор

1. Создайте `themes/mytheme/theme.json` с `name`, `version`, `author`.
2. Добавьте `layout.twig`: скопируйте базовый и поменяйте разметку шапки и подвала.
3. Добавьте `index.twig` и `blog/post.twig`. В записи не забудьте
   `{{ content_html|raw }}` и блок комментариев с `comment-actions.twig`.
4. Положите стили в `assets/theme.css` и подключите через `theme_asset('theme.css')`.
5. Выберите тему в «Админка → Оформление» и очистите кэш:
   `storage/cache/twig` и `storage/cache/pages`.
6. Проверьте главную, запись с комментариями, поиск, архив, категорию, тег и страницу
   `blog/page.twig` (она придёт из базовой темы).

Префикс CSS-классов лучше держать свой (`m-`, `j-`, `h-` в существующих темах), чтобы
стили темы не перекрывали админку, которая всегда грузится из `themes/default`.

## Безопасность

- Любой текст из базы выводите через `|e('html')`; `content_html` — единственное
  исключение, он уже прошёл санитайзер и выводится `|raw`.
- Никакого inline-JS: CSP сайта запрещает `onclick`/`onchange`/`onsubmit` и `eval`.
  Подтверждения — атрибут `data-confirm`, поведение — отдельный файл в `public/assets/js`.
- В формах с POST держите `<input type="hidden" name="csrf" value="" data-csrf="cookie">`:
  значение подставит `csrf.js` из cookie.
- Не выводите `content_json` напрямую и не собирайте HTML из его полей в шаблоне.

## Установка и удаление тем

«Админка → Темы»:

- **Установить из ZIP** — архив до 10 МБ с одной папкой темы и `theme.json` внутри
  (`mytheme/theme.json`). Пути с `..` и абсолютные отвергаются, число файлов и распакованный
  размер ограничены. Тема появляется в списке и сразу может быть включена.
- **Включить** — переключает `site.theme`, проверяя манифест.
- **Удалить** — только неактивную, не базовую и не родителя других тем; удаляется вся папка
  после проверки, что путь лежит внутри `themes/`.

Всё оформление собрано на одной странице: блок «Тема» — установка из ZIP, включение и
удаление, блок «Вид сайта» — акцент, шрифт, ширина, шапка и приветствие. Отдельной вкладки
«Дизайн» в настройках больше нет; старый адрес `/admin/settings?tab=design` перенаправляет
на `/admin/themes#design`.

## Отладка

- `APP_DEBUG=true` включает `auto_reload` Twig: шаблоны перечитываются без очистки кэша.
- В production после правок чистите `storage/cache/twig` (шаблоны) и `storage/cache/pages`
  (кэш страниц, живёт 10 минут и не сбрасывается от изменения строки в базе).
- Ошибка «Unable to find template» означает, что файла нет ни в активной теме, ни в
  `themes/default`; проверьте путь относительно корня темы, без `themes/...`.
- Если статика темы отдаёт 404 — проверьте, что файл лежит в `themes/{slug}/assets`
  и запрос идёт на `/theme-asset`, а не на `/assets`.
- После правок шаблонов полезно прогнать `php vendor/bin/phpunit` и проверить страницы
  под гостем, автором и модератором: права комментариев зависят от роли.
- В тестах есть `TemplateCompileTest` (каждый `.twig` всех тем должен компилироваться)
  и `LangParityTest` (ключи `ru.php` и `en.php` совпадают, в переводах нет HTML).
- При `APP_DEBUG=true` Twig работает со `strict_variables`: обращение к несуществующей
  переменной — ошибка, а не пустая строка. В production режим мягкий.
