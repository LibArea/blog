# Плагины

Плагин — это папка `plugins/{slug}/` с манифестом `plugin.json` и классом,
наследующим `App\Services\Plugins\AbstractPlugin`. Плагины не трогают ядро:
всё, что им нужно, объявляется в манифесте и вызывается через хуки.

Установка плагина — это запуск чужого PHP-кода с правами приложения: он видит
базу, файлы и настройки. Ставьте архивы только из доверенного источника.
Проверки при установке (размер, число файлов, выход за папку, версия API)
защищают от повреждённого архива, но не от вредоносного кода.

```
plugins/
└── ai-assistant/
    ├── plugin.json        манифест
    ├── plugin.php         класс плагина
    ├── routes.php         маршруты (необязательно)
    ├── settings.twig      своя форма настроек (необязательно)
    ├── lang/
    │   ├── ru.php         переводы (необязательно)
    │   └── en.php
    └── assets/
        └── app.js         статика (необязательно)
```

## Манифест

```json
{
    "manifest": 1,
    "name": "AI-помощник",
    "version": "1.0.0",
    "requires": {"api": ">=1.0 <2.0", "app": ">=0.7"},
    "description": "Проверка текста перед публикацией.",
    "author": "Автор",
    "class": "Plugins\\AiAssistant\\Plugin",
    "file": "plugin.php",
    "routes": {"file": "routes.php", "admin": true},
    "types": "types.php",
    "assets": "assets",
    "admin_menu": {"label": "Портфолио", "url": "/admin/portfolio", "icon": "briefcase"},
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
| `manifest` | Версия схемы манифеста. Ядро понимает `1`; манифест с большей версией не загрузится (поле можно не указывать — считается `1`). |
| `requires` | Требования: `api` — версия API плагинов, `app` — версия приложения. Синтаксис semver: `^1.2`, `~1.2`, `>=1.0 <2.0`, `*`. Несовместимый плагин виден в списке с ошибкой, но не исполняется. |
| `api` | Устаревшая форма: число `1` читается как `requires.api: ">=1.0 <2.0"`. Новым плагинам указывать `requires`. |
| `routes` | Строка (файл маршрутов) или объект `{"file": "...", "admin": true}`. Массив объектов — несколько групп. Свой `prefix` (`"/series"`) заменяет технический `/plugin/{slug}`; `/admin` запрещён. |
| `assets` | Папка со статикой, по умолчанию `assets`. Файлы и вложенные подпапки доступны как `/plugin/{slug}/assets/{path}`. |
| `settings` | Описание полей настроек. `template` — своя форма вместо авто-формы (файл в `templates/`). |
| `capabilities` | Список прав, которые плагин объявляет сам (например `["review.manage"]`). Они проверяются `CapabilityRegistry`, попадают в `Gate::known()` — галки прав ролей в админке — и доступны в `capability`, `admin_menu` и типах записей плагина. |
| `capability` | Право, которое нужно для админ-страницы плагина и его пунктов меню. По умолчанию `plugin.manage` (раздел «Плагины»). Право берётся из `config/capabilities.php` или из объявленных плагином `capabilities`; неизвестное имя даёт ошибку и откат к `plugin.manage`. |
| `admin_menu` | Пункт меню админки или массив пунктов: `{"label": "...", "url": "/admin/...", "icon": "briefcase", "capability": "..."}`. `url` только внутренний (начинается с `/`); `icon` — имя иконки Bootstrap Icons без префикса `bi-`. `capability` у пункта переопределяет право плагина. Пункты активных плагинов показываются отдельным блоком «Плагины» в меню и только тем ролям, у кого есть право. |
| `types` | Файл с описаниями типов записей или сам массив. Подробнее — «Типы записей». |

## Стабильность API

Плагины работают с API ядра по semver: `PluginManager::API_VERSION` сейчас
`1.0.0`, схема манифеста — `1` (`PluginManager::MANIFEST_VERSION`). Плагин
указывает совместимость в `requires`: `api` — диапазон версий API
(`^1.0`, `>=1.0 <2.0`), `app` — диапазон версий приложения (`VERSION`).
Несовместимый плагин виден в списке, но не исполняется; манифест с `manifest`
больше понимаемой схемы не загружается.

Что входит в стабильный API 1.x (ломающие изменения — только в 2.0):

- поля манифеста: `manifest`, `name`, `version`, `requires`, `description`,
  `author`, `class`, `file`, `capabilities`, `routes`, `assets`, `settings`,
  `admin_menu`, `types` (и устаревшее `api`);
- хуки из таблиц раздела «Точки расширения» (константы
  `App\Services\Hooks\Hooks`);
- базовые классы `AbstractPlugin`, `PluginController` и их публичные методы;
- документированные здесь сервисы и модели: `Gate`, `ContentPolicy`,
  `EntryTypes`, `TypeDefinition`, `TypeFields`, `EntryCreator`, `EntryUpdater`,
  `SectionModerators`, `Subscription`, `Media`, `EntryAdminQuery::adminPage()`,
  `EntryAdminQuery::adminCounts()`;
- маршруты, шаблоны, переводы, настройки, миграции и статика плагина в
  описанном формате.

Что может меняться без смены major: добавление новых хуков, полей манифеста,
методов и сервисов. Внутренние классы `App\Services\*` и
`App\Controllers\*`, не перечисленные выше, публичным API не являются.
Удаление или переименование документированного API — только в следующем
major, с предупреждением в `CHANGELOG.md` и описанием замены в этом разделе.

## Контрольные суммы

При установке плагина из ZIP его файлы хешируются в `storage/plugin-lock.json`.
Проверить целостность (подмену файлов на диске) можно командой:

```
php console plugin-verify          # все плагины
php console plugin-verify series   # один плагин
php console plugin-verify 0 1      # записать хеши заново
```

Это не подпись издателя — ключей в проекте нет. Хеши фиксируют состояние
на момент установки и показывают, какие файлы изменились, пропали или появились.

## Подпись плагина

Подпись подтверждает, что архив собран известным издателем и не изменён.
Подписывается не ZIP, а список `путь: sha256` всех файлов плагина; подпись
хранится в `plugin.sig` внутри архива.

```
php console plugin-keygen              # создать пару ключей (один раз)
php console plugin-sign series         # записать plugins/series/plugin.sig
```

Приватный ключ остаётся у издателя (`storage/keys/plugin-private.pem`),
публичный добавляется администратором в настройку `plugins.trusted_keys` —
JSON-объект `{"отпечаток": "PEM"}` (отпечаток печатает `plugin-keygen`).

Поведение при установке:

- подпись верна — установка проходит;
- подпись не сходится — отказ всегда (файлы изменили после подписи);
- ключ неизвестен — отказ: ключ издателя не добавлен;
- подписи нет — установка разрешена, если `plugins.require_signature` не включена
  (по умолчанию выключена), иначе отказ. Администратор видит предупреждение
  о неподписанном плагине.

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
        $this->addFilter('entry.content', $this->mark(...));
        $this->addAction('admin.entry_edit.toolbar', $this->toolbar(...));
    }
}
```

