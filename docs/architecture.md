# Архитектура

Карта движка: какие слои есть, кто за что отвечает, где лежат проверки прав
и что ещё не доделано. Документ описывает состояние **v0.9.12** и задуман как
точка правды при рефакторинге.

Смежные документы: `docs/post-types.md` (типы и поля), `docs/plugins.md`
(плагины), `docs/security.md` (защита), `docs/database.md` (схема),
`docs/themes.md` (темы), `CHANGELOG.md` (история).

## Слои

| Слой | Где | Задача |
|---|---|---|
| Каркас | `vendor/phphleb/framework`, `app/Bootstrap` | маршрутизация HLEB2, контейнер `BaseContainer` |
| Маршруты | `routes/map.php`, `routes/plugins.php` | адреса ядра и активных плагинов |
| Middleware | `app/Middlewares` | `AdminMiddleware` — доступ в админку |
| Контроллеры | `app/Controllers` | разбор запроса, вызов сервисов, рендер |
| Сервисы | `app/Services/*` | правила предметной области |
| Модели | `app/Models` | SQL, без HTML и прав |
| Типы контента | `app/Services/Content` | реестр типов, поля, шорткоды |
| Темы | `themes/*`, `app/Services/Themes` | Twig, наследование, админ-шаблоны |
| Плагины | `plugins/*`, `app/Services/Plugins` | манифест, хуки, маршруты, миграции |
| Хуки | `app/Services/Hooks` | события и фильтры |
| Кэш | `app/Services/Cache` | страницы, инвалидация |
| Локализация и переводы | `app/Services/I18n`, `app/Lang/{locale}`, `config/i18n.php`, `config/content_i18n.php` | язык интерфейса, форматирование, язык контента, переводы записей/страниц/терминов, URL-префиксы и fallback |
| Оплата | `app/Services/Payments`, `app/Models/Payment*`, `plugins/{yookassa,robokassa}` | платные записи, заказы, платёжные шлюзы |

Правило слоёв: контроллер не пишет SQL, модель не рендерит, сервис не знает
о HTTP. Новый сервис получает зависимости через конструктор; сервис-локатор
`BaseContainer::instance()` и статические фасады — переходный слой (см. «Технический долг»).

**Политика по legacy-фасадам до 1.0.** Статические фасады и сервис-локаторы
(`EntryTypes`, `SettingsLocator`, `ContainerFactory::getSingleton()`,
`PluginSettings::for()`, `TranslatorService::instance()` и другие совместимые
входы) сохраняются до 1.0 только для уже существующих вызовов. Новый код не
должен добавлять их вызовы: зависимости получают через конструктор или штатный
контейнер (`$this->container->...` в контроллерах, middleware, событиях и
командах). Существующий долг зафиксирован исполняемым baseline в
`bin/check-static-services.php`; пополнять baseline запрещено — новый вызов
в `app/Services`, `app/Models` или `plugins` должен падать в CI. Удаление
legacy-фасадов после 1.0 — плановая цель, а не разрешение расширять их сейчас.

**Hleb — заменяемый адаптер, а не основа домена.** Бизнес-логика (модели,
сервисы, валидаторы) не вызывает фреймворк напрямую: она ходит только через
наши интерфейсы `App\Contracts\*`, а Hleb2 живёт за адаптерами
`app/Models/Hleb*Adapter.php`. Это делает домен тестируемым без фреймворка и
позволяет сменить реализацию, не переписывая сервисы.

Интерфейсы и адаптеры:

| Контракт (`App\Contracts`) | Фасад | Hleb-адаптер | Закрывает |
|---|---|---|---|
| `Database` | `App\Models\Db` | `HlebDatabaseAdapter` | `Hleb\Static\DB` |
| `Session` | `App\Models\Session` | `HlebSessionAdapter` | `Hleb\Static\Session` |
| `Request` | DTO `App\Http\Request` | `HlebRequestAdapter` | `Hleb\Reference\RequestInterface` |
| `RuntimeConfig` | `App\Models\RuntimeConfig` | `HlebConfigAdapter` | `Hleb\Static\Settings` |
| `Redirect` | `App\Models\Redirect` | `HlebRedirectAdapter` | `Hleb\Static\Redirect` |
| `UrlRouter` | `App\Models\UrlRouter` | `HlebUrlRouterAdapter` | `Hleb\Static\Router` |

Фасады (`App\Models\Db`, `Session`, `Redirect`, `RuntimeConfig`, `UrlRouter`) — переходный
слой: статика, делегирующая адаптеру; точка подмены `setAdapter()` используется
в юнит-тестах (MockDatabase, SessionMock и т.п.). `ContainerFactory` связывает контракты
с адаптерами и сервисами. Сервисы получают зависимости через конструктор; в частности,
`TypedSettings` внедряется в сервисы настроек, аналитики, согласия, капчи, почты,
резервного копирования, плагинов, переводчика и типов записей. `SettingsLocator`
остаётся переходным локатором для legacy-статических API, а `EntryTypes` — совместимым
статическим фасадом над `EntryTypesService` (DI). Новый код должен получать зависимости
через конструктор; переходный слой закрывается по мере касания файлов.

Контракты и сервисы регистрируются в `ContainerFactory` (один экземпляр на запрос):
кроме перечисленных выше адаптеров, там зарегистрированы контракт `Request`
(`HlebRequestAdapter` поверх текущего Hleb-запроса) и `AuthService`. В контроллерах
они доступны через `$this->container->appRequest()` и `$this->container->auth()`
(метод `request()` в базовом контейнере занят Hleb и возвращает `RequestInterface`,
поэтому у обёртки отдельное имя).

Прямое создание `new AuthService()` в коде приложения не используется: контроллеры
и их трейты берут `$this->container->auth()`, сервисы, хелперы, события, middleware
и плагины — `BaseContainer::instance()->auth()`; исключение — только регистрация
в `ContainerFactory`.

Хелперы `route()`, `content_route()`, `plugin_route()`, `route_absolute()` идут
через `App\Models\UrlRouter` → `App\Contracts\UrlRouter`, поэтому шаблоны тем не
зависят от `Hleb\Static\Router` напрямую.

Где Hleb **допустим** (пограничные слои): контроллеры (`extends Hleb\Controller`),
консольные команды (`Hleb\Base\Task`), middleware, `app/Bootstrap`, базовый
хостинг-класс для плагинов `Services\Plugins\PluginController`, файлы
`Hleb*Adapter`. Где **запрещён**: `app/Models` и `app/Services` (кроме адаптеров
и `PluginController`). Это закрепляет `bin/check-framework-in-services.php --check`.

**Доступ к БД — только через модели** (`app/Models/*`). Контроллеры и сервисы
не вызывают `Db::run()` и не содержат SQL-строк: они обращаются к данным через
методы моделей/репозиториев. Прямые запросы в `app/Services` считаются
техническим долгом и переносятся в модели (см. «Технический долг и план»). Исключения существуют (см. «Технический долг»), но новое так не пишем.
Модели тоже не вызывают `Db::`: они получают `App\Contracts\Database` через
конструктор. Проверку слоёв проводят `bin/check-db-in-services.php --check`
(`app/Services` и `app/Models`; исключения — фасад `Db.php` и адаптер
`HlebDatabaseAdapter.php`) и `bin/check-framework-in-services.php --check`.

