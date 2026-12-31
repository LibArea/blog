# История изменений

## v1.0.0-beta.2 — 31 декабря 2026

- `PageCache`: добавлен `resetContext()`, в web-режиме `key()` без предварительного `setContext()` выбрасывает `RuntimeException` (в CLI оставлен fallback для тестов), добавлен тест;
- CSP: политика `script-src` дополнена `nonce` текущего запроса (`Csp.php`), инлайновый JSON-LD во всех темах получил `nonce`; обновлён `CspTest`, устранено нарушение CSP на публичных страницах;
- E2E: добавлен Playwright-контур (`package.json`, `playwright.config.js`, `tests/e2e/`), роутер встроенного PHP-сервера `tests/e2e/router.php`, джоба `e2e` в CI; реализованы все 9 сценариев из `docs/e2e.md` — вход/выход, дымовая навигация, публикация записи, автосохранение, ревизии, медиа и обложка, модерация комментариев, настройки сайта и переключение темы; локальный прогон — 9 passed.

## v1.0.0-beta.1 — 31 декабря 2026

- DI сервисов: `TypedSettings` и контракты внедрены через конструкторы в `LegalPages`, `CommentService`, `Readiness`, `ContentExport`, `SettingsService`, `AuthService`, `OAuthService`, `WebmentionService`, `WebmentionOutgoingService`, `Maintenance`, `Dashboard`, `ListingSeo`, `ThemeManager`, `ThemeVars`, `Analytics`, `Consent`, `Captcha`, `SpamChecker`, `SiteAccess`, `Mailer`, `S3Storage`, `PluginManager`, `PluginSettings`, `PluginHost`, `TranslatorService`, а также в `OAuthProvider`; статические фасады и `SettingsLocator` оставлены переходным слоем для совместимости до 1.0;
- `EntryTypes` разделён на `EntryTypesService` с `TypedSettings` через контейнер и совместимый статический фасад `EntryTypes`; локальные `new` в `PluginAdminService`, `ThemeAdminService`, `RevisionAdminService`, `EntryFormService`, `MediaUploadService` заменены конструкторной инъекцией; добавлен `tests/Support/SettingsFactory.php`;
- интеграционный контур: `TestApp` сохраняет метаданные шаблонной БД на диск и переиспользует её между процессами PHPUnit (с отпечатком миграций/установщика и TTL), таймаут установки по умолчанию увеличен до 600 с (`TEST_APP_RUN_TIMEOUT`), добавлены очистка активных стендов при shutdown, удаление брошенных тестовых БД/каталогов, завершение дерева процессов установки по таймауту и удаление read-only файлов; расширены `tests/TestAppTest.php`;
- исправления по ревью: убран дублирующий `?v` у `theme_asset('medium.css')` в теме `medium`; удалён устаревший дубль `themes/medium/assets/theme.css` (используется `default/assets/theme.css` по цепочке тем); удалены мёртвые методы фасада `EntryTypes` (`adminUrl`, `fromArray`, `notifyMailPrefix`, `definitions`) и неиспользуемые методы `EntryTypesService`; сообщение 503 в `ControllerEvent` переведено на ключ `error.service_updating` (ru/en); в `PublishedScope` добавлена проверка `alias`, а тип записи подставляется через `Database::quote()` (метод добавлен в контракт и адаптеры); добавлены `tests/PublishedScopeTest.php`;
- архитектурные исправления по обзору: `EntryTypesService` добавлен в `ContainerInterface`/`BaseContainer` (`entryTypes()`), контроллеры и `AdminMiddleware` переведены с статического фасада на DI-сервис; карта `pathCapabilities` кэшируется на запрос; `PluginInstaller`, `ReactionController`, `ControllerEvent` получают настройки через `TypedSettings`/контейнер; ключ `PageCache` учитывает mtime CSS активной темы и общий `theme-base.css`; добавлен линтер `bin/check-static-services.php` с baseline существующих обращений; уточнён комментарий `ThemeAssetController` о общих базовых стилях;
- `ImageProcessor` и `UploadGuard` получают `TypedSettings` через конструктор; `PublishedScope` добавлен в исключение `check-db-in-services` как статический SQL-билдер с `Database::quote()`; ключ `PageCache` получает контекст темы/CSS/actor из `ControllerEvent`;
- исправления по итогам CI-прогона: `HlebDatabaseAdapter::quote()` передаёт `PDO::PARAM_STR` (устранён `TypeError` в `PDO::quote()` на страницах с `PublishedScope`), `console` подключает `vendor/autoload.php` до обращения к `WriteGate` (устранено `Class "App\Services\System\WriteGate" not found`);
- документация: обновлены `README.md`, `README.ru.md`, `docs/architecture.md`, `docs/security.md`; зафиксирована политика legacy-фасадов до 1.0 и добавлен план E2E-сценариев `docs/e2e.md`; обновлён этот `CHANGELOG.md`.

## v0.9.12 — 30 декабря 2026

- DI сохранения записей: `EntryPersistence`, `EntrySaveEvents` и `EntryTaxonomies` получают зависимости через конструктор; `EntryCreator`, `EntryUpdater` и `EntryAdminService` работают через внедрённые сервисы; `BaseContainer` и `ContainerInterface` получили `entryTaxonomies()`, `entryPersistence()`, `entrySaveEvents()`, `entryCreator()` и `entryUpdater()`; обновлены админ-контроллеры, плагин `frontend-posts` и тесты;
- темы и статика: `ViewFinder` поддерживает namespace `@shared` для `themes/_shared`; общий `pager.twig` для `medium` и `minimal` вынесен в `themes/_shared/blog/parts/pager.twig`; подключение `highlight.min.js`, `code-block.js` и `gallery-lightbox.js` в шести темах сделано условным по содержимому страницы; удалены `_orig`-копии EditorJS, `bin/build-release.php` исключает каталоги `_orig` из архива;
- тесты и CI: `composer test` разделён на `test:unit`, `test:integration` и `test:all`; в `phpunit.xml.dist` добавлены отдельные наборы `unit` и `integration`; интеграционные тесты читают только `TEST_DB_*` и пропускаются без `TEST_DB_HOST`, рабочий `.env` не используется; в `TestApp::run()` добавлен таймаут 120 с с завершением зависшего процесса; добавлены юнит-тесты `tests/TestAppTest.php`; CI устанавливает тестовую БД и выполняет `php bin/check-migrations.php --check` в обоих job; документация обновлена;
- исправления по повторному обзору 0.9.12: `Medium` и `Minimal` используют общий `@shared/blog/parts/pager.twig`; пустые миграции (`drop_author_subscriptions`, `bookmarks_polymorphic`) записываются как применённые; `TestApp` передаёт тестовые `DB_*` дочерним процессам и пишет вывод в файлы без блокировки каналов; форма `frontend-posts` передаёт `entry_id` плагину серий; рассылка не закрывается, пока письма находятся в отправке; платная запись не раскрывает автоматический анонс в ленте; поздний успех отменённого заказа с действующей попыткой оплаты выдаёт доступ; установщик возвращает ненулевой код при ошибке и точно проверяет имя БД; исправлены ротация бэкапов, `DB_PASS = "0"`, дата страницы, маршрут проверки орфографии, резерв `access`, путь автосохранения, заголовок `List-Unsubscribe-Post`, поле цены в коллективном блоге, Markdown-ограждения, текст списков/таблиц, скрипт кода на главной Notebook и комментарии о `entry.saved`.

## v0.9.11 — 30 декабря 2026

- медиатека и права: добавлено право `media.upload` — загрузка своих изображений и выбор только своих файлов в пикере и формах записи; `media.manage` остаётся полной медиатекой (все файлы, управление, раздел «Медиа»); право добавлено в конфиг ролей `editor`/`admin`, в управляемые права ролей в админке, требует подтверждённого e-mail;
- проверка обложек: в админке и плагине `frontend-posts` при `media.upload` допустим только собственный файл; уже установленная обложка сохраняется при редактировании; без права медиа поле не передаётся; `setMediaCover()` проверяет доступ к целевой записи; шаблоны скрывают кнопки медиа и выбора обложки без прав, ссылка на полную медиатеку показывается только при `media.manage`;
- публичная загрузка: `POST /media/upload` принимает `media.upload` или `media.manage`; `AdminMiddleware` открывает авторам с `media.upload` только `/media/picker` и `/media/upload`, оставляя полную библиотеку `/media` закрытой; для автора без `content.edit` список записей для обложки ограничен своими записями;
- редактирование текста: исправлен placeholder «Подпись» в блоке изображения EditorJS — конфликт с внеслойным правилом `.cdx-input[data-placeholder]` устранён, placeholder абсолютно позиционирован, не увеличивает высоту поля и не наезжает на фото; скрывается при вводе и фокусе;
- режим блога `site.blog_mode`: в личном блоге (`personal`) платные статьи доступны, в коллективном (`collective`) отключены — форма и плагин `frontend-posts` скрывают цену, `EntryFormService`, `EntryAccess`, `PaymentService` не принимают оплату, при редактировании сохраняется прежняя цена записи на случай возврата режима; переключатель добавлен в «Настройки → Сайт» и переведён на русский и английский;
- донаты: настройка `site.donate_mode` (`author` — автору записи, `site` — проекту, `off` — выключить), `SupportController` и `DonateShortcode` не создают платёж и не показывают форму при `off`, донат-заказ сохраняет получателя (`resource_type = author`, `resource_id`), заголовок «Поддержать автора»; в карточках автора и записях тем `habra`/`medium` появились кнопки доната, общий партиал `project-donate.twig` для доната сайту на страницах авторов;
- ссылка для донатов автора: поле `donate_url` в профиле и в редактировании пользователя админкой (только в коллективном блоге), миграция `Migration_20261230120000_add_users_donate_url`, проверка `DonationUrl` — только абсолютный HTTPS без `user:pass`, нормализация IDN, запрет управляющих символов, опциональный белый список доменов с поддоменами и префиксом `*.`; настройки белого списка и валидация в админке;
- подписки на авторов в ядре: маршрут `POST /author/{username}/subscribe` (`author.subscribe`), `ListingController::toggleAuthorSubscription()` с проверкой получателя и сбросом кэша страницы автора, `Subscription::isSubscribed()/subscribe()/unsubscribe()/toggle()`; кнопка подписки вынесена в общий `blog/parts/author-subscribe.twig` и подключена в темах `default`, `habra`, `medium`, `minimal`, `notebook` и в новых карточках автора `author-box.twig` тем `habra`/`medium`; в личном блоге подписка скрыта;
- плагин `feeds`: подписки переведены на ядровую таблицу `subscriptions` (`target_type = author`), удалены плагинная миграция `author_subscriptions` и шаблон `subscribe-button.twig`; миграция `Migration_20261230130000_drop_author_subscriptions` переносит оставшиеся записи и удаляет старую таблицу; в персональном режиме скрываются «Настроить ленту», секция «Мои подписки» и кнопки подписки, а `SubscribeController`, `FeedSettingsController`, `SubscriptionService` отклоняют подписку/отписку и список авторов;
- плагин `frontend-posts`: убрана ссылка из админ-меню (`admin_menu`), цена скрыта в коллективном режиме, обложка проверяется по тем же правилам `media.upload`/`media.manage`;
- ошибка заголовков плагинных JSON-ответов: `PluginHost::json()` больше не печатает JSON через `echo`, а возвращает тело, `PluginController::json()` выставляет `Content-Type` и статус через ответ фреймворка — устранены предупреждения `Cannot modify header information - headers already sent` в `ResponseHeaders::apply()` после ответов `/feeds/authors`, подписок и закладок;
- CSP и оплата: директива `form-action` дополняется доменами подтверждения настроенных платёжных шлюзов (Robokassa, ЮKassa) через необязательный интерфейс `PaymentGatewayFormAction`; Chrome больше не блокирует редирект после отправки формы доната/оплаты на `/support/pay` из-за `form-action 'self'`;
- тесты и документация: добавлены `tests/MediaOwnerFilterTest.php`, `tests/Integration/MediaUploadCapabilityTest.php`, `tests/ImageCaptionCssTest.php`, `tests/DonationSettingsTest.php`, `tests/DonationUrlTest.php`, `tests/Integration/AuthorBoxIntegrationTest.php`, `tests/PaymentGatewayFormActionTest.php`; обновлены `tests/DonateShortcodeTest.php`, `tests/PaymentServiceTest.php`, `tests/CspTest.php`, `tests/GateRoleCapsTest.php`, `tests/RoleRegistryTest.php`, `tests/FeedsPluginTest.php`, `tests/FrontendPostsPluginTest.php`, `tests/Integration/FrontendPostsPluginIntegrationTest.php`, `docs/admin-guide.md`, `docs/plugins.md`; в релиз добавлен `.github/FUNDING.yml`.

## v0.9.10 — 29 декабря 2026

- переходные фасады закрыты для прикладного кода: контроллеры, сервисы, middleware, событие контроллера, хелперы и Twig-расширение используют контракты `Database`, `Session`, `Redirect`, `RuntimeConfig`, `UrlRouter`; вызовы `Db::` остались только в `ContainerFactory` и адаптерах;
- админские маршруты `/admin/posts` → `/admin/entries`, имена `admin.posts.*` → `admin.entries.*`, шаблоны `admin/entries/*`; хуки переведены на канонические `entry.*`, `admin.entry_edit.*`, `author.entries`, legacy-алиасы `post.*` удалены; константы `Hooks::ENTRY_*`/`FILTER_ENTRY_*` канонические, старые `Hooks::POST_*` оставлены только PHP-алиасами для плагинов; публичные API-алиасы и тип записи `post` сохранены;
- внутренние имена переведены на `entries`: `Media::usedInEntries()`, `Dashboard::recentEntries()`, `EntrySelect::ENTRY_COLUMNS`, тесты `Entry*Test`; совместимые методы и ключи шаблонов оставлены обёртками;
- безопасность: `APP_DEBUG=false` для рабочего окружения, почтовый `mail.transport` переведён с `log` на `none` и `mail.log` очищен, вход и 2FA ограничены по IP и отдельно по аккаунту, подпись плагинов требуется по умолчанию, тестовые логи изолированы во временном каталоге;
- миграции `menu_item_entry_group` и `webmention_outbox_entry_id` применены; SQL-дампы добавлены в `.gitignore`, пустой `phpstan-baseline.neon` удалён, старые релизные архивы и бэкапы почищены; git-bundle резервная копия создана.

## v0.9.9 — 29 декабря 2026

- установка после сбоя записи `installed.lock` (B05): повтор мастера с тем же email администратора позволяет завершить создание отметки, CLI-установщик проверяет результат `lock()` и завершается ошибкой при неудаче;
- закрытый сайт и машинные маршруты (P01): `/plugin/robokassa/result`, `/plugin/yookassa/webhook`, `/newsletter/unsubscribe`, `/newsletter/confirm` разрешены в `SiteAccess` при любом режиме доступа;
- повторная покупка (P02): `PaymentService::createPostOrder()` переиспользует незавершённый заказ с тем же ценовым снимком, отменяет устаревший и создаёт замену; контроллер переиспользует уже созданную платёжную ссылку;
- рассылка (N01–N03): отписка отменяет ожидающие задания, очередь захватывается атомарно с токеном и сроком, отмена/повторная доставка учитывают владельца, перед каждой отправкой проверяется подтверждённость подписчика и доступность записи, выпуск при закрытии записи переводится в `paused`; добавлена миграция полей захвата очереди;
- импорт и локализация (D01/D03/D04): экспорт связей терминов содержит `term_id`/`locale`/`translation_group`, импорт строит карту ID и переносит атрибуты, WordPress-публикация с связями и комментариями импортируется одной транзакцией с откатом кеша терминов, существующая запись сохраняет свою локаль при отключении языка;
- редактор и страницы (E01/E02): повреждённый JSON больше не затирает последний пригодный автосейв; конфликт версии страницы сохраняет присланные правки в автосохранении, форма страницы показывает баннер восстановления;
- активация плагина (C01): `HlebMigrationAdapter` изолирует stdout библиотеки миграций буфером и корректно закрывает его при исключении;
- страховочная копия перед миграциями плагинов (B04): команда `php console migrate` учитывает ожидающие миграции в `plugins/*/migrations` (таблицы `migrations_plugin_{slug}`), поэтому резервная копия создаётся и при миграции только плагина; добавлен тест `tests/MigratePendingTest.php`;
- безопасность отката обновления (B03): при неудачном восстановлении файлов или БД каталог `storage/updates/rollback-*` сохраняется для ручного восстановления, а не удаляется в `finally`; результат `rollbackFiles()` учитывается в ветке несовпадения `VERSION`, в `catch` учитывается и результат отката БД; откат БД выполняется без создания новой страховочной копии; добавлен тест `UpdaterTest::testFailedRollbackKeepsCopiesForManualRecovery`;
- безопасность восстановления (B02): дамп разбирается и проверяется до страховочной копии, создания временных файлов и любых изменений схемы; отклонённый дамп возвращает ошибку без изменений и без новых архивов; внутренний откат выполняется без создания новой страховочной копии и только после реально выполненных запросов; на время замены данных включается режим обслуживания с восстановлением прежнего значения; добавлен интеграционный тест `testRejectedDumpDoesNotChangeSchemaOrCreateBackups`;
- безопасность ротации S3 (B01): `S3Client::list()` ограничен непосредственными объектами настроенного префикса, удаление в ротации идёт по точному полному ключу через `S3Client::deleteKey()`, `S3Storage::excessKeys()` не рассматривает вложенные каталоги и повторно исключает текущий ключ; добавлены тесты вложенных объектов с совпадающим именем;
- переименование хранилища записей: таблицы `posts` → `entries`, `post_meta` → `entry_meta`, `post_authors` → `entry_authors`, `post_slugs` → `entry_slugs`, `post_revisions` → `entry_revisions`, `post_autosaves` → `entry_autosaves`, `post_views_daily` → `entry_views_daily`; колонки `post_id` → `entry_id` в `comments`, `entry_meta`, `entry_authors`, `entry_slugs`, `entry_revisions`, `entry_autosaves`, `entry_views_daily`, `term_relationships`, `webmentions`; в плагинах `post_series` → `entry_series` и `newsletter_campaigns.post_id` → `entry_id`; миграция `Migration_20261228150000_rename_posts_to_entries`, а также миграция `Migration_20261228160000_rename_indexes_and_constraints` переименовывает оставшиеся индексы и внешние ключи `post_*`/`posts_*` в `entry_*`/`entries_*` (включая плагинные `Migration_20261228160000_rename_series_indexes` и `Migration_20261228160000_rename_newsletter_indexes`); PHP-классы, маршруты, хуки, полиморфный `target_type = 'post'` и ключи экспорта пока сохранены;
- публичные контракты этапа `entry_*`: хуки ядра переведены на канонические имена `entry.*`, `admin.entry_edit.*`, `author.entries`, старые `post.*`, `admin.post_edit.*`, `author.posts` принимаются `HookManager` как алиасы; полиморфный `target_type` реакций, уведомлений, закладок и кармы переведён на `entry` (миграции `Migration_20261228170000_rename_target_type_post_to_entry`, `bookmarks`/`karma` `Migration_20261228170000_*`), legacy `post` нормализуется кодом; добавлены API-алиасы `/api/entries`, `/api/entry/{slug}`, а экспорт/импорт понимает новые ключи `entries`, `entry_terms`, `entry_meta`, `entry_authors` при сохранении старых `posts`, `post_terms`, `post_meta`, `post_authors` и legacy `post_id` в строках; документация в `docs/` обновлена;
- внутренние PHP-классы, файлы, DI-методы и ключи массивов переименованы под записи: `Post` → `Entry` (`App\Models\Entry*`), `PostQuery` → `EntryQuery`, `PostAdminQuery` → `EntryAdminQuery`, `PostContent` → `EntryContent`, `PostTypes` → `EntryTypes`, `PostAccess` → `EntryAccess`, `PostCreator`/`PostUpdater`/`PostPersistence` → `Entry*`, `PostController` → `EntryController`, `PostLinkResolver` → `EntryLinkResolver`, `PostMarkdown` → `EntryMarkdown` и другие сервисы/контроллеры; методы контейнера `postQuery()`, `postAdminQuery()`, `postMeta()`, `postAuthor()`, `post()` и т.д. → `entryQuery()`, `entryAdminQuery()`, `entryMeta()`, `entryAuthor()`, `entry()`; в моделях и сервисах ключ `post_id` → `entry_id` (псевдонимы SQL `AS post_id` убраны), включая плагины `series` и `newsletter`; публичные маршруты, тип записи `post`, хуки `post.*`, `target_type = 'post'`, формат блоков EditorJS `postLink` и совместимые ключи экспорта `post_id` сохранены; документация в `docs/` обновлена;
- обновления, бэкапы и релиз (B06–B10): миграция уникального логина резервирует место под суффикс до обрезки с учётом многобайтовых имён и коллации MySQL; откат миграции закладок удаляет непредставимые типы и дубликаты до снятия индексов, затем переименовывает поле и восстанавливает индексы; бэкапы собираются в уникальные временные файлы и публикуются атомарно под общей блокировкой вместе с ротацией; список S3 читает все страницы ListObjectsV2 до решения о ротации; сборщик релиза прерывается при ошибке копирования/Composer/ZIP и проверяет повторным открытием обязательные файлы и автозагрузчик перед публикацией;
- платежи (P03–P05): подтверждение платежа повторно читает платёж и заказ под `FOR UPDATE`, идентичное конкурентное подтверждение распознаётся как успешный повтор; отмена попытки ЮKassa фиксируется вебхуком `payment.canceled` и проверками при возврате, заказ закрывается только без других действующих попыток; Robokassa передаёт `SuccessURL`/`FailURL`, возврат различает донат и покупку, гость на странице поддержки видит нейтральное подтверждение без данных чужого заказа;
- рассылка и консоль (N04–N05): консольное обслуживание загружает активные плагины и прогревает кэш маршрутов перед `maintenance.tick`, поэтому очередь рассылки обрабатывается и вне HTTP; рассылка ограничена статьями типа `post`, а ссылки в письме и админке строятся по маршруту типа и локали записи;
- перенос контента (D02): экспорт комментариев содержит `is_best`, импорт применяет отметку лучшего ответа после восстановления связей по новым ID и оставляет только один отмеченный одобренный ответ;
- языки и меню (D05–D08): управляемый пункт меню страницы привязан к `translation_group` (`menu_items.entry_group`, миграция `Migration_20261228190000_menu_item_entry_group`), удаление перевода не убирает пункт оригинала, при удалении последней страницы пункт скрывается и возвращается при восстановлении; фронтенд-редактор передаёт локаль записи в проверку уникальности slug и синхронизацию тегов; ссылки «Открыть» в списках и формах учитывают локаль материала; рубрики формы создания обновляются при смене языка, сервер сопоставляет выбранную рубрику с языком записи;
- редактор и медиа (E03–E14): автосохранение хранит исходные заголовок/анонс без HTML-сущностей; ошибки автосохранения (JSON `ok=0`, HTTP-ошибка, сеть) показываются с временем последнего успеха; отсутствие поля обложки у автора без `media.manage` сохраняет прежнюю обложку; пустая дата публикации означает «опубликовать сейчас», а не сохранение будущей даты; список страниц получил пагинацию, вкладки и корзину с восстановлением; ссылки отложенных записей строятся единым `EntryTypes::adminRecordUrl()`; список EditorJS сохраняет стиль `checklist`, отметки, вложенность, `start` и `counterType`; блок кода сохраняет отступы и буквальные сущности; медиатека помнит выбранные объекты между страницами и поиском; отменённая отправка не снимает предупреждение о несохранённых изменениях; лайтбокс галереи определяет позицию по DOM-элементу и управляет фокусом;
- кеш, комментарии и форматы (C02–C09): индекс страничного кеша читается/меняется/публикуется под общей блокировкой и атомарной заменой, удаление по тегу и вытеснение не оставляют старых страниц; изменение ответа на вопрос сбрасывает `listing:questions`; корень ветки комментариев определяется единым правилом по одобренным видимым сообщениям; массовое удаление отправляет `POST_DELETED` только для реально изменённых записей; RSS использует RFC 822 и размер enclosure; sitemap считает `lastmod` по id термина; webmention ставит задачу с `entry_id` (миграция `Migration_20261228200000_webmention_outbox_entry_id`) и проверяет ту же языковую версию; `check-sql-columns` теперь охватывает и плагины, широкие выборки в newsletter заменены явными колонками;
- исправление чистой установки: миграция уникального логина не обращается к ещё не созданной таблице `users`; проверка на пустой БД: 48 меток ядра, 12 меток плагинов, 46 таблиц, уникальный индекс `users.username` создан;
- проверка готовности: `doctor` и проверка схемы `Readiness` ищут таблицу `entries` после переименования `posts`; на чистой установке `myblog.local` с миграциями 0.9.9 `doctor` проходит без ошибок;
- тесты: добавлены `tests/S3ListPaginationTest.php`, сценарии в `PaymentServiceTest`, `YooKassaGatewayTest`, `RobokassaGatewayTest`, `NewsletterServiceTest`; проверки `PHPStan`, `php-cs-fixer`, `lang-scan --check`, `check-sql-columns` проходят; модульный набор — 810 тестов (единственный нестабильный `UpdaterTest::testFailedRollbackKeepsCopiesForManualRecovery` отдельно проходит);

## v0.9.8 — 28 декабря 2026