## Точки расширения

В ядре имена хуков хранятся константами в `App\Services\Hooks\Hooks` — в своём
плагине их можно использовать вместо строк, чтобы опечатка не превратилась в
молчаливо «не найденный» хук:

```php
use App\Services\Hooks\Hooks;

$this->addAction(Hooks::HEAD_END, $this->styles(...));
$this->addFilter(Hooks::FILTER_ENTRY_CONTENT, $this->mark(...));
```

Строковые имена по-прежнему работают — константы равны ровно тем именам, что в
таблицах ниже.

Действия (`do_action`):

| Хук | Когда | Аргументы |
|---|---|---|
| `head.end` | конец `<head>` публичных страниц | — |
| `header.start` | начало публичной шапки сайта (во всех темах) | — |
| `header.actions` | область действий в шапке рядом с кнопками входа/профиля | — |
| `header.end` | конец публичной шапки | — |
| `footer.before` | перед подвалом публичных страниц | — |
| `footer.end` | конец подвала публичных страниц | — |
| `footer.links` | внутри блока ссылок подвала | — |
| `plugin.activated` | плагин включён (после сохранения списка активных) | `$slug`, `$manifest` |
| `plugin.deactivated` | плагин выключен | `$slug`, `$manifest` |
| `entry.saved` | после сохранения записи | `$id`, `$data`, `$isNew` |
| `comment.created` | после создания комментария | `$postId`, `$content` |
| `reaction.toggled` | реакция на запись или комментарий переключена | `$type` (`post`/`comment`), `$targetId`, `$kind`, `$active`, `$userId` (или `null` для гостя), `$actorKey`, `$action` (`added`/`removed`/`changed`), `$previousKind` (или `null`) |
| `admin.head` | конец `<head>` админки | — |
| `admin.footer` | перед скриптами админки | — |
| `admin.entry_edit.toolbar` | страница редактора записи | `$post` или `null` |
| `admin.plugins.card_actions` | строка плагина в списке | `$slug` |
| `admin.dashboard.after` | конец списка записей в админке | — |
| `media.uploaded` | после загрузки файла в медиатеку | `$id`, `$image` |
| `entry.content.before` | перед содержимым записи на странице поста | `$post` |
| `entry.content.after` | после содержимого записи на странице поста | `$post` |
| `entry.card.before` | перед содержимым карточки записи в ленте/списке | `$post` |
| `entry.card.after` | после содержимого карточки записи в ленте/списке | `$post` |
| `listing.header.before` | перед шапкой страницы-списка | `$context`: `type` (`home`, `category`, `tag`, `archive`, `search`, `categories`, `author`) и данные страницы (`title`, `category`, `tag`, `query`, `author`, `total`, …) |
| `listing.header.after` | после шапки страницы-списка | `$context` |
| `listing.empty` | пустое состояние главной ленты: можно вывести свой HTML вместо «Записей пока нет» | `$context`: `type` (`home`), `feed` (id ленты) |
| `author.profile.before` | страница автора, перед карточкой | `$author` |
| `author.profile.card` | в карточке автора рядом с аватаркой | `$author` |
| `author.profile.after` | страница автора, после списка записей | `$author` |
| `entry.deleted` | запись удалена в админке | `$id` |
| `user.registered` | регистрация читателя | `$id`, `$email`, `$username` |
| `auth.register.fields` | форма регистрации, перед капчей | — |
| `auth.register.saved` | пользователь создан, до входа | `$id`, `$request` |
| `auth.profile.fields` | форма профиля в кабинете | `$user` |
| `auth.account.sections` | дополнительные секции личного кабинета (например, подписки) | `$user` |
| `auth.profile.saved` | профиль сохранён | `$user`, `$request` |
| `user.login` | успешный вход | `$user` |
| `user.logout` | выход | `$userId` |
| `comment.status_changed` | смена статуса комментария | `$id`, `$status` |
| `comment.deleted` | комментарий удалён | `$id`, `$by` (`admin`, `moderator`, `author`) |
| `media.deleted` | файл удалён из медиатеки | `$id`, `$path` |
| `term.saved` | категория или тег созданы/изменены | `$id`, `$type` (`category`/`tag`), `$action` (`created`/`updated`) |
| `term.deleted` | категория или тег удалены | `$id`, `$type` |
| `settings.saved` | сохранены настройки сайта | `$values`, `$section` |
| `admin.nav.end` | конец меню админки: свой блок ссылок | — |
| `admin.entry_edit.box` | форма записи, после карточки SEO | `$post` или `null` |

Фильтры (`apply_filters`):