**`Db::` — переходный слой, а не постоянный API.** Статический фасад
`App\Models\Db` (`run()`, `lastId()`, `transaction()`, `hasTable()`, `adapter()`)
существует для бутстрапа и для тестовой подмены (`Db::setAdapter()`). Все
модели переведены на конструкторную инъекцию `Database`; новые модели и
методы ею пользуются. Прямых вызовов `Db::` в контроллерах и сервисах нет:
фасад остаётся в `ContainerFactory`, адаптерах и `Repositories\SettingsLocator`
(переходный локатор настроек). Полную миграцию общего фасада делать не спешат:
она рискованна без отдельного этапа и тестов.

- `Db::setAdapter()` — только точка подмены для тестов, продакшен его не
  вызывает.

Когда статические фасады и сервис-локатор перестанут использоваться в
бизнес-коде, их можно будет снять вместе с адаптером в точке входа.

### Исключения уровня СУБД

Есть несколько сервисов, работающих с базой напрямую (собственный `PDO`, DDL,
дамп): это делается «мимо» слоя моделей сознательно — операции затрагивают
схему/метаданные или выполняются до готовности приложения, где штатный доступ
ещё не применим. На бизнес-данные через слой моделей они не завязаны:

- `app/Services/Backup/BackupService`, `RestoreService` — резервное копирование
  и восстановление на уровне СУБД (`SHOW CREATE TABLE`, `INSERT INTO` в дамп).
  Бэкап обязан видеть реальный DDL, иначе дамп невосстановим.
- `app/Services/Installer.php` — установка БД и первого администратора до того,
  как приложение инициализировано.
- `app/Services/Plugins/PluginMigrator.php`, `app/Services/System/SchemaStatus.php`
  — миграции схемы плагинов и проверка версии схемы (метаданные).
- `app/Services/System/LegacyDataMigrator.php` — перенос устаревших JSON-настроек
  после применения SQL-миграций (выполняется установщиком).

При проверке слоёв (`bin/check-db-in-services.php`) эти сервисы не ловятся,
потому что не используют `Db::run()`; при будущем рефакторинге их трогать
не нужно — это осознанные исключения.

## Поток запроса

**Публичная страница**

1. `public/index.php` → `Bootstrap::init()` (общая с `console`) загружает `.env`
   и автозагрузчик плагинов; затем HLEB ищет маршрут в `routes/map.php`.
2. Событие `ControllerEvent::before` проверяет CSRF для всех изменяющих методов
   (кроме `GET/HEAD/OPTIONS`); исключение — `/webmention`, где источник
   проверяется по протоколу. Отказ: 403 JSON для AJAX, иначе возврат на страницу.
3. Middleware (если есть): для админки — `AdminMiddleware`.
4. Контроллер: `HomeController` (главная, обслуживание), `Content\EntryController`
   (запись, страница, превью), `Content\ListingController` (категории, теги,
   автор, поиск, архив), `Content\CommentController` (комментарии),
   `SeoController` (sitemap, RSS/JSON), `QuestionsController`,
   `Content\TypeController`; отдельные контроллеры поддержки, оплаты, подписок,
   медиа, уведомлений и плагинов — в таблице ниже.
5. Данные: `EntryQuery` / `EntryContent`; права и настройки — `Settings`, `Gate`.
6. Рендер: `ViewFinder` ищет шаблон в активной теме, затем в `default`.
7. Кэш страницы проверяется до рендера, запись в кэш — после.

**Админка**

1. Префикс `/admin`, middleware проверяет право раздела.
2. `app/Controllers/Admin/*`: список, форма, действия.
3. `AdminHelpers`: JSON, рендер, проверки типа записи; CSRF уже проверен
   в `ControllerEvent::before` — ручные вызовы остаются как страховка.
4. Действия пишут `Audit`, дергают хуки, инвалидируют кэш.

**Плагин**

1. `PluginManager` читает `plugin.json` включённых плагинов.
2. `routes/plugins.php` подключает файлы маршрутов под префиксом плагина.
3. `boot()` создаёт класс плагина и вызывает `register()` — тот вешает хуки.

## Контроллеры

| Файл | Ответственность |
|---|---|
| `Auth\LoginController` | вход, второй шаг 2FA, выход |
| `Auth\RegisterController` | регистрация, подтверждение email |
| `Auth\PasswordResetController` | «забыли пароль», установка нового |
| `Auth\OAuthController` | вход через внешних провайдеров, callback, привязка |
| `Account\ProfileController` | кабинет, профиль, пароль, аватар, ссылка донатов |
| `Account\TwoFactorController` | включение, подтверждение и отключение 2FA |
| `Account\CommentsController` | «мои комментарии»: список, правка, удаление |
| `Content\EntryController` | запись, страница, превью черновика, пароль доступа |
| `Content\ListingController` | главные списки, категории, теги, автор, поиск, архив, подписка на автора |
| `Content\CommentController` | комментарии на странице записи |
| `Content\TypeController` | публичные страницы типа, объявленного плагином |
| `HomeController` | главная, обслуживание, смена языка |
| `SeoController` | sitemap, RSS/JSON-лента, robots |
| `ApiController` | JSON API записей и таксономий |
| `QuestionsController` | вопрос читателя: список, форма, страница |
| `SupportController` | приём донатов и страница возврата с оплаты |
| `PaymentCheckoutController` | заказ и проверка оплаты платных записей |
| `SubscribeController` | страница e-mail-подписки на рассылку |
| `NotificationsController` | уведомления пользователя, отметка о прочтении |
| `MediaController` | публичная загрузка изображений из редакторов плагинов |
| `ReactionController` | переключение реакций |
| `ContactController` | обратная связь |
| `WebmentionController` | приём и отправка webmention |
| `AccessController` | ввод пароля закрытого сайта |
| `HealthController`, `CronController` | health-check и служебные задачи |
| `PluginAdminController`, `PluginAssetController` | страницы и статика плагинов |
| `ThemeAssetController`, `ThemeVarsController` | статика темы и `/theme.css` |
| `Admin\EntryController`, `Admin\EntryActionsController` | записи: список, форма, сохранение, корзина, массовые действия |
| `Admin\TypeRecordsController`, `Admin\TypeActionsController` | универсальная админка типов, действия и модерация |
| `Admin\PageController`, `Admin\QuestionController`, `Admin\RevisionController` | страницы, очередь вопросов, ревизии |
| `Admin\CommentController`, `Admin\MediaController`, `Admin\MediaActionsController` | комментарии и медиатека |
| `Admin\CategoryController`, `Admin\TagController`, `Admin\MenuController` | таксономии, термины и меню |
| `Admin\SettingsController`, `Admin\SeoIndexingController`, `Admin\SystemController`, `Admin\BackupController` | настройки, SEO-индексация, система, бэкапы |
| `Admin\UserController`, `Admin\RoleController`, `Admin\ProfileFieldController` | пользователи, роли и права, поля профиля |
| `Admin\PaymentController`, `Admin\ImportController`, `Admin\MessageController`, `Admin\WebmentionAdminController`, `Admin\PluginListController`, `Admin\ThemeController`, `Admin\SpellerController`, `Admin\DashboardController` | платежи, импорт, сообщения, webmention, плагины, темы, орфография, дашборд |

