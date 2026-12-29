# База данных

Карта данных блога: какие таблицы есть, что в них лежит, какие связи и правила
нельзя нарушать при прямых запросах и импорте.

Источник правды — миграции в `db/migrations/`. Этот документ их не заменяет:
если схема изменилась, правится и то, и другое.

> С версии 0.9.9 хранилище записей переименовано: `entries`, `entry_meta`,
> `entry_authors`, `entry_slugs`, `entry_revisions`, `entry_autosaves`,
> `entry_views_daily`, колонка `entry_id`; индексы и внешние ключи также
> переименованы в `entry_*`/`entries_*`. PHP-классы `Entry*`, маршруты,
> хуки и полиморфный `target_type = 'post'` пока сохраняют прежние имена.
> В исторических разделах ниже могут встречаться старые имена таблиц.

- Базовая схема: `db/migrations/Migration_20261207140000_create_schema.php`.
- Применить миграции: в админке «Состояние» → «Проверить обновление схемы» (без консоли)
  или `php console migrate`; обычно это делает установщик `bin/install.php`.
- Кодировка: `utf8mb4` / `utf8mb4_unicode_ci` у всех таблиц.
- Часовой пояс: при подключении сессия MySQL получает смещение `APP_TIMEZONE`
  (`config/database.php` → `MYSQL_ATTR_INIT_COMMAND`, класс
  `App\Services\Db\DbTimeZone`). Поэтому `NOW()` в SQL и `date()` в PHP
  считают одинаково, а `published_at`, записанный формой, сразу попадает
  в выдачу. Менять пояс сервера MySQL не требуется.

## Состав

Таблицы создаются миграциями проекта:

| Таблица | Назначение |
|---|---|
| `users` | аккаунты: админы, модераторы, читатели |
| `user_meta` | значения дополнительных полей профиля |
| `entries` | записи всех типов (`post`, `page`, `question` и др.) |
| `entry_authors` | дополнительные авторы записи (соавторы) |
| `comments` | комментарии с ответами |
| `taxonomies` | категории и теги в одной таблице |
| `term_relationships` | связь записей с категориями и тегами |
| `section_moderators` | модераторы разделов: пользователь ↔ категория |
| `media` | файлы медиатеки: обложки, картинки в тексте, аватары |
| `entry_slugs` | прежние адреса записей: старый slug → id записи (301 при смене) |
| `entry_views_daily` | просмотры записей по дням (запись × день → число просмотров) |
| `entry_revisions` | снимки версий записи |
| `entry_autosaves` | автосохранение редактора (строка на запись и редактора) |
| `menu_items` | пункты меню |
| `settings` | настройки в формате ключ → значение |
| `audit_logs` | журнал действий в админке |
| `rate_limits` | счётчики ограничения частоты запросов |
| `user_bans` | блокировки пользователей |
| `password_resets` | заявки на сброс пароля |
| `reactions` | лайки и эмодзи-реакции к записям и комментариям |
| `oauth_identities` | привязки внешних аккаунтов (Яндекс ID, VK ID, плагины) |

Плюс служебная `migrations` — её ведёт библиотека миграций, руками не трогать.
Миграции `Migration_20261219130000_post_slug_per_locale.php` и
`Migration_20261219140000_taxonomy_slug_per_locale.php` переносят уникальность
slug на язык (для терминов — на тип таксономии и язык) и добавляют язык в историю
`post_slugs`.

## entries — записи и страницы

| Поле | Что внутри |
|---|---|
| `id` | первичный ключ |
| `type` | тип записи: `post`, `page`, `question` или тип из `config/post_types.php` / плагина |
| `locale` | язык материала (по умолчанию `ru`); для переводов версии расходятся по этому полю |
| `translation_group` | общий идентификатор группы равноправных переводов; не `parent_id` |
| `status` | `draft`, `published` или `pending` (очередь модерации; `pending` также у вопросов) |
| `visibility` | видимость: `public`, `unlisted`, `members`, `private`, `password` |
| `password_hash` | хеш пароля записи при `visibility = password` |
| `title` | заголовок, до 255 символов |
| `slug` | адрес, до 191 символа, уникален в пределах языка (`locale, slug`) |
| `excerpt` | краткое описание для карточек и SEO |
| `content_json` | содержимое в формате EditorJS (см. ниже) |
| `cover_id` | обложка, ссылка на `media.id` |
| `author_id` | автор, ссылка на `users.id` |
| `seo_title`, `seo_description` | переопределение метатегов |
| `published_at` | дата публикации (`datetime`, может быть в будущем) |
| `created_at`, `updated_at` | служебные отметки |
| `deleted_at` | мягкое удаление: `NULL` — запись жива |
| `search_text` | полнотекстовый индекс `FULLTEXT` (`ngram` на MySQL, обычный парсер на MariaDB) |
| `reading_minutes` | время чтения в минутах |
| `in_sitemap` | попадёт ли запись в `sitemap.xml` |
| `comments_closed` | комментарии к записи закрыты |
| `is_pinned` | «закрепить»: запись идёт первой в списках |
| `version` | номер версии: растёт при каждом сохранении, защита от перезаписи из другой вкладки |
| `views` | всего просмотров записи (растёт вместе с `post_views_daily.views`) |