| Хук | Что фильтрует |
|---|---|
| `entry.content` | готовый HTML записи |
| `entry.title` | заголовок записи |
| `entry.excerpt` | анонс для карточки и API: `($text, $post)` |
| `nav.items` | пункты публичного меню: `(array $items)`, каждый пункт — `['label' => string, 'url' => string, 'target' => '_self'|'_blank']`. Плагин может добавить, изменить или удалить пункт; пустые `label`/`url` отбрасываются, относительные адреса нормализуются |
| `user.menu.items` | пункты выпадающего меню пользователя в шапке: `(array $items, array $user)`, каждый пункт — `['label' => string, 'url' => string]` (можно указать `'target' => '_blank'`). Базовые пункты — страница автора, настройки профиля, мои комментарии; плагин может добавить, изменить или убрать пункт |
| `entry.new_url` | адрес кнопки «Новая запись» в шапке публичных тем: `(string $url)`. Пустая строка скрывает кнопку; плагин может подставить свой редактор, например `/publish` |
| `entry.edit_url` | адрес ссылки «Редактировать» на странице полной записи: `(string $url, array $post)`. Пустая строка скрывает ссылку; плагин может вести в свой редактор, например `/publish/edit/{id}` |
| `seo.description` | `meta description` страницы: `($text, $context)`, где `$context['type']` — `post`, `page`, `category`, `tag`, `archive`, `archive_month`, `categories`, `author`, `search`, `contact`, `subscribe` |
| `comment.spam_check` | признак спама для комментария: `true` — не сохранять |
| `auth.register.errors` | ошибки полей регистрации до создания: `($errors, $request)`, массив сообщений |
| `auth.profile.errors` | ошибки полей профиля: `($errors, $request, $user)` |
| `author.entries` | выборка записей на странице автора: `($fetch, $author)`, см. ниже |
| `feed.visibility` | условие выборки записей в публичных лентах и списках: `($condition, $viewer, $context)`, см. «Видимость записей в лентах» ниже |
| `feed.default` | лента главной по умолчанию: `(string $id, ?array $viewer)`; плагин может вернуть id своего провайдера для вошедшего читателя |
| `shortcode.{name}` | обработчик шорткода `[name ...]`, см. «Шорткоды в тексте» |

Пример добавления ссылки в публичное меню и кнопки в шапку/подвал/карточку:

```php
use App\Services\Hooks\Hooks;

public function register(): void
{
    $this->addFilter(Hooks::FILTER_NAV_ITEMS, static function (array $items): array {
        $items[] = ['label' => 'Каталог', 'url' => '/catalog', 'target' => '_self'];

        return $items;
    });

    $this->addAction(Hooks::HEADER_ACTIONS, static function (): void {
        echo '<a class="header-extra-link" href="/catalog">Каталог</a>';
    });
    $this->addAction(Hooks::FOOTER_LINKS, static function (): void {
        echo '<a href="/catalog">Каталог</a>';
    });
    $this->addAction(Hooks::ENTRY_CARD_AFTER, static function (array $post): void {
        echo '<a class="card-extra-link" href="/catalog?from=' . (int) $post['id'] . '">В каталоге</a>';
    });
}
```

`reaction.toggled` срабатывает после успешного переключения реакции и до
инвалидации кэша страницы поста. При смене вида реакции приходит `$action = 'changed'`
и `$previousKind` — прежний вид; при снятии `$active = false`. Собственный пример
использования — плагин `plugins/karma` (начисление баллов авторам за реакции).

`listing.header.before`/`after` получают контекст списка: тип страницы (`type`) и её
данные — например, для категории `title` и `category`, для поиска `query`, для автора
`author` и `total`. Обработчик может по `type` показывать свой блок только на нужных
списках.

`author.entries` получает встроенную выборку и возвращает свою — с другой
сортировкой или набором записей. Пагинация и шаблон остаются ядровыми:

```php
$this->addFilter('author.entries', static function (callable $default, array $author): callable {
    return static fn (int $limit, int $offset): array
        => EntryQuery::byAuthorPopularPage((int) $author['id'], $limit, $offset);
});
```

Функция обязана вернуть `[строки, всего]`: строки — те же поля, что у
`EntryQuery::latestByAuthorPage()`. Невалидное значение фильтра игнорируется.

`feed.visibility` получает условие видимости записей для зрителя и может его
расширить. `$condition` — `['sql' => string, 'params' => array]` (SQL-фрагмент с
алиасом `p`, без `WHERE` и без ограничения типа), `$viewer` — массив
пользователя или `null` для гостя, `$context['scope']` — `feed`, `category`,
`tag`, `author`, `search`, `archive` или `type`. Хук вызывается для главной
ленты (`LatestFeed`), категорий и тегов, страницы автора, поиска, архива и
списков типов; RSS/JSON, sitemap и API условие не используют — там только
публичные записи. Невалидное значение фильтра игнорируется.

```php
use App\Services\Feed\FeedVisibility;
use App\Services\Hooks\Hooks;

$this->addFilter(Hooks::FILTER_FEED_VISIBILITY, static function (array $condition, ?array $viewer, array $context): array {
    if ($viewer === null || ($context['scope'] ?? '') !== FeedVisibility::SCOPE_FEED) {
        return $condition;
    }

    // Пример: в общую ленту добавляются записи «только для подписчиков»
    // авторов, на которых подписан читатель (id — из своей таблицы подписок).
    $authorIds = [/* ... */];
    if ($authorIds === []) {
        return $condition;
    }

    $marks = implode(', ', array_fill(0, count($authorIds), '?'));
    $condition['sql'] = '(' . $condition['sql']
        . " OR (p.`visibility` = 'members' AND p.`author_id` IN ($marks)))";
    $condition['params'] = [...$condition['params'], ...$authorIds];

    return $condition;
});
```

Число плейсхолдеров `?` в `sql` должно совпадать с числом элементов `params`:
условие подставляется в SQL как есть. Свои записи в чужой ленте плагин также
может показать, расширив условие по `p.author_id`.

В шаблонах доступны `do_action('hook')` и `apply_filters('hook', value)`.

Сбой обработчика не роняет страницу: исключение перехватывается, пишется
в `storage/logs/plugins.log`, а действие пропускается (для фильтра остаётся
предыдущее значение).

## Аналитика

Счётчики живут в отдельном реестре, а не в шаблоне. Встроены Яндекс.Метрика
и Google Analytics 4; включаются в «Настройки → Аналитика»: пустой
идентификатор выключает счётчик, заполненный — добавляет скрипт и домены в CSP.

Плагин может зарегистрировать свой провайдер в `register()`:

```php
use App\Services\Analytics\AnalyticsProvider;
use App\Services\Analytics\AnalyticsRegistry;

final class MatomoProvider implements AnalyticsProvider
{
    public function id(): string { return 'matomo'; }
    public function label(): string { return 'settings.analytics_matomo'; }
    public function counterLabel(): string { return 'settings.analytics_matomo_counter'; }
    public function placeholder(): string { return 'https://matomo.example'; }
    public function settingKey(): string { return 'analytics.matomo_url'; }
    public function isValid(string $id): bool { return str_starts_with($id, 'https://'); }
    public function scriptUrl(string $id): ?string { return $id . '/matomo.js'; }
    public function hosts(): array
    {
        return ['script' => ['https://matomo.example'], 'connect' => []];
    }
}

AnalyticsRegistry::register(new MatomoProvider());
```