Публичные контроллеры разделены по предметным областям: `Content\*`, `Account\*`,
`Auth\*`; служебные вынесены в отдельные классы (`SupportController`,
`PaymentCheckoutController`, `MediaController`, `NotificationsController` и др.),
админка — `Admin\*`. Общие помощники кабинета живут в трейте
`Concerns\AccountHelpers`, письма об аккаунте — в `Services\Auth\AccountMailer`.

Правило: контроллер отвечает за одну предметную область.
Публичное чтение — `Content\*`, кабинет — `Account\*`, админка — `Admin\*`,
вход и безопасность — `Auth\*`.

Контроллер читает запрос только через `$this->request()`: `post()`, `get()`,
`getFiles()`, `server()`, `getMethod()`, `getUri()`, `getHeaderLine()`.
Суперглобалы `$_POST`, `$_GET`, `$_REQUEST`, `$_COOKIE`, `$_FILES`, `$_SERVER`
в `app/Controllers` запрещены. CSRF для всех изменяющих запросов проверяется
один раз в `ControllerEvent::before`; контроллеры не вызывают `Csrf::validate()`
повторно (у `/webmention` своя проверка источника по протоколу). Правило
закрепляет `bin/check-controller-request.php --check`.

## Права

Права описаны в `config/capabilities.php`: карта «роль → список прав». Базовые роли — `user`, `moderator`, `editor`, `admin`; администратор наследует
всё. Дополнительные роли создаются в админке и хранятся в `roles.custom`,
поэтому `users.role` — строка, а не enum. Проверка — `Gate::allows($userId, $cap)` и `Gate::allowsCurrent($cap)`;
результат кэшируется на запрос.

Разделы админки закрывает `AdminMiddleware`. У него две карты:

- `PATH_CAPABILITIES` — статические разделы (`/media` → `media.manage`,
  `/payments` → `payment.manage`, `/settings` → `settings.manage` и т. д.);
- `TYPE_PATHS` — разделы контента (`/entries` → тип `post`, `/pages` → `page`,
  `/questions` → `question`). Право берётся из `EntryTypes::capability($type)`,
  поэтому тип может объявить своё право.

Записи проверяются отдельно от разделов: `AdminHelpers::authorizePost($post)`
для загруженной записи и `authorizeRecord($id)` (тип и автор по id через
`EntryAdminQuery::accessRow()`). Это закрывает подмену id: открыть вопрос
через `/admin/entries/{id}` нельзя.

### Соавторы

Владелец записи остаётся в `entries.author_id`, дополнительные участники — в
`entry_authors` (`entry_id`, `user_id`, `role`). `EntryAuthor::sync()` заменяет
список, `isCoAuthor()` проверяет участие. `ContentAccess::canManage()` считает
соавтора автором: с `content.create` он правит запись, чужую — нет. Админ-списки
и авторская страница ищут по `author_id` **или** по `entry_authors`; формы поста
и универсального типа, а также формы страницы и вопроса дают выбрать соавторов. Тема получает `co_authors` в
`EntryContent::decorate()`.

Шаблоны спрашивают право через `auth.can(...)`; для типов есть Twig-функция
`type_capability('post'|'page'|'question')`.

**Пользовательские роли.** `RoleRegistry` читает `roles.custom` (JSON: `slug → name + capabilities`), `Gate` объединяет их с конфигом и переключателями. Создать,
переименовать и выдать права можно на странице «Пользователи → Пользовательские
роли»; удалить роль — только если она не назначена ни одному пользователю. После
изменений `Gate::clearCache()` сбрасывает кэш прав.

**Переключатели в админке.** Права `content.create`, `content.edit` и
`media.upload` для ролей `user`, `moderator` и `editor` можно менять на странице
«Пользователи → Права ролей». Значения хранятся в настройке
`roles.capability_overrides`, базой остаётся `config/capabilities.php`;
`Gate::merge()` накладывает переключатели, администратор не участвует — у него
всё. Право `media.upload` требует подтверждённого e-mail и даёт загрузку своих
изображений и выбор только своих файлов; `media.manage` открывает полную
медиатеку. После сохранения вызывается `Gate::clearCache()`.

**Владение.** Право типа (`content.edit` у встроенных) открывает любую запись
типа. Право `content.create` — только свои: правило живёт в
`App\Services\Content\ContentAccess::canManage()` и вызывается через
`AdminHelpers::authorizePost()` / `authorizeRecord()`. Списки и счётчики
фильтруются по `author_id`, если права на чужие нет. Модерация вопросов
(одобрить, отклонить, очистить) требует именно права типа, а не создания.

## Типы контента

Описание типа — массив с ключами `label`, `public`, `settings_flag`, `route`,
`list_route`, `template`, `list_template`, `feed`, `search`, `sitemap`,
`comments`, `capability`, `admin_url`, `priority`, `fields`.

- Источники: `config/post_types.php` (встроенные `post`, `page`, `question`)
  и плагины (секция `types` манифеста).
- `App\Services\Content\EntryTypes` — единственная точка, где ядро спрашивает
  «как вести себя с типом». `normalizeType()` общий для конфига и плагинов.
- `App\Services\Content\PluginTypes` — читает включённые плагины, проверяет
  описания, пишет ошибки в `storage/logs/plugins.log`.
- `Content\TypeController` — готовый рендер публичной страницы и списка типа.
- Поля: `fields` в описании, значения в `entry_meta` (JSON), чтение и запись —
  `TypeFields`, разметка — макрос `admin/parts/type-fields.twig`.
- Возможности типа (`public`, `feed`, `comments`, `search`, `sitemap`,
  `best_answer`) можно переопределять в настройке `types.{type}.{capability}`;
  `EntryTypes` читает их раньше `config/post_types.php`.
- Админ-списки: `EntryAdminQuery::adminPage($type)` и `adminCounts($type)`.

Встроенные типы: `post` (`/{slug}`), `page` (`/{slug}`, приоритет ниже),
`question` (`/questions/{slug}`, видимость по `types.question.public`).

## Плагины

Манифест `plugins/{slug}/plugin.json`, секции: `class`, `file`, `routes`,
`assets`, `admin_menu`, `settings`, `capability`, `api`, `types`.

- `PluginManager` — обнаружение, нормализация, включение/выключение, загрузка
  классов, ошибки.
- Маршруты: свой `prefix` (`/series`) или технический `/plugin/{slug}`;
  `"admin": true` накрывает группу `AdminMiddleware`; префиксы ядра и чужие
  префиксы запрещены.
- Шаблоны: namespace `@plugin-{slug}` указывает на `templates/`.
- Настройки: `PluginSettings`, секция `settings` в манифесте.
- Миграции: `PluginMigrator` при активации.
- Права: `capability` манифеста закрывает страницу плагина; право типа —
  отдельная история (см. `docs/post-types.md`).