- редактирование вопросов в админке: `question` добавлен в универсальный редактор типов — форма доступна по `/admin/type/question/{id}/edit` (список и модерация остаются в `/admin/questions`, пункт меню не дублируется), в списке вопросов появилась ссылка «Редактировать»; `post_edit_url()`, дашборд и отчёт «Качество контента» строят адрес редактора по типу записи, а старый `/admin/posts/{id}/edit` для не-`post` перенаправляет в редактор соответствующего типа;
- тема `habra`: в правую колонку (блок «Разделы») добавлена ссылка «Задать вопрос» на `/questions/ask`, если в настройках включён приём вопросов (`questions.enabled`);
- подписи и поведение комментариев на уровне типа: свойства типа `comments_reply` и `comments_submit` (ключи перевода кнопки «Ответить» и кнопки формы; у вопроса — `questions.reply` и `questions.answer_submit`), `comments_sort` (сортировка по умолчанию `new`/`best`; учитывается в `PostViewData`, если в адресе нет `?comments=`, и переопределяется в «Настройках → Типы записей» ключом `types.{type}.comments_sort`), `notify_mail_subject` / `notify_mail_intro` / `notify_mail_button` (ключи перевода письма о первом ответе; без них берутся по `notify_mail_prefix`); шаблоны комментариев default и habra используют ключи типа, кнопка формы комментария по умолчанию — `comment.leave` («Оставить комментарий»); в форме «Типы записей» добавлен выбор сортировки комментариев и исправлена передача флага `best_answer` (раньше чекбокс «Лучший ответ» не отображал сохранённое значение и при сохранении вкладки флаг сбрасывался в 0);
- поведение типа вместо проверок «question»: свойства типа `notify_first_comment`, `author_email_meta`, `notify_mail_prefix`, `comments_title`, `comments_empty`; у вопроса блок комментариев называется «Ответы», пустой список — «Ответов пока нет.»; `Notify::firstComment()` и `CommentService` больше не проверяют тип литералом, письмо использует общие переводы `comment.answer_mail_*` (у вопроса — префикс `questions`);
- лучший ответ — уведомления и список вопросов: при отметке комментария лучшим его автор получает уведомление на сайте (`Notification::COMMENT_BEST = comment.best`, подпись в `notification.twig`, перевод `notify.comment_best`), а гость с указанной почтой — письмо (`comment.best_mail_*`); в списке `/questions` у вопроса с лучшим ответом выводится отметка «есть лучший ответ» (`Comment::bestForPosts()`, `QuestionsController`, партиал `best-answer-marker.twig`, стиль `.question-best-marker`) во всех темах;
- лучший ответ: возможность типа `best_answer` (у вопроса включена, у обычных записей выключена; переключатель в «Настройках → Типы записей»), миграция `Migration_20261228120000_add_comment_is_best` добавляет `comments.is_best`, модель `Comment::setBest()`/`clearBest()` держит один лучший комментарий на запись, `CommentPolicy::canMarkBest()` разрешает автору/соавтору записи, модератору и владельцу совпадающей почты внешнего автора; добавлено действие `POST /comment/{id}/best` (`comment.best`), бейдж «Лучший ответ» и подъём ветки вверх в `PostViewData`, кнопка в `comment-actions.twig` тем default и habra, стили `.comment-best-badge`/`.comment-best-toggle`; тесты `CommentBestAnswerTest` и `PostTypeCapabilityTest`;
- оформление вопросов: список `/questions` переведён на карточки ленты активной темы — в каждой теме добавлен общий партиал `blog/parts/post-list.twig`, карточки вынесены в `blog/parts/post-card.twig`, заголовок страницы изменён на «Вопросы»; в ленте у записей не-`post` около заголовка появилась общая пометка типа `.post-type-label` (`blog/parts/type-badge.twig`, на `/questions` скрыта), убран старый список `.question-list`;
- единый источник публичности вопросов: возможности типа хранятся только в `types.{type}.{capability}`; миграция `Migration_20261228130000_move_questions_public_setting` переносит прежний ключ `questions.public` в `types.question.public` и удаляет старый; вкладка «Настройки → Вопросы» оставляет только приём вопросов (`questions.enabled`) со ссылкой на «Типы записей», `questions.public` убран из схемы настроек и формы;
- оставшиеся тип-зависимые выборки переведены на общие списки/маршруты типов: похожие записи (`PostQuery::related()`), проверка внутренних ссылок (`publishedSlugs()` и `ContentAudit`), ссылка-карточка из редактора (`PostLinkResolver` и `PostQuery::findPublishedPostForLink()`); в редакторе разбираются маршруты публичных типов (`/questions/{slug}` и др.) и строятся адреса через `PostTypes::url()`; подсказка авторов в плагине лент использует `feedTypes()`;
- гибкость типов записей: возможности `public`, `feed`, `comments`, `search`, `sitemap`, `best_answer` теперь переопределяются в админке — новая вкладка «Настройки → Типы записей» сохраняет ключи `types.{type}.{capability}`, а `PostTypes` читает их раньше `config/post_types.php`; `feedTypes()` учитывает публичность, `PostViewData` скрывает комментарии, если они выключены у типа;
- все «ленточные» выборки переведены на общие флаги типов (`PostTypes::feedSql()`): лента, RSS/JSON Feed, архив (`PostArchive`), API `/api/posts`, страница автора, таксономии, аудит контента (`PostStats`), дата последнего обновления;
- комментарии отвязаны от типа `post`: выборки `Comment` (`latestApproved`, `forAdmin`, `forAdminDeleted`, `forUser`, `approvedForUser`, `countApprovedForUser`) берут публичные комментируемые типы и отдают `post_url` с учётом типа; ссылки в админке комментариев, профиле автора, кабинете и сайдбаре темы «Хабра» переведены на `post_url`; добавлен тест `tests/PostTypeCapabilityTest.php`;
- CSS: стили настроек изображения редактора («Растянуть», «С рамкой», «С фоном») перенесены в общий `public/assets/css/public-base.css` (слой `components`) и больше не привязаны к обёртке контента темы (`.m-content`, `.h-content`, `.j-content`, `.article-content`): селекторы `.image-block.image-stretched`, `.image-block.image-bordered img`, `.image-block.image-background` работают во всех темах; из `themes/default/assets/theme.css`, `themes/medium/assets/theme.css`, `themes/habra/assets/theme.css` и `themes/journal/assets/journal.css` удалены тематические дубли, в `themes/medium/assets/medium.css` правило `.article-content figure` переведено на `margin-block`, чтобы не перебивать центрирование растянутой картинки; добавлен регресс-тест `tests/ImageBlockCssTest.php`;
- чистка мёртвого CSS и шаблонов тем: `themes/medium/assets/minimal.css` удалён как неиспользуемая копия `base.css`; удалены неиспользуемые классы, переменные и правила из `themes/default/assets/theme.css`, `themes/medium/assets/theme.css`, `themes/medium/assets/base.css`, `themes/habra/assets/theme.css`, `themes/journal/assets/journal.css`, `themes/minimal/assets/minimal.css`, `themes/notebook/assets/notebook.css`; убраны мёртвые `set`-переменные (`brand`, `accent`, `avatarSize`, `emojis` с параметром макроса комментариев, `header_image`) и правила-остатки чужих тем (`.j-pinned` в `habra`); сторонний `themes/notebook/assets/vendor/twentyeleven/base.css` не редактировался;
- CSS-компонент реакций: базовые правила `.m-reactions`, `.m-reaction`, `.m-reaction:hover`, `.m-reaction.is-active`, `.m-reaction-emoji`, `.m-reaction-count` и компактные `.m-comment .m-reaction` перенесены в `public/assets/css/public-base.css` (слой `base`, чтобы переопределения тем в `@layer theme` оставались сильнее) и удалены из `themes/default/assets/theme.css`, `themes/medium/assets/theme.css` и `themes/habra/assets/theme.css`; у кнопок реакций убрана рамка (`border: 0`, заливка `#f2f2f2`), из `:hover`/`.is-active` и `themes/notebook/assets/notebook.css` удалены неиспользуемые `border-color`; добавлен тест `tests/ReactionCssTest.php`;
- тема `journal`: изображения в статье центрируются по колонке — `.j-content figure` получил flex-колонку с `align-items: center`, поэтому обычные картинки и подписи стоят по центру; растянутые (`image-stretched`) остаются на месте; на странице категории в шапку передаётся логотип категории (`category.logo_path`), как в остальных темах;
- общий компонент шапки страницы: в `public/assets/css/public-base.css` добавлено правило `.head[data-with-logo]` (`align-items: center; justify-content: flex-start; gap: 16px`) — при наличии логотипа (`page-head.twig` ставит `data-with-logo="1"`) заголовок и описание остаются слева рядом с картинкой, а не уезжают вправо из-за `justify-content: space-between`; правило действует для любой темы, использующей общий `page-head.twig` (чинит шапку категории в `journal`), в `themes/minimal/blog/category.twig` добавлена передача `logo` — раньше логотип категории в minimal не выводился; добавлен тест `tests/CategoryHeadCssTest.php`;
- вопросы читателей: ответы на вопросы переведены на обычные комментарии — у типа `question` включены `comments: true` и `feed: true`, поле `question_answer` в `post_meta` и форма ответа в админке удалены; вопросы участвуют в общей ленте и RSS/JSON Feed (`PostTypes::feedTypes()`, `PostTypes::commentableTypes()`), адреса RSS-элементов и уведомлений строятся через `PostTypes::url()`; первый одобренный комментарий к вопросу один раз уведомляет спросившего — зарегистрированный получает уведомление в кабинете (`question.answered` в `Notification`, подпись в `blog/parts/notification.twig`), гость — письмо на `question_email` через `Mailer`; метка `question_notified_at` в `post_meta` не даёт отправить уведомление повторно, собственный комментарий автора вопроса не считается; блок комментариев вынесен в `themes/habra/blog/parts/comments.twig` и переиспользуется страницей вопроса;
- оформление страниц вопросов: общие стили `.question-*` в `public/assets/css/public-base.css` (слой `components`) — форма `/questions/ask`, список `/questions`, мета на странице вопроса; шаблоны `themes/default/questions/ask.twig`, `index.twig` и `post.twig` переведены с тематических `m-form`/`m-list`/`m-alert` на общие классы, поэтому страницы одинаково оформлены во всех темах (в «Хабре» форма и список ранее были без стилей); блок `.question-answer` удалён; добавлен тест `tests/QuestionPagesTest.php`;
- документация: в `docs/themes.md` добавлено описание общих стилей блока изображения и кнопок реакций и запрета дублировать их в темах; в `docs/post-types.md` описаны ответы-комментарии, участие вопросов в ленте и метка `question_notified_at`.

## v0.9.7 — 26 декабря 2026

- DI-моделей: из `PostQuery`, `Post` и `User` убраны вызовы `Db::adapter()` — модели берут `App\Contracts\Database` через конструктор; в `app/Models` фасад `Db::` больше не используется;
- `bin/check-db-in-services.php --check` проверяет и `app/Models`: в моделях запрещён любой вызов `Db::` (исключения — фасад `Db.php` и адаптер `HlebDatabaseAdapter.php`); для `app/Services` оставлен прежний набор паттернов;
- `docs/architecture.md`: обновлены разделы «Доступ к БД», «`Db::` — переходный слой» и «Проверка»;
- локализация: добавлены `Locales::isProvided()` (задан ли явный фильтр языка) и `ContentLocale::isFallbackLocale()`; 13 проверок «язык задан» в `PostQuery`, `PostAdminQuery` и `Taxonomy` переведены на хелпер, а `PostQuery::isFallbackLocale()` и `Taxonomy::isFallbackLocale()` делегируют в `ContentLocale::isFallbackLocale()`; два SQL-условия языка (`localeCondition` и `termLocaleCondition`) не объединялись;
- литералы `'public'` заменены на `PostAccess::PUBLIC` в `ListingPrivacy`, `Comment`, `PublishedScope`, `PostAdminService`, `IndexNow` и `Post`; удалён неиспользуемый `Settings::all()` (в `docs/architecture.md` ссылка переведена на `TypedSettings::all`); в `RestoreService::archiveDumpSize()` ошибка чтения архива пишется в лог (`error_log`) вместо тихого `return null`;
- производительность (по замеру): `PostContent::decorate()` разбирает `content_json` один раз на запись — декодированные блоки переиспользуются для `cover_image`, `card_excerpt` и `card_excerpt_html` (было до трёх разборов JSON на запись; на записях 53–538 КБ ускорение ~2,6–5,8×); из `PostSelect::POST_COLUMNS` убран `p.search_text` — он только пишется при сохранении и ищется SQL-запросом FULLTEXT, а из строк не читается; от колонки-кэша обложки отказались: замер показал ~0,1 мс на страницу из 10 карточек на рабочих данных и ~1 мс на запись ~540 КБ;
- длинные методы разбиты на шаги: `SettingsService::collect()` собирает значения через отдельные методы на раздел (`siteValues()`, `commentsValues()` и т.д.) и проверки `validateAnalytics()`, `validateAccessPassword()`; `ContentImport::import()` выполняет транзакцию через `importAll()` и шаги `importUsers()`, `importMedia()`, `importTerms()`, `importPosts()`, `importPostMeta()`, `importPostAuthors()`, `importTermLinks()`, `importComments()`, `importMenu()`; `PublishController` плагина `frontend-posts` разделён на три трейта в `Concerns/` — `PublishFormTrait` (поля формы и форматы), `PublishAccessTrait` (права и сохранение), `PublishPageTrait` (подписи, контекст и рендер страницы); поведение и маршруты не менялись.

## v0.9.6 — 26 декабря 2026

- DI-контейнер: в `ContainerFactory` зарегистрированы контракт `App\Contracts\Request` (через `HlebRequestAdapter` поверх текущего Hleb-запроса) и `AuthService` (один экземпляр на запрос); в `BaseContainer` и `ContainerInterface` добавлены методы `appRequest()` и `auth()`;
- `AuthService`: все ручные `new AuthService()` заменены на получение из контейнера — в контроллерах и их трейтах через `$this->container->auth()`, в сервисах, хелперах, событиях, middleware и плагинах через `BaseContainer::instance()->auth()`; класс создаётся только при регистрации в `ContainerFactory`;
- пилот DI-миграции моделей: `PostStats` получает `App\Contracts\Database` через конструктор (методы стали нестатическими, зарегистрирован в `ContainerFactory`, доступен через `postStats()`); `Dashboard`, `ContentAudit` и плагин `feeds` переведены на внедрение, статических вызовов `PostStats::` больше нет;
- DI-миграция моделей продолжена: `PostSlug` получает `App\Contracts\Database` через конструктор (методы `remember()`, `exists()`, `target()` стали нестатическими, зарегистрирован в `ContainerFactory`, доступен через `postSlug()`); вызовы обновлены в `Post`, `PostPersistence`, `PostController` и `PageController`; контейнерный контракт `Database` отдаёт `Db::adapter()`, чтобы подмена `Db::setAdapter()` в тестах продолжала работать;
- DI-миграция моделей, партия 1: `PostFeedQuery`, `PostSearch`, `Migration`, `PostViewDaily` переведены на `Database` через конструктор (методы нестатические, зарегистрированы в `ContainerFactory` с методами доступа `postFeedQuery()`, `postSearch()`, `migration()`, `postViewDaily()`); вызовы обновлены в `FeedQuery`, `Version`, `PostViews`, `Dashboard`, `DashboardController` и `PostQuery`.
- DI-миграция моделей, партия 2: `PostArchive`, `RateLimit`, `AuditLog`, `PaymentEvent`, `Subscription`, `UserMeta` переведены на `Database` через конструктор (методы нестатические, зарегистрированы в `ContainerFactory` с методами доступа `postArchive()`, `rateLimit()`, `auditLog()`, `paymentEvent()`, `subscription()`, `userMeta()`); модели в контейнере создаются на каждый вызов с текущим `Db::adapter()`, чтобы подмена адаптера в тестах действовала между тестами; вызовы обновлены в `PostQuery`, `Audit`, `Throttle`, `LocaleResolver`, `PostViewData`, `Maintenance`, `Notify`, `ProfileFields`, `PaymentService`, `PaymentController` и `CommentController`.
- DI-миграция моделей, партия 3: `AccessGrant`, `PostAutosave`, `PostRevision`, `SectionModerator` переведены на `Database` через конструктор (методы нестатические, кроме `SectionModerator::clearCache()` и `isValid*`; зарегистрированы в `ContainerFactory` с методами доступа `accessGrant()`, `postAutosave()`, `postRevision()`, `sectionModerator()`); вызовы обновлены в `Maintenance`, `PaymentService`, `PaymentController`, `PostAccess`, `PostPersistence`, `PostFormService`, `Admin\PostController`, `TypeRecordsController`, `Admin\QuestionController`, `PostAdminService`, `RevisionAdminService` и `SectionModerators`.
- DI-миграция моделей, партия 4: `Payment`, `PaymentOrder`, `PostMeta`, `PostAuthor`, `OAuthIdentity` переведены на `Database` через конструктор (методы нестатические, кроме `PostMeta::isValidKey()`; зарегистрированы в `ContainerFactory` с методами доступа `payment()`, `paymentOrder()`, `postMeta()`, `postAuthor()`, `oauthIdentity()`); вызовы обновлены в `PaymentService`, `OAuthService`, `PostContent`, `PostPersistence`, `PostAccess`, `PostAdminService`, `TypeFields`, `ContentImport`, `ContentExport`, `ContentPolicy`, `Notify`, `MyBlogTwigExtension`, контроллерах `Admin\PaymentController`, `Admin\QuestionController`, `Admin\PageController`, `Admin\Concerns\AdminHelpers`, `Content\PostController`, `Content\TypeController`, `PaymentCheckoutController`, `SupportController`, `QuestionsController`, `Account\ProfileController`, плагинах `frontend-posts` и `series`, а также в `tests/PaymentServiceTest.php`.
- DI-миграция моделей, партия 5: `ContactMessage`, `Notification`, `Reaction` переведены на `Database` через конструктор (методы нестатические, кроме `Notification::safeUrl()`; зарегистрированы в `ContainerFactory` с методами доступа `contactMessage()`, `notification()`, `reaction()`); вызовы обновлены в `MyBlogTwigExtension`, `Notify`, `PostContent`, `Maintenance`, `PostViewData`, `Dashboard`, `ReactionController`, `ContactController`, `NotificationsController`, `Admin\MessageController`, `Comment`, а также в `tests/ReactionModelTest.php`; «устаревшие» проверки исходников в `tests/FrontendPostsPluginTest.php` обновлены под вызовы через контейнер.
- DI-миграция моделей, партия 6: `MenuItem`, `Webmention` переведены на `Database` через конструктор (методы нестатические, кроме `MenuItem::safeUrl()`; зарегистрированы в `ContainerFactory` с методами доступа `menuItem()`, `webmention()`); вызовы обновлены в `Dashboard`, `PostViewData`, `Maintenance`, `MyBlogTwigExtension`, `ContentExport`, `ContentImport`, `Admin\PageController`, `PostFormService`, `Admin\WebmentionAdminController`, `Health\Readiness`, `Admin\MenuController`, `WebmentionService`, `WebmentionOutgoingService`.
- DI-миграция моделей, партия 7: `Media` переведена на `Database` через конструктор (методы нестатические; зарегистрирована в `ContainerFactory` с методом доступа `media()`); вызовы обновлены в `ContentImport`, `ContentExport`, `Dashboard`, `PostInput`, `MediaUploadService`, `Commands\OptimizeImages`, `Admin\TypeRecordsController`, `Admin\PostController`, `Admin\MediaController`, `Admin\MediaActionsController`, `Account\ProfileController` и плагине `frontend-posts`.
- DI-миграция моделей, партия 8: `Comment` переведена на `Database` через конструктор (методы нестатические; зарегистрирована в `ContainerFactory` с методом доступа `comment()`); вызовы обновлены в `Dashboard`, `ContentExport`, `ContentImport`, `MyBlogTwigExtension`, `PostViewData`, `PostContent`, `ReactionController`, `Notify`, `Content\CommentController`, `CommentService`, `Admin\CommentController`, `Account\CommentsController`, `Content\ListingController`, `WordPressImporter`, `CommentActions`, а также в `tests/CommentTreeTest.php`.
- DI-миграция моделей, партия 9: `UserQuery` переведена на `Database` через конструктор (методы нестатические; зарегистрирована в `ContainerFactory` с методом доступа `userQuery()`); вызовы обновлены в `WordPressImporter`, `ListingController`, `Notify`, `PostContent`, `MyBlogTwigExtension`, `ContentImport`, `Dashboard`, `CommentService`, `Account\ProfileController`, плагине `frontend-posts`, `Health\Readiness`, `AdminHelpers`, `Admin\QuestionController`, `OAuthService`, `Admin\UserController`, `Gate`, плагине `feeds`, `TermAdminHelpers`, `Auth\PasswordResetController`, `Auth\RegisterController`, `RoleRegistry`, `AuthService`, `User`, `Commands\Import`, а также в `tests/UserQueryCoauthorTest.php`.
- DI-миграция моделей, партия 10: `User` переведена на `Database` через конструктор (методы нестатические; зарегистрирована в `ContainerFactory` с методом доступа `user()`); вызовы обновлены в `Admin\UserController`, `AuthService`, `OAuthService`, `RoleRegistry`, `Auth\RegisterController`, `Auth\PasswordResetController`, `Gate`, плагине `frontend-posts`, `Account\ProfileController`, `CommentService`, `ContentImport`, `Notify`, `Content\ListingController`, `ContentExport`, `Commands\OptimizeImages`, `ControllerEvent`, `Account\TwoFactorController`, `CommentPolicy`.
- DI-миграция моделей, партия 11: `Post` переведена на `Database` через конструктор (публичные методы нестатические, кроме чистых `makeSlug()`, `newTranslationGroup()`, `forgetReservedSlugs()`; зарегистрирована в `ContainerFactory` с методом доступа `post()`); вызовы обновлены в `ContentExport`, `ContentImport`, плагине `frontend-posts`, `Admin\QuestionController`, `WordPressImporter`, `PostInput`, `Admin\PostController`, `Admin\TypeRecordsController`, `PostFormService`, `Admin\PageController`, `PostPersistence`, `PostAdminService`, `QuestionsController`, `Content\PostController`, `RevisionAdminService`, плагине `feeds`, `Admin\TypeActionsController`, `Admin\PostActionsController`, а также в `tests/PostTranslationTest.php`, `tests/PostCreatorTest.php`, `tests/SlugTest.php`.
- DI-миграция моделей, партия 12: `PostAdminQuery` переведена на `Database` через конструктор (методы нестатические; зарегистрирована в `ContainerFactory` с методом доступа `postAdminQuery()`); вызовы обновлены в `PostPersistence`, `Admin\PostActionsController`, `Admin\TypeActionsController`, плагине `feeds`, `RevisionAdminService`, `Content\PostController`, `PostAdminService`, `Admin\PageController`, `PostFormService`, `Admin\TypeRecordsController`, `Admin\PostController`, `PostInput`, `Admin\QuestionController`, плагине `frontend-posts`, `Notify`, `AdminHelpers`, `Dashboard`, `MyBlogTwigExtension`, `Admin\MediaActionsController`, `Admin\MediaController`, `NotificationsController`, `PostUpdater`, плагинах `newsletter`, `Admin\SettingsController`, `IndexNow`, `TypeRecordHelpers`, а также в `tests/PostAdminQuerySectionTest.php`.
- DI-миграция моделей, партия 13: `PostQuery` переведена на `Database` через конструктор (методы нестатические, кроме чистых `localeCondition()` и `isFallbackLocale()`; зарегистрирована в `ContainerFactory` с методом доступа `postQuery()`); вызовы обновлены в `MyBlogTwigExtension`, `Content\PostController`, `QuestionsController`, `Content\ListingController`, `CommentService`, `Content\CommentController`, `ReactionController`, `PostViewData`, `WebmentionOutgoingService`, `WebmentionService`, плагине `series`, `PaymentCheckoutController`, `Content\TypeController`, `PaymentService`, `PostViews`, `PostSearch`, `ContentAudit`, `PostTranslations`, `PostLinkResolver`, плагине `karma`, `SeoController`, `SettingsService`, `LegalPages`, `ApiController`, `AuthorPosts`, `LatestFeed`.
- DI-миграция моделей, партия 14 (финальная): `Taxonomy` переведена на `Database` через конструктор (методы нестатические, кроме чистых `normalizeColor()`, `isFallbackLocale()`, `newTranslationGroup()`; зарегистрирована в `ContainerFactory` с методом доступа `taxonomy()`); вызовы обновлены в `ApiController`, `SeoController`, `Content\CommentController`, `Content\ListingController`, `Content\PostController`, `Admin\SettingsController`, плагине `frontend-posts`, `Admin\PostController`, `Admin\TypeRecordsController`, `Admin\PostActionsController`, `Admin\UserController`, `TermAdminHelpers`, `HomeController`, `Admin\TagController`, `SubscribeController`, `MyBlogTwigExtension`, `PostViewData`, `PostFormService`, `PostAdminService`, `WordPressImporter`, `ContentImport`, `ContentExport`, `PostInput`, `PostContent`, `ContentPolicy`, `PostTaxonomies`, `ContentAudit`; все модели проекта переведены на внедрение `Database` через конструктор и контейнер.
- Тесты: удалён `tests/Integration/NovaThemeTest.php` — тест темы `nova`, которой в проекте нет и не планируется (все 4 его теста постоянно уходили в `skipped`).
- Чистка: из `app/`, `plugins/` и `tests/` удалены 168 неиспользуемых импортов `use App\Models\...;`, оставшихся после перевода вызовов на контейнер.

## v0.9.5 — 26 декабря 2026

- тема `habra`: фото в ленте больше не растягиваются на всю ширину — маленькие изображения выводятся в натуральную величину, большие ограничиваются `max-width: 100%`;
- плагин `frontend-posts`: после публикации новой записи с фронта редирект ведёт на опубликованную статью; черновик и отложенная публикация открываются в форме редактирования сохранённой записи, а не на пустой форме;
- форма публикации с фронта: основные поля (описание, рубрика, статус) собраны в компактный блок над редактором, остальные настройки скрыты в сворачиваемом блоке «Дополнительные настройки»; кнопки сохранения и удаления в редактировании выровнены в один ряд;
- производительность публичных страниц: переводы записи для переключателя языка и `hreflang` запрашиваются один раз на страницу (`PostTranslations::translationsFor()`); запись по корневому адресу `/{slug}` ищется одним запросом среди типов в порядке приоритета (`PostQuery::findPublishedAnyVisibilityAmong()`); занятые корневые адреса (`Post::reservedSlugs()`) кэшируются на запрос; при сохранении записи существующие теги выбираются одним запросом (`Taxonomy::findBySlugs()`), а не по запросу на тег;
- страница записи: сбор данных шаблона (контент и SEO, комментарии с правами и реакциями, похожие записи, метки, упоминания, переводы) вынесен из `PostController::renderPost()` в `Services\Content\PostViewData::build()`, а работа с переводами — в `Services\Content\PostTranslations`; контроллер оставляет за собой заголовки видимости, учёт просмотра и рендер шаблона;
- аналитический блок `PostQuery` (`totalViews()`, `questionCounts()`, `publishedByDay()`, `recentForAdmin()`, `publishedForAudit()`) вынесен в `App\Models\PostStats`; `Dashboard`, `ContentAudit` и плагин `feeds` переведены на него;
- тема `medium`: в узкой версии (до 820px) превью записи в ленте показывается не справа от текста, а сразу под заголовком записи на всю ширину;
- `ListingController`: страницы категории и тега сведены к общему методу `termListing()` — они отличались только типом таксономии, областью видимости ленты, SEO-схемой и шаблоном;
- единая инициализация точек входа: `app/Bootstrap/Bootstrap.php` (`Bootstrap::init()` — загрузка `.env` и автозагрузчик плагинов), её используют и `public/index.php`, и `console`;
- документация: в `docs/architecture.md` закреплено правило для `Db::` — новые модели получают `Database` через конструктор, старые переводятся по мере касания; список статических состояний, небезопасных для async, дополнен `PageCache` и `Post::$reservedSlugsCache`;
- `app/Services/Content/PostCreator.php`: удалён неиспользуемый импорт `PostSlug`;
- нормализация соавторов из входа вынесена в `PostInput::coAuthorIds()`, её используют `PostCreator` и `PostUpdater` (убран дубль `coAuthorIds()`);
- события после сохранения записи (хук `post.saved` и постановка исходящих webmention для опубликованной записи) собраны в `PostSaveEvents::dispatch()`; на него переведены `PostCreator`, `PostUpdater`, `Admin\PostController` и `TypeRecordsController` (для типов без корневого адреса webmention по-прежнему не ставятся);
- общий конвейер сохранения записи — `PostPersistence` (`create()` / `update()`): транзакция, запись, таксономии, соавторы, ревизия и сброс кэша в одном месте; на него переведены `PostCreator`, `PostUpdater` и `PostAdminService`; синхронизация тегов в админке теперь тоже пачечная (`PostTaxonomies::sync()` с локалью и `Taxonomy::findBySlugsExact()`);
- разбор пагинации (`page` из запроса и `site.posts_per_page`) вынесен в трейт `Controllers\Concerns\PaginationInput` (`pageNumber()`, `postsPerPage()`); на него переведены публичные листинги (главная, категории/теги, автор, поиск, архив, вопросы, типы записей), уведомления, комментарии кабинета и админ-списки через `AdminHelpers`;
- документация: в `docs/architecture.md` зафиксировано, почему `PostQuery::localeCondition()` и `Taxonomy::termLocaleCondition()` остаются отдельными условиями.

## v0.9.4 — 25 декабря 2026