Ядро выводит маркер `#analytics` с JSON включённых счётчиков и подключает
`/assets/js/analytics.js` (Метрика и GA4). Своему провайдеру нужен отдельный
front-end-скрипт: прочитайте `data-analytics` и загрузите код сами, соблюдая CSP.
Идентификатор хранится в настройке из `settingKey()`; для нестандартных полей
добавьте свою вкладку в админке или используйте существующую настройку.
## Внешний вход (OAuth)

Встроенные провайдеры — Яндекс ID и VK ID. Плагин может добавить свой
провайдер в `register()`: он появится на страницах входа/регистрации и во
вкладке «Настройки → Вход через ID», если `isEnabled()` вернёт `true`.

```php
use App\Services\OAuth\OAuthProvider;
use App\Services\OAuth\OAuthRegistry;

final class MyOAuthProvider implements OAuthProvider
{
    public function id(): string { return 'myid'; }
    public function label(): string { return 'plugin.my-oauth.provider'; }

    public function settings(): array
    {
        return [
            'enabled' => [
                'key' => 'oauth.myid_enabled', 'type' => 'bool',
                'label' => 'plugin.my-oauth.enabled', 'help' => '',
                'placeholder' => '', 'default' => '0',
            ],
            'client_id' => [
                'key' => 'oauth.myid_client_id', 'type' => 'string',
                'label' => 'plugin.my-oauth.client_id', 'help' => '',
                'placeholder' => '', 'default' => '',
            ],
        ];
    }

    public function isEnabled(): bool
    {
        return \App\Models\Settings::flag('oauth.myid_enabled')
            && trim((string) \App\Models\Settings::get('oauth.myid_client_id', '')) !== '';
    }

    public function authorizationUrl(string $state, string $redirectUri, string $codeVerifier): string
    {
        return 'https://provider.example/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => (string) \App\Models\Settings::get('oauth.myid_client_id', ''),
            'redirect_uri' => $redirectUri,
            'state' => $state,
            // PKCE: code_challenge = base64url(sha256(code_verifier))
        ]);
    }

    public function fetchUser(string $code, string $redirectUri, string $codeVerifier, array $params = []): ?array
    {
        // Обмен кода на токен и запрос профиля через OAuthHttp::postForm()/getJson().
        // Вернуть ['id' => string, 'email' => ?string, 'name' => ?string,
        //         'email_verified' => bool] или null при ошибке.
        return null;
    }
}

// В Plugin::register():
OAuthRegistry::register(new MyOAuthProvider());
```

Ядро само ведёт `state` и PKCE (`code_verifier`/`code_challenge`), принимает
callback по адресу `/oauth/{id}/callback`, ищет привязку в `oauth_identities` и
создаёт пользователя при первом входе, если регистрация разрешена. Провайдер
только описывает поля настроек, собирает адрес авторизации и возвращает
профиль; `email_verified = true` разрешает автоматически привязать внешний
аккаунт к существующему пользователю с тем же email. При `false` ядро просит
войти паролем и привязывает аккаунт после входа. Адрес callback для кабинета
провайдера: `https://ваш-сайт/oauth/{id}/callback`. События входа и регистрации
доступны через хуки `user.login` и `user.registered`.

## Блоки редактора

Свой блок в контенте записи делается тремя шагами: инструмент в редакторе,
сохранение данных и рендер на сайте. Ядро знает только встроенные типы,
поэтому каждый шаг — через свой фильтр.

**1. Инструмент в админском редакторе.** Скрипт плагина (подключается хуком
`admin.footer`) кладёт класс EditorJS-инструмента в глобальный объект:

```js
window.MyBlogEditorTools = {
    portfolio: { class: PortfolioTool }
};
```

Ядро добавляет такие инструменты в конфигурацию редактора, если имя ещё
не занято встроенным (`paragraph`, `header`, `list`, `quote`, `code`,
`checklist`, `table`, `delimiter`, `gallery`, `image`, `postLink`, `embed`).

**2. Сохранение.** Незнакомый тип ядро пропускает только через фильтр
`editor.block.data`: он получает `(null, $type, $data)` и возвращает
очищенный массив данных либо `null`, чтобы блок отбросить. Схему полей знает
только плагин, поэтому проверка значений — на нём:

```php
$hooks->addFilter('editor.block.data', function ($clean, string $type, array $data) {
    if ($type !== 'portfolio') {
        return $clean;
    }

    $album = (int) ($data['album'] ?? 0);

    return $album > 0 ? ['album' => $album] : null;
});
```

Поля, которых нет в возвращённом массиве, в базу не попадают.

**3. Рендер.** Встроенные блоки собирает `EditorJsRenderer`, остальные —
фильтр `editor.block.render` с той же сигнатурой `($html, $type, $data)`;
возвращать нужно готовый HTML-фрагмент или `null`:

```php
$hooks->addFilter('editor.block.render', function ($html, string $type, array $data) {
    return $type === 'portfolio'
        ? '<div class="portfolio" data-album="' . (int) $data['album'] . '"></div>'
        : $html;
});
```

**О безопасности.** Плагин исполняет код с правами ядра, поэтому его HTML
вставляется как есть: экранирование и санитайзинг — ответственность плагина.
Не вставляйте в блок пользовательские строки без `htmlspecialchars` и не
выводите поля, которых нет в вашем же очищенном массиве из шага 2.

## Шорткоды в тексте

Шорткод — квадратные скобки в тексте записи. Плагин регистрирует фильтр
`shortcode.{name}` и возвращает HTML:

```php
$hooks->addFilter('shortcode.gallery', function ($value, array $attrs, array $post): string {
    return render_album((int) ($attrs['album'] ?? 0));
});
```

Теперь `[gallery album=5]` в тексте превращается в альбом. Правила:

- имя — латиница, цифры, дефис, подчёркивание, до 40 символов;
- аргументы пишутся как `key=value`, `key="два слова"` или `key='...'`;
- раскрываются **только зарегистрированные** имена: `arr[0]` и `[code]` в статье
  останутся как есть, если фильтра `shortcode.code` нет;
- обработчик вернул `null` — шорткод остаётся видимым текстом;
- за один показ раскрывается не больше 100 шорткодов.