События ядра (константы `Hooks::*`): `head.end`, `header.start`,
`header.actions`, `header.end`, `footer.end`, `footer.before`, `footer.links`,
`plugin.activated`, `plugin.deactivated`, `entry.saved`, `entry.deleted`,
`entry.content.before`, `entry.content.after`, `entry.actions`, `entry.card.before`,
`entry.card.after`, `listing.header.before`, `listing.header.after`,
`listing.empty`, `author.profile.before`, `author.profile.card`,
`author.profile.after`, `comment.created`, `comment.status_changed`,
`comment.deleted`, `reaction.toggled`, `media.uploaded`, `media.deleted`,
`term.saved`, `term.deleted`, `settings.saved`, `user.registered`, `user.login`,
`user.logout`, `auth.register.fields`, `auth.register.saved`, `auth.profile.fields`,
`auth.profile.saved`, `auth.account.sections`, `admin.head`, `admin.footer`,
`admin.nav.end`, `admin.dashboard.after`, `admin.entry_edit.box`,
`admin.entry_edit.toolbar`, `admin.plugins.card_actions`.

Фильтры: `entry.content`, `entry.title`, `entry.excerpt`, `entry.new_url`,
`entry.edit_url`, `seo.description`, `comment.spam_check`, `nav.items`,
`user.menu.items`, `auth.register.errors`, `auth.profile.errors`,
`author.entries`, `feed.visibility`, `feed.default`, `editor.block.data`,
`editor.block.render`, `embed.rules`, `subscribe.after`, `maintenance.tick`,
`shortcode.{name}`.

## Темы

`theme.json` объявляет `tokens` (значения по умолчанию для CSS) и `supports`
(какие настройки оформления теме небезразличны). Админка показывает только
поддерживаемые поля, шаблоны проверяют `theme_supports('sidebar')` и читают
`setting('design.*')`. Не объявленные ключи: всё `true`, кроме `sidebar`.

Настройки `design.*` глобальные и переживают смену темы; «Сбросить оформление»
удаляет их и возвращает значения по умолчанию. Подробности — `docs/themes.md`.

Шаблоны загружает `ThemeLoader`: обычные ищутся в активной теме, затем в
`default`; служебные (`admin/`, `auth/`, `errors/`, `maintenance`) всегда берутся
только из `default`. `ThemeManager` поддерживает поле `parent` в `theme.json`
(цепочка наследования), но у встроенных тем `parent` не задан. Общие партиалы
тем вынесены в `themes/_shared` и доступны через namespace `@shared` (например,
`@shared/blog/parts/pager.twig` в `medium` и `minimal`). Остальные темы
переопределяют нужные шаблоны `default` (11–19 файлов на тему) и частично
дублируют разметку и CSS — см. «Технический долг».

## Ленты и профиль

Главная лента выбирается провайдером: `App\Services\Feed\FeedProvider` +
`FeedRegistry`. Встроенный провайдер — `LatestFeed`; плагины регистрируют свои
в `register()` и доступны через `?sort=<id>`. Неизвестный id — встроенная лента.

Какие записи попадают в ленту и публичные списки, решает
`App\Services\Feed\FeedVisibility::condition($viewer, $scope)` (алиас `p`,
без типа и `WHERE`): гостю — публичные и парольные, авторизованному — ещё
`members`, автору/соавтору/носителю права типа — доступные ему `private`;
`unlisted` в списки не попадает. Условие передаётся в выборки `EntryQuery`,
`Taxonomy`, `EntrySearch`, `EntryArchive` и в `LatestFeed`; плагин расширяет
его хуком `feed.visibility` (например, записями авторов из подписок).
`EntryContent::decorate($posts, $viewer)` выставляет `is_locked` (парольная
запись без доступа — без анонса, обложки и текста) и `visibility_marker`;
шаблоны тем выводят пометку после заголовка через
`blog/parts/visibility.twig`. Авторизованные списки не кэшируются и получают
`Cache-Control: private, no-store`, а списки с непубличными (кроме парольных)
записями — `X-Robots-Tag: noindex, nofollow` (`ListingPrivacy`).

Профиль автора отдаёт три точки расширения: `author.profile.before`,
`author.profile.card` (в карточке рядом с аватаром) и `author.profile.after`
(аргумент — массив автора). Через них плагин добавляет блоки вклада, кармы и
прочего, не трогая шаблон. Хуки стоят в `default`, `habra`, `medium`, `minimal`
и `notebook`; `journal` берёт `blog/author.twig` из `default`. На странице автора
также выводятся подписка (`blog/parts/author-subscribe.twig`) и донаты
(`blog/parts/project-donate.twig`), а карточка автора под записью —
`blog/parts/author-box.twig` в `habra` и `medium`. Выборку списка можно подменить
фильтром `author.entries` (`Services\Content\AuthorEntries`): пагинация и шаблон
остаются ядровыми.

## Аналитика

Просмотры записей ведёт `Services\Analytics\EntryViews`: итог — в `entries.views`,
разбивка по дням — в `entry_views_daily`. Засчитывается не больше одного просмотра
записи в сутки на посетителя (cookie `mts_seen`, HttpOnly, SameSite=Lax), без ботов;
авторизованные пользователи учитываются наравне с гостями (повтор за сутки отсекает
cookie). Вызовы — из рендера записи и из отдачи страницы кэшем (`ControllerEvent`).
Ошибки учёта выдачу не ломают. На дашборде админки `entries.views` даёт общий итог,
а `entry_views_daily` — просмотры за сегодня, за 7 дней и третью серию графика
активности; при ограничении по автору обе выборки фильтруются по его записям.

Провайдеры — `Services\Analytics\*`: интерфейс `AnalyticsProvider`, реестр
`AnalyticsRegistry` (Метрика и GA4), `Analytics` собирает включённые счётчики,
CSP-домены и маркер `#analytics`. Идентификаторы хранятся в
`analytics.metrika_id` и `analytics.google_id`, вкладка «Аналитика» — в
настройках сайта. Домены попадают в `script-src` и `connect-src` только для
включённых счётчиков; `public/index.php` оставляет строгий CSP по умолчанию.

Согласие на cookies ведёт `Services\Consent\Consent`: настройки `consent.enabled`
и `consent.version`, cookie `mts_consent` и first-party `consent.js`/`consent.css`.
Баннер и `analytics.js` работают на клиенте, поэтому HTML страницы одинаков для
всех и совместим с `PageCache`; до согласия сторонние счётчики не загружаются.
Капча относится к необходимым сервисам, её предупреждения и рекомендация
SmartCaptcha выводятся в админке, а страница политики общая для аналитики и капчи.

## SEO и индексация

Мультиязычный контент: при включённых переводах (`content_i18n.enabled`) маршруты
дополнительных языков живут в группе `/{locale}/...`, `ContentLocale::current()` задаёт
язык контента, а `EntryQuery::localeCondition()` и `Taxonomy::termLocaleCondition()` фильтруют
поиск, архив, ленты, категории и теги. Общие проверки языка вынесены в
`Locales::isProvided()` (задан ли явный фильтр языка) и
`ContentLocale::isFallbackLocale()` (язык строки отличается от текущего);
`EntryQuery::isFallbackLocale()` и `Taxonomy::isFallbackLocale()` — тонкие обёртки
над последней. Это два отдельных SQL-условия, а не общий
билдер: у записей fallback проверяет статус и дату публикации перевода в `entries`,
а у терминов — ещё и совпадение `taxonomy`, плюс явный язык и отключаемый fallback;
обобщение усложнило бы самую чувствительную часть i18n без выигрыша.
Страница записи получает `language_links` для
переключателя языков; для опубликованных переводов выводятся `hreflang`/`x-default`.
Переводы группы для обоих блоков запрашиваются один раз на страницу
(`EntryTranslations::translationsFor()`). Данные шаблона страницы записи
(контент, SEO, комментарии с правами и реакциями, похожие, метки, переводы)
собирает `Services\Content\EntryViewData::build()` — контроллер только считает
просмотр и рендерит шаблон.
Если найден только язык по умолчанию, адрес с чужим префиксом отвечает `301` на язык
исходной записи. `sitemap.xml` содержит URL всех языковых версий, а RSS/JSON Feed и
фиды категорий доступны с языковым префиксом (`/en/feed`, `/en/feed.json`).
Slug записи уникален в пределах `(locale, slug)`, термина — в пределах
`(taxonomy, locale, slug)`; история `entry_slugs` также различает языки.