- плагин «Серии статей» (`series`): серия стала отдельной сущностью (`series` и `post_series`, миграция `20261225120000_create_series_tables`), появились владелец серии и проверки доступа для автора, соавтора и редактора; выбор серии добавлен в форму записи и на публикацию с фронта (`frontend_posts.form.fields`), обновлены блок «часть N из M» и его стили;
- многоязычность: при выключенном `content_i18n` публичные выборки фильтруются по языку сайта по умолчанию (`PostQuery`, `Taxonomy`), поэтому английские дубли категорий и записей больше не попадают на русские страницы;
- комментарии: в темах `habra` и `default` ник зарегистрированного автора стал ссылкой на профиль, гостевые комментарии остаются текстом;
- предпросмотр записи: баннер теперь нейтральный — «Предпросмотр записи. Ссылка доступна только тому, кому её передали.» — и подходит как для черновика, так и для опубликованной записи;
- темы: в `medium` и `minimal` убрана вторая стрелка в ссылке «Все категории»; в `medium` восстановлен вывод логотипа категории в шапке; исправлено выравнивание шапки категории в `habra` и `default` (правило перенесено в `@layer overrides`);
- админка: сценарии импорта, тем, плагинов и ревизий вынесены из `ImportController`, `ThemeController`, `PluginListController` и `RevisionController` в сервисы `ImportAdminService`, `ThemeAdminService`, `PluginAdminService`, `RevisionAdminService`; контроллеры оставлены тонкими, поведение сохранено; в `docs/architecture.md` закрыт пункт техдолга о разделении контроллеров.

## v0.9.3 — 25 декабря 2026

- тема `medium`: новая публичная тема в духе Medium и w3a.ru — чистая лента карточками-строками с обложкой справа, серифные заголовки, спокойная типографика, собственные шапка и подвал; ссылки шапки строятся из раздела «Админка → Меню» без фильтрации пунктов, подвал остаётся ручным;
- тема `medium`: у карточек ленты появились аватары авторов рядом с ником; при отсутствии аватара выводится круглая заглушка с первой буквой ника (единообразно с комментариями, профилем автора, меню пользователя и списками `feeds`); мета-ссылки приведены к единому цвету (серые, акцент только при наведении); комментарии сохраняют переносы строк (`white-space: pre-wrap`);
- ядро: `PostContent::decorate()` отдаёт `author_avatar_path`, а `UserQuery::avatarPathsForIds()` загружает аватары авторов одной пакетной выборкой на страницу ленты;
- плагин `feeds`: кнопка «Настроить ленту» на главной для вошедшего читателя — всплывающее окно со списком авторов, поиском, подпиской/отпиской и догрузкой «Показать ещё»; `GET /feeds/authors` (`FeedSettingsController`), `feed-settings.js`, аватары авторов с буквенным фолбэком;
- доступ: `Gate` требует подтверждённый e-mail для `content.create` и `content.edit`; `frontend-posts` показывает экран «Подтвердите e-mail» и больше не добавляет пункт «Написать» в публичное меню; установщик по умолчанию не включает ни одного плагина (`plugins.enabled = []`);
- плагины: при включении/выключении плагина метка времени `routes/plugins.php` сдвигается вперёд, поэтому HLEB гарантированно пересобирает кеш маршрутов, даже если активация и сборка кеша попали в одну секунду;
- темы `default`: широкая рабочая область `.page-shell--wide` не выходит за ширину оболочки темы `.m-wrap`;
- документация: обновлены `README.md`, `README.ru.md`, `docs/admin-guide.md` и `plugins/feeds/README.md` — тема `medium`, окно настройки ленты и аватары авторов;
- тесты: обновлены проверки прав (`GateTest`, `GateTypeContextTest`, `SectionModeratorsTest`), политики контента и интеграционные сценарии `frontend-posts`.

## v0.9.2 — 24 декабря 2026

- плагин «Закладки» (`bookmarks`): личный список закладок — кнопка на карточке и странице записи (только вошедшим, с AJAX-переключением и обычной формой-фолбэком), страница `/bookmarks` с пагинацией, секция в личном кабинете и пункт в меню пользователя; таблица `user_bookmarks` (миграция плагина), при удалении записи закладки очищаются; в комплекте `README.md` плагина. Схема закладок универсальная: привязка к паре `target_type` + `target_id` (сейчас тип `post`), методы `BookmarkService` принимают тип сущности, а `FeedQuery`/`FeedVisibility` используются как общая выборка — другие типы (страницы, комментарии, сущности плагинов) добавляются позже без новой миграции; миграция `Migration_20261224160000_bookmarks_polymorphic` переводит уже созданную таблицу с `post_id` на `target_type`/`target_id`;
- закладки в интерфейсе: в статье кнопка закладки вынесена на строку реакций справа (новый хук действий `post.actions`), в лентах тем «Блог», «Хабра», «Газета» и «Тетрадь» закладка прижата к правому краю рядом с карандашом редактирования, кнопка отображается одной иконкой без рамки; пункт меню переименован в «Мои закладки», меню пользователя получило иконки;
- предпросмотр черновика: шаблон и данные выбираются по типу записи (записи, страницы, вопросы, типы записей), добавлена версия ссылки и кнопка «Обновить ссылку» (`posts.preview_version`, миграция `20261224150000_add_post_preview_version`), чтобы старые ссылки переставали работать после ротации;
- редактор: добавлен блок «Встройка» (`embed`) для видео и постов внешних сервисов — YouTube, ВКонтакте (`vk.com`, `vkvideo.ru`), Rutube и Telegram. В записи хранится только ссылка автора, а провайдер и адрес `iframe` вычисляются при показе по правилам `config/embeds.php`: смена формата ссылок у сервиса (например, у ВКонтакте) — правка одного файла без миграции записей. При сохранении принимаются только ссылки, распознанные правилами, а удалённое позже правило выводит блок обычной ссылкой; в редакторе админки и на `/publish` показывается превью видео или поста через `GET /admin/posts/embed-preview` и `/publish/embed-preview` (с проверкой прав); домены `iframe`-провайдеров автоматически добавляются в CSP `frame-src`; плагины расширяют правила фильтром `embed.rules`; экспорт в Markdown выводит адрес встройки ссылкой;
- тема «Хабра»: оранжевый акцент удалён из палитры (светлая и тёмная темы переведены на синюю гамму ссылок), цвет активной закладки привязан к `--hdanger`;
- документация: добавлен `docs/embeds.md` (правила, добавление провайдера, правка под смену URL) и описание блока в `docs/admin-guide.md`.

## v0.9.1 — 23 декабря 2026

- загрузки: при запросе больше серверного `post_max_size` точка входа (`app/Services/Http/PayloadLimit.php`) сразу отдаёт понятную страницу 413 «Файл слишком большой» (для AJAX — JSON) вместо каскада предупреждений `headers already sent`;
- точка входа: при `APP_DEBUG=false` ошибки PHP не выводятся в ответ (`ini_set('display_errors', '0')`), а `header()` и `SessionPolicy::apply()` защищены проверкой `headers_sent()`, чтобы не сыпать вторичных предупреждений;
- загрузки: `UploadGuard` различает превышение серверного лимита (`UPLOAD_ERR_INI_SIZE`/`FORM_SIZE`, пустой `$_FILES` при превышении `post_max_size`) и сообщает «Файл больше допустимого размера» вместо «Файл не загружен»;
- редактор: блок кода (`code`) получил выбор языка подсветки — `CodeLangTool` (`public/assets/js/editor-code-tool.js`, подключается в редакторах записей, страниц, типов и в публикации с фронта) с выпадающим списком языков, вкладкой/Shift+Tab и вставкой языка из `<pre>`; `TextRule` сохраняет язык (`language`) и отбрасывает некорректное значение, `CodeRenderer` выводит подпись языка и кнопку копирования, `EditorJsToMarkdown` подставляет язык в фенс;
- темы: в статьи добавлена подсветка кода на локальной highlight.js 11.11.1 (`public/assets/js/vendor/highlight/highlight.min.js`), кнопка копирования с подтверждением (`public/assets/js/code-block.js`), светлые стили `.code-block` и токены `.hljs-*` в `public/assets/css/public-base.css`, тёмные палитры в темах `default` и `habra`; скрипты подключены во все пять тем (`default`, `habra`, `journal`, `minimal`, `notebook`), переводы `content.code_copy` / `content.code_copied`;
- плагин «Рассылка по e-mail» (`newsletter`): подписка на странице `/subscribe` с подтверждением адреса (double opt-in), подтверждение и отписка по ссылке из письма, one-click отписка POST (RFC 8058), письма с `Precedence: bulk`, `Auto-Submitted` и `List-Unsubscribe*`; ручные выпуски из админки (`/plugin/newsletter`) — черновик из опубликованной публичной бесплатной записи, тест себе, отправка всем подтверждённым подписчикам, отмена, список подписчиков; очередь расгребает обслуживание по хуку `maintenance.tick`; настройки `batch_size` (10–200, по умолчанию 50) и `subject_prefix`; таблицы `newsletter_subscribers`, `newsletter_campaigns`, `newsletter_queue` (миграция плагина);
- ядро для рассылки: `Mailer::send()` принимает дополнительные заголовки (белый список, без CR/LF), хуки `subscribe.after` и `maintenance.tick`, CSRF-исключение для `POST /newsletter/unsubscribe`, `{{ do_action('subscribe.after') }}` перед формой на `/subscribe` в темах `default`, `habra` и `minimal`;
- документация: добавлены `plugins/newsletter/README.md` и описание плагина рассылки в `docs/admin-guide.md`, в README перечислен плагин `newsletter`;
- тесты: `tests/PayloadLimitTest.php` — разбор `post_max_size`, `CONTENT_LENGTH` и превышения лимита; тесты подсветки кода в `EditorJsRendererTest` и `EditorJsSanitizerTest`.

## v0.9.0 — 23 декабря 2026

- админка: исправлена 500-я ошибка на вкладке SEO (`/admin/settings?tab=seo`) — `SettingsController` передаёт `indexnowKeyUrl`, а шаблон `admin/settings/parts/seo.twig` проверяет наличие переменной через `is defined`;
- установщик: `public/install.php` подключает `Installer.php` и `SessionPolicy.php` через `require_once`, чтобы не конфликтовать с автозагрузчиком Composer и не падать с `Cannot declare class`;
- ядро: зависимости от Hleb вынесены за контракты-обёртки — `UrlRouter` (генерация адресов), `Request` (параметры, заголовки, файлы, метод, URI), `MigrationRunner` (миграции через `phphleb/migration`); фасад `UrlRouter` и адаптер `HlebMigrationAdapter` оставляют движком Hleb, поведение не менялось;
- ядро: помощники контроллеров плагинов вынесены в `PluginHost`, проверка CSRF — в `CsrfGuard`, заголовки безопасности — в `ResponseHeaders`, публичный путь — в `PublicPath` (своя константа `APP_PUBLIC_DIR`); `PluginController` и `ControllerEvent` стали тонкими обёртками;
- DI: контракты `Database`, `Session`, `Redirect`, `RuntimeConfig`, `UrlRouter`, `MigrationRunner` зарегистрированы в `ContainerFactory` (те же адаптеры Hleb);
- проверки: `bin/check-framework-in-services.php` дополнительно ловит `Phphleb\*`, константы `HLEB_*` и глобальный фасад `Route::`; известный долг выводится отдельным списком и сейчас пуст; добавлен отчёт по слоям `bin/report-framework-surface.php`;
- стиль: исправлены 9 файлов, из-за которых падал `php-cs-fixer --dry-run` в CI.

## v0.8.9 — 22 декабря 2026

- страницы оплаты: заказ (`/pay/order/{id}`) и страница записи с платным доступом переведены на общие компоненты `.content-shell`, `.head`, `.pay-panel` и `.btn` из `public-base.css` вместо классов Bootstrap и темы `default`, которые на публичных страницах не подключались; добавлены общие стили `.pay-panel*` и `.pay-cover`, страницы получили `wide_content`;
- админка: сообщение о сохранении и сбросе настроек плагина подставляет переведённое имя плагина (`PluginText::translate`), а не ключ из манифеста — вместо «plugin.yookassa.name» теперь показывается «ЮKassa»;
- редактор: проверка орфографии очищает HTML-разметку блоков EditorJS перед отправкой в Яндекс.Спеллер, поэтому теги вроде `<b>` и `<a href>` больше не попадают в список ошибок;
- плагин «Публикация с фронта»: у поля тегов появилась такая же выпадающая подсказка существующих тегов, как в админке (эндпоинт `/publish/tags-suggest`, стили в `publish.css`);
- плагин «Публикация с фронта»: на форме появилось поле «Соавторы» с поиском пользователей, как в админке (эндпоинт `/publish/coauthors-suggest`, общий `coauthors.js`). Соавторы сохраняются при создании и редактировании через `PostCreator`/`PostUpdater` (`PostAuthor::sync`), владелец и несуществующие пользователи отбрасываются, при снятии отмеченных соавтор удаляется;
- плагин «Публикация с фронта»: добавлены цена и валюта, закрепление записи и закрытие комментариев, как в админке; `PostCreator` и `PostUpdater` сохраняют флаги `is_pinned`/`comments_closed`, цена разбирается через `PostAccess::parsePriceInput` (пусто или 0 — бесплатная запись);
- плагин «Публикация с фронта»: добавлена видимость записи (публичная, скрытая, для участников, личная, по паролю) и пароль доступа; `PostInput` проверяет обязательный пароль для видимости `password` и сохраняет прежний хеш при пустом поле, `PostCreator`/`PostUpdater` передают видимость и хеш пароля в модель;
- темы: введён общий контракт параметров страниц `hide_sidebar` и `wide_content` для всех тем (`default`, `habra`, `journal`, `minimal`, `notebook`): обёртка контента получает `page-shell` и модификаторы `page-shell--single` / `page-shell--wide`, а общее правило ширины 1280px лежит в `public/assets/css/public-base.css` (слой `components`). Это убирает зависимость плагинов от конкретной разметки темы и `:has()`-хаки;
- CSS: базовое правило `.btn` в `public-base.css` обёрнуто в `:where()`, чтобы цепочка `:not(...)` не повышала специфичность и не перекрывала модификаторы `.btn--primary`, `.btn--danger`, `.btn--small`, `.btn--pill` — кнопка публикации с фронта снова отображается основной (акцентной), как и остальные кнопки плагинов;
- плагин «Публикация с фронта»: редактирование сохраняет прежние цену, валюту и видимость, если соответствующие поля вообще не пришли в запросе (старые клиенты и тесты); в полной форме поле цены всегда отправляется, поэтому пустое значение по-прежнему снимает плату;
- плагин «Ленты и подписки»: страница `/feeds/my-posts` оформлена в том же дизайне, что и «Статистика»: общая шапка с кнопками «Написать» (`btn btn--primary` с иконкой) и «Статистика» (`btn`), таблица `stats-table` со статусами, датой и действиями, `stats-empty` для пустого списка и `stats-pager` с кнопками вместо текстовых ссылок; дата в обеих таблицах выровнена вправо (`is-num`), «Редактировать» и «Удалить запись» в «Моих записях» используют те же `stats-edit`, что и на странице статистики; из `public-base.css` удалены мёртвые дубли `.item-list*`, `.item-actions*`, `.item-action*`, `.page-pager*`;
- личный кабинет: вкладки «Настройки / Комментарии / Уведомления» переведены на штатный Bootstrap `nav nav-underline`; пункт «Профиль» убран из вкладок кабинета (это страница автора, а не раздел настроек), у ссылок убрано подчёркивание при наведении утилитой `text-decoration-none`; самодельные `.account-tabs` и его стили удалены из тем `default` и `habra`;
- страница `/notifications` переведена на общий дизайн: заголовок с описанием и кнопкой «Прочитать все» в `.head`, список уведомлений в таблице `stats-table` (дата справа, действия `stats-edit`), пустое состояние `stats-empty`, пагинация `stats-pager`; подсветка непрочитанных и стиль подписи вынесены в `public-base.css`, дубли из тем удалены;
- страница `/account/comments` переведена на тот же дизайн: описание в шапке, таблица `stats-table` (комментарий со ссылкой на запись, статус, дата справа, действия `stats-edit`), пустое состояние `stats-empty`, пагинация `stats-pager`; старый блок `.account-comments` (~5,7 КБ) удалён из `public-base.css`;
- страница `/account` (настройки): секции `.account-section` переведены с карточек с рамками на разделы без рамок — заголовок секции с нижней линией и шевроном, как разделы на страницах статистики; стили перенесены в `public-base.css`, дубли из тем `default` и `habra` удалены;
- плагин «Публикация с фронта»: шапка `/publish` и `/publish/edit/{id}` переведена на общий компонент `.head` / `.head__text` / `.title` / `.intro` / `.head__actions`; самодельные `.fp-head`, `.fp-title`, `.fp-intro` удалены из `publish.css`;
- плагин «Публикация с фронта»: форма `/publish` и `/publish/edit/{id}` перестроена в одну колонку — поля и параметры записи идут последовательно, кнопка публикации перенесена в конец формы; удалены `.fp-layout`-сетка, `.fp-main-col`, `.fp-side-col`, `.fp-side-card` из `publish.css` и разметки; блок «Мои последние записи» убран со страниц публикации и редактирования вместе с данными и стилями `.fp-my*` — список записей остаётся на отдельной странице `/feeds/my-posts`;
- CSS: добавлен общий класс `.content-shell` (максимальная ширина 920px) в `public-base.css`; на него переведены форма публикации, кабинет (`/account`, `/account/comments`, `/notifications`), а также страницы «Статистика» и «Мои записи» — их рабочая ширина теперь совпадает с `/publish`;
- CSS и шаблоны: дублирующие заголовки страниц (`.page-heading`/`.page-lead`, `.stats-head`/`.stats-title`/`.stats-intro`/`.stats-actions`) заменены единым компонентом `.head` / `.head__text` / `.title` / `.intro` / `.head__actions` в `public-base.css`; на него переведены страницы «Статистика», «Мои записи», уведомления плагина feeds, страницы входа/регистрации/кабинета и списки записей всех тем (`archive`, `categories`, `category`, `search`, `tag`, `contact`, `subscribe`, вопросы); добавлен общий партиал `themes/default/blog/parts/page-head.twig`;
- плагин «Публикация с фронта»: редактор на `/publish` и `/publish/edit/{id}` снова получает широкую рабочую область, а кнопки «+» и «⋮» стоят слева от блока, как в админке. Причина смещения вправо была не в настройках панели: страница оставалась в узком контейнере темы, после боковой колонки редактору доставалось меньше 650px, и EditorJS сам включал узкий режим `codex-editor--narrow`. Теперь ширина задаётся общим классом `page-shell--wide`, у редактора есть левый отступ, а переопределения ширины содержимого и панели вынесены из `@layer plugins` — встроенные стили EditorJS вставляются без слоя и иначе перекрывают слоёные правила. Такие же переопределения без слоя добавлены в `admin-theme.css` для редактирования записи в админке;
- статьи: добавлена кнопка «Наверх» — плавающая кнопка слева, видна только на широких экранах (`min-width: 1280px`) после прокрутки вниз и возвращает к началу статьи; партиал `blog/parts/back-to-top.twig` подключён в темах `default`, `minimal`, `notebook`, `habra` и `journal`, поведение — в `theme.js`, стили — в `public-base.css`.

## v0.8.8 — 21 декабря 2026

- редактор: добавлен встроенный блок «Карточка статьи» (`postLink`). В редакторе вставляется ссылка на опубликованную статью блога (относительный путь, slug или полный адрес сайта), после чего показывается карточка с обложкой (если есть), заголовком и анонсом; её можно удалить кнопкой «×» или стандартным меню блока. Для блока добавлены админский эндпоинт `GET /admin/posts/link-preview`, санитайзер `PostLinkRule`, рендерер `PostLinkRenderer`, стили в `editor-tools.css` и `public-base.css`;
- документация: в `docs/themes.md` добавлены правила для авторов тем по CSS-слоям — собственный CSS в `@layer theme`, без `!important` и обходов специфичности; правки общих компонентов в `shared`, служебные переопределения в `overrides`, вендорские файлы в `assets/vendor/`, стили плагинов в `assets/` через `plugin_asset()`/`head.end`;
- безопасность: `twig/twig` обновлён до 3.32.1 — закрыты уведомления CVE-2026-156285, CVE-2026-156286, CVE-2026-156287 и CVE-2026-156288 (обход autoescape и sandbox).
- исправления по ревью:
  - правка записи через плагин «Публикация с фронта» больше не обнуляет цену и валюту: `PostUpdater` передаёт в модель только присланные поля, а `Post::updatePost()` сохраняет прежние значения при `null`; явный `price=0` в админке по-прежнему снимает плату;
  - экспорт и импорт контента переносят цену, валюту, язык и группу переводов: записи из старого архива без цены/валюты и записи с некорректными значениями импортируются черновиками с предупреждением; переводы получают общую новую группу, а slug проверяется в пределах языка;
  - плагин Robokassa получил настройку «Валюта магазина»: заказы в другой валюте не отправляются на оплату, а ResultURL подтверждает платёж с валютой магазина — несовпадение с валютой заказа отклоняется;
  - откат восстановления без локального `storage/installed.lock` работает: внутренний откат не требует отметки в страховочной копии, если её не было до восстановления; при неудачном откате сообщение называет страховочную копию и причину;
  - ссылка из оплаченного заказа ведёт на языковую версию оплаченной записи;
  - при одном активном языке контента ленты скрывают записи отключённых языков; отложенный перевод не скрывает опубликованный оригинал до даты публикации;
  - точечный сброс кэша учитывает языковые префиксы: `/en` и `/en/archive` сбрасываются тегами главной и архива;
  - тесты: `FakeStatement` получил возвращаемые типы `mixed`, поэтому два теста сессий больше не падают при выводе `Deprecated` в PHP CLI; добавлены проверки на все перечисленные сценарии.

## v0.8.7 — 21 декабря 2026

- резервные копии всегда включают `storage/installed.lock`, а восстановление возвращает его из архива: после восстановления бэкапа сайт больше не уводит на мастер установки с уже существующим администратором; `.env` по-прежнему в копию не попадает без явной опции;
- безопасность: внутренние ошибки загрузки аватара/логотипа и импорта WXR больше не показываются пользователю (логируются, пользователю — общее сообщение); POST-запросы к формам входа, регистрации, обратной связи и т. п. не сбрасывают страничный кэш; каталог загрузок проверяется на выход за пределы `public/uploads`; определение HTTPS учитывает `X-Forwarded-Proto` от адресов из `TRUSTED_PROXIES`;
- безопасность: санитайзеры URL (`EditorJs\InlineHtml::cleanUrl()`, `EditorJs\TextSanitizer::url()`) отклоняют протокол-относительные адреса `//host`, обход через обратный слэш `/\host` и управляющие символы; SVG-файлы тем и плагинов отдаются с заголовком `Content-Security-Policy: sandbox` (без скриптов и внешних загрузок);
- безопасность и CSP: стили встроенных плагинов `feeds`, `footer-note`, `karma`, `series` и `share-buttons` вынесены из инлайн-блоков в их `assets/*.css` (манифесты получили `"assets": "assets"`, файлы подключаются через `PluginAssets` и `head.end`/`plugin_asset()`), поэтому `style-src` больше не зависит от nonce для этих плагинов;
- CSS: добавлен файл `public/assets/css/layers.css` с порядком каскадных слоёв `tokens, base, vendor, theme, components, shared, utilities, plugins, overrides`; он подключается первым во всех публичных темах и в админке. Переменные темы из `ThemeVars` теперь лежат в слое `tokens`, `public-base.css` разложен на `base`/`components`/`shared`/`overrides`, `utilities.css` — в `utilities`, `error.css` вынесен из слоёв. Убраны хаки специфичности и `!important` в авторском CSS; `brand.css` объединён с `admin-theme.css`, лишние дубли компонентов и классов (`auth-card`, `empty-state`, `.btn`, `minimal.css` с `--ml-*` → `--m-*`) устранены;
- темы: в `notebook` вендорская база Twenty Eleven перенесена в `assets/vendor/twentyeleven/` с лицензией GPL и README; исправлен верхний отступ `#site-title`; в шапку добавлены меню пользователя и колокольчик уведомлений через общие партиалы, для гостей — вход и регистрация; подключён `theme.js` с опцией `data-own-theme`, чтобы он не перебивал собственную тёмную схему «Тетради»; поправлены размер аватара и отступ меню от переключателя темы;
- темы: в `habra` категории и теги выводят записи карточками, как на главной; в `default` («Блог» v2.0.1) убрано дублирующее меню ленты `m-feeds` — остаётся меню плагина `feeds`; в подвалах всех тем ссылка RSS перенесена в конец (в `notebook` — из виджета в нижнюю строку подвала);
- рефакторинг: единый `Env::debug()` вместо ручного разбора `APP_DEBUG` в шести местах; условие «опубликовано» вынесено в `PublishedScope` (лента, поиск, архив, sitemap, таксономии, `FeedVisibility`); `Services\EditorJs\InlineHtml` стал единым DOM-санитайзером, `Services\Content\InlineHtml` — обёрткой для анонса;
- тесты: интеграционные стенды ускорены — `TestApp` один раз за прогон готовит шаблонную БД после установки и копирует её для новых стендов без повторного запуска миграций; `ReviewTestCase` переиспользует один стенд на класс, а `reset()` между тестами восстанавливает данные через `DELETE` + `INSERT` в транзакции вместо пересоздания схемы; дочерним PHP-процессам на Windows пробрасываются `SystemRoot`/`TEMP`. `ContentRegressionTest` ускорен примерно с 394 до 134 с, клонирование нового стенда занимает ~25 с вместо ~82 с установки;
- документация: обновлены `README.md` и `README.ru.md` (шаблонная БД интеграционных тестов), `docs/themes.md` (слои CSS, порядок стилей, `assets/vendor/`, общие партиалы шапки), `docs/plugins.md` и `docs/security.md` (стили плагинов в `assets/` и CSP), `docs/architecture.md`, `plugins/feeds/README.md`;
- статический анализ: `plugins/` добавлен в PHPStan (level 8) и php-cs-fixer, исправлены 9 замечаний PHPStan и 4 файла по стилю.

## v0.8.6 — 20 декабря 2026

- вопросы читателей: раздел `/admin/questions` доступен только при праве `content.edit` (администратор и редактор); у типа `question` отключён `author_create`, поэтому пользователи с одним `content.create` больше не видят пустой раздел и кнопки, ведущие к `403`. Кнопки действий и форма ответа в шаблоне дополнительно скрыты без права управления.
- плагин «Ленты и подписки»: страницы «Статистика», «Мои записи» и уведомление переведены на классы активной темы (`h-*`/`m-*`, `h-list`/`m-list` и др.); собственный `feeds-pages.css` с классами `fp-*` удалён. На странице статистики сводка снова показана карточками через общие утилиты `u-stat-*`, а список записей — таблицей на существующих стилях контента (`h-content`/`m-content`). Широкая рабочая область темы `habra` (`.h-wrap--wide`) ограничена шириной шапки и подвала — 1134px. Страницы «Мои записи», «Мои комментарии», «Настройки профиля» и «Уведомления» получили ту же широкую область.
- ленты: вкладка «Моя лента» и персональная лента скрыты от незарегистрированных посетителей; прямой заход гостя на `?sort=my` перенаправляется на общую ленту.
- адреса авторов: каноническим стал адрес по никнейму — `/author/{username}` или `/@{username}`; старый `/author/{id}` и второй формат отвечают `301` на канонический. Все ссылки на страницы авторов в темах, плагинах, SEO-разметке и редиректах строятся через единый `AuthorUrl`, а формат переключается в админке: «Настройки → SEO → Адреса страниц авторов» (`seo.author_url_format`).