Обработчик отвечает за безопасность HTML: текст приходит уже после
`EditorJsRenderer`, повторной очистки нет. Собирайте разметку из проверенных
данных, а не из аргументов, введённых читателем.

## Метаданные записи

Колонки в `posts` плагин добавить не может, поэтому произвольные значения
хранятся в таблице `post_meta` (пары «ключ — значение», значение в JSON).

```php
use App\Models\EntryMeta;

EntryMeta::set($postId, 'reading_source', ['url' => $url, 'title' => $title]);
$data = EntryMeta::get($postId, 'reading_source', []);
$all  = EntryMeta::all($postId);          // ключ => значение
EntryMeta::delete($postId, 'reading_source');
```

Ключ — латиница, цифры, дефис, подчёркивание (до 100 символов). В ленте
`EntryContent::decorate()` кладёт все метаданные в `post.meta`, в шаблонах
доступна функция `post_meta(post.id, 'ключ', default)`:

```twig
{% set source = post_meta(post.id, 'reading_source') %}
```

Сохранять значения удобно на `entry.saved`: запись уже имеет `id`. Поля формы
добавляйте через `admin.entry_edit.box` — они попадут внутрь `<form>` записи и
придут в `$_POST`.

## Типы записей

Плагин может объявить свой тип контента — ядро будет обращаться с ним так же,
как с `post`, `page` и `question`: адрес, шаблон, поля, участие в поиске,
ленте и карте сайта.

Секция `types` в манифесте — имя файла относительно папки плагина или готовый
массив:

```json
"types": "types.php"
```

```php
// plugins/reviews/types.php
return [
    'review' => [
        'label' => 'Отзывы',                       // ключ перевода или готовый текст
        'public' => true,
        'route' => '/reviews/{slug}',
        'list_route' => '/reviews',
        'template' => '@plugin-reviews/post',      // шаблон страницы
        'list_template' => '@plugin-reviews/index',// шаблон списка
        'feed' => false,
        'search' => true,
        'sitemap' => true,
        'comments' => false,
        'moderation' => false,                     // предварительная модерация записей
        'capability' => 'content.edit',
        'admin_url' => '/admin/reviews',
        'priority' => 40,
        'fields' => [
            'rating' => ['type' => 'int', 'label' => 'Оценка'],
        ],
    ],
];
```

Страницы типа отдаёт готовый контроллер `App\Controllers\Content\TypeController`:
наследник называет тип, маршруты ведут на его методы.

```php
final class ReviewController extends TypeController
{
    protected function type(): string
    {
        return 'review';
    }
}
```

```php
// routes.php, префикс группы "/reviews"
Route::get('/', null)->controller(ReviewController::class, 'index');
Route::get('/{slug}', null)->controller(ReviewController::class, 'show');
```

Шаблон страницы получает `post`, `content_html`, `fields` (все метаданные записи)
и `seo`; шаблон списка — `posts`, `pager`, `title`, `type`. Хуки `entry.content` и
`entry.title` работают как у обычной записи, шорткоды раскрываются.

Правила:

- имя типа — строчная латиница, цифры и `_`, до 30 символов; встроенные типы
  (`post`, `page`, `question`) переопределить нельзя;
- адрес обязан содержать `{slug}` и не повторять адрес другого типа;
- шаблон обязателен; `admin_url` — только `/admin/...`; право — из
  `config/capabilities.php` или объявлено плагином в секции `capabilities`
  `plugin.json` (тогда оно появляется в галках ролей в админке), иначе откат к
  `content.edit`;
- право типа закрывает записи типа в админке; своя страница плагина проверяет
  его сама через `Gate::allowsCurrent(EntryTypes::capability('review'))`; если
  нужно учитывать и модераторов разделов, передайте контекст
  `['type' => 'review', 'category' => $categoryId]`;
- при `'moderation' => true` записи, сохранённые без права публикации, уходят в
  очередь «На модерации» (`pending`) универсальной админки с кнопками
  «Опубликовать»/«Снять»;
- тип без `settings_flag` виден читателям всегда, как `post` и `page`.

Записи типа хранятся в `posts` с нужным `type`, значения полей — в `post_meta`.
Готовая админка — `/admin/type/{type}`: список, форма, категории и теги, обложка,
SEO-поля, ревизии, автосохранение и очередь модерации. Свой контроллер нужен
только для особой логики; при этом `EntryAdminQuery::adminPage($type)` и
`EntryAdminQuery::adminCounts($type)` дают общий список и счётчики по типу.

Поля в форме рисует общий макрос — своя разметка под каждое поле не нужна:

```twig
{% import 'admin/parts/type-fields.twig' as typeFields %}
<form method="post" action="/admin/reviews/{{ post.id }}/fields">
    <input type="hidden" name="csrf" value="{{ csrf|e('html') }}">
    {{ typeFields.render(fieldDefs, values, 'field-' ~ post.id) }}
    <button class="btn btn-sm btn-outline-primary">{{ __('admin.save') }}</button>
</form>
```

`fieldDefs` — `EntryTypes::fields('review')`, `values` — `TypeFields::values('review', post.id)`,
третий аргумент — префикс `id`.

Ошибки секции `types` пишутся в `storage/logs/plugins.log` и показываются на
странице «Плагины»; невалидный тип просто не регистрируется.

## Ленты главной

Главная страница спрашивает ленту у провайдера, а не сортирует сама. Встроенная
лента — «свежее» (`latest`). Плагин может добавить свою, например «горячее»:

```php
use App\Services\Feed\FeedProvider;
use App\Services\Feed\FeedRegistry;

final class HotFeed implements FeedProvider
{
    public function id(): string { return 'hot'; }
    public function label(): string { return 'feed.hot'; } // ключ перевода или текст
    public function priority(): int { return 20; }

    public function page(int $limit, int $offset): array
    {
        return [/* записи */, /* всего */];
    }
}

// в register()
FeedRegistry::register(new HotFeed());
```

Выбор — через `?sort=hot`; неизвестный id откатывается к `latest`. Порядок
в переключателе задаёт `priority`. Ключ кэша страницы включает `sort`, поэтому
разные ленты кэшируются отдельно; включение и выключение плагина сбрасывает
кэш страниц целиком, а после публикации кэш `/?sort=...` живёт до TTL —
плагин может сбрасывать свои варианты сам.