`Services\Seo\IndexNow` хранит ключ `seo.indexnow_key`, пишет файл
`public/{key}.txt` и отправляет изменённые URL в `api.indexnow.org`. Хуки
`entry.saved` и `entry.deleted`, зарегистрированные в `ControllerEvent`,
уведомляют поисковики об опубликованных и удалённых записях; отложенные и
черновики пропускаются. Ошибки сети пишутся в `storage/logs/indexnow.log` и не
ломают сохранение записи. Ручной пинг доступен в SEO-вкладке настроек.

`Services\Seo\YandexWebmaster` работает с API Вебмастера v4 по OAuth-токену
`seo.webmaster_token`: определяет `user_id` и `host_id` (или берёт
`seo.webmaster_host_id`), проверяет подключение, отправляет sitemap в
`user-added-sitemaps`, читает `diagnostics` и ставит URL в `recrawl/queue`.
Действия вызываются из SEO-вкладки (`POST /admin/settings/indexing`).

`Services\Seo\YandexSpeller` проксирует проверку орфографии через
`speller.yandex.net`; `SpellerController` принимает текст из редактора
(`POST /admin/entries/spellcheck`), а кнопка в шаблоне записи показывает список
ошибок и вариантов.

## Приватность записей и доступ к сайту

Видимость записи хранится в `entries.visibility` (`public`, `unlisted`, `members`,
`private`, `password`), пароль — в `entries.password_hash`. Правила проверки собраны
в `Services\Content\EntryAccess`: `canView()` (public/unlisted доступны всем,
members — авторизованным, private — автору/соавтору/носителю права типа,
password — после разблокировки или владельцу), `needsPassword()`,
`verifyPassword()`, `unlock()`/`lock()` (сессионный флаг `post_unlock_{id}`).
Формы записи и страницы (`EntryFormService`) сохраняют видимость и хеш пароля.
В публичных лентах и списках (главная, категории, теги, автор, поиск, архив,
списки типов) действует условие `FeedVisibility`: гостю видны публичные и
парольные записи (парольная — с пометкой после заголовка, без анонса и обложки
до открытия), авторизованному — ещё `members`, автору/соавтору/носителю права
типа — доступные ему `private`; `unlisted` в списки не попадает. В RSS/JSON,
sitemap, API, IndexNow, Webmention и сайдбаре комментариев непубличные записи
по-прежнему исключены. Публичный контроллер
`Content\EntryController` находит запись по корневому адресу одним запросом среди
типов с маршрутом `/{slug}` в порядке приоритета
(`EntryQuery::findPublishedAnyVisibilityAmong()`) и
показывает форму пароля (`blog/password.twig`, `POST /{slug}/unlock`), а для
непубличных страниц отключает `PageCache` и ставит `X-Robots-Tag: noindex, nofollow`.

Закрытие сайта — `Services\Access\SiteAccess`: режим `site.access_mode`
(`open`, `members`, `password`), пароль `site.access_password_hash`, версия
`site.access_version` для сброса сессий, флаг `site.noindex`. Гейт
`ControllerEvent::before()` пропускает админку, вход/выход, `/access`, статику,
служебные адреса и `/preview`, для лент/API/sitemap отвечает 403, остальным —
редирект на `/access` или `/login`. Страница входа — `AccessController` и
`auth/access.twig`, попытки ограничены `Throttle`. Закрытый режим и
`site.noindex` добавляют `X-Robots-Tag: noindex, nofollow` и meta robots.

## Внешний вход (OAuth)

Вход через Яндекс ID и VK ID устроен как реестр провайдеров: интерфейс
`Services\OAuth\OAuthProvider`, встроенные `YandexOAuthProvider` и
`VkOAuthProvider`, регистрация — `OAuthRegistry::register()` (плагин может
добавить своего провайдера в `register()`). `Services\OAuth\OAuthService`
хранит в сессии `state` и PKCE `code_verifier`, собирает callback
`/oauth/{provider}/callback` и через `OAuthProvider::fetchUser()` получает
`id`, `email`, `name`, `email_verified`. Привязки лежат в таблице
`oauth_identities` (уникальны по паре провайдер и внешний id, одна привязка
провайдера на пользователя). Автосвязывание с существующим аккаунтом по email
разрешено только при `email_verified = true` (Яндекс ID); иначе вход паролем
привязывает внешний аккаунт из `oauth_pending_link`. Новый пользователь
создаётся через `User::create` с `registered_via` провайдера (и
`email_verified_at` при подтверждённой почте), если регистрация включена.
Маршруты — `GET /oauth/{provider}` и `/oauth/{provider}/callback`
(`Auth\OAuthController`), настройки — вкладка «Вход через ID»
(`oauth.yandex_*`, `oauth.vk_*`), формы входа/регистрации показывают кнопки
через Twig-функцию `oauth_providers()`, в кабинете — привязка и отвязка.

## Обновление движка

`Services\System\Updater` принимает ZIP-архив релиза (архив с корневой папкой или
файлами в корне), проверяет пути и размеры, сверяет `VERSION` с установленной
версией и распаковывает архив в staging `storage/updates/stage-*`. Перед заменой
создаётся страховочная копия базы и uploads (`BackupService`). Файлы накладываются
поверх текущих с сохранением копий изменённых в `rollback-*`; `.env`, `storage/`,
`public/uploads/`, `.git/` и пользовательские плагины/темы не затрагиваются.
Затем выполняются миграции ядра и плагинов (`Installer::migrate()`); при ошибке
файлы возвращаются из rollback-каталога, а база — из страховочной копии, кэш и
OPcache сбрасываются. Доступно в админке («Состояние» → «Обновление движка из ZIP»)
и командой `php console update path/to/release.zip`.

## Кэш

- `PageCache`: полный HTML страницы, ключ — `sha1(локаль | хост | тема | версия | URI)`.
  Тема в ключе с 0.6.5: после смены оформления старый HTML не отдаётся; версия берётся
  из файла `VERSION` — после обновления файлов разметка из старого кэша не отдаётся.
- CSP-nonce в кэше не хранится: при записи значение заменяется меткой `{{CSP_NONCE}}`
  (`PageCache::normalize()`), при отдаче подставляется nonce текущего запроса
  (`PageCache::render()`). ETag считается по нормализованному HTML, поэтому одинаков
  для всех запросов к странице.