Правила:

- **Отложенная публикация** — это `status = 'published'` и `published_at` в будущем.
  Отдельного статуса `scheduled` нет: он вычисляется в запросах админки
  (`app/Models/EntryAdminQuery.php:130`).
- **`search_text` и `reading_minutes` производные.** Их считают
  `EntryContent::searchableText()` (заголовок + текст блоков) и
  `EntryContent::readingForContent()` (1 минута на 180 слов, минимум 1).
  Если заполнить их вручную неправильно, поиск и подпись «N мин» будут врать.
  `Entry::createPost()` и `Entry::updatePost()` пересчитывают оба поля сами.
- **`slug` уникален в пределах языка** (`locale, slug`), поэтому переводы одной
  статьи могут иметь одинаковый адрес и различаться языковым префиксом.
  `Entry::uniqueSlug()` транслитерирует кириллицу, обходит занятые системные адреса
  (`admin`, `login`, `tag`, `uploads` и т. п.) и добавляет `-2`, `-3` при совпадении
  внутри того же языка. У перевода при создании язык задаётся явно.
- **История адресов**: при смене slug прежний адрес сохраняется в `post_slugs`
  (`EntrySlug::remember()`, вызов из транзакции сохранения) вместе с языком;
  первичный ключ таблицы — `(locale, slug)`. Публичный адрес при промахе проверяет
  историю своего языка и отвечает 301 на текущий адрес опубликованной записи.
  `Entry::slugExists()` учитывает историю, поэтому новый контент чужой прежний адрес
  не занимает; возврат к прежнему slug удаляет его из истории.
- **Оптимистическая блокировка**: `version` увеличивается при каждом сохранении
  (`Entry::updatePost()`). Если форма передала `version` и она устарела (запись успели
  сохранить в другой вкладке), сохранение отклоняется с сообщением
  `admin.post_version_conflict`; без поля `version` проверка не выполняется.
- **Удаление мягкое**: `Entry::softDelete()` проставляет `deleted_at`,
  `Entry::restore()` снимает. Окончательного удаления из админки нет — записи
  остаются в базе, реакции и комментарии сохраняются.
- **Закрепление** — это `is_pinned = 1`. Публичные списки (лента, рубрики, теги, архив)
  сортируются как `is_pinned DESC, published_at DESC`; поиск остаётся по релевантности.
- Внешние ключи: `author_id → users.id` и `cover_id → media.id`, оба
  `ON DELETE SET NULL` — удаление автора или файла не уносит запись.

## post_authors — соавторы

Владелец записи хранится в `posts.author_id`, а таблица `post_authors` добавляет
участников, которые могут править запись наравне с владельцем (при наличии
`content.create`). Первичный ключ — пара `post_id` + `user_id`, поэтому один
пользователь не попадёт в соавторы дважды.

| Поле | Что внутри |
|---|---|
| `post_id` | запись, `posts.id`, `ON DELETE CASCADE` |
| `user_id` | пользователь, `users.id`, `ON DELETE CASCADE` |
| `role` | роль участника, сейчас всегда `coauthor` |
| `created_at` | когда добавили |

Список заменяется целиком через `EntryAuthor::sync($postId, $userIds, $ownerId)`:
владелец и несуществующие id отбрасываются; сохраняется не больше 50
участников. Чтение — `EntryAuthor::forPost()` и
`forPosts()`, проверка участия — `isCoAuthor()`.

## content_json — формат содержимого

Поле хранит JSON редактора EditorJS, а не HTML:

```json
{
  "time": 1796692422552,
  "blocks": [
    {"type": "paragraph", "data": {"text": "Текст абзаца"}},
    {"type": "header", "data": {"text": "Подзаголовок", "level": 2}}
  ],
  "version": ""
}
```

Разрешённые типы блоков (`EditorJsSanitizer`, правила — в `App\Services\EditorJs\Sanitizer`) и их поля:

| Тип | Данные |
|---|---|
| `paragraph`, `quote`, `code` | `text` |
| `header` | `text`, `level` (1–6, по умолчанию 2) |
| `list` | `style` (`ordered` / `unordered`), `items` (строки или `{content}`) |
| `checklist` | `items`: `{text, checked}` |
| `image` | `file.url`, `caption` |
| `gallery` | `images`: `{url, alt}` |
| `table` | `content` (массив строк), `withHeadings` |
| `linkTool`, `link` | `link`, `meta: {title, description, image.url}` |
| `delimiter` | без данных |

Ограничения санитайзера: до 500 блоков, 20 000 символов на текстовый блок,
до 24 картинок в галерее, до 100 строк и 20 колонок в таблице.

Рендер в HTML — `app/Services/EditorJsRenderer.php`; HTML каждого блока собирает свой
рендерер в `App\Services\EditorJs\Renderer`. В `paragraph.text`
допускается inline-HTML (ссылки, `strong`, `em`), но не скрипты: всё, что
сохраняется через админку, проходит санитайзер.

Если импортируете старый HTML, разбирайте его на блоки: `<p>` → `paragraph`,
`<h2>` → `header`, `<ul>/<ol>` → `list`, `<img>` → `image`, `<table>` → `table`.

## taxonomies и term_relationships

Категории и теги — одна таблица, различаются полем `taxonomy`:

- `taxonomy = 'category'` — рубрики;
- `taxonomy = 'tag'` — метки.

Поля: `name` (до 100), `slug` (до 191, **уникален в пределах `taxonomy, locale`**),
`description`, `locale`, `translation_group`. Константы — `Taxonomy::CATEGORY` и `Taxonomy::TAG`.
Переводы терминов связываются общим `translation_group`; у них может быть одинаковый `slug`.

Связь с записями — `term_relationships(post_id, taxonomy_id)`, первичный ключ
по паре, оба ключа `ON DELETE CASCADE`. Одна запись может иметь несколько
категорий и тегов.

Создание и привязка: `Taxonomy::createTaxonomy()` и
`EntryFormService::syncTaxonomies()` — второй умеет создавать тег по имени,
если его ещё нет в нужном языке. При переводе записи
`EntryAdminService::syncTranslatedTaxonomies()` подбирает или создаёт переводы
категорий и тегов и привязывает их к новой версии. Для поиска перевода термина
используются `Taxonomy::findBySlug()` (с учётом языка и fallback),
`findBySlugExact()`, `translationInGroup()` и `translationsForGroup()`.

## media — файлы

| Поле | Что внутри |
|---|---|
| `disk` | хранилище, сейчас всегда `local` |
| `user_id` | кто загрузил |
| `purpose` | `post` (контент) или `avatar` |
| `path` | путь относительно `public/`, уникален |
| `mime`, `width`, `height`, `bytes` | параметры файла |
| `alt` | альтернативный текст |

Файлы лежат в `public/uploads/`:

- посты — `uploads/posts/ГГГГ/ММ/`;
- аватары — `uploads/users/avatars/{id}/`.

Картинки сохраняются в WebP: базовый файл — самый крупный вариант,
рядом `<hash>-480.webp` и `<hash>-1024.webp` (ширины 480/1024/1600,
`ImageProcessor::WIDTHS`). В шаблонах варианты выбираются через
`image_path(path, width)` и `image_srcset(path)`.

Запись в медиатеку: `ImageProcessor::storeUpload()` (или `storeAvatar()`)
готовит файл и возвращает размеры, затем `Media::create([...])` вставляет строку;
`user_id` заполняется при загрузке (пост — текущий пользователь, аватар — владелец).
Менять alt и удалять файл может администратор или тот, кто его загрузил
(`MediaController::canManageMedia()`); старые файлы без `user_id` доступны только
администратору. Библиотека при этом общая — файлы можно выбирать для любого поста.
Обложка записи — это `posts.cover_id`, картинки в тексте — URL в блоках
`image`/`gallery`, отдельной связи с записью нет.

Каталог `public/uploads` закрыт от исполнения файлов через `.htaccess`;
не кладите туда ничего, кроме изображений, которые прошли обработку.

## comments

- `post_id` — обязательно, `parent_id` — для ответов (дерево через самоссылку).
- `user_id` — автор-пользователь, для гостя `NULL` и заполнены `author_name`,
  `author_email`.
- `status`: `pending`, `approved`, `spam` (`Comment::STATUS_*`).
- `content` — обычный текст (не HTML), при выводе экранируется шаблоном; длина ограничена `Comment::MAX_LENGTH`.
- `deleted_at` — мягкое удаление: строка остаётся в таблице, но не показывается
  в лентах комментариев, админке и счётчиках. Ответы на удалённый комментарий
  сохраняются и поднимаются на уровень выше.
