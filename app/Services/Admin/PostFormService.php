<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\MenuItem;
use App\Models\Post;
use App\Models\PostAdminQuery;
use App\Models\PostAutosave;
use App\Models\Taxonomy;
use App\Contracts\Request;
use App\Models\Redirect;
use App\Models\Session;
use App\Services\Auth\AuthService;
use App\Services\Content\EditorJsSanitizer;
use App\Services\Content\PostAccess;
use App\Services\I18n\ContentI18n;
use App\Services\I18n\Locales;
use App\Services\Security\Csrf;

/**
 * Разбор и проверка форм записей и страниц.
 *
 * Собирает данные из запроса, нормализует контент, синхронизирует
 * таксономии и пункт меню, показывает флеш-сообщения об отложенной публикации.
 */
final class PostFormService
{
    /** @var \Closure(string, array<string, mixed>=): string */
    private \Closure $t;

    /** Причина отказа разбора контента: empty | too_big | too_many_blocks | invalid | no_blocks. */
    private ?string $contentError = null;

    /** Состояние тела из формы: absent | empty | invalid | clear | present. */
    private string $contentState = 'absent';

    /**
     * @param \Closure(string, array<string, mixed>=): string $translator
     */
    public function __construct(
        private readonly Request $request,
        \Closure $translator,
    ) {
        $this->t = $translator;
    }