- Рядом с HTML лежит `.meta` с id записи (если страница отрендерена как запись) —
  по нему при отдаче из кэша засчитывается просмотр. Файлы `.meta` удаляются вместе
  с HTML при `forget()`, `flush()`, `evict()` и `purgeExpired()`.
- `CacheInvalidator`: сброс при публикации, удалении, комментарии, смене темы;
  для переводов `forPostGroup()` инвалидирует страницы всех версий `translation_group`
  и общие списки, `forTermGroup()` — все переводы термина и его slug.
- Настройки (`TypedSettings::all`) и результат `Gate::allows` кэшируются в памяти
  на запрос; `Settings::set`/`setMany` сбрасывают кэш.
- Кэш типов и плагинов — статический, в пределах запроса; список типов не
  кэшируется между запросами.
- Занятые корневые адреса (`Entry::reservedSlugs()`: статические пути ядра и
  префиксы маршрутов из `plugins/*/plugin.json`) кэшируются на запрос; сброс —
  `Entry::forgetReservedSlugs()`.

Вычисляемые поля карточки: если у записи нет `cover_id`, обложка берётся из
первой картинки EditorJS. `EntryContent::decorate()` разбирает `content_json`
один раз на запись и переиспользует блоки для `cover_image`, `card_excerpt` и
`card_excerpt_html` (раньше JSON мог разбираться до трёх раз). Замер на
рабочей базе (11 записей, в среднем ~2 КБ JSON) дал ~0,1 мс на страницу из
10 карточек; синтетическая запись на 500 блоков (~540 КБ) разбирается ~1 мс.
Поэтому отдельная колонка-кэш обложки не заводилась — миграция и синхронизация
дороже выигрыша. `search_text` в выборки постов не входит: он только
записывается при сохранении и используется в SQL FULLTEXT-поиске, а из строк
не читается, и его не гоняют в списках.

## Состояние на запрос и асинхронность

Приложение рассчитано на синхронный режим HLEB: один процесс — один запрос,
статические значения живут до его конца. В асинхронном режиме (`Settings::isAsync()`)
воркер обслуживает несколько запросов подряд, и такой кэш перетекает между ними.

Небезопасные точки:

- `AuthService::$current`, `$loaded`, `$avatar`, `$avatarLoaded` — текущий пользователь;
- `Gate::$capabilities`, `$cache` — права роли и результаты проверок;
- `SigningKey::$key`, `$persistFailed`, `$fileOverride` — ключ подписи CSRF и ссылок;
- `PageCache::$disabled`, `$dirOverride`, `$postId`, `$requestTags` — режим
  отключения, подмена каталога для тестов, запись текущего рендера и теги
  страницы; между запросами их нужно сбрасывать
  (`PageCache::resetTags()` и явный сброс состояния в начале запроса);
- `Entry::$reservedSlugsCache` — кэш занятых корневых адресов на запрос
  (сбрасывается `Entry::forgetReservedSlugs()`); список плагинов между запросами
  может измениться.

Перед включением async эти значения нужно сбрасывать в начале запроса или
переносить в объекты с временем жизни запроса. Пока `Settings::isAsync()` должен
оставаться `false`; асинхронный запуск не поддерживается.

## Данные

Основные таблицы: `entries` (все типы), `entry_meta` (поля, JSON),
`entry_authors` (соавторы), `entry_revisions`, `entry_autosaves`,
`entry_slugs`, `entry_views_daily`, `taxonomies`, `term_relationships`,
`comments`, `reactions`, `media`, `users`, `user_meta`, `user_bans`,
`settings`, `notifications`, `webmentions`, `webmentions_outbox`,
`contact_messages`, `menu_items`, `audit_logs`, `rate_limits`,
`auth_attempts`, `remember_tokens`, `password_resets`, `email_activations`,
`subscriptions`, `section_moderators`, `payment_orders`, `payments`,
`payment_events`, `access_grants`, `oauth_identities`.

Миграции — `phphleb/migration` (движок Hleb) за контрактом
`App\Contracts\MigrationRunner`: сервисы работают через адаптер
`App\Models\HlebMigrationAdapter`, файлы `db/migrations/Migration_<версия>_<имя>.php`
наследуют `Phphleb\Migration\Src\StandardMigration`, учёт применённых — таблица
`migrations` (label, datecreate). `phinxlog` осталась от прежних версий и в чистой
установке её нет; код её не читает. Страница `/admin/status/schema` сверяет файлы
миграций с `migrations` и показывает неприменённые.

Общий список полей и JOIN'ов для выборок записей — `App\Models\EntrySelect`;
его используют и публичные (`EntryQuery`), и админские (`EntryAdminQuery`)
запросы, чтобы колонки не расходились. Аналитические сводки (просмотры,
вопросы, активность публикаций по дням, последние записи для дашборда и данные
аудита контента) собраны в `App\Models\EntryStats`, а не в публичном `EntryQuery`.
Модели DI-миграции — `EntryStats`, `EntrySlug`, `EntryFeedQuery`, `EntrySearch`,
`Migration`, `EntryViewDaily`, `EntryArchive`, `RateLimit`, `AuditLog`,
`PaymentEvent`, `Subscription`, `UserMeta`, `AccessGrant`, `EntryAutosave`,
`EntryRevision`, `SectionModerator`, `Payment`, `PaymentOrder`, `EntryMeta`,
`EntryAuthor`, `OAuthIdentity`, `ContactMessage`, `Notification`, `Reaction`,
`MenuItem`, `Webmention`, `Media`, `Comment`, `UserQuery`, `User`, `Entry`,
`EntryAdminQuery`, `EntryQuery`, `Taxonomy`: получают `App\Contracts\Database`
через конструктор, не вызывают `Db::` и создаются в `ContainerFactory` заново на
каждый вызов с текущим `Db::adapter()` (не кэшируются как синглтоны — так
подмена `Db::setAdapter()` в тестах действует и между тестами). Доступны как
`entryStats()`, `entrySlug()`, `entryFeedQuery()`, `entrySearch()`, `migration()`,
`entryViewDaily()`, `entryArchive()`, `rateLimit()`, `auditLog()`,
`paymentEvent()`, `subscription()`, `userMeta()`, `accessGrant()`,
`entryAutosave()`, `entryRevision()`, `sectionModerator()`, `payment()`,
`paymentOrder()`, `entryMeta()`, `entryAuthor()`, `oauthIdentity()`,
`contactMessage()`, `notification()`, `reaction()`, `menuItem()`,
`webmention()`, `media()`, `comment()`, `userQuery()`, `user()`,
`entryAdminQuery()`, `entryQuery()`, `taxonomy()` в контейнере и через
`BaseContainer::instance()`. Контракт `Database` в контейнере отдаёт
`Db::adapter()`, поэтому подмена `Db::setAdapter()` в тестах продолжает работать.

Термины по набору slug выбираются пачкой — `Taxonomy::findBySlugs()` (язык с
fallback) или `Taxonomy::findBySlugsExact()` (точная локаль); обе использует
`EntryTaxonomies::sync()` при сохранении рубрики и тегов записи, чтобы не делать
отдельный запрос на каждый тег.

Многошаговые записи выполняются в транзакции через
`App\Contracts\Database::transaction(callable)`:
исключение внутри откатывает все изменения, вложенный вызов присоединяется к
внешней транзакции. Так создаются и правятся посты, страницы и записи типов.