- Удаление записи каскадно удаляет комментарии и их ответы.

## subscriptions

Полиморфные подписки пользователей: `user_id` — подписчик, `target_type` —
тип цели (`comment_thread`, `author`, `category`, `tag`), `target_id` — id цели
(для ветки — корневой комментарий). Уникальный ключ
`(user_id, target_type, target_id)` и индекс `(target_type, target_id)`.
`user_id` связан с `users` через `ON DELETE CASCADE`; внешнего ключа на
полиморфный `target_id` нет, поэтому удаление целей код чистит отдельно.

При новом ответе внутри ветки подписчики с `comment_thread` получают уведомление
`comment.thread_reply` (кроме автора ответа и тех, кому уже отправлено уведомление
об этом ответе). Код — `App\Models\Subscription`,
`App\Services\Notifications\Notify`.

## reactions

Полиморфная таблица: `target_type` (`post` или `comment`) + `target_id`.

- `actor_key` — кто поставил: `u:{id}` для пользователя, `g:{hash}` для гостя
  (`App\Services\Reactions\ActorKey`).
- `kind` — вид реакции (`like`, `heart`, `fire`, `laugh`, `wow`, `sad`).
- Уникальный ключ `uniq_actor(target_type, target_id, actor_key)` — одна реакция
  на цель от одного посетителя: повторное нажатие снимает, другой вид заменяет.
- `ON DELETE CASCADE` на запись/комментарий не настроен: реакции удаляются
  кодом (`Reaction::clearFor()`), потому что цель полиморфная.

## user_meta — дополнительные поля профиля

Схема полей задаётся в админке («Пользователи» → «Поля профиля») и хранится
в настройке `profile.fields` как список объектов `{key, label, type, options,
required, public}`. Типы: `text`, `textarea`, `url`, `date`, `select`.

Значения — пары «ключ — строка» в `user_meta` (первичный ключ `user_id` + `meta_key`,
`ON DELETE CASCADE` от `users`). Пустые значения не хранятся. Публичные поля
выводятся на странице автора; код — `App\Services\Profile\ProfileFields`
и `App\Models\UserMeta`.

Ключи колонок `users` (`username`, `email`, `about`, `avatar_id`, `role`,
`created_at` и остальные) зарезервированы константой `ProfileFields::RESERVED`:
`upsert()` возвращает `admin.profile_field_reserved`, поэтому `meta_key` в
`user_meta` никогда не совпадает с колонкой `users`.

## users

- `role`: `user`, `moderator`, `editor`, `admin` или slug пользовательской роли
  из настройки `roles.custom`.
- `about` — текст «О себе» для публичной страницы автора (миграция
  `20261213170000`).
- `is_active`: `1` — активен; `0` — не активирован (значение по умолчанию).
- `email` уникален, `password` — хеш.
- `notify_replies` — письма об ответах на комментарии.
- `avatar_id` — ссылка на `media.id` без внешнего ключа (чтобы не плодить цикл).
- `email_verified_at`, `email_verify_hash` — подтверждение адреса.
- `privacy_accepted_at`, `privacy_accepted_ip` — согласие с политикой.
- `deleted_at` — мягкое удаление.

## Служебные таблицы

- `settings` — `setting_key` (первичный ключ) и `setting_value` (текст).
  Доступ: `Settings::value()`, `Settings::flag()`, `Settings::number()`,
  `Settings::setMany()`. Ключи точечные: `site.name`, `comments.enabled`,
  `reactions.guests`; значения по умолчанию — в `Settings::DEFAULTS`.
- `section_moderators` — модераторы разделов: `user_id` и `category_id` (пара
  уникальна), внешние ключи на `users.id` и `taxonomies.id` с `ON DELETE CASCADE`.
  Доступ: `App\Models\SectionModerator` и `App\Services\Security\SectionModerators`.
- `post_revisions` — снимки записи, `reason`: `create`, `save`, `restore`, `autosave`.
- `post_views_daily` — просмотры по дням, первичный ключ `(post_id, day)`, `views` — счётчик
  за день; `post_id` — внешний ключ на `posts.id` с `ON DELETE CASCADE`. Учёт ведёт
  `App\Services\Analytics\EntryViews::record()` (раз в сутки на посетителя по cookie
  `mts_seen`, без ботов и авторизованных; итог дублируется в `posts.views`).