Тема показывает переключатель, если лент больше одной: переменные `feeds`
(id → подпись) и `active_feed` уже передаются на главную. В теме `default`
переключатель встроен; остальные темы могут отрисовать его по желанию.

Встроенная лента `LatestFeed` берёт условие из `FeedVisibility::condition($viewer, 'feed')`:
гостю видны публичные и парольные записи (парольная — с пометкой после
заголовка, без анонса и обложки до открытия), авторизованному — ещё и «только
зарегистрированным», автору/соавтору/администратору — доступные ему приватные.
Свой провайдер может использовать то же условие и общий запрос:

```php
use App\Models\EntryQuery;
use App\Services\Feed\FeedVisibility;

public function page(int $limit, int $offset): array
{
    $condition = FeedVisibility::condition(FeedVisibility::viewer(), FeedVisibility::SCOPE_FEED);

    return EntryQuery::visibleFeedPage($condition, $limit, $offset);
}
```

Подробнее о расширении отбора — хук `feed.visibility` в разделе «Точки
расширения». Пометку видимости после заголовка выводит
`themes/default/blog/parts/visibility.twig` (её подключают шаблоны всех тем по
полям `post.visibility_marker` и `post.visibility_label_key`).
## Контроллер плагина

Для публичных страниц плагина есть базовый класс
`App\Services\Plugins\PluginController` (наследник `Hleb\Base\Controller`).
Он даёт единые помощники:

```php
use App\Services\Plugins\PluginController;

final class AlbumController extends PluginController
{
    protected function pluginSlug(): string { return 'portfolio'; }

    public function show(): string
    {
        $user = $this->currentUser();               // или null
        $this->requireCapability('content.edit');   // 403, если права нет
        // requireUser() — 403 для гостя; validCsrf() / validateCsrfOrRedirect()
        // проверяют CSRF; canAny('a', 'b') — любое из прав.
        // authorizeUser(fn($u) => ..., fn($u) => ...) возвращает пользователя
        // или готовую страницу-отказ (гость/нет прав).
        return $this->renderPlugin('album', ['user' => $user]); // @plugin-portfolio/album.twig
    }
}
```

Дополнительные помощники базового класса:

- `flash($key, $message)` / `flashed($key)` — запись и чтение flash-сообщений;
- `errorMessages($codes, $labels['errors'])` — перевод кодов ошибок сервисов
  (`EntryCreator`, `EntryUpdater`) в сообщения по языковой карте плагина;
- `translateKeys($keys, $prefix)` — сборка подписей из `lang/{locale}.php`
  с namespace `plugin.{slug}.`;
- `pluginSettings()` — настройки плагина из манифеста (`PluginSettings`);
- `authorizeUser($allow, $denied)` — проверка входа и условия доступа с возвратом
  пользователя или результата отказа.

`renderPlugin()` сам подставляет namespace `@plugin-{slug}` и расширение `.twig`.
Шаблоны по умолчанию расширяют `layout.twig` и получают общую шапку и подвал
активной темы; передайте `hide_sidebar => true`, если странице нужна одна
широкая колонка.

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

Свой префикс задаётся в том же объекте; тогда адрес выглядит частью сайта,
а не техническим путём плагина:

```json
"routes": {"file": "routes.php", "prefix": "/series"}
```

```php
// plugins/series/routes.php
Route::get('/{slug}', null)->controller(\Plugins\Series\SeriesController::class, 'show');
// → /series/hleb2-s-nulya
```