Общий конвейер сохранения записи — `Services\Content\EntryPersistence`
(`create()` / `update()`): транзакция, `Entry::createPost`/`updatePost`,
таксономии, соавторы, снимок ревизии и сброс страничного кэша. Его используют
и `EntryCreator`/`EntryUpdater` (фронт, плагины, API), и `EntryAdminService`
(админка постов и универсальная админка типов), чтобы порядок шагов и побочных
эффектов не расходился; события после сохранения (хук `entry.saved` и webmention)
вызываются через `EntrySaveEvents::dispatch()`. `EntryPersistence` и
`EntrySaveEvents` — обычные сервисы с зависимостями через конструктор:
`EntryPersistence` получает `Database`, `Entry`, `EntryAdminQuery`,
`EntryAuthor`, `EntryRevision`, `EntrySlug`, `EntryTaxonomies`, а
`EntrySaveEvents` — `HookManager`, `EntryAdminQuery`, `WebmentionOutgoingService`.
`EntryUpdater` получает `EntryAdminQuery`, `EntryPersistence` и `EntrySaveEvents`
через конструктор; в контейнере сервисы доступны как `entryPersistence()`,
`entrySaveEvents()`, `entryCreator()` и `entryUpdater()`.

## Как расширять

- **Новый встроенный тип** — запись в `config/post_types.php` + шаблон.
- **Тип от плагина** — секция `types`, наследник `TypeController`, два маршрута.
- **Поле типа** — `fields` в описании; форма рисуется макросом.
- **Событие/фильтр** — `HookManager`; имена фиксированных хуков — константы `App\Services\Hooks\Hooks`,
  список и аргументы — в `docs/plugins.md`.
- **Новая страница ядра** — маршрут в `routes/map.php`, контроллер в
  `app/Controllers`, шаблон в `themes/default`.

## Сделано

- Права `content.create`/`content.edit` с проверкой владения и переключателями
  ролей в админке.
- 0.9.11: подписки на авторов перенесены в ядро (`subscriptions`), добавлены
  `site.blog_mode`, `site.donate_mode`, ссылка доната автора, право
  `media.upload`, CSP `form-action` с доменами платёжных шлюзов.
- 0.9.12: `EntryPersistence`, `EntrySaveEvents` и `EntryTaxonomies` переведены на
  конструкторную инъекцию; `EntryUpdater` получает `EntryAdminQuery`,
  `EntryPersistence` и `EntrySaveEvents`. Подключение `highlight`/`code-block` и
  `gallery-lightbox` сделано условным по содержимому страницы; `_orig`-копии
  EditorJS исключены из сборки; `themes/_shared` доступен через `@shared`,
  общий `pager.twig` вынесен туда; тесты разделены на unit/integration, а CI
  проверяет применённые миграции.
- Страница проверки схемы `/admin/status/schema`.
- Ленты главной через `FeedProvider`, хуки профиля автора в `default`, `habra`,
  `medium`, `minimal`, `notebook` (`journal` наследует `default`).
- Разбор `COUNT(*) OVER ()` — `Services\Pagination\PageRows`.
- `AuthController` разделён на `Auth\*` и `Account\*`; письма об аккаунте —
  `Services\Auth\AccountMailer`.
- Аналитика через `Services\Analytics\*`: Метрика и GA4, вкладка «Аналитика»,
  внешний `analytics.js` и динамический CSP без inline-кода. В настройках
  выбирается опубликованная страница политики; ссылка выводится в подвале,
  а при включённых сторонних сервисах без страницы админка показывает предупреждение
  на дашборде и во вкладке «Аналитика». Счётчики загружаются после согласия в баннере.
- Логотипы: настройка `site.logo` для шапки и `taxonomies.logo_path` для
  категорий; вывод в `default`, `habra` и `notebook`, загрузка и удаление в админке.
- Пользовательские роли: `RoleRegistry`, `roles.custom`, создание и выдача прав
  в админке, `users.role` хранится строкой.
- Дополнительные поля профиля: конструктор в админке (`profile.fields`), значения
  в `user_meta`, публичные поля — на странице автора.
- Соавторы записей, страниц и вопросов: `entry_authors`, общий блок выбора,
  права владельца и вывод в публичных шаблонах.
- Тема `notebook`: одноколоночный дневник, тёмная схема, превью в админке и
  оформленные комментарии с реакциями.
- Универсальная админка типов `/admin/type/{type}`: список, форма, корзина,
  восстановление, категории и теги, обложка, SEO-поля, ревизии, автосохранение
  и поля из `entry_meta` без своего контроллера.
- Права и модерация: единая политика доступа к контенту
  `Services\Security\ContentPolicy` (права типа, `content.create`, разделы,
  модерация, владение/соавторство); контекст `type`/`category` в `Gate::allows()`,
  права плагинов через `CapabilityRegistry`, модераторы разделов в таблице
  `section_moderators` (модель `SectionModerator`, сервис `SectionModerators`),
  фильтрация админ-списков по модерируемым разделам, флаг типа `moderation`,
  очередь «На модерации» (`pending`) и действия `approve`/`reject` в
  универсальной админке.
- Стабильный plugin API: `PluginManager::API_VERSION = 1.0.0`, схема манифеста `1`,
  `requires.api`/`requires.app`, раздел «Стабильность API» в `docs/plugins.md`
  и контрактный тест `tests/PluginApiContractTest.php`.
- Контроллеры читают запрос через `$this->request()` без суперглобалов, CSRF
  проверяется один раз в `ControllerEvent`; проверка слоя —
  `bin/check-controller-request.php --check`.
- Админ-контроллеры разделены по предметным областям: `UserController`
  (пользователи, баны, роли пользователей), `RoleController` (переключатели
  прав и пользовательские роли), `ProfileFieldController` (поля профиля);
  `CategoryController` и `TagController` с общим трейтом `TermAdminHelpers`
  вместо `TaxonomyController`; `BackupController` (копии, восстановление и
  экспорт) отделён от `SystemController`; `SeoIndexingController` — от
  `SettingsController`; `MediaActionsController` (удаление, alt, массовые
  операции, обложка) — от `MediaController`; `EntryActionsController`
  (массовые действия, корзина, Markdown) — от `EntryController`;
  `TypeActionsController` (удаление, восстановление, модерация) — от
  `TypeRecordsController` с общим трейтом `TypeRecordHelpers`. Проверка
  назначения ролей живёт в `RoleRegistry` (`userRole`, `userCapabilities`,
  `canUserAssignRole`, `assignableRoles`). Фабрика `EntryFormService` вынесена
  в `AdminHelpers::forms()`, сохранение автосохранения — в
  `EntryFormService::autosave()`, а создание/обновление записи с таксономиями,
  соавторами и ревизией — в `Services\Admin\EntryAdminService` поверх общего
  конвейера `Services\Content\EntryPersistence`.
