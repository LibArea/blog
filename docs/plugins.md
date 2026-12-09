# Плагины

Плагин — это папка `plugins/{slug}/` с манифестом `plugin.json` и классом,
наследующим `App\Services\Plugins\AbstractPlugin`. Плагины не трогают ядро:
всё, что им нужно, объявляется в манифесте и вызывается через хуки.

```
plugins/
└── ai-assistant/
    ├── plugin.json        манифест
    ├── plugin.php         класс плагина
    ├── routes.php         маршруты (необязательно)
    ├── settings.twig      своя форма настроек (необязательно)
    └── assets/
        └── app.js         статика (необязательно)
```

## Манифест

```json
{
    "name": "AI-помощник",
    "version": "1.0.0",
    "api": 1,
    "description": "Проверка текста перед публикацией.",
    "author": "Автор",
    "class": "Plugins\\AiAssistant\\Plugin",
    "file": "plugin.php",
    "routes": {"file": "routes.php", "admin": true},
    "assets": "assets",
    "settings": {
        "fields": {
            "model": {"type": "string", "label": "Модель", "default": "demo"},
            "limit": {"type": "int", "label": "Лимит токенов", "default": 2000, "min": 100, "max": 8000},
            "enabled": {"type": "bool", "label": "Включено", "default": true},
            "mode": {"type": "select", "label": "Режим", "default": "fast", "options": {"fast": "Быстро", "slow": "Подробно"}}
        }
    }
}
```

Обязательны только `name`, `class` и `file`. Остальные секции необязательны.

| Поле | Что делает |
|---|---|
| `api` | Версия API плагинов. Ядро поддерживает `1`. Если плагин требует больше — он не загрузится и попадёт в ошибки. |
| `routes` | Строка (файл маршрутов) или объект `{"file": "...", "admin": true}`. Массив объектов — несколько групп. |
| `assets` | Папка со статикой, по умолчанию `assets`. Файлы доступны как `/plugin/{slug}/assets/{file}`. |
| `settings` | Описание полей настроек. `template` — своя форма вместо авто-формы. |

Манифест должен быть в UTF-8 **без BOM**: BOM ядро снимает у `plugin.json`,
но PHP-файл с BOM не выполнится (ошибка `strict_types`), такой плагин
не загрузится и попадёт в лог.

## Класс плагина

```php
namespace Plugins\AiAssistant;

use App\Services\Plugins\AbstractPlugin;

final class Plugin extends AbstractPlugin
{
    public function register(): void
    {
        $this->addFilter('post.content', $this->mark(...));
        $this->addAction('admin.post_edit.toolbar', $this->toolbar(...));
    }
}
```

## Точки расширения

Действия (`do_action`):

| Хук | Когда | Аргументы |
|---|---|---|
| `head.end` | конец `<head>` публичных страниц | — |
| `footer.end` | конец подвала публичных страниц | — |
| `post.saved` | после сохранения записи | `$id`, `$data`, `$isNew` |
| `comment.created` | после создания комментария | `$postId`, `$content` |
| `admin.head` | конец `<head>` админки | — |
| `admin.footer` | перед скриптами админки | — |
| `admin.post_edit.toolbar` | страница редактора записи | `$post` или `null` |
| `admin.plugins.card_actions` | строка плагина в списке | `$slug` |
| `admin.dashboard.after` | конец списка записей в админке | — |
| `media.uploaded` | после загрузки файла в медиатеку | `$id`, `$image` |
| `post.content.before` | перед содержимым записи на странице поста | `$post` |
| `post.content.after` | после содержимого записи на странице поста | `$post` |
| `post.card.after` | после каждой карточки записи в ленте | `$post` |

Фильтры (`apply_filters`):

| Хук | Что фильтрует |
|---|---|
| `post.content` | готовый HTML записи |
| `post.title` | заголовок записи |
| `comment.spam_check` | признак спама для комментария: `true` — не сохранять |

В шаблонах доступны `do_action('hook')` и `apply_filters('hook', value)`.