## v0.8.5 — 20 декабря 2026

- плагин «Ленты и подписки»: страницы «Мои записи» `/feeds/my-posts` и «Статистика» `/feeds/stats`, а также пункты выпадающего меню перенесены сюда из «Публикации с фронта» (фильтр `user.menu.items`). Они работают и при выключенном `frontend-posts`; ссылка на редактирование тогда ведёт в админку. Плагин «Публикация с фронта» отвечает только за `/publish` и `/publish/edit/{id}`.
- плагин «Ленты и подписки»: «Моя лента» стала первой вкладкой и лентой по умолчанию для вошедшего читателя (фильтр `feed.default`); гостю по-прежнему открывается «Свежее». Вкладки лент и пагинация теперь всегда передают `?sort=`, чтобы «Свежее» не подменялось лентой по умолчанию после клика. Пустая «Моя лента» показывает подсказку и авторов с кнопками подписки (хук `listing.empty`).
- страницы закрыты правом `page.manage` (по умолчанию только у администратора); `content.create` действует только для типов с `author_create` (у `page` — `false`), так что автор записей больше не может создавать и править страницы-документацию.
- плагин «Ленты и подписки»: в личном кабинете появилась секция «Мои подписки» со списком авторов и отпиской с возвратом в кабинет (хук `auth.account.sections`); «Популярное» теперь учитывает просмотры, реакции и свежесть публикаций.
- плагин «Ленты и подписки»: кнопка подписки на странице автора отправляет POST на `/feeds/subscribe/{author_id}` и корректно обрабатывает JSON-ответ (проверяются статус и `Content-Type`), поэтому HTML-ответ с ошибкой больше не приводит к `JSON.parse`. Проверены подписка, отписка и возврат в кабинет.
- админка, переводы: переключатель языка открывает только существующий перевод и не создаёт его автоматически; перевод по-прежнему создаётся явной кнопкой в блоке «Переводы». В формах записей, страниц и терминов есть защита несохранённых изменений (`public/assets/js/admin-forms.js`).
- списки записей, страниц и терминов: рядом с языком показываются метки переводов по каждому языку и добавлен фильтр «Без перевода».
- настройки языков: у каждого языка показано количество материалов (записи, страницы, рубрики, метки), а при снятии языка с материалами выводится подтверждение.
- документация: обновлены `README.ru.md`, `README.md`, `docs/admin-guide.md`, `docs/architecture.md`, `docs/plugins.md`, `plugins/feeds/README.md`.
- тесты: 695 модульных тестов (включая проверки маршрутов и AJAX-ответа подписки `FeedsPluginTest`), Twig, PHPStan, PHP CS Fixer, `lang-scan` проходят.

## v0.8.4 — 19 декабря 2026

- мультиязычный контент:
  - в админке добавлен раздел «Настройки → Сайт → Языки контента»: включение переводов, выбор языков и отдельный флаг префикса для языка по умолчанию; сам язык по умолчанию берётся из общей настройки `site.default_lang` и не дублируется;
  - сохранение локали и группы переводов для записей, страниц, категорий и тегов; `ContentI18n` читает настройки из БД поверх `config/content_i18n.php`, `ContentLocale` учитывает включённые языки;
  - переводы записей и страниц: выбор языка при создании, переключатель языка в форме существующей записи открывает существующий перевод или создаёт черновик перевода с копией текста, SEO, обложки, соавторов и терминов; язык исходной записи при сохранении не меняется;
  - переводы категорий и тегов: выбор языка, создание и переключение переводов в админке, локализованные названия и описания на публичных страницах, `301` при fallback на язык по умолчанию, автоматическое связывание терминов при переводе записи;
  - одинаковый `slug` у переводов: уникальность адреса перенесена на язык записей и на `(taxonomy, locale, slug)` для терминов; история `post_slugs` хранит язык; миграции `Migration_20261219130000_post_slug_per_locale.php` и `Migration_20261219140000_taxonomy_slug_per_locale.php`;
  - публичная часть: переключатель языка в записях и страницах, `hreflang`/`x-default`, fallback с `301` на язык исходного материала, locale-aware поиск, архив, категории, теги, RSS/JSON Feed и `sitemap.xml`; добавлены префиксные ленты `/en/feed`, `/en/feed.json` и фиды категорий;
  - списки админки записей, страниц, категорий и тегов показывают язык сайта по умолчанию; «Все языки» включается явно, рядом со `slug` выводится метка языка; при выключенной мультиязычности фильтр и переключатели скрыты;
  - сброс страничного кэша всей группы переводов при сохранении версии (`CacheInvalidator::forPostGroup()`), а также всех переводов термина (`forTermGroup()`);
  - сборка релиза не включает локальный верификационный файл IndexNow из `public/`;
  - плагин «Кнопки Поделиться»: исправлен путь к скрипту (`assets/share.js`) после перехода на `PluginAssets`;
- документация: обновлены `README.ru.md`, `README.md`, `docs/admin-guide.md`, `docs/architecture.md`, `docs/database.md`, `docs/themes.md`;
- тесты: 691 модульный тест, включая `PostTranslationTest`, проверки локали и slug, тесты инвалидации групп переводов; PHPStan, PHP CS Fixer, проверки слоёв, Twig и `lang-scan` проходят.

## v0.8.3 — 19 декабря 2026

- оплата платных записей:
  - у записи появились цена в копейках и валюта (`post.price`, `post.currency`), платный материал показывается с формой покупки; доступ покупателя хранится в `access_grants` и выдаётся после подтверждения платежа;
  - заказы и попытки оплаты — таблицы `payment_orders`, `payments`, `payment_events` (миграция `Migration_20261219090000_create_payments.php`); `PaymentService` идемпотентно завершает оплату, поддерживает возврат и повторную доставку события;
  - плагины оплаты: `plugins/yookassa/` (`/plugin/yookassa/webhook`) и `plugins/robokassa/` (`/plugin/robokassa/result`); настройки магазинов — в админке, в том числе тестовый режим и выбор алгоритма подписи;
  - в админке добавлен раздел «Платежи» (`/admin/payments`), страницы заказов и оплаты на сайте (`/pay/order/{id}`, `/pay/return`);
  - для внешних уведомлений платёжных систем добавлены исключения CSRF для `/plugin/yookassa/webhook`, `/plugin/robokassa/result` и `/pay/return`.
- локализация интерфейса:
  - `config/i18n.php` и классы `Locales`, `Locale`, `LocaleResolver`, `CatalogLoader`, `TranslatorService`; язык выбирается из профиля, cookie, `Accept-Language` и настройки сайта, переключатель доступен в профиле и админке;
  - словари разнесены по доменам: `app/Lang/{ru,en}/{admin,account,content,common,payment,seo,export}.php`, добавлены переводы для плагинов и манифестов (`plugin.{slug}.*`);
  - локализованное форматирование дат, чисел, валют и плюрализация без ext-intl (`DateFormatter`, `LocaleFormatter`, `PluralRules`), форматтеры и `TranslatorService` принимают явную локаль;
  - публичный переключатель языка убран из подвалов всех тем, чтобы не смешивать язык интерфейса с языком контента;
  - `bin/lang-scan.php` проверяет ядро, плагины, их шаблоны и манифесты.
- подготовка к переводу контента:
  - `config/content_i18n.php`, `ContentI18n` и `ContentLocale`; язык контента отделён от языка интерфейса, заложены стратегия URL-префиксов, fallback, `hreflang` и `translation_group`;
  - единый построитель URL контента: `Url::content()`, `Url::post()`, `Url::term()`, `Url::author()` и Twig-функция `content_url()`; на него переведены все темы, плагины, API, sitemap, RSS/JSON Feed, StructuredData и Webmention;
  - в шаблонах добавлены `content_locale`, `content_locale_intl`, `og:locale`; `inLanguage`, язык RSS и JSON Feed берутся из языка контента;
  - миграция `Migration_20261219120000_add_content_locale.php` добавляет `locale` и `translation_group` в `posts` и `taxonomies`; включение переводов контента пока не активировано (`url.strategy = none`).
- плагины и шаблоны:
  - манифесты плагинов переведены на ключи, значения настроек по умолчанию также локализуются;
  - серии статей, кнопки «Поделиться», публикация с фронтенда и карма используют общие URL и переводы;
  - `RevisionDiff`, `app_name()` и админские шаблоны избавлены от захардкоженных русских строк;
- тесты: 666 модульных тестов, включая `I18nCoreTest`, `I18nContentPrepTest`, `LocaleFormattingTest`, `PaymentServiceTest`, `RobokassaGatewayTest`, `YooKassaGatewayTest` и `PostAccessPriceTest`.

## v0.8.2 — 18 декабря 2026

- ленты и списки:
  - непубличные записи показываются в публичных лентах и списках с учётом
    зрителя: гостю — публичные и парольные, авторизованному — ещё
    «только зарегистрированным», автору/соавтору/администратору — доступные
    ему приватные; «по прямой ссылке» в списки не попадают;
  - парольные записи в лентах показываются заголовком с пометкой после
    заголовка (как в WP/Habr), без анонса, обложки и текста до открытия;
    пометка «По паролю» / «Только зарегистрированным» / «Приватная» выводится
    через `themes/default/blog/parts/visibility.twig` во всех темах;
  - условие видимости строит `App\Services\Feed\FeedVisibility` и его можно
    расширить хуком `feed.visibility` (например, плагин может добавить в ленту
    записи из подписок); выборки `PostQuery`, `Taxonomy`, `PostSearch`,
    `PostArchive`, `LatestFeed`, `AuthorPosts` и `TypeController` принимают
    готовое условие;
  - авторизованные списки не кэшируются (`Cache-Control: private, no-store`),
    а списки с непубличными записями получают `X-Robots-Tag: noindex, nofollow`;
    структурированные данные SEO включают только публичные записи.
- исправление P0 (ревью 0.8.1) — импорт и экспорт контента:
  - `Post::allForExport()` выгружает явный список полей `Post::EXPORT_COLUMNS`
    с `visibility`, без `password_hash` и производного `search_text`;
  - `ContentImport` переносит видимость записи; парольные записи не публикуются
    и требуют нового пароля (черновик + предупреждение), неизвестный режим
    становится приватным черновиком до проверки; старые архивы без поля
    `visibility` считаются публичными;
  - `Post::importCreate()` сохраняет `visibility` (и никогда не пишет хеш пароля);
  - предупреждения импорта показываются в сообщении админки, добавлены
    недостающие ключи переводов `export.import_role_reduced`,
    `export.import_unknown_type`, `export.import_password_draft`,
    `export.import_unknown_visibility`.
- исправление P1 (ревью 0.8.1):
  - ротация S3 больше не удаляет только что загруженный архив: свежий ключ
    исключается из кандидатов, удаляются только старые копии сверх `keep − 1`
    (`S3Storage::excessKeys()`), при равных датах порядок задают номер копии и ключ;
  - сбой загрузки в S3 не удаляет локальные архивы: `BackupService::create()`
    возвращает `s3_attempted`, `s3_ok`, `s3_error`, а готовый локальный архив можно
    повторно отправить кнопкой в «Система → Резервное копирование» или через
    `BackupService::uploadToS3()`; об ошибке S3 сообщается отдельно;
  - перед автообновлением страховочный бэкап проверяется через
    `RestoreService::preflight()`: если архив не читается или дамп больше лимита
    32 МБ, обновление отменяется до замены файлов;
  - очередь модерации передаёт версию записи: одобрение и отклонение меняют
    запись только атомарно при `status = pending` и совпадении версии
    (`Post::moderate()`), иначе показывается сообщение об устаревшем запросе,
    запись не меняется, событие аудита не пишется;
  - отложенная дата публикации сохраняется при отправке типа в очередь и
    используется при одобрении; пустое поле даты при одобрении заполняется
    моментом решения;
  - редактор не отправляет форму при сбое сериализации и не сохраняет
    устаревший или пустой ответ вместо тела: поле `content_json` различает
    отсутствие, сбой и осознанную очистку; явная очистка сохраняет пустое тело
    и сообщает об этом, сбой оставляет запись, версию и статус без изменений.
- исправление P2/P3 (ревью 0.8.1):
  - перенос модераторов из `moderation.section_moderators` не удаляет
    повреждённую настройку, проверяет формат до записи, выполняет вставки и
    удаление ключа одной транзакцией и сообщает число пропущенных ссылок;
  - автосохранение сравнивает тело без сгенерированных id блоков и не вызывает
    полный сброс кэша публичных страниц (публикация по-прежнему инвалидирует кэш);
  - список комментариев в профиле автора и счётчик используют общий фильтр
    опубликованных публичных статей: черновики, корзина, будущее время и
    скрытые режимы видимости не показываются;
  - отправка комментариев и реакции проверяют право просмотра конкретной записи
    (`members`, `unlisted`, закрытые записи); кнопки ответа и реакций скрываются,
    если действие запрещено;
  - пагинация вкладки комментариев в темах `default` и `habra` исправлена;
  - в очереди вопросов показывается имя гостя из метаданных, а для
    зарегистрированного автора — его логин;
  - уведомления об ответах собираются по приоритету (личный ответ, явная
    подписка, комментарий к статье) и не дублируются;
  - уведомление webmention ведёт на якорь `#mentions` статьи и хранит исходную
    ссылку в данных; для удалённой публикации показывается понятное сообщение;
  - тесты 2FA и `SigningKey` восстанавливают окружение через `finally`,
    устраняя зависимость от порядка запуска;
  - явные списки колонок во всех выборках моделей и тестов, дамп бэкапа
    формирует перечень полей из метаданных таблицы и указывает его в `INSERT`,
    добавлена проверка `bin/check-sql-columns.php` и `composer sql-columns`.

## v0.8.1 — 18 декабря 2026

- исправление: стиль кода по замечаниям `php-cs-fixer` в `ContentExport.php`
  (отступы), `AuditLog.php`, `RateLimit.php`, `Migration.php`, `PostViewDaily.php`,
  `bin/check-db-in-services.php` (перевод строки в конце файла);
- исправление: замечания phpstan в `app/Commands/OptimizeImages.php` (лишняя
  проверка `??` у `path`) и `app/Models/Media.php` (тип параметра
  `updateOptimized()`);
- документация: в `docs/database.md` у `posts.status` добавлено значение
  `pending` (очередь модерации и вопросы);
- права и контент:
  - `App\Services\Security\ContentPolicy` — единая политика доступа к контенту
    (`canManageType`, `canCreateType`, `canAccessTypeSection`,
    `canManageTypeInCategory`, `canPublishType`, `canModeratePost`,
    `canManagePost`, `canManageTypeOrEditContent`, `moderatedCategoryIds`);
    на неё переведены `AdminHelpers`, `AdminMiddleware`, `TypeRecordsController`,
    `PageController`, `QuestionController`, `DashboardController` и проверка
    видимости приватных записей в `PostAccess`;
  - модераторы разделов перенесены из JSON-настройки
    `moderation.section_moderators` в таблицу `section_moderators`
    (миграция `Migration_20261218090000_create_section_moderators.php`: внешние
    ключи на `users` и `taxonomies` с `ON DELETE CASCADE`, уникальная пара
    «пользователь — категория»); старые назначения из JSON переносит
    `App\Services\System\LegacyDataMigrator` после применения миграций
    (`Installer::migrateWith()`), ключ настройки удаляется; доступ —
    `App\Models\SectionModerator` и
    `App\Services\Security\SectionModerators`;
  - подписки уже хранятся в таблице `subscriptions` — перенос не требуется;
- рефакторинг контроллеров:
  - `Admin\UserController` разделён по областям: пользователи и баны остались
    в `UserController`, права и пользовательские роли вынесены в
    `RoleController`, дополнительные поля профиля — в `ProfileFieldController`;
    проверка назначения ролей и список доступных ролей — в
    `RoleRegistry::userRole()/userCapabilities()/canUserAssignRole()/assignableRoles()`;
  - `Admin\TaxonomyController` разделён на `CategoryController` и `TagController`
    с общим трейтом `Admin\Concerns\TermAdminHelpers`; маршруты и шаблоны не
    изменились;
  - общая фабрика `PostFormService` вынесена в `AdminHelpers::forms()`,
    сохранение черновика редактора — в `PostFormService::autosave()`, а
    создание/обновление записи с таксономиями, соавторами и ревизией — в
    `App\Services\Admin\PostAdminService` (`PostController` и
    `TypeRecordsController`);
  - `SystemController` разделён с `BackupController` (бэкапы, восстановление,
    экспорт контента), `SettingsController` — с `SeoIndexingController`,
    `MediaController` — с `MediaActionsController` (удаление, alt, массовые
    операции, обложка), `PostController` — с `PostActionsController` (массовые
    действия, корзина, Markdown), `TypeRecordsController` — с
    `TypeActionsController` (удаление, восстановление, модерация) и общим
    трейтом `TypeRecordHelpers`;
- контроллеры: запрос читается через `$this->request()` (`post()`, `get()`,
  `getFiles()`, `server()`, `getMethod()`, `getUri()`, `getHeaderLine()`) —
  суперглобалов `$_POST`, `$_GET`, `$_FILES`, `$_SERVER` и др. в
  `app/Controllers` больше нет; удалены дублирующие проверки CSRF и хелперы
  `validCsrf()`/`checkCsrf()`/`guardCsrf()` (CSRF один раз проверяет
  `ControllerEvent::before`), в загрузках файлов добавлены ранние `return`
  после ошибок; правило контролирует `bin/check-controller-request.php --check`
  (в `composer check` и CI);
- тесты:
  - `tests/ContentPolicyTest.php` и обновлённый `tests/SectionModeratorsTest.php`
    (таблица `section_moderators`, контекст `category` в Gate);
  - интеграционный `tests/Integration/ModerationPolicyTest.php`: назначение
    модератора в карточке категории (только с правом `user.manage`), модератор
    раздела видит только свои разделы, очередь модерации типа с
    `moderation: true` — одобрение и отклонение, запрет автору одобрять свою
    очередь, одобрение модератором раздела;
- plugin API зафиксирован: в `docs/plugins.md` добавлен раздел «Стабильность
  API» (semver для `PluginManager::API_VERSION = 1.0.0`, схема манифеста 1,
  `requires.api`/`requires.app`, состав API 1.x и правило ломающих изменений),
  тест `tests/PluginApiContractTest.php` проверяет правила совместимости и
  наличие всех задокументированных хуков в `Hooks`;

## v0.8.0 — 18 декабря 2026

- в профиле автора появились вкладки: «Записи», «Комментарии»; переключение без
  перезагрузки, шаблоны `blog/parts/author-tabs.twig` и `blog/parts/author-comments.twig`;
- шаблон настроек админки разбит на партиалы по вкладкам
  (`admin/settings/parts/*.twig`): поля каждой вкладки вынесены из монолитного
  `index.twig` в `parts/{site,questions,comments,media,analytics,seo,antispam,
  reactions,mail,backup,service,webmention,plugins,access,oauth,auth}.twig`,
  дополнительные формы (проверка почты, SEO-действия) — в `parts/mail-test.twig`
  и `parts/seo-actions.twig`;
- блок полей профиля автора вынесен в `blog/parts/author-fields.twig` и включён
  партиалом в темах `default`, `habra`, `minimal`, `notebook` вместо дублирования;
- удалены неиспользуемые ключи переводов `author.posts_count` и `author.no_posts`;
- inline-`<script>` на странице настроек вынесен в `assets/js/admin-settings.js`
  (показ поля пароля «Доступ»): строгий CSP (`script-src 'self'`) больше не
  блокирует его в production;
- страница подписки в теме `habra`: заголовки секций («Как подписаться»,
  «Ленты по категориям») получили верхний отступ, контент обёрнут
  в `.h-subscribe`, чтобы не задеть «Похожие записи» на странице записи;
- слой данных: доступ к БД перенесён из части сервисов в модели — `Version`
  → `Migration::latest()`, `RoleRegistry` → `UserQuery::countByRole()`,
  `OAuthService` → `UserQuery::usernameExists()`, `IndexNow` →
  `PostAdminQuery::indexRow()`, `MyBlogTwigExtension` →
  `PostAdminQuery::countPendingQuestions()`, термины записей → методы
  `Taxonomy::detachAll()/attach()`, пароль записи → `PostAdminQuery::passwordHash()`;
- правило слоёв зафиксировано в `docs/architecture.md` («Доступ к БД — только
  через модели») и контролируется скриптом `bin/check-db-in-services.php`
  (команда `composer db-layer`, включена в `composer check`);
- права и типы записей:
  - `App\Services\Content\TypeDefinition` — иммутабельная объектная обёртка над
    описанием типа (`PostTypes::definition()`, `definitions()`, `fromArray()`);
  - `App\Services\Plugins\CapabilityRegistry`: права, объявленные плагином в
    `plugin.json` (секция `capabilities`), проходят проверку манифеста и типов и
    попадают в `Gate::known()` — в галки прав ролей админки и проверки плагинов;
  - `Gate::allows()` получил необязательный контекст: `type` (право типа записи)
    и `category` (права модератора раздела); `Gate::allowsCurrent()` принимает тот
    же контекст, кэш различает `cap@type#category`;
  - модерация разделов: `App\Services\Security\SectionModerators` хранит
    назначения «пользователь → категории» в настройке
    `moderation.section_moderators`; блок «Модератор разделов» есть в форме
    пользователя и в карточке категории (`/admin/categories/{id}/edit`,
    назначение — при праве `user.manage`); `AdminMiddleware` пускает модератора раздела в
    контентные разделы, `AdminHelpers::managesAllInPost()` и
    `Taxonomy::categoryIdsForPost()` дают право на записи его категорий, а
    админ-списки (`PostAdminQuery::adminPage()`, `adminCounts()`, `trashedPage()`,
    `countTrashed()`) фильтруются по модерируемым разделам;
  - предварительная модерация типов: флаг типа `moderation`, статус `pending`
    («На модерации»), вкладка очереди и действия
    `/admin/type/{type}/{id}/approve|reject` с проверкой права типа или раздела
    (без права `content.create` на свою запись);
- универсальная админка типов доведена до уровня формы постов: категории и теги,
  обложка из медиатеки, SEO-поля и `in_sitemap`, ревизии (`PostRevision`),
  автосохранение (`PostAutosave`), маршруты `/admin/type/{type}/{id}/autosave` и
  `/admin/type/{type}/{id}/revisions/{revisionId}/preview|diff|restore`,
  поддержка произвольных типов в `RevisionController`, сохранение контента при
  пустом теле формы, `TypeRecordsController::type()` через `PostTypes::definition()`;
- отвязка бизнес-слоя от Hleb2: контракты
  `App\Contracts\{Database,Session,Request,RuntimeConfig,Redirect}`, адаптеры
  `App\Models\Hleb*Adapter`, фасады `Db`, `Session`, `Redirect`, `RuntimeConfig`,
  DTO `App\Http\Request` и `RequestField`; контроллеры и валидаторы получают
  `App\Contracts\Request` через `HlebRequestAdapter`; `AuthService` больше не
  наследует `Hleb\Base\Container`, `CommentService` бросает доменное
  `ContentNotFoundException` (404 отдаёт контроллер); проверка слоёв
  `bin/check-framework-in-services.php` (`composer framework-layer`) запрещает
  любой `Hleb\*` в `app/Services` и `app/Models`, кроме адаптеров и
  `PluginController`;
- тестовая инфраструктура без БД: `tests/Support/MockDatabase`, `FakeStatement`,
  `SessionMock`; юнит-тесты `PostAccessSessionTest`, `ReactionModelTest`,
  `CapabilityRegistryTest`, `TypeDefinitionTest`, `GateTypeContextTest`,
  `SectionModeratorsTest`, `PostAdminQuerySectionTest`;
- исправление: `ContentImport` явно импортирует `App\Models\Db` и возвращает
  предупреждения при ошибке транзакции;

## v0.7.9 — 17 декабря 2026

- согласие на cookies: баннер `consent.js`/`consent.css`, настройки `consent.enabled`
  и `consent.version`, cookie `mts_consent`; выбор сохраняется на 180 дней, ссылка
  «Настройки cookies» добавлена в подвалы тем; HTML кэшируется одинаково для всех;
- аналитика (`analytics.js`) загружает Метрику и GA4 только после согласия, при
  отзыве новые счётчики не подключаются; при выключенном баннере поведение прежнее;
- админка: предупреждения о сторонних сервисах без страницы политики теперь
  учитывают и аналитику, и капчу; для Google Analytics и Google reCAPTCHA
  добавлены предупреждения о передаче данных, рекомендация Яндекс SmartCaptcha;
- пресет политики в админке дополнен разделами о cookie, согласии и отзыве;
- ZIP-апдейтер (`Services\System\Updater`): проверка архива и `VERSION`, staging в
  `storage/updates`, страховочная копия, наложение файлов с сохранением `.env`,
  `storage/`, `public/uploads/` и пользовательских плагинов/тем, миграции и откат
  файлов/базы при ошибке; команда `php console update <zip>` и карточка обновления
  в админке («Состояние»);
- меню настроек админки: вкладки собраны в группы («Сайт», «Общение»,
  «Продвижение», «Интеграции», «Система») в вертикальном меню на десктопе и
  раскрывающемся списке на мобильных; реестр вкладок вынесен в `SettingsTabs`,
  старые ссылки `?tab=...` сохранены;
- SEO и индексация: IndexNow (ключ и файл `public/{key}.txt`, автоматический
  пинг по хукам `post.saved`/`post.deleted`, ручной пинг в SEO-вкладке),
  Яндекс Вебмастер API v4 (проверка подключения, отправка sitemap, диагностика,
  переобход), Яндекс.Спеллер в редакторе записей (кнопка проверки орфографии);
- настройки SEO: ключ IndexNow, OAuth-токен и host-id Яндекс Вебмастера;
- приватность записей: поле `posts.visibility` (`public`, `unlisted`, `members`,
  `private`, `password`) и `posts.password_hash`; выбор видимости и пароль в формах
  записи и страницы, бейдж видимости в списках; непубличные записи исключены из
  ленты, категорий, тегов, поиска, архива, RSS/JSON, sitemap, API, IndexNow,
  Webmention и сайдбара комментариев; запись по паролю открывается формой
  `/slug/unlock` (сессионная разблокировка), непубличные страницы не кэшируются
  и отдают `noindex`;
- закрытие сайта: вкладка «Доступ» в настройках (`site.access_mode` — `open`,
  `members`, `password`; пароль `site.access_password_hash`; флаг `site.noindex`);
  гейт в `ControllerEvent` пускает админку, вход и системные адреса, для лент/API/
  sitemap отвечает 403, для остальных — редирект на `/access` или `/login`; смена
  пароля сбрасывает активные сессии доступа (`site.access_version`);
- внешний вход: Яндекс ID и VK ID (OAuth 2.0/2.1 + PKCE) — кнопки на страницах
  входа и регистрации, callback `/oauth/{provider}/callback`, привязки в таблице
  `oauth_identities`, вход/регистрация по данным провайдера (автосвязывание по
  подтверждённому email, иначе после входа паролем), привязка и отвязка внешнего
  аккаунта в личном кабинете; вкладка «Вход через ID» в настройках; реестр
  `Services\OAuth\OAuthRegistry` и интерфейс `OAuthProvider` позволяют плагину
  добавить своего провайдера;
- страницы обслуживания и входа по паролю: боковая колонка скрыта, текст и форма
  по центру; у всех добавленных полей пароля есть кнопка-«глазок» для показа
  пароля (доступ, запись по паролю, настройки доступа, пароль записи/страницы);