- Безопасность: ссылки в письмах из `APP_URL` (`Url::absoluteFromApp`), CSRF отклоняет
  POST без `Origin`/`Referer`, webmention пиннит проверенный IP (IPv6 + DNS rebinding),
  `deleteFiles` проверяет реальный путь, роль `admin` назначает только администратор,
  `.env` в бэкап по умолчанию не попадает (включается опцией для переноса),
  `installed.lock` входит в архив всегда и восстанавливается вместе с базой.
  Внешние копии в S3: `Services\Backup\S3Storage` + минимальный `S3\S3Client`
  (подпись AWS Signature V4 через cURL, без внешних библиотек).
- Общая CSP (`App\Services\Security\Csp`), транзакции через `App\Contracts\Database::transaction()`, общий список полей
  (`EntrySelect`), константы хуков (`Hooks`), рендер и санитайзер EditorJS разбиты на классы
  по типам блоков.
- Бизнес-слой отвязан от Hleb2: интерфейсы `Database`, `Session`, `Request`, `RuntimeConfig`,
  `Redirect` + адаптеры `Hleb*Adapter` и юнит-моки (MockDatabase, SessionMock, `App\Http\Request`).
  Проверка слоёв — `bin/check-framework-in-services.php`.

## Технический долг и план

Технический долг не блокирует выпуск 0.9.x, но требует плановой чистки к 1.0:

- **Статические фасады и сервис-локатор.** Контракты `App\Contracts\{Database,Session,Redirect,RuntimeConfig,UrlRouter}`
  зарегистрированы в `ContainerFactory`. Сервисы, модели, `app/helpers.php` и плагины
  уже переведены на конструкторную инъекцию зависимостей, `PluginHost` и
  существующие фасады без `BaseContainer::instance()`. Middleware, события
  и консольные команды получают контейнер штатно через `$this->container`;
  `BaseContainer` остаётся только определением контейнера. `ContainerFactory`
  не обращается к `BaseContainer::instance()`: запрос приходит через
  `RequestReference`, откат БД — через `DbReference::rollback()`, а контейнер
  передаётся плагинам при `PluginManager::boot()`. Статические фасады
  `App\Models\{Db,Session,Redirect,RuntimeConfig,UrlRouter}` сосредоточены
  в адаптерах, `ContainerFactory`, `Repositories\SettingsLocator` и тестовых
  подменах; новых вызовов фасадов в контроллерах и сервисах быть не должно.
  Цель к 1.0 — устранить оставшиеся статические фасады в адаптерах, передавая
  зависимости через конструктор.
- **Дубли шаблонов и CSS тем.** `themes/default` содержит 114 Twig-шаблонов;
  остальные темы переопределяют 11–19 файлов `default` (всего: `habra` 20,
  `medium` 17, `minimal` 16, `journal` 14, `notebook` 13). Часть общих
  партиалов уже вынесена в `themes/_shared` (namespace `@shared`, например
  `pager.twig` для `medium` и `minimal`), но структура многих переопределений
  всё ещё повторяется; `parent` в `theme.json` не используется. CSS: общий
  `public/assets/css/public-base.css` — 45,6 КБ, `theme.css` у `default` 35,4 КБ,
  у `habra` 45,3 КБ, у `medium` 34,8 КБ (плюс `base.css` и `minimal.css`), у
  `notebook` 20,9 КБ (плюс vendor-стили 54,8 КБ). Дальнейшие кандидаты — новые
  общие партиалы в `@shared` и вынос общих CSS-правил в `public-base.css`.
- **Имена `post` вокруг общего хранилища `entries`.** Тип записи `post` —
  полноценный тип наряду с `page`, `question` и типами плагинов; публичные
  страницы записей открываются по `/{slug}` (и `/{locale}/{slug}`), поэтому
  `post` в индексируемых URL нет. Таблицы и колонки БД переименованы в
  `entries`/`entry_*`; админские маршруты и имена переведены на `/admin/entries`
  и `admin.entries.*` без редиректов со старых путей; хуки работают через
  канонические `entry.*`, `admin.entry_edit.*`, `author.entries`. Совместимыми
  остаются PHP-константы `Hooks::POST_*`/`FILTER_POST_*`, API-алиасы
  `/api/posts`, `/api/post/{slug}`, `target_type = 'post'`, ключи экспорта
  `posts`/`post_*`/`post_id`, методы `Entry::createPost()`/`updatePost()` и
  Twig-функция `post_meta()`. Внутренние имена, охватывающие все записи,
  переведены на `entries`: `Media::usedInEntries()`,
  `Dashboard::recentEntries()`, шаблоны `admin/entries/*`, локальные `$entries`;
  старые `usedInPosts()`, `recentPosts()` и ключи шаблонов
  `posts`/`recent_posts` оставлены совместимыми обёртками.
- **`LegacyDataMigrator`.** Сознательный legacy-слой для переноса старых
  JSON-настроек при обновлении очень старых установок; новый код не должен
  опираться на него, удалять его до прекращения поддержки таких обновлений
  нельзя.
- **Крупные классы.** `Taxonomy` (1040 строк), `RestoreService` (992), `ContentImport` (924),
  `Comment` (829), `EntryQuery` (827), `PageCache` (810), `Updater` (722),
  `EntryTypesService` (610), `Installer` (626), `SettingsService` (626),
  `EntryAdminQuery` (624), `BaseContainer` (1050) — первые кандидаты на распил
  после стабилизации, не перед 1.0. Выделять самостоятельные сервисы по мере
  изменения соответствующих сценариев, не переписывать их одним пакетом.
- **Тесты и CI.** CI проверяет PHP 8.2/8.3, MySQL 8.0 и MariaDB 10.5, PHPStan,
  переводы, SQL-колонки, слои, контроллеры, CS Fixer, PHPUnit, применённые
  миграции и синтаксис JS.
  Браузерных/E2E-сценариев для админки пока нет; их стоит добавить отдельным
  этапом. Установка из релизного архива и обновление проверяются вручную.

Полноценные ревизии для вопросов не планируются: в админке вопросов меняется
только ответ, а изменение фиксируется в журнале аудита (`question.answer`).
При необходимости в запись аудита можно добавить прежний и новый текст ответа.

## Проверка

```bash
composer test:unit                # юнит-тесты без БД
composer test:integration         # интеграционные тесты; нужны TEST_DB_*, рабочий .env не используется;
                                  # без TEST_DB_HOST или MySQL интеграционные пропускаются;
                                  # шаблон БД переиспользуется между процессами, таймаут установки — TEST_APP_RUN_TIMEOUT (600 с)
composer test:smoke               # быстрый HTTP-smoke админки без браузера и JS
composer test:all                 # оба набора PHPUnit
php vendor/bin/phpstan analyse    # level 8
php bin/lang-scan.php --check     # ключи ru/en
php bin/check-sql-columns.php --check      # нет SELECT * в app, migrations, plugins и tests
php bin/check-db-in-services.php --check   # нет прямого SQL в app/Services и app/Models (кроме Db.php и HlebDatabaseAdapter.php)
php bin/check-framework-in-services.php --check  # бизнес-слой без Hleb (классы, Phphleb, HLEB_*, Route::); известный долг — отдельным списком
php bin/report-framework-surface.php             # отчёт: где Hleb используется, по слоям (--files — список файлов)
php bin/check-controller-request.php --check     # контроллеры без суперглобалов и дублей CSRF
php bin/check-migrations.php --check             # все миграции ядра и плагинов применены к БД из .env
php bin/build-release.php         # архив для установки
```

