# Архитектура

Карта движка: какие слои есть, кто за что отвечает, где лежат проверки прав
и что ещё не доделано. Документ описывает состояние **v0.6.6** и задуман как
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

Правило слоёв: контроллер не пишет SQL, модель не рендерит, сервис не знает
о HTTP. Исключения существуют (см. «Технический долг»), но новое так не пишем.

## Поток запроса

**Публичная страница**

1. `public/index.php` → HLEB ищет маршрут в `routes/map.php`.
2. Middleware (если есть): для админки — `AdminMiddleware`.
3. Контроллер: `HomeController` (главная), `BlogController` (запись, листинги,
   комментарии), `SeoController` (sitemap, RSS), `QuestionsController`, `Content\TypeController`.
4. Данные: `PostQuery` / `PostContent`; права и настройки — `Settings`, `Gate`.
5. Рендер: `ViewFinder` ищет шаблон в активной теме, затем в `default`.
6. Кэш страницы проверяется до рендера, запись в кэш — после.

**Админка**

1. Префикс `/admin`, middleware проверяет право раздела.
2. `app/Controllers/Admin/*`: список, форма, действия.
3. `AdminHelpers`: CSRF, JSON, рендер, проверки типа записи.
4. Действия пишут `Audit`, дергают хуки, инвалидируют кэш.

**Плагин**

1. `PluginManager` читает `plugin.json` включённых плагинов.
2. `routes/plugins.php` подключает файлы маршрутов под префиксом плагина.
3. `boot()` создаёт класс плагина и вызывает `register()` — тот вешает хуки.

## Контроллеры

| Файл | Строк | Ответственность |
|---|---|---|
| `AuthController` | средняя | вход, регистрация, 2FA, пароль, профиль, аватар |
| `Account\CommentsController` | небольшая | «мои комментарии»: список, правка, удаление |
| `Content\PostController` | крупная | запись, страница, превью черновика |
| `Content\ListingController` | крупная | категории, теги, автор, поиск, архив |
| `Content\CommentController` | средняя | комментарии на странице записи |
| `HomeController` | небольшая | главная, обслуживание, смена языка |
| `SeoController` | ~322 | sitemap, RSS/JSON-лента, robots |
| `ApiController` | средняя | JSON API записей и таксономий |
| `QuestionsController` | средняя | вопрос читателя: список, форма, страница |
| `Admin\PostController` | ~358 | записи: список, форма, сохранение, корзина |
| `Admin\PageController` | небольшая | страницы |
| `Admin\QuestionController` | средняя | очередь вопросов, ответ, корзина |
| `Admin\RevisionController` | небольшая | превью, diff, откат ревизий |
| `Admin\*` | — | комментарии, медиа, меню, таксономии, настройки, темы, пользователи, импорт, статус |
| `Content\TypeController` | небольшая | публичные страницы типа, объявленного плагином |

Раскладка сделана в 0.6.7: `BlogController` больше нет, его методы разложены
по `Content\*`; «мои комментарии» вынесены из `AuthController` в
`Account\CommentsController`. Общие помощники кабинета (`service()`,
`requireUser()`, `backWithError()`) живут в трейте `Concerns\AccountHelpers`.

Правило на будущее: контроллер отвечает за одну предметную область.
Публичное чтение — `Content\*`, кабинет — `Account\*`, админка — `Admin\*`,
вход и безопасность — `AuthController`.

## Права

Права описаны в `config/capabilities.php`: карта «роль → список прав». Роли
фиксированы (`user`, `moderator`, `editor`, `admin`), администратор наследует
всё. Проверка — `Gate::allows($userId, $cap)` и `Gate::allowsCurrent($cap)`;
результат кэшируется на запрос.

Разделы админки закрывает `AdminMiddleware`. У него две карты:

- `PATH_CAPABILITIES` — статические разделы (`/media` → `media.manage`,
  `/settings` → `settings.manage` и т. д.);
- `TYPE_PATHS` — разделы контента (`/posts` → тип `post`, `/pages` → `page`,
  `/questions` → `question`). Право берётся из `PostTypes::capability($type)`,
  поэтому тип может объявить своё право.

Записи проверяются отдельно от разделов: `AdminHelpers::authorizePost($post)`
для загруженной записи и `authorizeRecord($id)` (тип и автор по id через
`PostAdminQuery::accessRow()`). Это закрывает подмену id: открыть вопрос
через `/admin/posts/{id}` нельзя.

Шаблоны спрашивают право через `auth.can(...)`; для типов есть Twig-функция
`type_capability('post'|'page'|'question')`.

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
- `App\Services\Content\PostTypes` — единственная точка, где ядро спрашивает
  «как вести себя с типом». `normalizeType()` общий для конфига и плагинов.