- исправление: при режиме обслуживания (`service.maintenance`) стили активной темы
  (/`theme.css` и `/theme-asset`) больше не редиректятся на заглушку — добавлены в
  список исключений гейта, так что страница «Сайт на обслуживании» отображается со
  стилями темы;
- исправление: в комментариях темы `habra` сохранены переносы строк (`white-space:
  pre-line` на `.h-comment-body`) — раньше новые строки и пробелы схлопывались;
- исправление: во всех встроенных темах (`habra`, `default`, `journal`, `minimal`,
  `notebook`) «Категории» и «Архив» больше не зависят от пунктов меню. Раньше
  добавление нового пункта в меню (например, страницы политики) переключало тему
  на показ только меню, и из навигации пропадали «Категории»/«Архив». Теперь эти
  ссылки показываются всегда, если их нет в меню (без дублей); страница политики
  остаётся только в подвале;
- внешние резервные копии в S3-совместимое хранилище (Яндекс Облако, VK Cloud,
  SberCloud, Selectel, MinIO и др.): новый `Services\Backup\S3Storage` и минимальный
  `Services\Backup\S3\S3Client` (AWS Signature V4 через cURL, без внешних библиотек);
  после локального создания архив дополнительно загружается в хранилище, ротация
  ведётся отдельно от локальной (`backup.s3_keep`); настройки `backup.s3_*` на вкладке
  «Резервное копирование» в группе «Система», индикатор статуса на странице
  «Состояние»; команда `php console backup` выводит результат внешней загрузки;
- страница автора: публикации и комментарии разделены вкладками
  (`/author/{id}?tab=posts|comments`) со счётчиками; показываются только
  непустые — вкладка с нулём не обещает список, которого нет; если контента
  нет вовсе, страница сообщает об этом одной строкой (`author.no_content`),
  а переход на пустую вкладку ведёт на непустую; дублирующий заголовок
  «Публикации: N» убран — количество уже в счётчике вкладки; пагинация
  сохраняет выбранную вкладку; разметка вынесена в общие
  `blog/parts/author-tabs.twig` и `blog/parts/author-comments.twig`
  (доступны всем темам через цепочку наследования), стили вкладок — в
  `public/assets/css/public-base.css`;
- документация (`architecture`, `security`, `admin-guide`, `themes`, `plugins`, `database`) обновлена.

## v0.7.8 — 16 декабря 2026

Исправления по внутренней ревизии кода (отчёт `myblog-hleb2-0.7.7-review`):

- безопасность: восстановление из резервной копии снова атомарное — `.env`
  и `installed.lock` готовятся во временном файле и заменяются через `rename`
  (страховочная копия включает их при `withEnv`); при входе в аккаунт пароль
  перечитывается после перехеширования, чтобы сессия не сбрасывалась;
  строки паролей обрабатываются без HTML-преобразования (`RawValue`) с
  совместимостью со старыми хешами;
- исправлена ошибка, при которой первый запрос после повторного входа
  мог сбрасывать сессию при обновлении устаревшего хеша пароля;
- внешняя публикация (`frontend-posts`): при ошибке форма сохраняет исходную
  версию и не затирает чужой текст; автозаполнение заголовка/анонса;
- комментарии: письмо читателю отправляется только после фактического
  одобрения; сортировка веток, свёртывание и подписка не ломаются на удалённых
  родителях; повторное одобрение не шлёт дублирующее уведомление;
- серии и теги: пустой `series_title` не удаляет метаданные серии; теги-дубли
  по регистру объединяются;
- публикации: предотвращение дублей по занятым `slug` (включая префиксы
  плагинов), импорт переиспользует существующий `media.id`, отложенные статьи
  не попадают в очередь Webmention;
- карма: возврат баллов при снятии реакции восстанавливает исходную сумму;
- кэш/контроллер: кэшированная страница не отдаётся как `304` (всегда `200`
  с актуальным nonce), ключ кэша учитывает гостя при включённых реакциях;
- тесты: ужесточён `TestClient::loginAs()` (проверяет `/account` и нужный
  аккаунт, а не только статус 302),   инфраструктура интеграционных тестов
  ускорена. Полный прогон штатного набора: 638 тестов, 4 skip; 21 регрессионная
  проверка из отчёта перенесена в `tests/Integration/Regression/`.

## v0.7.7 — 16 декабря 2026

- ядро: добавлен хук `reaction.toggled` — после переключения реакции `Reaction::toggle()`
  возвращает `action` (`added`/`removed`/`changed`) и `previous_kind`, а `ReactionController`
  вызывает хук с типом цели, id, видом, активностью, пользователем, ключом посетителя,
  действием и прежним видом реакции;
- новый плагин `karma`: начисляет авторам баллы за реакции, хранит журнал в `karma_log`
  и итог в `user_karma`, показывает значок в карточках, блок в карточке профиля автора
  рядом с аватаркой (новый хук `author.profile.card`) и счётчик в шапке, добавляет
  ленту `?sort=karma`; настройки показа и вес реакции;
- страницы автора в темах `habra`, `minimal` и `notebook` показывают `username`
  вместо числового id пользователя (включая fallback-аватар);
- комментарии: сортировка «Новые»/«Лучшие» (`?comments=best`, лучшие — по сумме
  реакций), свёртывание веток с запоминанием состояния в `localStorage` и
  автоматическим раскрытием ветки при переходе по якорю, подписка на ветку
  (`POST /comment/{id}/subscribe`, полиморфная таблица `subscriptions`, уведомление
  `comment.thread_reply`); `comments.js` подключён в теме `notebook`,
  `?comments=` разрешён в кэше страниц.

## v0.7.6 — 16 декабря 2026

Подготовка ядра к плагинам:
- базовый `App\Services\Plugins\PluginController` для контроллеров плагинов:
  `currentUser()`, `can()`, `canAny()`, `requireUser()`, `requireCapability()`,
  `validCsrf()`, `validateCsrfOrRedirect()`, `csrfToken()`, `redirect()`,
  `renderPlugin()` (namespace `@plugin-{slug}`), а также `authorizeUser()`,
  `flash()`/`flashed()`, `errorMessages()`, `translateKeys()` и `pluginSettings()`;
  `AuthService::current()`/`currentId()`;
- публичный контроллер `frontend-posts` сокращён: повторные проверки входа/прав,
  сборка формы и ошибок, работа с flash и языковыми подписями вынесены в
  `PluginController` и приватные помощники (`authorizeUser`, `executeSave`,
  `formState`) — логика и тексты ответов прежние;
- ранняя PSR-4-автозагрузка классов плагинов `PluginAutoloader` по `class` из `plugin.json`
  подключается в `public/index.php` и `console` до разбора маршрутов — `require_once`
  контроллеров в `routes.php` больше не нужен (убрано у `frontend-posts` и `series`);
- `PluginManager::enabledSlugs()` при недоступной БД берёт последний сохранённый список
  из `storage/cache/plugins-enabled.json`, поэтому сборка кэша маршрутов в консоли
  не падает без базы;
- статика плагинов любой вложенности отдаётся через fallback-маршрут
  `PluginAssetController::fallback()` вместо шести отдельных маршрутов по уровням;
- `PostInput`/`PostCreator`/`PostUpdater`: поддержка `cover_id`, `seo_title`,
  `seo_description` и `published_at` (пусто — сейчас, будущая дата — расписание),
  коды ошибок `seo_title_too_long`, `seo_description_too_long`, `cover_not_found`,
  `published_at_invalid`; `PostUpdater` сохраняет поля, которых нет во входе;
  добавлен `Post::previewUrl($id)` для ссылки предпросмотра черновика; страницы
  `/preview/{id}/{token}` дополнительно отдают `<meta name="robots" content="noindex, nofollow">`
  в дополнение к заголовку `X-Robots-Tag: noindex, nofollow` и `Cache-Control: no-store`;
- медиа: общий сервис `MediaUploadService` и публичный `POST /media/upload` для
  редакторов плагинов (вход, право `media.manage`, CSRF, лимит 30 загрузок / 10 минут);
  `Admin\MediaController` использует тот же сервис;
- просмотры: авторизованные посетители теперь тоже учитываются (повтор за сутки
  отсекает cookie `mts_seen`), поэтому `posts.views` и `post_views_daily` наполняются
  и под администратором; на дашборде админки добавлены карточка «Просмотры»
  (всего, сегодня, 7 дней из `post_views_daily`) и третья серия графика активности;
- `frontend-posts`: `/publish` и `/publish/posts` переведены на общий `layout.twig`
  (общая шапка и подвал активной темы, без боковой колонки) вместо собственной шапки
  `.fp-top` и `layout-bare.twig`; страницы передают `wide_content => true`, и тема
  `habra` снимает для них ограничение `.h-wrap--single` в `860px` (`.h-wrap--wide`);
  публикация изображений идёт через `/media/upload`; контроллер наследует `PluginController`;
- `frontend-posts` доделан: обложка (загрузка через `/media/upload`), SEO-заголовок и
  SEO-описание, отложенная публикация (`published_at`), предпросмотр черновика по
  `/preview/{id}/{token}`, удаление своей записи в корзину с проверкой прав, CSRF,
  аудитом и хуком `post.deleted`; в списках появились статус «Запланировано», дата
  публикации и удаление записей; новые коды ошибок `PostInput` переведены в ru/en;
- хуки публичной темы: `header.start`, `header.actions`, `header.end`, `footer.links`,
  `post.card.before`/`post.card.after` и `listing.header.before`/`listing.header.after`
  подключены во всех публичных темах (`default`, `habra`, `journal`, `minimal`, `notebook`);
  добавлен фильтр `nav.items` для пунктов публичного меню (добавление, изменение, удаление
  пунктов без JS);
- статика плагинов: `assets/` поддерживает вложенные подпапки (до пяти уровней — JS-модули,
  картинки, шрифты); добавлены MIME-типы `mjs`, `avif`, `otf`, а `plugin_asset()` кодирует
  сегменты пути по отдельности; `PluginAssets` отклоняет выход за пределы `assets/`, `..`,
  скрытые файлы и слишком глубокие пути;
- единый CSP-nonce helper `public/assets/js/csp-nonce.js` (`window.CspNonce`) и мета-тег
  `csp-nonce` во всех layout-шаблонах: сторонние библиотеки вроде EditorJS получают nonce
  для создаваемых `<style>`/`<script>`; `admin-editor.js` и `frontend-posts/publish.js`
  используют helper вместо отдельных обходов;
- переводы плагинов: `TranslatorService` загружает `plugins/{slug}/lang/{locale}.php` активных
  плагинов, ключи доступны как `plugin.{slug}.key` (в Twig — `t('plugin.frontend-posts.…')`),
  с фолбэком на язык по умолчанию; подписи `admin_menu.label` и `settings.fields.*`
  (`label`, `help`, `options`) в `plugin.json` могут быть такими ключами и переводятся
  в админке через `PluginText`;
- хуки жизненного цикла плагинов `plugin.activated` и `plugin.deactivated`
  (`(string $slug, array $manifest)`): вызываются при включении/выключении плагина в админке;
- фильтр `post.edit_url` на странице полной записи во всех темах (`default`, `habra`, `journal`,
  `minimal`, `notebook`): плагин может вести «Редактировать» в свой редактор или скрыть ссылку
  пустой строкой;
- фильтр `post.new_url` в шапке публичных тем (`default`, `habra`, `journal`): плагин может
  подставить свой редактор вместо `/admin/posts/create` или скрыть кнопку пустой строкой;
- плагин «Публикация с фронта» получил переводы ru/en в `plugins/frontend-posts/lang/`, а ссылка
  «Редактировать» в полной статье ведёт на `/publish/edit/{id}` для пользователей с правом
  редактировать запись;
- базовый шаблон `themes/default/layout-bare.twig` для полноэкранных страниц плагинов без
  шапки, сайдбара и подвала темы (блоки `head`, `content`, `scripts`, `body_class`);
- сервис `App\Services\Content\PostCreator`: создание записи с проверкой заголовка и
  контента EditorJS, рубриками, тегами, начальной ревизией и хуком `post.saved` без
  привязки к админке;
- сервис `App\Services\Content\PostUpdater`: редактирование записи с проверкой версии,
  историей slug, обновлением рубрик/тегов и ревизией; общие проверки полей вынесены в
  `PostInput`, синхронизация таксономий — в `PostTaxonomies`;
- исправлена выдача JS/CSS плагинов: `PluginAssetController` отдаёт файлы через
  `BinaryResponse`, поэтому отладочная панель не дописывается в конец ассетов;
- добавлен плагин «Публикация с фронта» (`plugins/frontend-posts/`): полноэкранный
  редактор `/publish`, редактирование `/publish/edit/{id}` с сохранением версии и
  старых slug, публикация и черновики, рубрики, теги, список своих записей; пункт
  «Написать» в публичном меню и ссылка «Редактировать» в карточках записей добавлены
  через новые хуки `nav.items` и `post.card.after` (без JS); добавлена страница
  `/publish/posts` со всеми записями автора и пагинацией.

## v0.7.5 — 15 декабря 2026

Исправления по итогам проверки снимка 0.7.4:

- Импорт/экспорт контента сохраняет тип записи (вопросы не превращаются в статьи), `post_meta` и
  `post_authors`; неизвестные типы пропускаются с отчётом; формат обновлён до версии 2. Роли
  пользователей по умолчанию переносятся как `user`, роли из архива — только по явной галочке
  и в пределах прав импортирующего.
- Поиск и `sitemap.xml` учитывают только публичные типы (`PostTypes::publicTypes()`), поэтому
  закрытые вопросы не попадают в выдачу; WordPress-импорт сохраняет статьи с паролем черновиками
  с предупреждением.
- Автосохранение: очищается только черновик сохранившего редактора, при конфликте версий его
  вариант сохраняется; браузер сравнивает содержимое без `time` и не пишет до решения по баннеру,
  отметка об отправке ставится только после `ok` в JSON.
- Версия записи растёт при массовых действиях, удалении/восстановлении, откате ревизии и смене
  обложки; откат ревизии выполняется в транзакции с проверкой ожидаемой версии. Редактор статей
  проверяет тип записи, а «Обзор» ведёт в редактор своего типа.
- Санитайзер EditorJS сохраняет вложенные пункты списков и подпись цитаты; лимиты (512 КиБ,
  500 блоков) и ошибки разбора контента показываются сообщением до записи, а не выглядят
  успешным сохранением.
- Вопросы: окончательное удаление блокирует строку и проверяет, что вопрос всё ещё в корзине;
  антиспам для вопросов учитывает время заполнения формы.
- Резервные копии и восстановление: проверка размера дампа до чтения в память, отказ до изменения
  таблиц при невозможности отката, запрещённые конструкции ищутся вне строковых значений
  (технические статьи не ломают восстановление), ротация не удаляет только что созданный архив,
  `installed.lock` восстанавливается в `storage/`, недоступный `public/uploads` отменяет
  восстановление до подмены базы.
- Миграция `unique_username` подбирает свободные логины несколькими проходами (включая
  конфликты вида `anna-2`), а не создаёт новый дубликат.
- Админка и публичная часть: предпросмотр черновика не падает без автора, формы отката ревизий
  вынесены из основной формы, ссылки списка постов ведут на `/admin/posts` с сохранением фильтров;
  CSRF-cookie ставится на любом GET, формы связи всех тем берут токен из cookie; пагинация автора
  ведёт по id и 301 сохраняет `?page=`; последние комментарии не показывают черновики и будущие
  записи; глубина ответов соответствует `comments.max_depth`; неактивные плагины не регистрируют
  свои типы записей; AJAX-отказ CSRF получает статус 403 и при `output_buffering=0`.
- Очередь вопросов показывает полный текст вопроса рядом с формой ответа, ссылка «Открыть» ведёт
  на админ-предпросмотр (работает и для pending/закрытого режима). `bin/demo-reset.php` очищает
  новые таблицы (`post_meta`, `post_authors`, `post_slugs`, `post_views_daily`, `post_revisions`,
  `post_autosaves`, `notifications`, `webmentions`) и сбрасывает файловый кэш.

Новые возможности:
- Чтение `APP_URL` сведено в `Url` (`appUrl()`, `appBase()`, `appHost()`, `appScheme()`):
  `Mailer`, `Csrf` и `Readiness` пользуются им вместо повторного разбора переменной окружения;
  поведение прежнее.
- Медиа: при загрузке записывается `user_id`; менять alt, удалять файл и ставить его обложкой
  может загрузивший его пользователь или администратор (в массовом удалении чужие файлы
  пропускаются). Старые файлы без владельца доступны только администратору; библиотека
  для выбора остаётся общей.
- История адресов: таблица `post_slugs` (миграция `20261215170000`). При смене slug прежний
  адрес сохраняется и `/{slug}` отвечает 301 на новый; `Post::slugExists()` учитывает
  историю, поэтому новый контент чужой прежний адрес не занимает. Ссылки пагинации и
  кабинета на страницу автора переведены на id.
- Ограничение создания записей: не больше 20 за 10 минут на пользователя (пост, страница,
  тип записи) — `AdminHelpers::allowCreateRate()`.
- Уведомление о новом комментарии к записи получают не только её владелец, но и соавторы.
- Кэш и CSP: `PageCache` хранит HTML с меткой `{{CSP_NONCE}}` вместо nonce и подставляет
  nonce текущего запроса при отдаче из кэша; в ключ кэша входит версия из `VERSION`, ETag
  считается по нормализованному HTML. Рядом с HTML хранится `.meta` с id записи для учёта
  просмотров из кэша. Инлайн-стили плагинов `series` и `share-buttons` получили `nonce`.
- Просмотры записей: миграция `20261215180000` — колонка `posts.views` и таблица
  `post_views_daily (post_id, day, views)` с внешним ключом на `posts`. `PostViews::record()`
  засчитывает один просмотр записи в сутки на посетителя (cookie `mts_seen`), без ботов и
  авторизованных, в том числе на страницах из кэша; итог выводится на странице записи
  в темах `habra` и `default` («Просмотров: N»).
- Документация: обновлены `docs/database.md` (просмотры, `post_slugs`, владелец медиа,
  версия и автосохранение), `docs/themes.md` (токены через `/theme.css`),
  `docs/architecture.md` (кэш: версия, nonce, `.meta`; аналитика просмотров),
  `docs/security.md` (nonce в кэше и плагинах, лимит создания, эскалация прав),
  `docs/admin-guide.md` (владелец медиа, просмотры, лимит, соавторы и роли),
  `docs/plugins.md` (nonce для инлайн-`<style>`).

## v0.7.4 — 15 декабря 2026

Доступ и права:

- Не-администратор не может выдать роль с правами шире собственных: проверяется назначение роли
  (`userUpdate`, `userRole`), создание пользовательской роли (`saveCustomRole` отбрасывает чужие права)
  и переключатели прав (`saveRoleCaps` не трогает права выше своих). В формах показываются только
  доступные роли.
- Исправлен порядок маршрутов `/admin/users/roles*` и `/admin/users/role-caps`: раньше их перехватывал
  `POST /admin/users/{id}` и создание пользовательской роли отвечало 500.
- Проверка типа записи при удалении и восстановлении (`PageController::pageDestroy`,
  `PostController::destroy/restorePost/bulk`) — страница не удаляется через эндпоинт поста.
- Импорт: `deleted_at` постов переносится, `menu_items` без `page_id`; формат импорта определяется
  явно (`zip`, `sql` и др.). Формы обратной связи и вопроса используют CSRF из cookie; редактирование
  и удаление комментария сбрасывает кэш страницы.
- Смена пароля завершает другие сессии (в сессии хранится отпечаток хеша пароля); подтверждение и
  отключение 2FA требуют текущий пароль.

Плагины, автосохранение, версии записей:

- Пустая настройка `plugins.enabled` означает, что не активен ни один плагин; установщик записывает
  туда явный список встроенных плагинов. **После обновления на существующих установках плагины нужно
  включить в админке.**
- Автосохранение черновика хранится на пару `(запись, редактор)`: соавторы не перезаписывают черновик
  друг друга. Браузер не отправляет запрос, если с прошлой отправки ничего не изменилось.
- У записи появилась колонка `posts.version`: сохранение с устаревшей версией из другой вкладки
  отклоняется с сообщением (`admin.post_version_conflict`), а не затирает чужые правки. Ревизия
  записи создаётся в той же транзакции, что и сохранение; при создании — с пометкой `create`.
- Явные списки колонок в выборках записей (без `SELECT *`), сортировки с `id`, внешний ключ
  `post_autosaves.post_id → posts.id` (`ON DELETE CASCADE`, сироты удаляются миграцией).

Ссылки и автор:

- Постоянный адрес страницы автора — `/author/{id}`; старые `/author/{username}` отвечают 301 на
  адрес по id. Ссылки в шаблонах автора и личного кабинета ведут на id.

Бэкапы, установка, готовность:

- Дамп БД снимается в согласованном снимке (`START TRANSACTION WITH CONSISTENT SNAPSHOT`) с проверкой
  записи; архив проверяется до удаления старых копий; при разборе дампа учитываются `/*!…*/`-комментарии
  (ngram), ошибки медиа и корневых файлов возвращают `ok: false` и попадают в лог.
- Установщик блокирует создание второго администратора, `lock()` возвращает признак успеха, токен
  установки хранится в `storage/install.token`; `/healthz` проверяет не только соединение, но и схему.
- Миграции: `MEDIUMTEXT` для контента, уникальный `username` (дубли и пустые значения
  нормализуются SQL-ом), `post_autosaves` на пару `(post_id, user_id)`, `posts.version`, внешний ключ
  `post_autosaves`.
- `WebmentionHttpClient` (cURL с `CURLOPT_RESOLVE` и лимитом размера, сокетный резерв с TLS/SNI)
  используется при загрузке и отправке webmention.

## v0.7.3 — 14 декабря 2026

- Внутренний рефакторинг без изменения поведения и публичного API.
- `PluginManager` (798 строк) разделён на `ManifestNormalizer` (разбор и проверка
  `plugin.json`), `PluginLoader` (загрузка классов и автозагрузка) и `PluginLog`
  (ошибки для админки и `storage/logs/plugins.log`). Константы и статические
  методы остались на прежнем месте.
- `ImageProcessor` (534 строки) разделён на `UploadGuard` (проверка `$_FILES`
  и лимиты), `GdTransformer` (чтение, EXIF-поворот, ресайз, альфа-канал)
  и `ImageFiles` (пути, варианты, `srcset`, удаление). Статические хелперы
  делегируют в `ImageFiles`.
- `WebmentionService` (600 строк) разделён на `WebmentionUrl`, `WebmentionFetcher`
  (SSRF-защита, пиннинг IP, редиректы) и `WebmentionParser` (ссылки и microformats2).
- `PostQuery` (523 строки): поиск вынесен в `PostSearch`, архив и карта сайта —
  в `PostArchive`; условия публикации стали общими константами, чтобы SQL
  не дублировался.
- Тесты, phpstan и стиль: 571 тест, level 8, PSR-12 — без изменений в покрытии.

## v0.7.2 — 14 декабря 2026

- CSRF-cookie на HTTPS получает префикс `__Host-` (`__Host-mts_csrf`): браузер
  не примет её с `Domain` и не даст подменить с поддомена. На HTTP имя прежнее,
  прежняя cookie читается при переходе, поэтому активные формы не ломаются.
- `Url::base()` использует хост запроса, только если он разрешён: совпадает с
  `APP_URL` или подходит под `common.allowed.hosts`. Иначе canonical, og:url,
  sitemap и RSS строятся от `APP_URL` — чужой Host в них не попадёт.
- В `docs/architecture.md` зафиксировано, что статические кэши `AuthService`,
  `Gate` и `SigningKey` не рассчитаны на асинхронный режим.

## v0.7.1 — 14 декабря 2026

- Сессия: cookie получает `Secure` на HTTPS, включён `session.use_strict_mode`
  (идентификатор, который сервер не выдавал, не принимается). Настройка вынесена
  в `App\Services\Security\SessionPolicy` и общая для сайта и мастера установки.
- Ошибки загрузки медиа и установки: пользователь видит понятный текст без путей
  и SQL, подробности пишутся в лог (с request id для медиа, `storage/logs/install.log`
  для мастера). `ImageProcessor` бросает `UploadException` для безопасных сообщений.
- Заголовки: `X-Powered-By` удаляется (а не подменяется), добавлены
  `Cross-Origin-Opener-Policy` и `Cross-Origin-Resource-Policy`; в документации —
  готовый конфиг Nginx закрывает `config/`, `storage/`, `vendor/`, `db/`, `tests/`, `bin/`
  и служебные расширения.
- Вход: если стоимость или алгоритм хеша устарели, пароль перехешируется
  при успешной проверке (`User::rehashPasswordIfNeeded`).
- Почта: значения заголовков (`From`, `Subject`) очищаются от CR/LF — имя
  отправителя из настроек больше не может добавить чужие поля. LIMIT и INTERVAL
  в запросах админки передаются параметрами, без склейки SQL.
- Тесты HTTP-уровня: матрица «роль × раздел админки» (403 для чужого раздела),
  редирект гостя на вход, отказ POST без CSRF, блокировка входа после десяти
  неудачных попыток, отказ SVG и превышения лимита при загрузке, полиглот
  «PNG + PHP» сохраняется как WebP без исполняемого кода.
- CSRF проверяется централизованно для всех не-GET запросов в
  `ControllerEvent::before` (исключение — `/webmention`); отказ: 403 JSON для AJAX
  и возврат на страницу для форм. Источник запроса сравнивается с `APP_URL`,
  а не с `Host`. Проверка HTTPS сведена в `SessionPolicy`, пустой
  `DefaultMiddleware` удалён.
- Уведомления о webmention и сообщениях из формы контакта приходят только ролям
  с правом на раздел (`webmention.moderate`, `message.manage`): модератор больше
  не получает ссылку, ведущую на 403. В обзоре ссылки на «Состояние системы»
  показываются только при наличии `system.manage`.
- Гигиена: `storage/installed.lock` создаётся только для чтения (`0444`);
  `Installer` переведён в `App\Services` и грузится по PSR-4, classmap оставлен
  только для `vendor/phphleb` (там классы вне PSR-4). Добавлен `php-cs-fixer`
  (PSR-12), `composer lint` и шаг проверки стиля в CI.
- Rate limit: фиксированные окна и атомарный инкремент
  (`INSERT ... ON DUPLICATE KEY UPDATE`) вместо чтения-записи с гонкой; IP клиента
  определяется с учётом `TRUSTED_PROXIES` (IP или CIDR, иначе `REMOTE_ADDR`).
- Восстановление из бэкапа: до выполнения дамп проверяется — запрещены операции
  с учётками, грантами, глобальными настройками, файлами и плагинами, а таблицы
  сверяются со списком текущей базы; дамп без `users`/`settings` отвергается.
- Плагины: версия API стала semver (`PluginManager::API_VERSION`), в манифесте
  появились `manifest` и `requires` (`api`, `app`) с проверкой совместимости
  при загрузке и установке; прежнее `api: 1` читается как `>=1.0 <2.0`.
  Несовместимый плагин виден в списке с ошибкой, но не исполняется.
  При установке пишутся контрольные суммы в `storage/plugin-lock.json`,
  проверка — `php console plugin-verify`.
- Настройки плагинов в админке («Настройки» → «Плагины»): доверенные ключи
  издателей и режим «только подписанные плагины»; отпечаток сверяется с ключом
  при сохранении.
- Подпись плагинов: `plugin.sig` с подписью списка хешей файлов (OpenSSL,
  SHA-256 + RSA). Доверенные ключи задаются в `plugins.trusted_keys`, режим
  «только подписанные» — `plugins.require_signature`. Команды
  `php console plugin-keygen` и `php console plugin-sign <slug>`.