Правила: только латиница, цифры и дефисы в сегментах, до 60 символов;
`/admin` запрещён (для админки есть `"admin": true`), а первый сегмент не должен
совпадать с адресами ядра — `/category`, `/tag`, `/search`, `/archive`, `/account`
и прочие из `PluginManager::RESERVED_PREFIXES` отклоняются с ошибкой. Два плагина
с одним префиксом тоже не уживутся: второй не загрузится, в логе будет пара
«кто занял». Класс из `routes.php`
указывайте полностью: `use` в файле маршрутов не работает. Классы плагинов
автоматически подхватываются ранним `PluginAutoloader` по полю `class` из
`plugin.json` (пространство имён до последнего `\` привязывается к папке
плагина), поэтому `require_once` в начале `routes.php` больше не нужен.
Автозагрузчик подключается в `public/index.php` и `console` до разбора маршрутов.

Класс `Route` — глобальный (`Hleb\Main\Routes\Route`), `use` не требуется.

Кеш маршрутов пересобирается автоматически при включении и выключении
плагина; после ручной правки файлов плагина — `php console --update-routes-cache`.
Если БД на момент сборки кэша недоступна, список включённых плагинов берётся
из последнего сохранённого `storage/cache/plugins-enabled.json`.

## Шаблоны

Разметка плагина живёт в папке `templates/`, отдельно от кода:

```
plugins/portfolio/
├── plugin.json
├── plugin.php
└── templates/
    ├── album.twig
    └── settings.twig
```

Namespace `@plugin-{slug}` указывает на `templates/`, поэтому в шаблонах
короткий путь без лишнего сегмента. Плагин может отдать как отдельный фрагмент,
так и целую страницу в оформлении текущей темы:

```twig
{# plugins/portfolio/templates/album.twig #}
{% extends 'layout.twig' %}

{% block content %}
    <h1>{{ album.title|e('html') }}</h1>
    {% include 'blog/parts/icon.twig' with {name: 'image'} only %}
{% endblock %}
```

Контроллер рендерит его так же, как любой другой шаблон — имя без `.twig`,
расширение `ViewFinder` добавит сам:

```php
return $this->container->viewFinder()->render('@plugin-portfolio/album', [
    'album' => $album,
]);
```

Что важно знать:

- папки `templates/` может не быть: тогда namespace указывает на корень плагина
  (так работали плагины до её появления). Держать шаблоны в корне рядом с
  `plugin.php` не нужно — при наличии `templates/` корень уже не просматривается;
- своя форма настроек: `"settings": {"template": "settings.twig"}` — имя
  пишется от корня шаблонов, префикс `templates/` не нужен и срезается;
- пути ищутся в активной теме, затем в родительских, затем в `themes/default`,
  поэтому `extends 'layout.twig'` подхватывает оформление сайта;
- по умолчанию страница плагина расширяет `layout.twig` и получает общую шапку
  и подвал активной темы; для одной широкой колонки передайте `hide_sidebar => true`,
  а для рабочей области до 1280px (редакторы, таблицы, дашборды) — ещё и
  `wide_content => true` (общие классы `page-shell--single` / `page-shell--wide`);
  для полностью автономной страницы без шапки, сайдбара и подвала темы
  используйте `{% extends 'layout-bare.twig' %}` (шаблон лежит в `themes/default`):
  блоки `head`, `content`, `scripts`, необязательный `body_class`, плюс хуки
  `head.end` и `footer.end`; тему можно стилизовать своим CSS в `assets/`;
- служебные шаблоны (`admin/`, `auth/`, `errors/`) тема переопределять
  не может — их политика защищает;
- тема не может переопределить шаблон плагина: namespace `@plugin-{slug}`
  указывает прямо в папку шаблонов плагина;
- для публичной страницы объявите маршрут в `routes.php` без `"admin": true` —
  адрес будет вида `/plugin/portfolio/album/{id}`;
- CSP: стили плагина кладите в `assets/` (в манифесте `"assets": "assets"`) и подключайте
  через `PluginAssets::url()` в `head.end` или `plugin_asset()` в шаблоне. Если без инлайн-`<style>`
  не обойтись, он обязателен с nonce — в Twig `<style nonce="{{ csp_nonce() }}">`, в PHP
  `htmlspecialchars(\App\Services\Security\Csp::nonce(), ENT_QUOTES, 'UTF-8')`. Инлайн-скрипты запрещены — код кладите
  в `assets/` и подключайте внешним файлом. Для сторонних библиотек (например,
  EditorJS), которые сами вставляют `<style>`, используйте общий helper
  `public/assets/js/csp-nonce.js`: шаблоны подключают его через мета-тег
  `<meta name="csp-nonce">`, а JS вызывает `CspNonce.styleConfig()` или
  `CspNonce.install()`. Подробнее — раздел «Статика» и `docs/security.md`.

## Переводы плагина

Подписи интерфейса не нужно держать в PHP-массиве контроллера: положите их в
`plugins/{slug}/lang/{locale}.php` (например, `ru.php` и `en.php`). Файл возвращает
плоский массив «ключ => строка»:

```php
<?php

// plugins/frontend-posts/lang/ru.php
return [
    'heading_default' => 'Публикация с фронта',
    'errors.not_found' => 'Запись не найдена.',
];
```

В общем переводчике ключи активного плагина получают namespace `plugin.{slug}.`,
поэтому в PHP и Twig используются полные имена:

```php
use App\Services\I18n\TranslatorService;

$heading = TranslatorService::instance()->t('plugin.frontend-posts.heading_default');
```

```twig
{{ t('plugin.frontend-posts.heading_default') }}
```

Правила:

- переводы загружаются только у включённых плагинов (из `plugins.enabled`);
- если в текущей локали ключа нет, берётся значение из языка по умолчанию (`ru`);
- файл с ошибкой разбора или отсутствующий ключ не роняют страницу: неизвестный
  ключ выводится как есть, поэтому опечатку видно в разработке;
- поддерживаются плейсхолдеры `{var}` и плюральные формы через `|`, как в ядровых
  переводах;
- ключи лучше группировать префиксами (`errors.`, `admin.`), как в `app/Lang/`;
- в `plugin.json` подписи `admin_menu.label`, `settings.fields.*.label`, `settings.fields.*.help`
  и `settings.fields.*.options` можно задавать ключами `plugin.{slug}.key` — при выводе в админке
  они переводятся, обычный текст остаётся как есть;
- `plugin.activated` и `plugin.deactivated` получают `(string $slug, array $manifest)`:
  например, плагин может записать настройки по умолчанию или очистить свой кэш. Хук
  `plugin.activated` вызывается только при фактическом включении, повторное включение
  активного плагина его не дублирует.

## Создание записи из плагина

Для публикации записей с фронта не нужно повторять валидацию и SQL админки — используйте
`App\Services\Content\EntryCreator`:

```php
use App\Services\Content\EntryCreator;

$result = (new EntryCreator())->create([
    'title' => $title,
    'slug' => $slug,
    'excerpt' => $excerpt,
    'content_json' => $contentJson, // сырой JSON EditorJS
    'status' => 'draft',            // или published
    'category_id' => $categoryId,
    'tags' => 'php, hleb2',         // строка через запятую или массив
    'cover_id' => 12,               // id из медиатеки или null
    'seo_title' => 'SEO-заголовок',
    'seo_description' => 'SEO-описание',
    'published_at' => '2026-12-20 10:00', // пусто — сейчас; будущая дата — расписание
], $authorId);

if (!$result['ok']) {
    // $result['errors'] — коды: title_required, title_too_long, content_empty,
    // content_invalid, content_too_big, content_too_many_blocks, content_no_blocks,
    // seo_title_too_long, seo_description_too_long, cover_not_found, published_at_invalid
}
$postId = $result['id'];
$slug = $result['slug'];
$status = $result['status'];
```

Сервис проверяет заголовок, контент EditorJS и дополнительные поля, подбирает
уникальный slug, сохраняет запись, рубрику, теги и начальную ревизию в одной
транзакции, вызывает хук `entry.saved` и ставит исходящие webmention для
опубликованной записи. `published_at` действует при `status = published`: пустое
значение — публикация сейчас, будущая дата — отложенная публикация. `EntryUpdater`
обновляет обложку, SEO и дату, только если эти ключи переданы, иначе сохраняет
прежние значения. Ссылка предпросмотра черновика — `Entry::previewUrl($id)`
(маршрут `/preview/{id}/{token}`, `noindex` и без кэша).

Для редактирования есть парный сервис `App\Services\Content\EntryUpdater`:

```php
$result = (new EntryUpdater())->update($postId, $input, $userId, $expectedVersion);

if (!$result['ok']) {
    // кроме ошибок полей: not_found, version_conflict, author_required
}
```

Он проверяет те же поля, сохраняет запись с проверкой версии, запоминает прежний slug
для 301-редиректа, обновляет рубрики и теги, пишет ревизию `save` и вызывает
`entry.saved`. Право на редактирование чужой/своей записи проверяет вызывающий контроллер
(например, через `App\Services\Content\ContentAccess`).

## Медиа-пикер

Выбор файлов из медиатеки — готовый компонент, его не нужно писать заново.
На странице плагина подключите партиал и скрипт:

```twig
{% include 'admin/parts/media-picker.twig' %}
<script src="{{ asset('js/media-picker.js') }}"></script>
```

Затем открывайте его из своего JS:

```js
window.MediaPicker.open({
    mode: 'multiple',       // 'single' по умолчанию
    allowNone: false,       // показывать кнопку «Без изображения»
    addLabel: 'Выбрать',
    addLabelMany: '{count} · Выбрать',
    onSelect: function (items) {
        // items — массив объектов медиа: id, url, alt, width, height
    }
});
```

Компонент сам работает с `/admin/media/picker` и `/admin/media/upload`,
подставляет CSRF-токен и не требует вашей проверки прав: страница плагина
с `"admin": true` уже закрыта `AdminMiddleware`.

Для загрузки изображений из публичного редактора плагина (без доступа к админке)
есть `POST /media/upload` с тем же форматом ответа (`success`, `file.id/url/size/name`),
что и у `/admin/media/upload`. Нужны вход, право `media.manage` или `media.upload` и CSRF-токен
(заголовок `X-CSRF-Token` или поле `csrf`); действует лимит 30 загрузок за 10 минут.
Общая операция сохранения — `App\Services\Content\MediaUploadService`.

## Статика

Файл из папки `assets` отдаётся по `/plugin/{slug}/assets/app.js`. Внутри `assets/`
можно держать вложенные подпапки (до пяти уровней): JS-модули, картинки, шрифты.
Статику любой вложенности разбирает fallback-маршрут `PluginAssetController::fallback()`
(отдельные маршруты на каждый уровень не нужны); остальные несовпавшие адреса
получают 404. Путь в шаблоне передаётся через `plugin_asset()` и автоматически
получает версию файла:

```twig
<link rel="stylesheet" href="{{ plugin_asset('frontend-posts', 'css/publish.css') }}">
<script type="module" src="{{ plugin_asset('frontend-posts', 'js/modules/app.js') }}"></script>
```

В PHP URL строит `App\Services\Plugins\PluginAssets::url($slug, $path, $manifest)`:
сегменты пути кодируются по отдельности, поэтому импорты ES-модулей и ссылки на
шрифты из CSS работают как обычно. Выход за пределы `assets/`, сегменты `..`,
скрытые файлы и слишком глубокая вложенность отклоняются.

Папка `plugins/` недоступна из браузера напрямую, отдаются только файлы
с известным расширением (js, mjs, css, json, svg, png, jpg, jpeg, webp, avif, gif,
ico, woff, woff2, ttf, otf) и только из объявленной папки. Для выключенного плагина
статика не отдаётся. Ответы кешируются с `immutable`.

Классические `<script>` в админке работают, потому что CSP разрешает `script-src 'self'`:
инлайн-скрипты в проде запрещены, поэтому JS плагина должен быть файлом.

### CSP-nonce для сторонних библиотек

Библиотеки вроде EditorJS вставляют собственные `<style>` и `<link>` через
`document.createElement` без nonce, и строгий `style-src 'self' 'nonce-…'` их блокирует.
Вместо копирования обхода в каждый плагин подключите общий helper
`/assets/js/csp-nonce.js` — он уже подключён во всех layout-шаблонах и сам читает
nonce из `<meta name="csp-nonce">`:

```js
// Необязательно: helper устанавливает nonce автоматически при загрузке.
// Явный вызов нужен, если скрипт инициализируется до появления meta или nonce
// передан извне.
window.CspNonce.install();

// Конфиг EditorJS:
new EditorJS({
    holder: holder,
    style: window.CspNonce.styleConfig(),
    // ...
});
```

API helper: `CspNonce.get()` — nonce текущей страницы, `CspNonce.install(nonce?)` —
включить подстановку nonce для создаваемых через `document.createElement` /
`createElementNS` тегов `<style>` и `<script>`, `CspNonce.styleConfig()` —
готовый объект `{ nonce }` для EditorJS. Шаблон может передать nonce и через
`data-csp-nonce="{{ csp_nonce() }}"`; helper использует его как запасной источник,
если мета-тега нет.

Для собственных инлайн-стилей плагина по-прежнему ставьте `nonce="{{ csp_nonce() }}"`
вручную. Подробнее о CSP — `docs/security.md`.

## Настройки

Поля из `settings.fields` показываются в админке на странице
`/admin/plugins/{slug}`, ссылка-шестерёнка появляется в списке плагинов.
Значения хранятся в таблице `settings` с префиксом `plugin.{slug}.`.

Страница настроек и пункты `admin_menu` закрыты правом из манифеста
(`capability`, по умолчанию `plugin.manage`): редактор без этого права
получит 403 и не увидит ссылку в меню. Если плагин меняет настройки сайта,
объявите `"capability": "settings.manage"` — иначе настройки плагина
открылись бы любому, кому доступен раздел «Плагины».

Типы полей: `string`, `text`, `int` (с `min`/`max`), `bool`, `select` (с `options`).
При сохранении значения проверяются и приводятся к типу: `int` обрезается
по границам, `select` принимает только объявленные варианты, `bool` — `1`/`0`.

Своя форма: положите шаблон `templates/settings.twig` и укажите в манифесте
`"template": "settings.twig"` (имя — от корня шаблонов). Шаблон подключается
как `@plugin-{slug}/settings.twig` и получает переменные `plugin`, `slug`,
`fields`, `values`, `csrf`. Действие формы — POST на `/admin/plugins/{slug}`;
CSRF-поле обязательно.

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

## Готовый пример

`plugins/series` — рабочая серия статей, а не заготовка: поля в форме записи,
метаданные в `post_meta`, блок «часть N из M» с навигацией, шорткод `[series]`
и страница `/series/{slug}` со своим префиксом маршрутов. Серии собираются
только из записей типа `post`. Смотрите его, когда
нужно понять, как связать эти механизмы вместе.

## Ошибки

Ошибки разбора манифеста, загрузки класса и маршрутов показываются в админке
на странице «Плагины» и пишутся в `storage/logs/plugins.log`.
Сломанный плагин не должен ронять сайт: исключения при регистрации хуков
и при загрузке маршрутов перехватываются.