- `App\Services\Content\PluginTypes` — читает включённые плагины, проверяет
  описания, пишет ошибки в `storage/logs/plugins.log`.
- `Content\TypeController` — готовый рендер публичной страницы и списка типа.
- Поля: `fields` в описании, значения в `post_meta` (JSON), чтение и запись —
  `TypeFields`, разметка — макрос `admin/parts/type-fields.twig`.
- Админ-списки: `PostAdminQuery::adminPage($type)` и `adminCounts($type)`.

Встроенные типы: `post` (`/{slug}`), `page` (`/{slug}`, приоритет ниже),
`question` (`/questions/{slug}`, видимость по `questions.public`).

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

События ядра: `post.saved`, `post.deleted`, `comment.created`,
`comment.status_changed`, `comment.deleted`, `media.uploaded`, `media.deleted`,
`term.saved`, `term.deleted`, `settings.saved`, `user.registered`,
`user.login`, `user.logout`, `admin.nav.end`, `admin.head`, `admin.footer`,
`admin.post_edit.box`, `admin.post_edit.toolbar`, `head.end`, `footer.end`,
`post.content.before`, `post.content.after`, `post.card.after`.

Фильтры: `post.content`, `post.title`, `post.excerpt`, `seo.description`,
`comment.spam_check`, `editor.block.data`, `editor.block.render`,
`shortcode.{name}`.

## Темы

`theme.json` объявляет `tokens` (значения по умолчанию для CSS) и `supports`
(какие настройки оформления теме небезразличны). Админка показывает только
поддерживаемые поля, шаблоны проверяют `theme_supports('sidebar')` и читают
`setting('design.*')`. Не объявленные ключи: всё `true`, кроме `sidebar`.

Настройки `design.*` глобальные и переживают смену темы; «Сбросить оформление»
удаляет их и возвращает значения по умолчанию. Подробности — `docs/themes.md`.
## Кэш

- `PageCache`: полный HTML страницы, ключ — `sha1(локаль | хост | тема | URI)`.
  Тема в ключе с 0.6.5: после смены оформления старый HTML не отдаётся.
- `CacheInvalidator`: сброс при публикации, удалении, комментарии, смене темы.
- Настройки (`Settings::all`) и результат `Gate::allows` кэшируются в памяти
  на запрос; `Settings::set`/`setMany` сбрасывают кэш.
- Кэш типов и плагинов — статический, в пределах запроса; список типов не
  кэшируется между запросами.

## Данные

Основные таблицы: `posts` (все типы), `post_meta` (поля, JSON),
`post_revisions`, `post_autosaves`, `taxonomies`, `term_relationships`,
`comments`, `reactions`, `media`, `users`, `user_meta`, `user_bans`,
`settings`, `notifications`, `webmentions`, `webmentions_outbox`,
`contact_messages`, `menu_items`, `audit_logs`, `rate_limits`,
`auth_attempts`, `remember_tokens`, `password_resets`, `email_activations`,
`phinxlog`.

Миграции — Phinx, `db/migrations`. В 0.6.6 новых миграций нет: изменения
только в коде и настройках (дефолты `Settings::DEFAULTS`).

## Как расширять

- **Новый встроенный тип** — запись в `config/post_types.php` + шаблон.
- **Тип от плагина** — секция `types`, наследник `TypeController`, два маршрута.
- **Поле типа** — `fields` в описании; форма рисуется макросом.
- **Событие/фильтр** — `HookManager`, имя в документации хуков.
- **Новая страница ядра** — маршрут в `routes/map.php`, контроллер в
  `app/Controllers`, шаблон в `themes/default`.

## Технический долг и план

1. **Права на действие и владение** (2–3 дня): `content.create` (создать),
   `content.edit` (управлять любым), `canManage($post)` = автор или
   `content.edit`. Проверку писать сразу как «право + объект»
   (`Gate::allowsOn($user, $cap, $post)`), чтобы позже добавить контейнеры
   без переписывания вызовов.
2. **Generic-админка для плагинных типов** (2–3 дня): список и форма поверх
   `PostAdminQuery::adminPage($type)` и макроса полей.
2. **Ревизии для вопросов** (0,5–1 день): флаг типа, общий механизм
   `PostRevision`.
3. **Обновление из админки**: проверка схемы (миграции против `phinxlog`) —
   обязательный минимум; ZIP-апдейтер со staging и откатом — позже.
4. **Косметика**: мёртвые `$auth = $this->service();` в десяти методах
   `AuthController`.

## Проверка

```bash
php vendor/bin/phpunit            # 442 теста, 4 skip на 0.6.6
php vendor/bin/phpstan analyse    # level 8
php bin/lang-scan.php --check     # ключи ru/en
php bin/build-release.php         # архив для установки
```