- CSP для стилей: переменные темы вынесены в `/theme.css`, инлайновые `style=""`
  в шаблонах заменены классами (`utilities.css`), высоты столбцов обзора — классами;
  `style-src` переведён на `nonce`, который получают инлайн-стили плагинов и
  редактора (`config.style.nonce`). `'unsafe-inline'` в `style-src` остаётся только
  при `APP_DEBUG=true`.

## v0.7 — 14 декабря 2026

- Часовой пояс: пояс сессии MySQL выравнивается по `APP_TIMEZONE` при подключении
  (`DbTimeZone`), поэтому `NOW()` в запросах и `date()` в PHP согласованы. Дата
  публикации, не указанная в форме, берётся из базы. Исправляет записи, которые
  на сервере с MySQL в UTC три часа оставались невидимыми.

- Дополнительные поля профиля: конструктор в админке («Пользователи» → «Поля профиля»),
  значения в `user_meta`, публичные поля на странице автора; поля редактируются
  в кабинете и в админке. На странице показан список встроенных полей `users`
  (логин, email, «О себе», аватар, уведомления и др.), их ключи зарезервированы:
  создать дубль дополнительным полем нельзя.

## v0.6.9 — 14 декабря 2026

- Новая тема `minimal`: одноколоночная лента в духе shipachev.com — записи списком
  по годам, дата слева, без карточек. В шапке — логотип сайта, иначе аватар владельца.
- Рефакторинг: рендер EditorJS разбит на классы по типам блоков
  (`App\Services\EditorJs\Renderer\*`), санитайзер — на правила
  (`App\Services\EditorJs\Sanitizer\*`). Публичный API `EditorJsRenderer` и
  `EditorJsSanitizer` и хуки `editor.block.render` / `editor.block.data` сохранены.
- Рефакторинг: имена хуков вынесены в `App\Services\Hooks\Hooks` (константы
  с описанием аргументов); ядро и штатные плагины используют их вместо строк,
  строковый API сохранён для совместимости.
- Исправлено: `post.saved` из админки постов получал перевёрнутый флаг `$isNew`
  (теперь true при создании, false при обновлении — как в записях типов и docs).
- Рефакторинг: общий список полей и JOIN'ов для выборок записей вынесен в
  `App\Models\PostSelect` — используется `PostQuery` и `PostAdminQuery`.
- БД: добавлен `Db::transaction()` (откат при исключении, вложенный вызов
  присоединяется к внешней транзакции). Создание и правка записей (посты,
  страницы, типы) выполняются в одной транзакции.
- Рефакторинг: общий контекст формы записи (CSRF и соавторы) вынесен в
  `AdminHelpers::contentFormContext()` — используется формами постов, страниц
  и записей произвольных типов.
- Рефакторинг: разбор параметров списка (страница, поиск, статус, ограничение
  по автору) вынесен в `AdminHelpers::adminListParams()` — общий для постов и
  записей произвольных типов.
- Рефакторинг: валидация формы записей произвольных типов вынесена в
  `PostFormService::validateTypedData()` — одна реализация с постами и
  страницами; `TypeRecordsController` стал тоньше (убран дублирующий `validate()`).
- Безопасность: CSRF-проверка без поля токена отклоняется, если нет ни
  `Origin`, ни `Referer` (раньше такой POST принимался, полагаясь только на
  `SameSite=Lax`).
- Безопасность: webmention (SSRF) резолвит IPv4 и IPv6, проверяет публичность
  и «пиновает» IP через `CURLOPT_RESOLVE`, закрывая DNS rebinding (TOCTOU).
- Безопасность: кастомная роль с правом `user.manage` больше не может
  назначить или снять `admin` — это делает только администратор
  (`RoleRegistry::canAssignRole`); в формах роль `admin` видит только он.
- Безопасность: `ImageProcessor::deleteFiles()` проверяет реальный путь и
  удаляет только файлы внутри `public/uploads` (защита от path traversal).
- Безопасность: CSP вынесена в единый `App\Services\Security\Csp`
  (`public/index.php` и `ControllerEvent`), добавлены `object-src 'none'`
  и `worker-src 'self'`.
- Безопасность: `.env`/`installed.lock` в бэкап по умолчанию не входят, но
  есть опция включить их для переноса (`BackupService::create($keep, true)`,
  `php console backup [keep] 1`, галочка в «Состоянии»). Подсказка в админке
  и `docs` приведены в соответствие.
- Тема «Минимал»: в шапке приоритет у логотипа сайта, аватар владельца —
  запасной вариант; логотип больше не обрезается в круг.
- Безопасность: ссылки в письмах (сброс пароля, подтверждение email,
  уведомление об ответе на комментарий) строятся через `Url::absoluteFromApp()`
  — база всегда берётся из `APP_URL` и не зависит от Host запроса, поэтому
  Host-header injection больше не может увести токен сброса на чужой домен.
- Безопасность: добавлен `SECURITY.md` в корне репозитория (политика
  безопасности и процедура ответственного раскрытия уязвимостей, контакт
  `budo@narod.ru`); раздел «Сообщение об уязвимостях» в `docs/security.md`
  убран из TODO и ссылается на `SECURITY.md`.
- Поле «О себе»: при сохранении HTML-сущности раскодируются, в базе лежит
  обычный текст, а вывод идёт через экранирование шаблона (никакой XSS).
- Пользователи: админ может редактировать имя, email, роль и текст «О себе»
  (`/admin/users/{id}/edit`). Поле «О себе» добавлено в настройки профиля
  и выводится на публичной странице автора.
- Профиль: вкладка «Профиль» открыта по умолчанию; порядок вкладок и состояние
  «Аватара» не менялись.
- Логотипы категорий: минимальный размер 96×96 px, маленькие файлы
  отклоняются; в шапке категории логотип и текст выровнены в одну строку во всех
  темах, старые маленькие логотипы больше не растягиваются.
- Редактор: HTML-сущность `&nbsp;` при сохранении превращается в неразрывный
  пробел U+00A0; старые записи рендерятся без литерального `&nbsp;`, а `&amp;`
  больше не экранируется дважды.

## v0.6.8 — 13 декабря 2026

- Аналитика: выбор опубликованной страницы политики, предупреждение на дашборде
  и во вкладке «Аналитика», ссылка в подвале всех тем и заготовка страницы
  `/admin/pages/create?preset=privacy`. Счётчики не блокируются.
- Пользовательские роли: `RoleRegistry`, настройка `roles.custom`, `users.role`
  переведён в varchar, создание/редактирование/удаление ролей в админке и выбор
  такой роли пользователю. Базовые роли остаются в `config/capabilities.php`.
- Соавторы страниц и вопросов: общий блок выбора, синхронизация `post_authors`
  и права владельца для этих типов.
- Логотипы сайта и категорий выводятся в темах `default` и `habra`.
- У темы `notebook` появилось превью в админке; комментарии, реакции и форма
  комментария оформлены под тему, включая тёмную схему.
- Соавторы записей: таблица `post_authors` с внешними ключами на запись и
  пользователя, `PostAuthor::sync()`/`isCoAuthor()`,
  права `ContentAccess` учитывают участие, админ-списки и авторская страница
  ищут по автору или соавтору. В формах поста и универсального типа появился
  выбор соавторов, тема получает `co_authors`.
- Хуки форм аккаунта: `auth.register.fields`/`auth.register.errors` и
  `auth.register.saved` для регистрации, `auth.profile.fields`/`auth.profile.errors`
  и `auth.profile.saved` для профиля. Плагин добавляет поля, проверяет их до
  сохранения и пишет значения в `user_meta` без правки шаблонов.
- Универсальная админка для типов из конфига и плагинов: список, создание,
  редактирование, корзина и восстановление на `/admin/type/{type}`. Форма
  собирается из общих полей и `fields` типа, значения пишутся в `post_meta`.
  Встроенные `post`/`page`/`question` остаются на своих контроллерах; право
  и авторская фильтрация работают как у обычных записей.
- Аналитика: провайдеры `AnalyticsProvider`/`AnalyticsRegistry` (Метрика и GA4),
  вкладка «Аналитика» в настройках, внешний `analytics.js` без inline-кода.
  Домены счётчиков добавляются в CSP только при заполненном идентификаторе;
  включение и выключение не требует правки шаблонов. Плагин может
  зарегистрировать свой провайдер.
- Категории: загрузка и удаление логотипа в админке; картинка выводится
  в списке `/categories` и в шапке страницы категории. Новый столбец
  `taxonomies.logo_path` (миграция `20261213140000`).
- Оформление: загрузка логотипа сайта; при наличии картинки шапка темы
  `notebook` показывает её вместо текстового названия. Хранится в настройке
  `site.logo`.
- Новая тема `notebook` («Тетрадь») — одноколоночная тема для дневника:
  шапка с обложкой, поиском и меню, тёмная схема с переключателем, полные
  записи в ленте с «Читать далее», числовая пагинация. Главная теперь
  отдаёт `content_html` для записей ленты (нужен темам с полным текстом).
- Главная лента вынесена в провайдеры: интерфейс `FeedProvider`,
  реестр `FeedRegistry` и встроенный `LatestFeed`. Плагин регистрирует свою
  ленту и открывает её через `?sort=<id>`; ключ кэша учитывает `sort`.
  В теме `default` появился переключатель лент, если их больше одной.
- Включение и выключение плагина сбрасывает кэш страниц: плагин может менять
  главную, меню и шаблоны, старый HTML не должен пережить переключение.
- В профиль автора добавлены хуки `author.profile.before` и
  `author.profile.after`; они стоят в шаблонах `default` и `habra`, `journal`
  берёт шаблон из `default`.
- Фильтр `author.posts` для страницы автора: плагин возвращает свою выборку
  записей (другая сортировка или набор), пагинация и шаблон остаются ядровыми.
  Встроенная выборка — `Services\Content\AuthorPosts`; невалидный результат
  фильтра игнорируется.
- `AuthController` разделён по предметным областям: `Auth\LoginController`,
  `Auth\RegisterController`, `Auth\PasswordResetController`,
  `Account\ProfileController`, `Account\TwoFactorController`. Общая отправка
  писем о подтверждении email и смене адреса вынесена в
  `Services\Auth\AccountMailer`, проверка доступности 2FA — в
  `AuthService::totpAllowedFor()`. Адреса и поведение не менялись; мёртвые
  присваивания `$auth = $this->service();` убраны.
- Минимальное управление правами из админки: на странице «Пользователи» появился
  блок «Права ролей» с переключателями `content.create` и `content.edit` для
  `user`, `moderator` и `editor`. Значения хранятся в настройке
  `roles.capability_overrides`, конфиг остаётся базой, администратор всегда
  имеет все права. Сохранение пишется в аудит и сбрасывает кэш `Gate`.
- Проверка схемы из админки: «Состояние» → «Проверить обновление схемы»
  (`/admin/status/schema`). Сервис `SchemaStatus` сканирует `db/migrations`
  HLEB и сравнивает с таблицей `migrations`; неприменённые показывает списком,
  кнопка «Применить» запускает их через `Installer::migrate()` без консоли.
  Действие пишется в аудит, перед запуском напоминает про бэкап.
- Разбор строк страницы `COUNT(*) OVER ()` вынесен в
  `App\Services\Pagination\PageRows`; `PostQuery` и `PostAdminQuery` больше не
  повторяют его пять раз. Заодно total в корзине с фильтром по типу и автору
  считается с теми же условиями, что и выборка.

## v0.6.7 — 13 декабря 2026

- Права контента разделены: `content.create` — создать и вести свои записи,
  `content.edit` — управлять любыми. Проверка владения вынесена в
  `ContentAccess::canManage()`; правка, удаление, корзина, автосохранение,
  ревизии и экспорт закрыты правом на конкретную запись. Списки, счётчики и
  ближайшие публикации в админке фильтруются по автору, если права на чужие
  нет, включая сводку и график активности на дашборде. Модерация вопросов
  по-прежнему требует права типа.
- Контроллеры разложены по предметным областям: `BlogController` удалён,
  его методы переехали в `Content\PostController` (запись, страница, превью),
  `Content\ListingController` (категории, теги, автор, поиск, архив) и
  `Content\CommentController` (комментарии на странице). «Мои комментарии»
  вынесены из `AuthController` в `Account\CommentsController`; общие помощники
  кабинета — трейт `Concerns\AccountHelpers`. Маршруты и поведение не менялись.
- Тема объявляет свои возможности в `theme.json` (`supports`): акцент, шрифт,
  ширина, шапка, мастхед, приветствие, обложка, прогресс, сайдбар. Форма
  «Оформление» показывает только поддерживаемые поля, скрытые значения не
  затираются. Добавлена настройка `design.show_sidebar`; `habra` и `journal`
  учитывают её в лейауте, у `default` сайдбара нет.
- Кнопка «Сбросить оформление» (`/admin/themes/design/reset`) удаляет
  настройки `design.*` и возвращает значения по умолчанию.
- `docs/themes.md` — раздел «Возможности темы»; тест `tests/ThemeSupportsTest.php`.

## v0.6.6 — 12 декабря 2026

- Тип записи может объявить плагин: секция `types` в манифесте (файл или массив).
  `App\Services\Content\PluginTypes` читает включённые плагины, проверяет имена,
  адреса, шаблоны, права и поля, а `PostTypes` добавляет типы после встроенных.
  Переопределить `post`, `page` или `question` нельзя; повторы имён и адресов
  отклоняются с записью в `storage/logs/plugins.log` и выводом на странице плагинов.
- `App\Controllers\Content\TypeController` — готовые публичные страницы записи
  и списка для плагинного типа: шаблон, `{slug}`, поля из `post_meta`, хуки
  `post.content`/`post.title`, шорткоды. Плагину остаётся наследник с именем типа
  и два маршрута.
- Рендер полей типа вынесен в общий макрос `admin/parts/type-fields.twig`:
  `string`, `text`, `int`, `bool`, `select`, перевод подписей и подсказок,
  экранирование, префикс `id` для нескольких форм на странице. Форма ответа
  на вопрос переведена на него — своя разметка под каждое поле больше не нужна.
- Права типов: право берётся из `capability` в описании типа. `AdminMiddleware`
  закрывает `/admin/posts`, `/admin/pages`, `/admin/questions` правом своего типа;
  действия с записью проверяют право её типа (id другого типа не пройдёт),
  меню и быстрый доступ на дашборде тоже используют право типа. Тип без своего
  права остаётся на `content.edit`; неизвестное право плагинного типа
  откатывается к `content.edit` с записью в лог.
- `docs/plugins.md` — раздел «Типы записей» и пример формы на макросе;
  `docs/post-types.md` — типы из плагинов, рендер полей и права типов.
  Тесты `tests/PluginTypesTest.php`, `tests/TypeFieldsRenderTest.php`.

## v0.6.5 — 12 декабря 2026

- Карточка записи в темах `habra` и `journal` сведена к своему `blog/record.twig`:
  у каждой темы один шаблон обвязки, тип переопределяет блоки. Внешний вид
  сохранён, страницы всех типов рендерятся в обеих темах.
- Ключ кэша страниц учитывает активную тему: после переключения оформления
  старый HTML больше не отдаётся до истечения TTL.
- `tests/PostTypeContractTest.php` — контракт типа: ключи конфига, наличие
  шаблонов в базовой теме, поведение фиктивного типа. Раздел «Контракт типа»
  в `docs/post-types.md` описывает, что ядро гарантирует и что обязан дать тип.

- Карточка записи сведена к одному шаблону: `blog/record.twig` держит общую
  обвязку (заголовок, метаданные, контент, хуки `post.content.before/after`),
  а тип переопределяет только блоки. Страница и вопрос переведены на него;
  темы `habra` и `journal` не тронуты — у них свои карточки.

- Поля типа описываются в конфиге (`fields` в `config/post_types.php`), а значения
  хранятся в `post_meta` под теми же ключами. `TypeFields` читает, приводит типы
  (`string`, `text`, `int`, `bool`, `select`) и сохраняет; форма в админке
  строится по описанию, а не по разметке шаблона. Ответ на вопрос переведён на
  этот механизм: новый тип получает поля без собственного кода.

- Админ-списки приведены к одному запросу: `PostAdminQuery::adminPage()` и
  `adminCounts()` принимают тип. Страницы и вопросы больше не пишут свой SQL
  с фильтрами — используется общий, добавлен статус `pending` и тип `deleted`.
  Дубли `PostAdminQuery::pages()` и ручной запрос вопросов удалены.

- Поиск записи по адресу сведён к одному резолверу: `/slug` перебирает типы
  из реестра по приоритету (`post`, затем `page`), а не пытается «сначала пост,
  если нет — страница». `findPageBySlug()` удалён как дубль `findPublishedByType()`,
  шаблон страницы берётся из реестра (`PostTypes::template()`).

- Права контента приведены к одному имени: `content.edit` вместо `post.edit`,
  `page.manage` и `question.manage`. Одно право на создание, правку и публикацию
  любого типа; разделы `/admin/posts`, `/admin/pages`, `/admin/questions` и меню
  проверяют его же. Новый тип контента больше не требует новых прав и строк в
  `capabilities.php`.

- Типы записей стали данными: `config/post_types.php` описывает `post`, `page` и `question`
  (адрес, шаблоны, участие в ленте/поиске/sitemap, комментарии, право), а ядро спрашивает
  `App\Services\Content\PostTypes` вместо ветвлений по `type`. Лента и поиск собираются
  по флагам типа, sitemap умеет адреса с префиксом.
- Новый тип «Вопросы читателей»: форма `/questions/ask` для гостя и пользователя, очередь
  на проверку в `/admin/questions`, ответ автора, публикация. Видимость включается в
  настройках («Вопросы»): принимать вопросы и показывать их на сайте. Вопросы хранятся
  в `posts` с `type = 'question'`, поля — в `post_meta`.
- Право `question.manage` у `editor` и `admin`; раздел `/admin/questions` закрыт
  `AdminMiddleware`, в меню есть счётчик ожидающих.
- Ссылки на записи в шаблонах строятся по `post.url` — иначе вопрос из поиска вёл бы
  на `/{slug}` вместо `/questions/{slug}`.
- `docs/post-types.md`: описание реестра типов и как добавить свой.

- Плагин может занять свой префикс маршрутов: `"routes": {"file": "routes.php", "prefix": "/series"}`.
  Адреса выглядят частью сайта, а не техническим `/plugin/{slug}`. Префикс проверяется
  (`/admin` запрещён — для админки есть `"admin": true`), по умолчанию всё как раньше.
- Права плагинов: секция `capability` в манифесте (по умолчанию `plugin.manage`). Страница
  настроек плагина и его пункты `admin_menu` закрыты этим правом — редактор без
  `settings.manage` не откроет плагин, который управляет настройками сайта. Неизвестное
  имя права отклоняется с записью в лог плагинов.
- Префикс маршрутов не может совпасть с адресами ядра (`/category`, `/search`, `/archive`
  и остальные из `PluginManager::RESERVED_PREFIXES`) и не может быть занят другим плагином:
  второй плагин не загрузится, в логе будет записано, кто занял адрес.
- Рабочий пример вместо демонстрационного: плагин «Серия статей» (`plugins/series`).
  Поля серии в форме записи, хранение в `post_meta`, блок «часть N из M» с навигацией,
  шорткод `[series]`, страница `/series/{slug}` и настройки подписи блока.
- Для плагинов и подборок: `PostMeta::findIds()` — id записей по значению метаданных,
  `PostQuery::publishedByIds()` — опубликованные записи по списку id с сохранением порядка.
- `docs/plugins.md`: исправлено имя шаблона в примере (`render('@plugin-x/file')` без `.twig`,
  иначе получалось `file.twig.twig`), описаны свой префикс маршрутов и готовый пример.

- Исправлено падение `/admin/settings`: в `Settings::DEFAULTS` не было ключей
  `captcha.on_questions`, `questions.enabled` и `questions.public`, из-за чего шаблон получал
  неполный набор значений (500 на чистой установке). Вкладка «Вопросы» добавлена в список
  допустимых вкладок шаблона — раньше `?tab=questions` молча открывал «Сайт».

## v0.6.4 — 12 декабря 2026

- Шаблоны плагина переехали в папку `templates/`: namespace `@plugin-{slug}` указывает
  на неё, поэтому `@plugin-portfolio/album.twig` остался коротким, а `plugin.php` больше
  не соседствует с разметкой. У плагинов без этой папки namespace по-прежнему указывает
  на корень. `settings.template` пишется от корня шаблонов (`settings.twig`), лишний
  префикс `templates/` срезается.
- Плагины получили события жизненного цикла: `user.registered`/`user.login`/`user.logout`,
  `comment.status_changed`/`comment.deleted`, `media.deleted`, `term.saved`/`term.deleted`,
  `settings.saved`, `post.deleted`. Раньше плагин не узнавал об удалении медиа или термина
  и не мог почистить свои данные.
- Пункт в меню админки: секция `admin_menu` в `plugin.json` (`label`, `url`, `icon`) и хук
  `admin.nav.end` для собственной разметки. Адрес обязан быть внутренним — `//host` и
  `javascript:` отбрасываются. Пункты показываются блоком «Плагины» у активных плагинов.
- Таблица `post_meta` (`Migration_20261211120000_create_post_meta`), модель `App\Models\PostMeta`
  и Twig-функция `post_meta(post.id, 'ключ', default)` — плагину есть где хранить свои данные
  о записи без правки `posts`. В ленте они приходят в `post.meta`, ответ EditorJS-блока — через
  точку `admin.post_edit.box` в форме записи.
- Рабочие шорткоды: `[name key=value]` раскрывается через фильтр `shortcode.{name}`
  (`App\Services\Content\Shortcodes`). Только зарегистрированные имена — `arr[0]` в статье
  остаётся текстом; лимит 100 шорткодов за показ.
- Фильтры `post.excerpt` (анонс для карточки и API) и `seo.description` (`meta description`
  записей, страниц, категорий, тегов, архива, автора, поиска и служебных страниц).
- Настройка цвета категории: поле `taxonomies.color` хранит ключ палитры
  (`slate`, `green`, `blue`, `amber`, `red`, `violet`, `teal`, `pink`), а сами оттенки
  задаёт тема — в CSS есть отдельный набор для тёмной. В админ-форме термина выбор
  сделан цветными плашками; невалидное значение молча становится «по умолчанию».
- Плагины могут добавлять свои блоки в контент записи: фильтр `editor.block.data`
  пропускает и очищает незнакомый тип при сохранении (`EditorJsSanitizer`), фильтр
  `editor.block.render` отдаёт его HTML на сайте (`EditorJsRenderer`), а в админском
  редакторе `window.MyBlogEditorTools` добавляет инструмент EditorJS. Раньше блок
  неизвестного типа молча отбрасывался при сохранении, и рендерить было нечего.
- `docs/plugins.md` дополнен разделами «Блоки редактора», «Шорткоды в тексте»,
  «Шаблоны» (`@plugin-{slug}`, `extends 'layout.twig'`, публичные маршруты),
  «Медиа-пикер» (`window.MediaPicker.open`, партиал, эндпоинты) и «Метаданные записи».
- Галерея в тексте открывается лайтбоксом: `gallery-lightbox.js` показывает снимок
  поверх страницы, стрелки листают кадры одной галереи, Esc и клик по фону закрывают.
  Скрипт без внешних библиотек, подключён в темах `default` и `habra`.
- Сохранение и удаление термина теперь сбрасывают кэш страниц, где видно название
  категории: главная, `/categories`, сама категория (и старый адрес, если слаг менялся).
  Раньше правка термина не появлялась на сайте до истечения TTL в 10 минут.
- Кэш страниц больше не обнуляется целиком при переполнении: вытесняются самые старые
  записи (20% при достижении 300 файлов), и только для них чистится индекс. Плюс
  кэшируются лишь адреса без query или с `page`/`q` — `?utm_source=`, `?preview=` и
  произвольный мусор от обходчиков не создают новых записей; порядок параметров и пустые
  значения дают тот же ключ. Раньше один краулер с query-строками мог выбить кэш всем.
- Сообщения об ошибках полей в формах входа и регистрации теперь видны: `backWithError()`
  дублирует текст в общий флеш `form`, который читают шаблоны. Раньше ник, адрес и пароль
  флешились под именами полей, а страница показывала только `form` — посетитель видел
  ту же форму без объяснений.
- Анонс в ленте показывает разметку редактора, оставаясь безопасным: `App\Services\Content\InlineHtml`
  пропускает только `b`, `strong`, `i`, `em`, `u`, `s`, `code`, `br`, выбрасывает атрибуты, ссылки
  и посторонние теги, а обрезка считает видимый текст и закрывает открытые теги на границе.
  В `card_excerpt_html` уходит HTML для карточек, а чистый `card_excerpt` остался для description,
  API и списков похожих записей. До этого в карточке было видно «&lt;b&gt;EMOM&lt;/b&gt;».
- Поисковый индекс очищен от inline-разметки: `PostContent::cleanText()` снимает теги редактора,
  `<br>` превращает в пробел, сущности раскодирует.
- Письмо о новом комментарии не приходит автору этого комментария: `notifyAdmin()` пропускает
  случай, когда адрес или учётная запись совпадает с получателем уведомлений. Ответы на свой
  комментарий и раньше не порождали письма, но при галке «уведомлять о комментариях» автор
  получал письмо о каждом своём комментарии под собственной записью.
- Переводы в контроллерах идут через один трейт `App\Controllers\Concerns\Translates`:
  убраны семь одинаковых приватных `t()` и копия в `AdminHelpers`. Импорт `TranslatorService`
  остался только в `HomeController`, где он нужен для языковой куки.
- Разгрузка `AuthController` продолжена: профиль и смена пароля разбираются в
  `AccountRequest` и `PasswordChangeRequest` (ник и адрес с обрезкой, флаги уведомлений,
  текущий пароль, политика для нового и совпадение с подтверждением). Проверка текущего
  пароля и занятости адреса осталась в контроллере — там база и троттлинг. Из четырёх
  действий ушло около 120 строк разбора и проверок, тексты ошибок и порядок шагов прежние.
- Начало разгрузки `AuthController`: формы входа и регистрации разбираются в
  `App\Services\Auth\Requests\LoginRequest` и `RegisterRequest` (обрезка адреса и ника,
  пароль без изменений, флаг «запомнить», токен капчи, проверки формата и готовый текст
  ошибки). Контроллер оставил себе CSRF, капчу, троттлинг, `PasswordPolicy`, проверку
  занятости адреса, сервис и редиректы — поведение и тексты ошибок прежние.
- Номера страниц и `limit` собираются в одном месте: `App\Services\Pagination\Paginator`
  (`lastPageFor`, `forTotal`, `load`, `clampLimit`). `last_page` больше не считается
  выражением в каждом контроллере, а «страница за пределами списка» — не пустая выдача:
  главная, категории, теги, поиск и автор показывают последнюю существующую страницу,
  как раньше умел только автор. `limit` из запроса приводится к границам до SQL — в
  комментариях, подсказках тегов, похожих записях и API.
- Ключ подписи `SigningKey` пишется атомарно (временный файл → `rename`, права `0600`) и
  больше не молчит при отказе: нечитаемый, обрезанный или несохраняемый ключ пишется в
  `error_log` и `storage/logs/app.log`, а страница «Состояние» показывает ошибку с
  подсказкой «задайте APP_KEY или выдайте права на `storage/keys`». Раньше при
  недоступном каталоге ключ молча генерировался заново на каждом запросе, и CSRF-формы
  с «запомнить меня» ломались без единого сообщения.

## v0.6.3 — 11 декабря 2026

- `php console migrate` перед применением неприменённых миграций делает резервную копию
  (без подчистки старых). Если копия не создалась, миграции не запускаются; отключается
  флагом `php console migrate 0`.