    /** Значение обычного текстового поля без HTML-преобразования. */
    private function rawPost(string $field): string
    {
        $value = $this->request->post($field)->value();

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @return array<string, mixed>
     */
    public function validatePostData(?int $id = null): array
    {
        if (!Csrf::validate($this->request->post('csrf')->asString())) {
            Session::setFlash('admin_error', ($this->t)('error.session_expired'));
            Redirect::to(route('admin.dashboard'));
            throw new \RuntimeException('Редирект не выполнен.');
        }

        $title = trim($this->rawPost('title'));
        $slug = trim($this->rawPost('slug'));
        $status = $this->rawPost('status');
        $contentJson = $this->contentJson();
        if ($this->contentError !== null) {
            $this->failContent($title, $id, $id === null ? route('admin.posts.create') : route('admin.posts.edit', ['id' => $id]));
        }
        $tagsRaw = trim($this->rawPost('tags'));
        $categoryId = $this->request->post('category_id')->asPositiveInt();
        $coverId = $this->request->post('cover_id')->asPositiveInt();

        if ($title === '') {
            Session::setFlash('admin_error', ($this->t)('admin.title_required'));
            Redirect::to($id === null ? route('admin.posts.create') : route('admin.posts.edit', ['id' => $id]));
        }

        $locale = $this->localeValue($id);

        // Slug из заголовка, если не задан; системные пути и уникальность в языке.
        $slug = Post::uniqueSlug($slug !== '' ? $slug : $title, $id, $locale);

        $status = in_array($status, ['draft', 'published'], true) ? $status : 'draft';
        $publishedAt = $this->publishedAt($status);
        $visibility = $this->visibilityFields(
            $id,
            $id === null ? route('admin.posts.create') : route('admin.posts.edit', ['id' => $id])
        );

        $price = PostAccess::parsePriceInput($this->rawPost('price'));
        if ($price === null || ($price > 0 && $price < PostAccess::MIN_PRICE)) {
            Session::setFlash('admin_error', ($this->t)('admin.post_price_invalid'));
            Redirect::to($id === null ? route('admin.posts.create') : route('admin.posts.edit', ['id' => $id]));
            throw new \RuntimeException('Редирект не выполнен.');
        }
        $currency = PostAccess::normalizeCurrency($this->rawPost('currency'));

        // Список тегов: строки через запятую.
        $tags = $tagsRaw === '' ? [] : array_values(array_filter(array_map(
            static fn (string $t) => trim($t),
            explode(',', $tagsRaw)
        )));

        return [
            'type' => 'post',
            'locale' => $locale,
            'status' => $status,
            'visibility' => $visibility['visibility'],
            'password_hash' => $visibility['password_hash'],
            'price' => $price,
            'currency' => $currency,
            'title' => $title,
            'slug' => $slug,
            'excerpt' => trim($this->rawPost('excerpt')) ?: null,
            'content_json' => $contentJson !== '' ? $contentJson : null,
            'published_at' => $publishedAt,
            'category_id' => $categoryId > 0 ? $categoryId : null,
            'cover_id' => $coverId > 0 ? $coverId : null,
            'tags' => $tags,
            'seo_title' => trim($this->rawPost('seo_title')) ?: null,
            'seo_description' => trim($this->rawPost('seo_description')) ?: null,
            'is_pinned' => $this->request->post('is_pinned')->asString() === '1' ? 1 : 0,
            'comments_closed' => $this->request->post('comments_closed')->asString() === '1' ? 1 : 0,
        ];
    }

    /**
     * Язык записи из формы: только из включённых языков контента.
     *
     * У существующей записи язык неизменяем: переключение языка в админке
     * открывает или создаёт отдельный перевод, а не переписывает locale
     * исходного материала.
     */
    private function localeValue(?int $id): string
    {
        $allowed = ContentI18n::contentLocales();

        if ($id !== null) {
            $existing = Locales::canonical((string) (PostAdminQuery::findForEdit($id)['locale'] ?? ''));
            if ($existing !== null && in_array($existing, $allowed, true)) {
                return $existing;
            }

            return ContentI18n::defaultLocale();
        }

        $posted = Locales::canonical($this->rawPost('locale'));
        if ($posted !== null && in_array($posted, $allowed, true)) {
            return $posted;
        }

        return ContentI18n::defaultLocale();
    }

    /**
     * Видимость и хеш пароля из формы записи/страницы.
     *
     * @return array{visibility:string,password_hash:?string}
     */
    private function visibilityFields(?int $id, string $back): array
    {
        $visibility = PostAccess::normalizeVisibility($this->rawPost('visibility'));

        if ($visibility !== PostAccess::PASSWORD) {
            return ['visibility' => $visibility, 'password_hash' => null];
        }

        $existing = '';
        if ($id !== null && $id > 0) {
            try {
                $existing = PostAdminQuery::passwordHash($id);
            } catch (\Throwable) {
                $existing = '';
            }
        }

        $new = $this->rawPost('password');
        $remove = $this->rawPost('remove_password') === '1';
        $hash = null;

        if (!$remove && $new !== '') {
            $hash = password_hash($new, PASSWORD_DEFAULT);
        } elseif (!$remove && $existing !== '') {
            $hash = $existing;
        }

        if ($hash === null) {
            Session::setFlash('admin_error', ($this->t)('admin.post_password_required'));
            Redirect::to($back);
            throw new \RuntimeException('Редирект не выполнен.');
        }

        return ['visibility' => $visibility, 'password_hash' => $hash];
    }


    /** id таксономий поста: categories[] и массив имён тегов.
     * @return array{categories: array<int, int>, tags: array<int, string>}
     */
    public function postTaxonomyIds(int $postId): array
    {
        $cats = [];
        $tags = [];

        $rows = Taxonomy::forPostAllTypes($postId);
        foreach ($rows as $row) {
            if ($row['taxonomy'] === 'category') {
                $cats[] = (int) $row['id'];
            } else {
                $tags[] = $row['name'];
            }
        }

        return ['categories' => $cats, 'tags' => $tags];
    }


    /** Синхронизация категории и тегов поста.
     * @param array<int, string> $tags
     */
    public function syncTaxonomies(int $postId, ?int $categoryId, array $tags, ?string $locale = null): void
    {
        $locale = \App\Services\I18n\Locales::canonical((string) ($locale ?? '')) ?? ContentI18n::defaultLocale();
        Taxonomy::detachAll($postId);

        // Теги: создать при отсутствии и привязать (без дублей по одному id).
        $termIds = [];
        if ($categoryId !== null) {
            $termIds[$categoryId] = true;
        }

        foreach ($tags as $tagName) {
            if ($tagName === '') {
                continue;
            }
            $tag = Taxonomy::findBySlugExact(Taxonomy::TAG, Post::makeSlug($tagName), $locale);
            if ($tag === null) {
                $tid = Taxonomy::createTaxonomy(Taxonomy::TAG, $tagName, null, null, null, null, null, $locale);
            } else {
                $tid = (int) $tag['id'];
            }
            if ($tid > 0) {
                $termIds[$tid] = true;
            }
        }

        Taxonomy::attach($postId, array_keys($termIds));
    }

    /**
     * Проверка полей страницы.
     *
     * @return array<string, mixed>
     */
    public function validatePageData(?int $id = null): array
    {
        if (!Csrf::validate($this->request->post('csrf')->asString())) {
            Session::setFlash('admin_error', ($this->t)('error.session_expired'));
            Redirect::to(route('admin.pages.index'));
            throw new \RuntimeException('Редирект не выполнен.');
        }

        $title = trim($this->rawPost('title'));
        if ($title === '') {
            Session::setFlash('admin_error', ($this->t)('admin.page_need_title'));
            Redirect::to($id === null ? route('admin.pages.create') : route('admin.pages.edit', ['id' => $id]));
        }

        $locale = $this->localeValue($id);
        $slugText = trim($this->rawPost('slug'));
        $slug = Post::uniqueSlug($slugText !== '' ? $slugText : $title, $id, $locale);

        $status = $this->rawPost('status');
        $status = in_array($status, ['published', 'draft'], true) ? $status : 'draft';
        $visibility = $this->visibilityFields(
            $id,
            $id === null ? route('admin.pages.create') : route('admin.pages.edit', ['id' => $id])
        );

        $seoTitle = trim($this->rawPost('seo_title'));
        $seoDescription = trim($this->rawPost('seo_description'));
        $contentJson = $this->contentJson();
        if ($this->contentError !== null) {
            $this->failContent($title, $id, $id === null ? route('admin.pages.create') : route('admin.pages.edit', ['id' => $id]));
        }

        return [
            'locale' => $locale,
            'title' => mb_substr($title, 0, 200),
            'slug' => $slug,
            'excerpt' => null,
            'content_json' => $contentJson,
            'cover_id' => null,
            'seo_title' => $seoTitle === '' ? null : mb_substr($seoTitle, 0, 191),
            'seo_description' => $seoDescription === '' ? null : mb_substr($seoDescription, 0, 255),
            'in_sitemap' => $this->request->post('in_sitemap')->asString() === '1' ? 1 : 0,
            'status' => $status,
            'visibility' => $visibility['visibility'],
            'password_hash' => $visibility['password_hash'],
            'published_at' => $this->publishedAt($status),
        ];
    }

    /**
     * Данные записи произвольного типа (плагин/конфиг) из формы админки.
     *
     * Единая реализация для TypeRecordsController: проверка CSRF, заголовок,
     * уникальный slug, статус, дата публикации, нормализованный контент,
     * категория и теги, обложка, SEO-поля.
     *
     * @return array{
     *     type:string, status:string, title:string, slug:string, excerpt:?string,
     *     content_json:?string, published_at:?string,
     *     category_id:?int, cover_id:?int, tags:list<string>,
     *     seo_title:?string, seo_description:?string, in_sitemap:int
     * }
     */
    public function validateTypedData(string $type, ?int $id = null): array
    {
        $back = $id === null
            ? route('admin.type.create', ['type' => $type])
            : route('admin.type.edit', ['type' => $type, 'id' => $id]);

        if (!Csrf::validate($this->request->post('csrf')->asString())) {
            Session::setFlash('admin_error', ($this->t)('error.session_expired'));
            Redirect::to($back);
            throw new \RuntimeException('Редирект не выполнен.');
        }

        $title = trim($this->rawPost('title'));
        if ($title === '') {
            Session::setFlash('admin_error', ($this->t)('admin.title_required'));
            Redirect::to($back);
            throw new \RuntimeException('Редирект не выполнен.');
        }

        $slugInput = trim($this->rawPost('slug'));
        $status = trim($this->rawPost('status'));
        $status = in_array($status, ['draft', 'published', 'pending'], true) ? $status : 'draft';
        $contentJson = $this->contentJson();
        if ($this->contentError !== null) {
            $this->failContent($title, $id, $back);
        }

        $categoryId = $this->request->post('category_id')->asPositiveInt();
        $coverId = $this->request->post('cover_id')->asPositiveInt();
        $tagsRaw = trim($this->rawPost('tags'));
        $tags = $tagsRaw === '' ? [] : array_values(array_filter(array_map(
            static fn (string $t) => trim($t),
            explode(',', $tagsRaw)
        )));
        $seoTitle = trim($this->rawPost('seo_title'));
        $seoDescription = trim($this->rawPost('seo_description'));

        return [
            'type' => $type,
            'status' => $status,
            'title' => $title,
            'slug' => Post::uniqueSlug($slugInput !== '' ? $slugInput : $title, $id),
            'excerpt' => trim($this->rawPost('excerpt')) ?: null,
            'content_json' => $contentJson,
            'published_at' => $this->publishedAt($status),
            'category_id' => $categoryId > 0 ? $categoryId : null,
            'cover_id' => $coverId > 0 ? $coverId : null,
            'tags' => $tags,
            'seo_title' => $seoTitle === '' ? null : mb_substr($seoTitle, 0, 191),
            'seo_description' => $seoDescription === '' ? null : mb_substr($seoDescription, 0, 255),
            'in_sitemap' => $this->request->post('in_sitemap')->asString() === '1' ? 1 : 0,
        ];
    }

    /**
     * Держать пункт меню в соответствии с галкой «добавить в меню».
     *
     * @param array<string, mixed> $data
     */
    public function syncPageMenu(int $id, array $data, ?string $oldSlug): void
    {
        $slug = (string) ($data['slug'] ?? '');
        if ($slug === '') {
            return;
        }

        $url = '/' . $slug;
        $wantsMenu = $this->request->post('in_menu')->asString() === '1';

        // Если адрес сменился, старый пункт меню надо либо переименовать, либо убрать.
        $existing = MenuItem::findByUrl($url);
        if ($existing === null && $oldSlug !== null) {
            $existing = MenuItem::findByUrl('/' . $oldSlug);
        }

        if ($wantsMenu) {
            $label = mb_substr((string) ($data['title'] ?? ''), 0, 100) ?: $slug;

            if ($existing !== null) {
                MenuItem::update((int) $existing['id'], $label, $url, (bool) $existing['is_active']);
            } else {
                MenuItem::create($label, $url);
            }

            return;
        }

        if ($existing !== null) {
            MenuItem::delete((int) $existing['id']);
        }
    }


    /**
     * Подсказка после сохранения, если публикация отложена на будущую дату.
     *
     * @param array<string, mixed> $data
     */
    public function flashSchedule(array $data): void
    {
        if (($data['status'] ?? '') !== 'published' || empty($data['published_at'])) {
            return;
        }

        $timestamp = strtotime((string) $data['published_at']);
        if ($timestamp === false || $timestamp <= time()) {
            return;
        }

        Session::setFlash('admin', ($this->t)('admin.post_scheduled_flash', [
            'datetime' => date('d.m.Y H:i', $timestamp),
        ]));
    }

    /**
     * JSON-контент EditorJS из POST.
     *
     * Значение берётся без HTML-экранирования: `asString()` прогоняет данные
     * через hl_clear_tags(), который превращает кавычки в `&quot;` и ломает JSON.
     * Возвращается только корректный JSON с массивом blocks, иначе null.
     */
    public function contentJson(): ?string
    {
        $this->contentError = null;
        $this->contentState = 'absent';
        $raw = $this->request->post('content_json')->value();

        // Поле не передано — форма без редактора: содержимое не трогаем.
        if ($raw === null) {
            return null;
        }

        if (!is_string($raw)) {
            $this->contentState = 'invalid';
            $this->contentError = 'invalid';

            return null;
        }

        $value = trim($raw);
        if ($value === '') {
            // Поле есть, но пустое: сериализация не удалась или форму отправили
            // до заполнения скрытого поля. Это сбой, а не очистка тела.
            $this->contentState = 'empty';
            $this->contentError = 'empty';

            return null;
        }

        $decoded = json_decode($value, true);
        if (!is_array($decoded) || !isset($decoded['blocks']) || !is_array($decoded['blocks'])) {
            $this->contentState = 'invalid';
            $this->contentError = 'invalid';

            return null;
        }

        // Нормализуем блоки до сохранения: неизвестные типы, опасные ссылки
        // и служебные поля в базу не попадают.
        $checked = (new EditorJsSanitizer())->sanitizeChecked($value);
        if ($checked['json'] === null) {
            if ($checked['error'] !== null) {
                $this->contentState = 'invalid';
                $this->contentError = $checked['error'];

                return null;
            }

            // Корректный пустой список блоков — осознанная очистка тела.
            $this->contentState = 'clear';

            return null;
        }

        $this->contentState = 'present';

        return $checked['json'];
    }

    /** Код ошибки разбора контента (null — ошибки нет). */
    public function contentError(): ?string
    {
        return $this->contentError;
    }

    /** Состояние поля content_json: absent | empty | invalid | clear | present. */
    public function contentState(): string
    {
        return $this->contentState;
    }

    /**
     * Выбранные соавторы записи из формы.
     *
     * @return list<int>
     */
    public function coAuthorIds(): array
    {
        $raw = $this->request->post('co_authors')->value();
        if (!is_array($raw)) {
            return [];
        }

        return array_values(array_filter(
            array_map('intval', $raw),
            static fn (int $id): bool => $id > 0
        ));
    }

    /**
     * Сохранить черновик редактора из полей формы.
     *
     * Черновик без тела не сохраняется: иначе он перекрывает осмысленную версию.
     *
     * @return array{ok:int, saved_at?:string, message?:string}
     */
    public function autosave(int $postId, int $userId): array
    {
        $contentJson = $this->contentJson();
        if ($contentJson === null) {
            $errorKey = match ($this->contentError) {
                'too_big' => 'admin.content_too_big',
                'too_many_blocks' => 'admin.content_too_many_blocks',
                'invalid', 'no_blocks' => 'admin.content_invalid',
                'empty' => 'admin.autosave_empty',
                default => 'admin.autosave_empty',
            };

            return ['ok' => 0, 'message' => ($this->t)($errorKey)];
        }

        PostAutosave::save($postId, [
            'title' => (string) $this->request->post('title')->asString(),
            'excerpt' => trim((string) $this->request->post('excerpt')->asString()) ?: null,
            'content_json' => $contentJson,
        ], $userId);

        return ['ok' => 1, 'saved_at' => date('H:i:s')];
    }

    /**
     * Показать причину отказа в содержимом и вернуть в форму, сохранив
     * присланный текст в автосохранении редактора (для существующей записи).
     */
    private function failContent(string $title, ?int $postId, string $back): never
    {
        $raw = $this->request->post('content_json')->value();
        $raw = is_string($raw) ? trim($raw) : '';
        $excerpt = trim($this->rawPost('excerpt')) ?: null;

        if ($postId !== null && $postId > 0 && $raw !== '') {
            PostAutosave::save($postId, [
                'title' => $title,
                'excerpt' => $excerpt,
                'content_json' => $raw,
            ], (int) (new AuthService())->id());
        }

        $key = match ($this->contentError) {
            'empty' => 'admin.content_empty',
            'too_big' => 'admin.content_too_big',
            'too_many_blocks' => 'admin.content_too_many_blocks',
            default => 'admin.content_invalid',
        };

        Session::setFlash('admin_error', ($this->t)($key));
        Redirect::to($back);
        throw new \RuntimeException('Редирект не выполнен.');
    }


    /**
     * Дата публикации из формы: пустое значение при статусе «published» —
     * публикация сейчас (дату ставит база), будущая дата — запись в расписании.
     */
    public function publishedAt(string $status): ?string
    {
        if (!in_array($status, ['published', 'pending'], true)) {
            return null;
        }

        $input = trim($this->rawPost('published_at'));
        if ($input === '') {
            // Дату поставит база (NOW()) — по тем же часам, по которым
            // проверяется публикация.
            return null;
        }

        $timestamp = strtotime($input);

        return $timestamp === false ? null : date('Y-m-d H:i:s', $timestamp);
    }
}
