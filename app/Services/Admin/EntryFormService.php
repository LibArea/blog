<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Bootstrap\BaseContainer;
use App\Contracts\Request;
use App\Services\Content\EditorJsSanitizer;
use App\Services\Content\EntryAccess;
use App\Services\Content\EntryTaxonomies;
use App\Services\I18n\ContentI18n;
use App\Services\I18n\Locales;
use App\Services\Security\Csrf;
use App\Services\Settings\BlogMode;

/**
 * Разбор и проверка форм записей и страниц.
 *
 * Собирает данные из запроса, нормализует контент, синхронизирует
 * таксономии и пункт меню, показывает флеш-сообщения об отложенной публикации.
 */
final class EntryFormService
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
            BaseContainer::instance()->appSession()->setFlash('admin_error', ($this->t)('error.session_expired'));
            BaseContainer::instance()->appRedirect()->to(route('admin.dashboard'));
            throw new \RuntimeException('Редирект не выполнен.');
        }

        $title = trim($this->rawPost('title'));
        $slug = trim($this->rawPost('slug'));
        $status = $this->rawPost('status');
        $contentJson = $this->contentJson();
        if ($this->contentError !== null) {
            $this->failContent($title, $id, $id === null ? route('admin.entries.create') : route('admin.entries.edit', ['id' => $id]));
        }
        $tagsRaw = trim($this->rawPost('tags'));
        $categoryId = $this->request->post('category_id')->asPositiveInt();
        $coverId = $this->request->post('cover_id')->asPositiveInt();

        if ($title === '') {
            BaseContainer::instance()->appSession()->setFlash('admin_error', ($this->t)('admin.title_required'));
            BaseContainer::instance()->appRedirect()->to($id === null ? route('admin.entries.create') : route('admin.entries.edit', ['id' => $id]));
        }

        $locale = $this->localeValue($id);
        $categoryId = BaseContainer::instance()->taxonomy()->categoryForLocale($categoryId, $locale);

        // Slug из заголовка, если не задан; системные пути и уникальность в языке.
        $slug = BaseContainer::instance()->entry()->uniqueSlug($slug !== '' ? $slug : $title, $id, $locale);

        $status = in_array($status, ['draft', 'published'], true) ? $status : 'draft';
        $publishedAt = $this->publishedAt($status);
        $visibility = $this->visibilityFields(
            $id,
            $id === null ? route('admin.entries.create') : route('admin.entries.edit', ['id' => $id])
        );

        if (BlogMode::paidPostsEnabled()) {
            $price = EntryAccess::parsePriceInput($this->rawPost('price'));
            if ($price === null || ($price > 0 && $price < EntryAccess::MIN_PRICE)) {
                BaseContainer::instance()->appSession()->setFlash('admin_error', ($this->t)('admin.post_price_invalid'));
                BaseContainer::instance()->appRedirect()->to($id === null ? route('admin.entries.create') : route('admin.entries.edit', ['id' => $id]));
                throw new \RuntimeException('Редирект не выполнен.');
            }
            $currency = EntryAccess::normalizeCurrency($this->rawPost('currency'));
        } else {
            // В коллективном режиме платные статьи отключены: новым записям
            // цена не нужна, а у существующих сохраняем прежнюю на случай
            // возврата в личный режим.
            $existing = $id !== null
                ? BaseContainer::instance()->entryAdminQuery()->findForEdit($id)
                : null;
            $price = $existing !== null ? EntryAccess::price($existing) : 0;
            $currency = $existing !== null ? EntryAccess::currency($existing) : 'RUB';
        }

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
            'publish_now' => $status === 'published' && trim($this->rawPost('published_at')) === '',
            'category_id' => $categoryId,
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
            $existing = Locales::canonical((string) (BaseContainer::instance()->entryAdminQuery()->findForEdit($id)['locale'] ?? ''));
            if ($existing !== null) {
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
        $visibility = EntryAccess::normalizeVisibility($this->rawPost('visibility'));

        if ($visibility !== EntryAccess::PASSWORD) {
            return ['visibility' => $visibility, 'password_hash' => null];
        }

        $existing = '';
        if ($id !== null && $id > 0) {
            try {
                $existing = BaseContainer::instance()->entryAdminQuery()->passwordHash($id);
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
            BaseContainer::instance()->appSession()->setFlash('admin_error', ($this->t)('admin.post_password_required'));
            BaseContainer::instance()->appRedirect()->to($back);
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

        $rows = BaseContainer::instance()->taxonomy()->forPostAllTypes($postId);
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
        (new EntryTaxonomies(BaseContainer::instance()->taxonomy()))->sync($postId, $categoryId, $tags, $locale);
    }

    /**
     * Проверка полей страницы.
     *
     * @return array<string, mixed>
     */
    public function validatePageData(?int $id = null): array
    {
        if (!Csrf::validate($this->request->post('csrf')->asString())) {
            BaseContainer::instance()->appSession()->setFlash('admin_error', ($this->t)('error.session_expired'));
            BaseContainer::instance()->appRedirect()->to(route('admin.pages.index'));
            throw new \RuntimeException('Редирект не выполнен.');
        }

        $title = trim($this->rawPost('title'));
        if ($title === '') {
            BaseContainer::instance()->appSession()->setFlash('admin_error', ($this->t)('admin.page_need_title'));
            BaseContainer::instance()->appRedirect()->to($id === null ? route('admin.pages.create') : route('admin.pages.edit', ['id' => $id]));
        }

        $locale = $this->localeValue($id);
        $slugText = trim($this->rawPost('slug'));
        $slug = BaseContainer::instance()->entry()->uniqueSlug($slugText !== '' ? $slugText : $title, $id, $locale);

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
            BaseContainer::instance()->appSession()->setFlash('admin_error', ($this->t)('error.session_expired'));
            BaseContainer::instance()->appRedirect()->to($back);
            throw new \RuntimeException('Редирект не выполнен.');
        }

        $title = trim($this->rawPost('title'));
        if ($title === '') {
            BaseContainer::instance()->appSession()->setFlash('admin_error', ($this->t)('admin.title_required'));
            BaseContainer::instance()->appRedirect()->to($back);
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
            'slug' => BaseContainer::instance()->entry()->uniqueSlug($slugInput !== '' ? $slugInput : $title, $id),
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
     * Управляемый пункт привязан к группе переводов страницы: смена адреса
     * у любого перевода обновляет один общий пункт, а ручной пункт с таким же
     * адресом не затрагивается.
     *
     * @param array<string, mixed> $data
     */
    public function syncPageMenu(int $id, array $data): void
    {
        $slug = (string) ($data['slug'] ?? '');
        if ($slug === '') {
            return;
        }

        $container = BaseContainer::instance();
        $group = $container->entry()->ensureTranslationGroup($id);
        $entryGroup = $group !== '' ? $group : null;
        $url = '/' . $slug;
        $wantsMenu = $this->request->post('in_menu')->asString() === '1';

        $existing = $entryGroup !== null ? $container->menuItem()->findByGroup($entryGroup) : null;

        if ($wantsMenu) {
            $label = mb_substr((string) ($data['title'] ?? ''), 0, 100) ?: $slug;

            if ($existing !== null) {
                $container->menuItem()->update((int) $existing['id'], $label, $url, (bool) $existing['is_active']);
            } else {
                $container->menuItem()->create($label, $url, true, $entryGroup);
            }

            return;
        }

        if ($existing !== null) {
            $container->menuItem()->delete((int) $existing['id']);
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

        BaseContainer::instance()->appSession()->setFlash('admin', ($this->t)('admin.post_scheduled_flash', [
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

        BaseContainer::instance()->entryAutosave()->save($postId, [
            'title' => $this->rawPost('title'),
            'excerpt' => trim($this->rawPost('excerpt')) ?: null,
            'content_json' => $contentJson,
        ], $userId);

        return ['ok' => 1, 'saved_at' => date('H:i:s')];
    }

    /**
     * Показать причину отказа в содержимом и вернуть в форму. Последний
     * пригодный черновик редактора не перезаписывается повреждённым вводом.
     */
    private function failContent(string $title, ?int $postId, string $back): never
    {
        $key = match ($this->contentError) {
            'empty' => 'admin.content_empty',
            'too_big' => 'admin.content_too_big',
            'too_many_blocks' => 'admin.content_too_many_blocks',
            default => 'admin.content_invalid',
        };

        BaseContainer::instance()->appSession()->setFlash('admin_error', ($this->t)($key));
        BaseContainer::instance()->appRedirect()->to($back);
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