- Импорт своего экспорта: `php console import <файл>` и карточка «Импорт своего экспорта»
  на `/admin/import` (ZIP с `export.json` или сам JSON). Переносятся записи, страницы,
  категории и теги со связями, комментарии с ветками, пользователи, медиа и меню.
  Пароли и настройки не переносятся, пользователи создаются с недоступным паролем;
  изображения — только при наличии файлов в `public/uploads`. Всё идёт в транзакции,
  при ошибке изменения откатываются.

- Главная страница админки — обзор (`/admin`): счётчики записей, комментариев, пользователей, медиа,
  сообщений и упоминаний; график активности за 14 дней; ближайшие публикации; последние комментарии
  и записи; блок состояния (версия, схема, бэкап, обслуживание). Виджеты показываются по правам роли.
  Список записей переехал на `/admin/posts`.
- Левое меню разбито на группы — обзор, контент, обсуждение, люди, внешний вид, система; пункты
  «Темы» и «Проверка контента» получили понятные названия.
- `App\Services\Admin\Dashboard` собирает все числа страницы; шкала графика общая для публикаций
  и комментариев, чтобы высота столбцов не врала о соотношении.
- Блок «Состояние системы» на обзоре ведёт на `/admin/status`: плашка с ошибками и предупреждениями
  стала ссылкой «Подробнее», в заголовке карточки — «Состояние». Текст теперь начинается с
  «Проверки готовности», чтобы было понятно, откуда числа.
- Ссылки на «Подписку» (`/subscribe`) и «Связаться» (`/contact`) добавлены в подвал тем Habra и
  Journal — раньше они были только в теме по умолчанию, и до формы обратной связи из этих тем
  нельзя было дойти.
- Habra, лента: дата убрана из-под заголовка и вместе с автором, числом комментариев и
  реакциями собрана в подвал карточки — рамка и ячейки на flex, без таблиц. Формат даты —
  «5 декабря 2026, 20:26», число комментариев склоняется через `post.comments`.
- Проверки CSRF больше не оставляют выполнение «висящим»: после `Redirect::to()` в 29 методах
  добавлен явный `return`, а в трёх, возвращающих массив, — `throw` (как в `backWithError`).
  Раньше обрыв происходил только потому, что `Script::standardExit()` делает `exit`, и
  разрушительные ветки (удаление медиа и плагинов, смена темы, удаление терминов) выглядели так,
  будто продолжаются после неудачной проверки. Поведение не изменилось, читаемость — да.
- Документация: `docs/security.md` — модель доверия, таблица механизмов защиты, сознательные
  компромиссы (CSRF-кука без HttpOnly, SVG без sandbox, `install.php`, `allowed.hosts`) и
  отдельный раздел про CSP: директивы, две точки установки и три послабления в политике; ссылка
  добавлена в оба README, в разделе «Безопасность» и в перечне документов.
- `ImageProcessor` вычисляет публичную папку в одном месте: приватный `publicDir()`
  используют и конструктор, и статические `variantPath()`, `variantSize()`, `srcset()`,
  `deleteFiles()` — раньше там лежали четыре копии одного выражения.
- Капча для формы обратной связи: новая настройка `captcha.on_contact` (только гости) и виджет
  на `/contact` во всех темах с формой. Проверка идёт вместе с антиспамом: ловушка, время
  заполнения и лимит сообщений остаются.
- Ошибки контактной формы передаются в адресе (`/contact?error=captcha`), а не через flash:
  страница кэшируется для гостей, и сообщение из сессии не показывалось. Общий код ответа
  переводится в текст в `ContactController::errorMessage()`.
- CSP ставится напрямую через `header()`: для страниц из кэша `serveCached()` завершает запрос
  через `exit`, отложенные заголовки `Response` не доходили, и домены капчи (Google/Яндекс)
  отсутствовали в `script-src` — виджет блокировался браузером.
- `AuthService::check()` проверяет не только id в сессии, но и саму запись: если аккаунт удалили
  или заблокировали при живой сессии, страница больше не падает на `user = null` (500 в шапке
  сайта), а показывает гостя.
- Установка плагина из ZIP в `/admin/plugins`: архив с папкой плагина и `plugin.json` внутри.
  Проверяются лимиты размера и числа файлов, пути на выход за папку, слаг и версия API;
  существующий плагин не перезаписывается, кэш найденных плагинов сбрасывается.
- Удаление плагина с диска из админки: кнопка у выключенного плагина, подтверждение,
  удаление файлов и настроек `plugin.{slug}.*`. Активный плагин удалить нельзя — сначала
  его нужно выключить, иначе файлы исчезают из-под работающего кода.
- `App\Services\Filesystem\DirectoryMove` — перенос распакованного каталога: на Windows `rename()`
  сразу после распаковки ZIP падает с «Отказано в доступе», поэтому сбрасывается stat-кэш, а при
  неудаче каталог копируется. Используется установщиками плагинов и тем (у тем была та же ошибка).

- Версия движка в файле `VERSION` и строка «Версия» на странице «Состояние»: ядро,
  схема базы (последняя миграция) и PHP. Видно, догнал ли `console migrate` файлы
  после обновления.
- Восстановление из бэкапа: `php console restore [файл] [env] [uploads]` и кнопка у копии
  в админке. Перед восстановлением автоматически делается страховочная копия, при ошибке
  дампа она применяется обратно; `.env` по умолчанию не перезаписывается, `uploads`
  распаковываются поверх.
- Разбор дампа на запросы учитывает кавычки и комментарии: точка с запятой внутри текста
  поста больше не рвёт INSERT.
- Экспорт контента: `php console export` и кнопка «Экспорт контента» — ZIP с `export.json`
  (записи, страницы, таксономии, комментарии, пользователи, медиа, меню, настройки) и
  Markdown каждой записи. Пароли, TOTP, ключи подтверждения почты, токены и секреты
  сервисов в архив не попадают.
- Одиночный экспорт поста в Markdown вынесен в `App\Services\Export\PostMarkdown` —
  тот же формат у полного экспорта.
- Исправлен корень проекта в `SystemController`: список и скачивание бэкапов, а также
  создание копии из админки смотрели в `app/storage/backups` вместо `storage/backups`.

## v0.6.2 — 11 декабря 2026

- Точечная инвалидация страничного кэша: `PageCache::forget()` удаляет только затронутые
  страницы по префиксу пути (индекс путь → ключ рядом с файлами кэша). Комментарий сбрасывает
  страницу поста, главную, архив и страницы его категорий и тегов; реакция — пост и списки;
  полная очистка осталась для админки и случаев «неизвестно, что изменилось».
- Правила инвалидации вынесены в `App\Services\Cache\CacheInvalidator` (чистые функции,
  без побочных эффектов) — покрыты тестами.
- `Taxonomy::forPostAllTypes()` возвращает `slug` термина: без него кэш страниц категорий
  и тегов не сбрасывался.
- Ссылки уведомлений ведут через `GET /notifications/open/{id}`: уведомление помечается
  прочитанным при переходе, адрес перехода проверяется (только локальный путь).
- «Запомнить меня» действительно работает: раньше долгой оставалась только cookie, а серверная
  сессия умирала через `session.gc_maxlifetime` (24 минуты простоя), и пользователя выбрасывало
  на форму входа. Теперь вход с галочкой ставит `mts_remember` и поднимает время жизни сессии
  до 30 дней на каждом запросе; выход снимает и флаг, и долгую cookie.
- Права ролей: корень `/admin` больше не требует прав на настройки — редактор попадает в панель,
  модератор уводится в комментарии; прямой заход в чужой раздел по-прежнему 403.
- Роль `editor` можно назначить: значение добавлено в `users.role`
  (`Migration_20261210200000_add_editor_role`). До этого MySQL отклонял `UPDATE`.
- `Gate` проверяет активность аккаунта и при готовом массиве пользователя: заблокированный
  редактор больше не сохраняет доступ.
- Пагинация за пределами выдачи отдаёт настоящий `total` (`COUNT(*) OVER ()` нечего вернуть
  на пустой странице): касается ленты, архива, поиска, категорий, админки и `/api/posts`.
- Админка пользователей считает посты и совпадения по IP только для текущей страницы,
  а не агрегатами по всей таблице.
- `/api/*` ограничивает номер страницы, отдаёт `X-Robots-Tag: noindex`; у несуществующего
  поста — 404.
- `strict_variables` включён и в production: опечатка в имени переменной шаблона больше
  не выводит пустое место в закэшированную страницу. Исправлена такая ошибка в
  `auth/parts/password-field.twig` (страница `/account` отдавала 500 при `APP_DEBUG=true`).
- CI: исправлено имя шага PHPStan, добавлен `composer audit --no-dev`, `bin/lang-scan.php`
  попал в репозиторий (без него проверка падала).
- Тесты: `GateTest`, `RememberMeTest`, границы пагинации в `ApiTest`; `NovaThemeTest`
  пропускается, если тема не установлена.

## v0.6.1 — SEO листингов и разметка

Релиз целиком про поисковую выдачу: убраны дубли описаний, добавлены SEO-поля терминов и страниц,
размечены страницы-списки, тонкие страницы закрыты от индекса.

- `App\Services\Seo\ListingSeo`: title и meta description для категорий, тегов, архива, списка
  категорий и страниц автора. Приоритет: SEO-описание → описание термина → шаблон с количеством;
  обрезка до 160 символов, «страница N» для пагинации. Общее `seo.description_default` больше
  не используется на листингах и служебных страницах.
- Поля «SEO-заголовок» и «SEO-описание» у категорий и тегов (`taxonomies.seo_title`,
  `taxonomies.seo_description`, миграция `Migration_20261210190000_add_taxonomy_seo`),
  а также у статических страниц в `/admin/pages`.
- JSON-LD: `CollectionPage` + `ItemList` + `BreadcrumbList` для листингов
  (`App\Services\Seo\ListingSchema`), `ProfilePage` + `Person` для страниц автора;
  у постов схема `BlogPosting` не изменилась.
- Индексация: `noindex, follow` для пустых категорий, тонких тегов (порог — настройка
  «Минимум записей для индексации тега», по умолчанию 3), авторов без публикаций и материалов
  со снятой галочкой «в sitemap»; такие адреса исключены из `sitemap.xml`.
- `sitemap.xml`: `lastmod` у главной, архива, категорий и тегов — двумя агрегатными запросами.
- Своё описание у `/contact` и `/subscribe`.

## v0.6 — размешен

### Федерация и IndieWeb

- Webmention: эндпоинт приёма `POST /webmention` с проверкой достоверности источника,
  троттлингом и пре-модерацией. Входящие попадают в админку («Упоминания»), одобренные —
  в блок «Обсуждение в вебе» под публикацией.
- Исходящие Webmention: при публикации поста сканируются внешние ссылки, для каждой
  обнаруживается эндпоинт и ставится задача в очередь `webmentions_outbox`; очередь
  разбирает обслуживание (крон).
- Fediverse / Mastodon: настройка «Ссылка на профиль (rel=me)» во вкладке Webmention;
  при заполнении выводится `rel="me"` в `head` и подвале всех тем — для верификации
  профиля и моста Bridgy.
- JSON Feed 1.1 (`/feed.json`) и RSS конкретной категории (`/category/{slug}/feed`)
  с авто-обнаружением в `head`; RSS-генератор общего `/feed` вынесен в общий метод.
- Хуки в публичных шаблонах: `post.content.before`, `post.content.after`, `post.card.after` —
  плагин может встраивать блок внутрь статьи и в ленту; каталог дополнен в `docs/plugins.md`.
- Таблицы `webmentions` и `webmentions_outbox` (миграция `Migration_20261209120000_create_webmentions`).

### Безопасность (2FA)

- Двухфакторная аутентификация TOTP (RFC 6238) на встроенном PHP, без внешних пакетов.
  Секрет шифруется ключом сайта, recovery-коды хранятся хешами.
- Политика в настройках («Вход и безопасность»): «требовать 2FA» и «разрешить включение»
  по ролям. По умолчанию админу показывается напоминание; обязательность включается в настройках.
- Двухшаговый вход (пароль, затем TOTP- или recovery-код), лимит попыток ввода кода,
  одноразовые recovery-коды с перевыпуском.
- Включение 2FA в личном кабинете: секрет, recovery-коды и подтверждение кодом.
- Колонки `users.totp_enabled/totp_secret/totp_recovery` (миграция `Migration_20261209130000_add_totp`).

### Уведомления на сайте

- Колокольчик в шапке со счётчиком непрочитанных и выпадающим списком последних событий;
  страница `/notifications` с историей, пагинацией, отметкой «прочитано» по одному
  и «прочитать все».
- События: ответ на ваш комментарий, комментарий к вашей статье, одобрение комментария,
  упоминание (webmention); для админов и модераторов — агрегированная очередь модерации;
  для админов — сбои резервного копирования и обслуживания.
- Настройка в профиле «уведомлять о комментариях к моим статьям и упоминаниях»;
  ответы на свои комментарии приходят всегда. Старые записи чистятся обслуживанием.
- Таблица `notifications` (`Migration_20261210160000_create_notifications`),
  колонка `users.notify_activity` (`Migration_20261210170000_add_notify_activity`).

### Личный кабинет

- Общий каркас `auth/account-layout.twig` с вкладками «Настройки · Комментарии ·
  Уведомления · Профиль»; страница настройки 2FA перенесена в тот же каркас.
- «Настройки» разбиты на секции: аватар, профиль, безопасность (пароль и 2FA),
  профиль автора, аккаунт.

### Обслуживание без cron

- Тяжёлая часть (бэкап, исходящие webmention) больше не выполняется в запросе
  до отдачи страницы: запуск после ответа (`fastcgi_finish_request`), лёгкая чистка
  не чаще раза в час, тяжёлая — раза в сутки, с бюджетом времени на очередь.
- Аренда задач `webmentions_outbox.locked_at` (10 минут) — упавший процесс не блокирует
  задачу навсегда; старые задачи очереди чистятся.
- Кнопка «Запустить обслуживание сейчас» на странице «Состояние» с отчётом.
- Проверки в «Состоянии»: «обслуживание не выполнялось N дней», застрявшие задачи очереди.

### Обратная связь и подписка

- Страница `/contact`: имя, email, тема и сообщение. Антиспам — ловушка `website`,
  минимальное время заполнения и стоп-слова из настроек «Антиспам», плюс лимит
  три сообщения с одного IP в час. Спам не сохраняется, но отправитель видит «отправлено».
- Раздел админки «Сообщения» (`/admin/messages`): счётчик новых, отметка «прочитано»,
  «отметить все» и удаление. Админам и модераторам приходит уведомление на сайте;
  письма не отправляются. Таблица `contact_messages`
  (`Migration_20261210180000_create_contact_messages`), чистка записей старше года в обслуживании.
- Страница `/subscribe` со ссылками на RSS, JSON Feed и ленты категорий — подписка без писем
  и без регистрации; ссылки на ленты в подвале.

### SEO листингов

- Категории, теги, архив и список категорий больше не берут общее `seo.description_default`:
  описание собирается из поля `description` термина, иначе из названия и количества записей
  (`App\Services\Seo\ListingSeo`).
- Описание ограничено 160 символами по границе слова; страницы пагинации получают
  «, страница N» в title и «Страница N.» в описании — дублей в выдаче больше нет.
- У категорий и тегов появились поля «SEO-заголовок» и «SEO-описание» в админке
  (`taxonomies.seo_title`, `taxonomies.seo_description`, миграция
  `Migration_20261210190000_add_taxonomy_seo`). Приоритет: seo-поля → обычное описание
  термина → шаблон с количеством записей.
- JSON-LD для листингов (`App\Services\Seo\ListingSchema`): `CollectionPage` с вложенным
  `ItemList` записей и `BreadcrumbList` на страницах категории, тега, архива, месяца архива
  и списка категорий. Заголовок и описание в разметке берутся из того же `ListingSeo`,
  что и meta-теги; у постов схема `BlogPosting` не изменилась.
- Тонкие листинги: пустые категории и теги с числом записей меньше «Минимума записей для
  индексации тега» (настройка SEO, по умолчанию 3) отдаются с `noindex, follow` и не попадают
  в `sitemap.xml`; значение 0 индексирует все теги.
- `sitemap.xml`: `lastmod` теперь и у главной, архива, категорий и тегов (дата последней
  записи термина), запросы к базе — два агрегата вместо запроса на каждый термин.
- Своё описание у `/contact` и `/subscribe` вместо общего `seo.description_default`.
- Галочка «в sitemap» у записи теперь работает в обе стороны: без неё пост не попадает
  в `sitemap.xml` и отдаётся с `noindex, follow`.
- Страницы автора (`/author/{username}`): своё описание из имени и числа записей
  (`ListingSeo::author`), `noindex` для автора без публикаций, разметка `ProfilePage`
  с `Person`, `ItemList` записей и `BreadcrumbList`. Метод `ListingSchema::author`.
- Статические страницы получили SEO-поля в админке (`/admin/pages`): свой title и
  meta description; снятая галочка «в sitemap» у страницы тоже даёт `noindex, follow`.
- Похожие записи: общая категория весит больше общего тега, а если совпадений меньше трёх,
  список добирается свежими публикациями.

### Качество кода

- PHPStan level 8 без исключений: обобщённые типы массивов размечены в моделях и сервисах
  (75 аннотаций), `missingType.iterableValue` из конфига убран.
- Тесты уведомлений: агрегация ролевых событий в одну строку со счётчиком и очистка
  старых записей при обслуживании.
- Все обращения к базе — через `App\Models\Db` (гарантированный `PDOStatement`),
  устранены SSRF/TLS в webmention, XSS в рендере изображений EditorJS,
  добавлены проверки дат, `json_encode`, GD-цветов и union-типов.
## v0.5 — выпущено

### Установка

- Каталог `vendor/` не хранится в репозитории: зависимости ставятся через
  `composer install --no-dev --optimize-autoloader`, после чего открывается мастер `/install.php`.
  В README обоих языков шаги установки переписаны под этот порядок.
- Схема ставится и на MariaDB: там FULLTEXT-индекс `search_text` создаётся
  без парсера `ngram` (MariaDB его не поддерживает), поиск работает по словам.
  На MySQL остаётся `ngram`, как раньше.
- Имя базы в мастере может содержать дефис (`w1a-ru`), проверка длины — до 64 символов.

### Публикация

- Блок «Запланировано на неделю» на дашборде: ближайшие отложенные записи с датой и ссылкой.
- После сохранения отложенной записи показывается сообщение с датой выхода.
- Страницы (`type = page`) поддерживают дату публикации: поле в форме, скрытие до срока.
- Удаление постов только мягкое: кнопка «Удалить навсегда» и маршрут `POST /admin/trash/{id}/delete`
  убраны, `Post::forceDelete()` удалён. Восстановить запись можно со вкладки «Удалённые».
- Отдельная страница корзины убрана: пункт меню «Корзина» и `/admin/trash` больше нет,
  удалённые посты живут во вкладке «Удалённые (N)» на странице постов — как у комментариев.
  Вкладка показывает дату удаления и кнопку «Восстановить»; маршрут восстановления —
  `POST /admin/posts/{id}/restore`.
- Закрепление записи: галочка «Закрепить запись» в карточке публикации. Закреплённые
  идут первыми в ленте, рубриках, тегах и архиве, внутри группы — обычная сортировка
  по дате; у заголовка метка «Закреплено», в списке админки — бейдж.
  Поле `posts.is_pinned`, миграция `Migration_20261208170000_add_post_pinned`.

### Реакции

- Реакции включаются отдельно для постов и комментариев; по умолчанию выключены.
- В настройках у постов и комментариев свой режим: «Выключено», «Лайки» или «Реакции»
  (`reactions.posts_mode`, `reactions.comments_mode`). Отдельных галочек включения больше нет.
  Старые ключи `reactions.posts` / `reactions.comments` / `reactions.mode` продолжают читаться
  и записываются при сохранении, поэтому ранее настроенные сайты ничего не теряют.
- Два режима: «лайки» (одна кнопка) и «реакции» (выбор эмодзи из разрешённых видов).
  Переключение сохраняет ранее поставленные реакции, данные не мигрируют.
- У посетителя одна реакция на запись или комментарий: повторное нажатие снимает,
  другой вид заменяет предыдущий. Гостям реакции можно разрешить или запретить.
- Кнопки работают без перезагрузки, счётчики обновляются через POST `/reactions/toggle`;
  реакции ставятся только к опубликованным постам и одобренным комментариям.
- При удалении поста или комментария реакции очищаются. Таблица `reactions`,
  миграция `Migration_20261208160000_create_reactions`.

### Комментарии

- У записи можно закрыть комментарии: старые остаются видимыми, форма скрыта, вместо неё
  плашка «Обсуждение закрыто»; галочка — в карточке публикации, бейдж — в списке постов.
- Глобальное отключение комментариев теперь проверяется на сервере: прямой POST не создаёт запись.
- Удаление комментария стало мягким: строка остаётся с `comments.deleted_at`, из выдачи
  и счётчиков скрывается, ответы других авторов сохраняются и становятся корневыми.
  Модератор физически ничего не стирает; миграция `Migration_20261209100000_add_comment_deleted_at`.
- У комментариев появилась вкладка «Удалённые» (только для администратора): видно, кто
  и когда удалил, текст сохранён, кнопка «Восстановить» возвращает комментарий
  на место с прежним статусом. Действие пишется в аудит (`comment.restore`).
- Премодерация касается только гостей: комментарии авторизованных (включая администратора)
  публикуются сразу. Подсказка настройки уточнена.
- Автор может править и удалять свой комментарий в течение 15 минут после публикации,
  модератор и администратор — любые комментарии в любое время. Кнопки появляются прямо
  под комментарием на странице записи: «Изменить» открывает форму, «Удалить» спрашивает
  подтверждение. Гость по-прежнему не правит и не удаляет.
- Права считает `App\Services\Comments\CommentPolicy` на сервере, тема только показывает
  кнопки: прямой POST мимо кнопок получает отказ. Удалённый комментарий не правится,
  автору не дают удалить комментарий, на который уже ответили (модератору — можно).
- Правка автором не меняет статус модерации; факт правки виден по отметке «изменено»
  (`comments.edited_at`, миграция `Migration_20261209110000_add_comment_edited_at`).
- Подсказка «Комментировать могут только зарегистрированные» снова показывает ссылки
  «Войти» и «зарегистрироваться»: из переводов убран HTML, ссылки собираются в шаблоне
  из ключей `nav.login`, `nav.register` и `common.or`.
- Адреса действий: `POST /comment/{id}/edit` и `POST /comment/{id}/delete` (CSRF,
  аудит `comment.update` / `comment.delete`), возврат на `/{slug}#comment-{id}`.
- После правки или удаления браузер возвращается к комментарию и он больше не прячется
  под закреплённой шапкой: `comments.js` измеряет sticky/fixed-панели и выравнивает
  прокрутку с их учётом, в том числе после догрузки картинок.

### История версий

- Сравнение версии с текущим состоянием: `GET /admin/posts/{id}/revisions/{rev}/diff`,
  построчный список «было / стало» по полям и блокам.
- В списке версий видно заголовок, число блоков и размер.
- Автосохранение показывается первой строкой истории с кнопкой «Показать в редакторе».
- Причина снимка (`save`, `restore`, `autosave`) хранится в `post_revisions.reason`
  (миграция `Migration_20261208090000_add_revision_reason`), откаты помечаются в списке.

### Безопасность

- Теме запрещено переопределять `admin/*`, `auth/*`, `errors/*` и `maintenance.twig`:
  загрузчик шаблонов всегда берёт их из `themes/default` (`ThemeTemplatePolicy`,
  `ThemeLoader`), поэтому сломанная тема больше не может сломать вход и админку.
- Капча при отправке комментария применяется только к гостям: вошедшие пользователи
  комментарий отправляют без неё, и виджет им не выводится.

- Санитизация контента перед сохранением (`App\Services\Content\EditorJsSanitizer`):
  белый список типов блоков, проверка ссылок (только http/https и относительные),
  обрезка полей, лимиты блоков и размера, удаление управляющих символов.
- Фаззинг-тесты рендерера: опасные payload'ы проверяются через DOM — ни скриптов,
  ни обработчиков, ни `javascript:`/`data:` в атрибутах.
- `/healthz` в проде отдаёт только статус и время; состав проверок — лишь при `APP_DEBUG`.
  `/cron/{token}` отвечает 404 на неверный токен и не дописывает отладочную панель.

### Внутреннее

- `lastInsertId()` вместо отдельного `SELECT LAST_INSERT_ID()` в шести моделях.
- Санитайзер контента отбрасывает пустые абзацы, заголовки, цитаты и код: EditorJS
  при загрузке считает их невалидными и писал «Block skipped because saved data is invalid».
- Пустой список в редакторе больше не ломает обработку вставки: в инструмент
  подставляется один пустой пункт и явный стиль.
- Резервная копия пишет дамп в `storage/backups` рядом с архивом, а не в системный
  `/tmp`: на хостингах с `open_basedir` вызов `tempnam()` давал предупреждение
  и копия не создавалась.
- `Comment::depth()` и `ancestorAtDepth()` — один рекурсивный запрос вместо запроса на уровень.
- Сборка архива: параметр `--version=` для имени файла релиза.
- Контроллеры админки разделены: класс переехал в `app/Controllers/Admin/AdminController.php`,
  общие помощники (`t`, `validCsrf`, `json`, `adminRender`) вынесены в трейт
  `Admin\Concerns\AdminHelpers`, а сам контроллер разложен по доменам: `PostController`,
  `PageController`, `TaxonomyController`, `MediaController`, `CommentController`,
  `RevisionController`, `SettingsController`, `UserController`, `MenuController`,
  `SystemController` и `PluginListController` — от 88 до 536 строк каждый.
  Разбор и проверка форм вынесены в `App\Services\Admin\PostFormService`: контроллеры
  только принимают запрос, вызывают сервис и отдают шаблон. Маршруты и шаблоны
  не изменились.
- Интеграционные тесты админки (`tests/Integration`): песочница копирует проект во временный
  каталог, ставит его на отдельную базу, поднимает встроенный сервер PHP и проверяет вход,
  дашборд, подсказки тегов, пикер медиа, фильтр «Запланировано», сравнение версий,
  правку комментария и `/healthz`. Без доступного MySQL тесты пропускаются; в CI добавлен
  сервис MySQL 8.0.
- Модель `Post` разделена: `PostQuery` — публичные выборки и поиск, `PostAdminQuery` — списки админки
  и корзина, `PostContent` — HTML, чистый текст, анонсы и время чтения; в `Post` остались CRUD, slug и токены.
- Юнит-тесты `RevisionDiffTest` и `PostFormServiceTest`: сравнение версий, санитизация контента
  при сохранении и выбор даты публикации.
- Приём комментариев вынесен в `App\Services\Comments\CommentService`, сохранение настроек —
  в `App\Services\Admin\SettingsService`: контроллеры проверяют CSRF и показывают флеши.
- Выборки пользователей вынесены в `UserQuery`; в `User` остались создание, роли, баны и пароль.
### Медиа

- Настройки блока изображения («растянуть», рамка, фон) хранятся в `data` блока и раньше
  терялись при сохранении: санитайзер выбрасывал эти ключи, поэтому растянутая картинка
  на сайте оставалась обычной. Теперь флаги сохраняются.
- В редакторе у растянутого изображения видна пунктирная рамка и метка «↔»:
  ширина колонки не меняется, и без подсветки клик по настройке выглядел как «ничего не произошло».
- Инструмент изображений EditorJS больше не использует `new Function`: при строгой CSP
  (`script-src 'self'`, без `unsafe-eval`) он загружается и работает.