- `post_autosaves` — черновик редактора: одна строка на пару `(post_id, user_id)`, первичный
  ключ составной; `post_id` — внешний ключ на `posts.id` с `ON DELETE CASCADE`. Черновик без
  блоков не применяется.
- `audit_logs` — действия в админке: `action`, `category`, `payload` (JSON),
  `user_id` с `ON DELETE SET NULL`.
- `rate_limits` — окно и счётчик запросов по `identifier` + `endpoint_action`.
  Окна фиксированные (`floor(time()/N)*N`), инкремент атомарный
  (`INSERT ... ON DUPLICATE KEY UPDATE`), старые окна чистит обслуживание.
- `password_resets` — селектор и хеш токена, сам токен не хранится.
- `user_bans` — история блокировок с `expires_at` и `unbanned_at`.

В базе, где проект долго разрабатывался, могут остаться таблицы от прежних
версий: `auth_attempts`, `banned_ips`, `email_activations`,
`remember_tokens`, `phinxlog`. Код их не использует, в чистой установке их нет —
на схему блога они не влияют. (`user_meta` — наоборот, теперь рабочая таблица.)

## Как добавлять данные

В примерах используются `App\Models\Entry`, `App\Models\Taxonomy`, `App\Models\Media`
и `Hleb\Static\DB`.

### Запись с контентом

```php
use App\Models\Entry;

$id = Entry::createPost([
    'type' => 'post',
    'status' => 'published',
    'title' => 'Заголовок',
    'slug' => Entry::uniqueSlug('Заголовок'),
    'excerpt' => 'Короткое описание',
    'content_json' => $json,      // EditorJS-JSON, см. выше
    'author_id' => $adminId,
    'published_at' => date('Y-m-d H:i:s'),
    'in_sitemap' => 1,
]);
```

`createPost()` сам заполнит `search_text` и `reading_minutes`. Если контент
пришёл извне, прогоните его через `App\Services\Content\EditorJsSanitizer`,
иначе в базе окажутся блоки, которые рендерер не знает.

### Категория и теги

```php
$categoryId = Taxonomy::createTaxonomy(Taxonomy::CATEGORY, 'Новости', 'news');
$tagIds = [Taxonomy::createTaxonomy(Taxonomy::TAG, 'HLEB2', 'hleb2')];

// Связи перезаписываются целиком — как это делает syncTaxonomies().
DB::run("DELETE FROM `term_relationships` WHERE `post_id` = ?", [$id]);
foreach (array_merge([$categoryId], $tagIds) as $taxonomyId) {
    DB::run(
        "INSERT IGNORE INTO `term_relationships` (`post_id`, `taxonomy_id`) VALUES (?, ?)",
        [$id, $taxonomyId]
    );
}
```

В админке ту же работу делает `EntryFormService::syncTaxonomies($postId, $categoryId, $tags)`:
связи удаляются и вставляются заново, а тег по имени создаётся автоматически.
Если вызываете сервис из скрипта, ему нужен объект запроса и замыкание-переводчик
(см. `app/Controllers/Admin/EntryController.php:36`) — в одноразовом импорте проще
повторить эти две операции, как в примере выше.

### Картинка

```php
$image = (new \App\Services\Images\ImageProcessor())->storeUpload($file);
$mediaId = Media::create([
    'purpose' => 'post',
    'path' => $image['path'],
    'mime' => $image['mime'],
    'width' => $image['width'],
    'height' => $image['height'],
    'bytes' => $image['bytes'],
    'alt' => 'Подпись',
]);
```

`path` уникален: повторная вставка того же файла даст ошибку уникального ключа.

### Что не делать

- Не писать в `content_json` сырой HTML — рендерер ждёт JSON с блоками.
- Не заполнять `search_text` и `reading_minutes` вручную — есть методы.
- Не вставлять теги и категории прямыми `INSERT` в `taxonomies` без проверки
  `slug`: он уникален глобально, а не в рамках `taxonomy`.
- Не писать в `migrations` (таблица HLEB-миграций) и в устаревшую `phinxlog`.
- Не удалять строки из `media`, пока файл используется как обложка или аватар:
  сначала проверьте `Media::usedInPosts()` и `Media::usedAsAvatar()`.

## Проверка после импорта

1. Число строк совпадает с источником: `SELECT COUNT(*) FROM posts WHERE deleted_at IS NULL`.
2. У опубликованных записей непустые `slug`, `search_text`, `reading_minutes`.
3. У каждой записи есть автор и, если нужна, обложка: `author_id`, `cover_id`.
4. Страницы открываются по адресам, `sitemap.xml` содержит нужные записи.
5. Поиск находит текст из середины записи.