Сбой обработчика не роняет страницу: исключение перехватывается, пишется
в `storage/logs/plugins.log`, а действие пропускается (для фильтра остаётся
предыдущее значение).

## Маршруты

Файл `routes.php` объявляет маршруты **относительно** префикса
`/plugin/{slug}`:

```php
Route::get('/check', null)->controller(CheckController::class, 'index');
Route::post('/check', null)->controller(CheckController::class, 'run');
```

Запрос идёт на `/plugin/ai-assistant/check`. Если в манифесте указано
`"admin": true`, вся группа закрыта `AdminMiddleware` — плагин может
открыть POST-эндпоинт для своей панели, не проверяя права сам.

Класс `Route` — глобальный (`Hleb\Main\Routes\Route`), `use` не требуется.

Кеш маршрутов пересобирается автоматически при включении и выключении
плагина; после ручной правки файлов плагина — `php console --update-routes-cache`.

## Статика

Файл из папки `assets` отдаётся по `/plugin/{slug}/assets/app.js`.
Подключение в шаблоне:

```twig
<script src="{{ plugin_asset('ai-assistant', 'app.js') }}"></script>
```

Папка `plugins/` недоступна из браузера напрямую, отдаются только файлы
с известным расширением (js, css, json, svg, png, jpg, webp, gif, ico, woff, woff2, ttf)
и только из объявленной папки. Для выключенного плагина статика не отдаётся.

Классические `<script>` в админке работают, потому что CSP разрешает `script-src 'self'`:
инлайн-скрипты в проде запрещены, поэтому JS плагина должен быть файлом.

## Настройки

Поля из `settings.fields` показываются в админке на странице
`/admin/plugins/{slug}`, ссылка-шестерёнка появляется в списке плагинов.
Значения хранятся в таблице `settings` с префиксом `plugin.{slug}.`.

Типы полей: `string`, `text`, `int` (с `min`/`max`), `bool`, `select` (с `options`).
При сохранении значения проверяются и приводятся к типу: `int` обрезается
по границам, `select` принимает только объявленные варианты, `bool` — `1`/`0`.

Своя форма: положите `settings.twig` и укажите его в `template`. Шаблон
подключается как `@plugin-{slug}/settings.twig` и получает переменные
`plugin`, `slug`, `fields`, `values`, `csrf`. Действие формы — POST на
`/admin/plugins/{slug}`; CSRF-поле обязательно.

Секреты (ключи API) в настройки плагина не пишите: они должны жить
в `.env`, как `APP_KEY`. База данных не подходящее место для платёжных ключей.

## Миграции

Если плагину нужны свои таблицы, положите миграции в `plugins/{slug}/migrations/`.
Они применяются при включении плагина, до того как он начнёт принимать запросы.
Формат — `phphleb/migration`: класс `Migration_<время>_<имя>` с методами `up()` и `down()`,
где SQL задаётся через `addSql()`.

```php
<?php

class Migration_1733500000000_create_ai_cache extends \Phphleb\Migration\Src\StandardMigration
{
    public function up(PDO $db): void
    {
        $this->addSql("CREATE TABLE IF NOT EXISTS `plugin_ai_cache` (
            `id` bigint unsigned NOT NULL AUTO_INCREMENT,
            `post_id` bigint unsigned NOT NULL,
            `payload` text,
            PRIMARY KEY (`id`),
            KEY `post_id` (`post_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function down(): void
    {
        $this->addSql("DROP TABLE IF EXISTS `plugin_ai_cache`");
    }
}
```

У каждого плагина своя таблица учёта версий: `migrations_plugin_{slug}`, поэтому
миграции плагинов не пересекаются с миграциями ядра.

Если миграция падает, плагин не включается, а причина попадает в
`storage/logs/plugins.log` и на страницу «Плагины». Повторное включение
попробует применить миграции снова.
## Ошибки

Ошибки разбора манифеста, загрузки класса и маршрутов показываются в админке
на странице «Плагины» и пишутся в `storage/logs/plugins.log`.
Сломанный плагин не должен ронять сайт: исключения при регистрации хуков
и при загрузке маршрутов перехватываются.