- Общий пикер медиа для всей админки: вкладки «Недавние» и «Все файлы», поиск, постраничный
  вывод, загрузка прямо в окне, режимы одиночного и множественного выбора. Обложка записи
  переведена на него же.
- Вставка уже загруженной картинки в текст: кнопка «Из медиатеки» над редактором создаёт
  блок изображения со ссылкой на файл, без повторной загрузки.
- Блок «Галерея» в EditorJS: выбор нескольких файлов из медиатеки, сетка в редакторе
  и в публикации, alt-подписи, ограничение 24 изображения на блок.
- Медиатека: редактирование alt-текста, копирование пути, URL и Markdown-разметки,
  назначение файла обложкой записи, массовое удаление (используемые файлы пропускаются,
  максимум 200 за раз).

### Админка

- Ссылка «На сайт» в шапке админки открывает сайт в новой вкладке (`target="_blank"`, `rel="noopener"`).
- Подтверждения опасных действий работают без inline-обработчиков: формы помечаются
  `data-confirm`, диалог показывает `assets/js/confirm.js`. CSP `script-src 'self'`
  больше не блокирует удаление в списках и корзине.
- Экспорт записи в Markdown: кнопка в редакторе, файл с YAML-шапкой (заголовок, slug, дата,
  категория, теги, описание, обложка) и телом в Markdown.
- Резервные копии по кнопке: создание на странице «Состояние» и скачивание любого архива оттуда же.
- Отчёт «Контент»: записи без обложки, без описания и без категории, а также битые внутренние ссылки
  (несуществующие slug, таксономии и файлы в `uploads`). Отчёт только читает данные.
- Редактирование комментариев: текст правится прямо в списке (разворачивающаяся форма),
  проверяется минимальная длина из настроек, правка попадает в аудит (`comment.update`).
- Подсказки тегов в форме записи: при вводе показываются существующие метки
  (`GET /admin/tags/suggest?q=…`) с числом опубликованных записей; выбор мышью или
  стрелками с Enter, уже добавленные метки в подсказки не попадают. В списке «Теги»
  колонка «Постов» показывает, сколько записей использует метку.
- Предпросмотр версии: у каждой ревизии кнопка «Просмотр» — `GET /admin/posts/{id}/revisions/{rev}/preview`
  отдаёт отрендеренный HTML в модалке, в пост ничего не пишется. Ответ идёт через
  `BinaryResponse`, чужая или несуществующая ревизия даёт 404.
- Вкладка «Запланировано» в списке записей (`?status=scheduled`): отложенные записи отделены
  от опубликованных, у них бейдж «запланирован» и дата в будущем. Вкладка «Опубликованные»
  больше не показывает отложенные; записи без даты остаются в ней как «скрытые без даты».
- Сохранение настроек возвращает на ту же вкладку (`/admin/settings?tab=…`), включая
  случай с истёкшей сессией; раньше всегда открывалась первая вкладка «Сайт».
- Обложка записи выбирается из медиатеки: модальное окно с миниатюрами, поиском по имени
  файла и `alt`, постраничным выводом и пунктом «Без обложки»; вместо выпадающего списка
  имён файлов — превью 16:9 и кнопки «Выбрать из медиатеки» / «Убрать». Ответ пикера
  отдаётся через `BinaryResponse`, без отладочной панели в JSON. Без JavaScript остаётся
  прежний `select` в `<noscript>`.

### Аккаунт читателя

- Личный кабинет позволяет менять имя и email, а также пароль.
  Смена email требует текущий пароль, смена пароля — ввод текущего и проверку политики.
  Действия пишутся в аудит (`user.profile`, `user.password`), попытки ограничены по частоте.
- Шаблон `/account` общий для всех тем: тема может переопределить `auth/account.twig`.
- Роль `moderator` получила доступ к `/admin/comments`: остальные разделы админки для неё
  закрыты, меню показывает только «Комментарии», ссылка на модерацию появилась в шапке сайта.
- Почта администратора считается подтверждённой: мастер установки сразу ставит
  `email_verified_at`, а роль `admin` не требует подтверждения. Раньше владелец
  свежего сайта видел предупреждение в кабинете и не мог комментировать.
- Страница «Мои комментарии» (`/account/comments`): статус модерации, ссылка на запись,
  правка и удаление своих комментариев в течение 15 минут; удаление блокируется, если есть ответы.
- Уведомление на email об ответе на комментарий (если включено в профиле и настроена почта);
  флаг `users.notify_replies` добавляется миграцией `Migration_20261208120000_add_notify_replies`.
- Подтверждение email при регистрации: письмо со ссылкой, повторная отправка из профиля,
  смена адреса сбрасывает подтверждение. Неподтверждённые аккаунты не могут комментировать
  (гостям это не мешает). Поля `email_verified_at`, `email_verify_hash` — миграция `Migration_20261208130000_add_avatar_and_email_verification`.
- Аватар в профиле: загрузка изображения, удаление, показ в комментариях; поле `users.avatar_id`.
- Смена email уведомляет старый адрес письмом «Email в аккаунте изменён».
- Прежний аватар удаляется из медиатеки и с диска, если больше нигде не используется.
- Загрузки разделены: посты — `public/uploads/posts/ГГГГ/ММ`, аватары — `public/uploads/users/avatars/{id}`.
  Существующие файлы перенесены, ссылки в постах и истории версий обновлены; аватар нельзя
  удалить из медиатеки, пока он используется.
- Папка `public/uploads` закрыта от исполняемых файлов и листинга (`.htaccess`).
- В `media` добавлены `user_id`, `purpose` и уникальный индекс по `path` (миграция `Migration_20261208140000_media_metadata`).
- Аватары режутся в квадрат и хранятся в 512 и 96 px; в профиле и комментариях выводится версия 96.
- При удалении пользователя аватар отвязывается, и файл можно удалить из медиатеки.

### Миграции

- Переход на `phphleb/migration`: схема собирается одной базовой миграцией вместо тринадцати
  шагов, из зависимостей убран `robmorgan/phinx` вместе с CakePHP-компонентами.
  Миграции плагинов тоже переведены на новую библиотеку.

### Страницы

- Публичные страницы (`type = page`): раздел в админке, общий редактор, адрес `/{slug}`,
  статус «черновик» и переключатель «показывать в sitemap». В ленту, архив и RSS не попадают.
- Миграция `posts.in_sitemap`.
- Галка «Добавить в меню сайта» в форме страницы: пункт меню создаётся, переименовывается
  и удаляется вместе со страницей.

### Плагины

- Миграции плагинов: `plugins/{slug}/migrations/` применяются при включении,
  с отдельной таблицей версий `migrations_plugin_{slug}`. Ошибка миграции не включает плагин
  и попадает в лог.
- Новые точки расширения: фильтр `comment.spam_check`, действия `media.uploaded`
  и `admin.dashboard.after`.
- Сбой обработчика больше не роняет страницу: исключение ловится и пишется в
  `storage/logs/plugins.log`, действие пропускается, фильтр сохраняет предыдущее значение.

### SEO

- Картинка для соцсетей по умолчанию (`seo.og_image`) и превью из обложки
  или первой картинки записи, если отдельного изображения нет.
### Тема

- Переопределение служебных страниц: тема может заменить `admin/*`, `auth/*`, `errors/*`,
  положив шаблон с тем же путём; иначе используются базовые из `themes/default`.
- Статика темы берётся только из папки активной темы (`theme_asset()`), без подмешивания
  файлов другой темы.
- Статика темы переехала внутрь её папки: `themes/{slug}/assets/` (CSS, JS, картинки),
  подключение — хелпер `theme_asset()`. Тема ставится и удаляется одной папкой.
- Новая тема «Газета» (`themes/journal`): две колонки на десктопе, лента с обложками 3:2,
  боковая колонка с рубриками, архивом и RSS, липкое оглавление в записи, типографика с засечками.
  Базовая тема остаётся: админка, вход и ошибки в любом случае берутся из неё.
- Единый вертикальный ритм и шкала заголовков, обложки списка в соотношении 16:9.
- Абзацы в статье больше не слипаются: правило `.m-content p { margin: 0 }` было
  специфичнее общего интервала между блоками и обнуляло отступы между абзацами.
  Правило убрано в обеих темах.
- Состояния фокуса для клавиатуры, выделение текста в цвете акцента, аккуратные пустые блоки.
- В тёмной теме акцентный цвет осветляется автоматически — исходный индиго на тёмном фоне давал слабый контраст.
- Иконка сайта и `theme-color` для светлой и тёмной схем.
- В журнале у карточек блока «Свежее» превью стоит справа от текста, а не слева.
- В лентах всех тем у записи показывается число комментариев.
- В правой колонке темы «Хабра» остались «Последние комментарии» (со стрелкой ↓) и «Разделы»
  (первая созданная страница, «Категории», «Архив»); блок «Прямой эфир» убран — он дублировал ленту.
- В «Хабре» заголовок «Читайте также» — мелкий капс (12 px, вес 500, трекинг 1.5 px),
  верхняя линия у блока убрана.
- Блок «Читайте также» во всех темах перенесён ниже комментариев: заголовок и анонс
  слева, превью справа; в выборку похожих записей добавлены обложка и анонс.
- В анонсах больше не видно HTML-сущностей: `&nbsp;` и `&amp;` раскодируются при выводе.
- Плашка «Ответ на комментарий … Отменить» в «Хабре» больше не слипается: имя автора
  и кнопка вынесены в отдельные элементы с отступами.
- Тема «Хабра»: `confirm.js` подключается всегда (раньше только при реакциях, из-за чего
  удаление комментариев шло без подтверждения), убраны дубли `csrf.js` и скриптов,
  булавка закрепления приведена к общему виду, добавлена поддержка растянутых изображений,
  рамки и фона, ограничена ширина форм входа, переведены жёстко зашитые строки.
- На главной в журнале обложка ведущей записи идёт после заголовка и строки
  с датой и временем чтения, а не перед ними.
- Закрепление показано компактной красной булавкой сразу после заголовка
  (`bi-pin-fill`, подсказка «Закреплено»), вместо крупной плашки перед названием.
- Публичные страницы больше не грузят Bootstrap и шрифт Bootstrap Icons: на них приходилось
  227 КБ и 84 КБ CSS плюс 127 КБ шрифта ради нескольких утилит и четырёх иконок. Осталась
  тема плюс `css/public-base.css` (`.d-none` и базовые стили иконок); Bootstrap подключается
  только в админке и в `auth/layout.twig` для входа, регистрации и служебных страниц.
- Иконки публичной части (закрепление, комментарии, поиск, переключатель темы) — inline SVG
  через `blog/parts/icon.twig` вместо иконочного шрифта.
- У обложек и превью «Читайте также» появились `width`/`height` по реальному размеру варианта
  (`image_size()`), поэтому текст больше не прыгает при загрузке картинок.
- Текст страницы обслуживания переведён (`maintenance.*`), убраны жёстко зашитые строки
  в теме «Хабра» («найти», «гость», подпись числа комментариев).
- В журнале теги под записью оформлены как отдельный блок: подпись «Теги» и чипы
  `#метка` с рамкой и скруглением. Раньше это была строка ссылок без подписи,
  и её легко было принять за остаток текста в конце статьи.

### Шаблоны и темы

- Статика темы наследуется: `theme_asset()` ищет файл в активной теме, затем в
  `themes/default/assets`, затем в `public/assets`. Дубль `themes/journal/assets/theme.css`
  (копия базового на 23 КБ) удалён — «Газета» получает базовые стили по цепочке.
- Блок комментариев вынесен в `themes/default/blog/parts/comments.twig`; `default` и
  `journal` подключают его одной строкой, копия в журнале удалена. «Хабра» сохраняет
  свою разметку списка.
- Все даты интерфейса идут через `date_locale()`: в записи — «5 декабря 2026», в лентах и
  админке — прежний `05.12.2026` или `05.12.2026 14:05`. Названия месяцев учитывают язык.
- В разработке (`APP_DEBUG=true`) Twig включает `strict_variables`: опечатка в имени
  переменной сразу даёт ошибку.
- Появились тесты `TemplateCompileTest` (компиляция всех шаблонов тем) и `LangParityTest`
  (одинаковые ключи `ru`/`en`, нет пустых строк и HTML в переводах), `DateFormatterTest`.
- Из переводов убран весь HTML: ссылки в подсказках входа, пустых списков и настроек
  собираются в шаблонах из отдельных ключей (`nav.login`, `admin.reset_filters`,
  `admin.create_first_post`, `admin.create_one`).

### Темы: установка, наследование, токены

- Новая страница «Админка → Темы»: установка из ZIP, включение и удаление. Архив до 10 МБ
  с одной папкой темы и `theme.json`; пути с `..`, абсолютные пути, лишние корневые папки
  и слишком большие архивы отвергаются. Удалить нельзя базовую, активную и тему, от которой
  наследуются другие.
- Манифест проверяется: обязательное `name`, формат `version`, существование `parent`,
  циклы наследования; ошибки и замечания показываются в карточке темы.
- Дочерние темы: `"parent": "default"` в `theme.json` — шаблоны и статика ищутся по цепочке
  дочерняя → родитель → … → `default` (`ThemeManager::chain()`).
- Дизайн-токены в `theme.json` (`accent`, `bg`, `text`, `muted`, `border`, `radius`, `font`,
  `width`) выводятся CSS-переменными `--theme-*` с проверкой формата значений. Настройка
  акцента из админки по-прежнему главнее токена.
- Доступность: skip-link «Перейти к содержимому» на всех публичных шаблонах и
  `aria-current="page"` у активного пункта меню.
### Оформление в одном месте

- Страница «Темы» стала «Оформлением» (`/admin/themes`): блок «Тема» — установка из ZIP,
  включение и удаление, блок «Вид сайта» — акцент, шрифт, ширина, шапка, приветствие,
  обложка и индикатор чтения. Выбор темы больше не дублируется.
- Вкладка «Дизайн» убрана из настроек; старый адрес `/admin/settings?tab=design`
  перенаправляет на `/admin/themes#design`.
- Пункт меню «Темы» переименован в «Оформление».
### Комментарии

- Во всех темах реакции и действия с комментарием («Изменить», «Удалить») стоят в одной
  строке под текстом (`.m-comment-foot` / `.h-comment-foot`), форма вокруг «Удалить»
  больше не добавляет высоту.
- Отметка «изменено» переехала к дате комментария: показывается сразу после времени,
  а не под текстом.
- Реакции к записи стали крупнее и заметнее: кнопка-пилюля выше и шире, эмодзи 19 px,
  подпись к счётчику жирнее, есть подсветка при наведении. В комментариях реакции
  остались компактными.
- В теме «Хабра» добавлены общие `--m-*` переменные: без них рамки реакций и элементы
  из базовой темы не отрисовывались.

### SEO-разметка и медиатека

- JSON-LD schema.org: `Organization` и `WebSite` со `SearchAction` на всех страницах,
  `BlogPosting` (заголовок, дата, автор, обложка, описание) и `BreadcrumbList` — на записях.
  JSON экранируется через `JSON_HEX_TAG`, поэтому тег `</script>` внутри данных невозможен.
- Медиатека: поиск по имени файла и alt; запрос сохраняется в пагинации и сбрасывается
  отдельной ссылкой, для пустой выдачи есть сообщение.
- Медиатека: можно выбрать несколько файлов — они загружаются по очереди с индикатором
  «Загрузка N из M».

### Импорт из WordPress

- Новая страница «Импорт» (`/admin/import`): загрузка файла экспорта WordPress (WXR).
- Переносятся записи и страницы (заголовок, текст, дата, статус, рубрики, теги),
  комментарии с датами, авторами и ответами, авторы сопоставляются по логину.
- HTML преобразуется в блоки Editor.js: заголовки, абзацы, списки с вложенностью,
  цитаты, код, таблицы, изображения и разделители.
- Повторный импорт пропускает записи с занятым slug; изображения остаются внешними
  ссылками.
- Разбор XML запрещает DOCTYPE и сеть (защита от XXE), HTML проходит через санитайзер.
- Исправлено: санитайзер сохранял блок `code`, рендер выводит `delimiter` как `<hr>`.
- Добавлены тесты `WordPressImportTest` и документация `docs/import.md`.

### Антиспам комментариев

- Вкладка «Капча» заменена вкладкой «Антиспам»; капча переехала внутрь неё,
  `?tab=captcha` перенаправляет на `?tab=antispam`.
- Режимы проверки: выключен, мягкий (подозрительное — на модерацию) и строгий
  (подозрительное — сразу в спам).
- Настройки: скрытая ловушка для ботов, минимальное время заполнения формы, лимит
  комментариев с одного IP, максимум ссылок, стоп-слова и домены.
- Спам сохраняется со статусом `spam`, без уведомлений и без хука `comment.created`;
  в мягком режиме сомнительный комментарий ждёт модерации.
- В формы добавлена скрытая метка времени; при отключённой ловушке поле не выводится.
- Добавлены тесты `SpamCheckerTest`.

### Страница 404 и аватары

- Коричневый `#b3541e` (акцент «Газеты») заменён нейтральным `#334155`, в тёмной
  схеме — `#cbd5e1`; тот же цвет в запасном HTML ошибки. «Газета» свой коричневый сохранила.
- Страница ошибки получила пояснение, поиск по сайту и ссылки на главную, архив и
  категории; работает и в тёмной системной схеме, есть рамка фокуса.
- У комментариев без загруженного аватара появилась круглая заглушка с первой буквой
  имени: в общей теме — 32 px, в «Хабре» — 24 px; цвет берётся из акцента темы.
  Заглушка показывается и в древовидных, и в плоских комментариях.

### «Хабра»: тёмная тема

- В шапке появилась кнопка переключения светлой и тёмной темы (иконка темы, выбор
  запоминается и учитывает системную настройку).
- Все цвета темы переведены на переменные (`--hsurface`, `--hheading`, `--hsecondary`,
  `--hhighlight`, цвета алертов и кнопок), поэтому тёмная палитра меняет и статьи,
  и сайдбар, и комментарии, и формы, и код с таблицами.
- Тёмная палитра включается через `data-bs-theme="dark"`, `--m-*` переменные для
  реакций и форм подчиняются ей же; `color-scheme: dark` для нативных элементов.

### Доступность и чтение

- Единая рамка `:focus-visible` в `public-base.css`: клавиатурный фокус виден во всех темах
  (в «Хабре» и «Газете» своих правил не было).
- «Хабра»: приглушённый текст затемнён с `#888` до `#767676` — контраст 4.54:1 на белом.
- Полоса прогресса чтения теперь работает и в «Хабре»: настройка «Полоса прогресса чтения»
  больше не игнорируется, при печати полосы скрываются.
- Длинные слова и ссылки в тексте записи переносятся (`.m-content`), заголовки
  балансируются (`text-wrap: balance`).

### Темы: токены и ветки комментариев

- CSS тем теперь читает дизайн-токены из `theme.json` (`--theme-accent`, `--theme-bg`,
  `--theme-text`, `--theme-muted`, `--theme-border`); если токен не задан, остаются
  прежние значения темы. Акцент, выбранный в «Оформлении», по-прежнему главнее токена.
- Ветки комментариев глубже третьего уровня больше не сдвигаются вправо: макросы
  `comment()` в общей теме и «Хабре» считают уровень вложенности и помечают глубокие
  списки классом `*-comment-children-flat`, который обнуляет отступ и направляющую линию.

### Темы: содержимое, превью, печать

- «Хабра» получила стили содержимого статьи: ссылки, списки, цитаты, `code`/`pre`,
  таблицы, разделители, встраиваемые блоки и перенос длинных слов. Раньше для `.h-content`
  были только картинки, и код с таблицами отрисовывались дефолтом браузера.
- Превью «Хабры» обновлено: вместо убранного «Прямого эфира» — «Последние комментарии»
  и блок «Разделы» (страница «О блоге», категории, архив).
- Добавлены печатные стили: при печати записи скрываются шапка, меню, сайдбар, комментарии,
  форма, реакции и «Читайте также»; ссылки печатаются с адресом, таблицы и код не рвутся
  между страницами.
### Документация

- `docs/database.md`: карта данных — состав таблиц, связи и ограничения,
  формат `content_json` с типами блоков и лимитами, правила для производных
  полей `search_text` и `reading_minutes`, примеры добавления записей, тегов
  и медиа из скрипта. Ссылка добавлена в оба README.
- `docs/themes.md`: устройство тем — структура папки и поля `theme.json`,
  цепочка поиска шаблонов и что можно не переопределять, блоки лейаута,
  переменные каждой страницы, список Twig-функций и фильтров, статика
  `theme_asset()`, общие компоненты (реакции, комментарии с правкой и удалением),
  таблица прав на правку и удаление, порядок создания своей темы, требования
  безопасности (экранирование, CSP без inline-JS, CSRF) и отладка с кэшем.
  Ссылка добавлена в оба README.

### Безопасность

- `content_json` в редакторах записи и страницы выводится в `<script type="application/json">`
  через новый фильтр `json_script`: `<`, `>`, `&` и кавычки экранируются как `\u003C`, поэтому
  последовательность `</script>` внутри контента больше не разрывает тег. Закрыт stored XSS
  в админских редакторах; данные при этом читаются как раньше — JSON разбирается без потерь.

## 2026.12.07 — первый выпуск

Первый публичный релиз: движок блога на HLEB2, который ставится в браузере. Мастер сам
создаёт `.env`, применяет миграции и заводит администратора — консоль и SSH на сервере
не нужны. Зависимости ставятся заранее, через `composer install` (каталога `vendor/`
в репозитории нет).

### Публичная часть

- Главная с карточками записей, обложка поста или первая картинка из текста.
- Запись с оглавлением по заголовкам, подсветкой кода, связанными записями и временем чтения.
- Архив по месяцам, категории, теги, поиск, комментарии с ответами.
- Тёмная тема, переключение RU/EN, RSS-лента и sitemap.

### Редактор и медиа

- EditorJS: заголовки, списки, цитаты, код, таблицы, изображения, встраивания.
- Автосохранение черновиков и история версий с откатом.
- Превью записи по секретной ссылке — для вычитки до публикации.
- Загрузка изображений с конвертацией в WebP и адаптивными размерами (`srcset`).

### Публикация

- Блок «Запланировано на неделю» на дашборде: ближайшие отложенные записи с датой и ссылкой.
- После сохранения отложенной записи показывается сообщение с датой выхода.
- Страницы (`type = page`) поддерживают дату публикации: поле в форме, скрытие до срока.

### История версий

- Сравнение версии с текущим состоянием: `GET /admin/posts/{id}/revisions/{rev}/diff`,
  построчный список «было / стало» по полям и блокам.
- В списке версий видно заголовок, число блоков и размер.
- Автосохранение показывается первой строкой истории с кнопкой «Показать в редакторе».
- Причина снимка (`save`, `restore`, `autosave`) хранится в `post_revisions.reason`
  (миграция `Migration_20261208090000_add_revision_reason`), откаты помечаются в списке.

### Безопасность

- Санитизация контента перед сохранением (`App\Services\Content\EditorJsSanitizer`):
  белый список типов блоков, проверка ссылок (только http/https и относительные),
  обрезка полей, лимиты блоков и размера, удаление управляющих символов.
- Фаззинг-тесты рендерера: опасные payload'ы проверяются через DOM — ни скриптов,
  ни обработчиков, ни `javascript:`/`data:` в атрибутах.
- `/healthz` в проде отдаёт только статус и время; состав проверок — лишь при `APP_DEBUG`.
  `/cron/{token}` отвечает 404 на неверный токен и не дописывает отладочную панель.

### Внутреннее

- `lastInsertId()` вместо отдельного `SELECT LAST_INSERT_ID()` в шести моделях.
- Резервная копия пишет дамп в `storage/backups` рядом с архивом, а не в системный
  `/tmp`: на хостингах с `open_basedir` вызов `tempnam()` давал предупреждение
  и копия не создавалась.
- `Comment::depth()` и `ancestorAtDepth()` — один рекурсивный запрос вместо запроса на уровень.
- Сборка архива: параметр `--version=` для имени файла релиза.
- Контроллеры админки разделены: класс переехал в `app/Controllers/Admin/AdminController.php`,
  общие помощники (`t`, `validCsrf`, `json`, `adminRender`) вынесены в трейт
  `Admin\Concerns\AdminHelpers`, а сам контроллер разложен по доменам: `PostController`,
  `PageController`, `TaxonomyController`, `MediaController`, `CommentController`,
  `RevisionController`, `SettingsController`, `UserController`, `MenuController`,
  `SystemController` и `PluginListController` — от 88 до 536 строк каждый.
  Разбор и проверка форм вынесены в `App\Services\Admin\PostFormService`: контроллеры
  только принимают запрос, вызывают сервис и отдают шаблон. Маршруты и шаблоны
  не изменились.
- Интеграционные тесты админки (`tests/Integration`): песочница копирует проект во временный
  каталог, ставит его на отдельную базу, поднимает встроенный сервер PHP и проверяет вход,
  дашборд, подсказки тегов, пикер медиа, фильтр «Запланировано», сравнение версий,
  правку комментария и `/healthz`. Без доступного MySQL тесты пропускаются; в CI добавлен
  сервис MySQL 8.0.
### Медиа

- Общий пикер медиа для всей админки: вкладки «Недавние» и «Все файлы», поиск, постраничный
  вывод, загрузка прямо в окне, режимы одиночного и множественного выбора. Обложка записи
  переведена на него же.
- Вставка уже загруженной картинки в текст: кнопка «Из медиатеки» над редактором создаёт
  блок изображения со ссылкой на файл, без повторной загрузки.
- Блок «Галерея» в EditorJS: выбор нескольких файлов из медиатеки, сетка в редакторе
  и в публикации, alt-подписи, ограничение 24 изображения на блок.
- Медиатека: редактирование alt-текста, копирование пути, URL и Markdown-разметки,
  назначение файла обложкой записи, массовое удаление (используемые файлы пропускаются,
  максимум 200 за раз).

### Админка

- Записи: список с фильтрами, создание, редактирование, мягкое удаление, массовые действия.
- Комментарии: модерация (pending → approved), ответы, спам.
- Категории, теги, медиатека, пользователи, настройки сайта, плагины.
- Страница «Состояние»: проверка готовности сайта к работе и ссылка для cron.

### Безопасность

- CSRF: сессионные токены в админке и stateless-токены (cookie + подпись) на кэшируемых страницах.
- Строгие cookie сессии, CSP, X-Frame-Options, nosniff, Referrer-Policy, Permissions-Policy, HSTS.
- Капча на комментариях и ограничение попыток входа, журнал действий, honeypot против спама.

### Производительность

- Кэш готовых страниц для гостей с автоматической инвалидацией при изменении контента.
- Сессия не создаётся на анонимных GET-запросах.
- Кэш статики в `.htaccess`, `loading="lazy"` и адаптивные изображения.

### Эксплуатация

- Установка в браузере: `/install.php` создаёт базу, `.env`, администратора и наполняет настройки.
- Обслуживание раз в сутки: чистка служебных таблиц, кэша и старых логов, резервная копия
  (`storage/backups`, хранится 7).
- Три способа запуска обслуживания: `php console maintenance [0]`, ссылка `/cron/<token>`
  и автоматически при первом посещении после суток.
- `php console doctor` — проверка 14 параметров перед запуском сайта.

### Разработка

- PHPStan уровня 6 (baseline для старого кода) и PHPUnit 10.5 — 39 тестов.
- `composer check` запускает статический анализ и тесты; конфигурация для CI в `.github/workflows/ci.yml`.
- Сборка релизного архива без dev-зависимостей: `php bin/build-release.php`.
