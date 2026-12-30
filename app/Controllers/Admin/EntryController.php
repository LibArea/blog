<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Taxonomy;
use App\Services\Admin\EntryAdminService;
use App\Services\Auth\AuthService;
use App\Services\Content\EntrySaveEvents;
use App\Services\Content\EntryTypes;
use App\Services\Settings\BlogMode;
use App\Services\EditorJs\EmbedResolver;
use App\Services\EditorJs\EntryLinkResolver;
use App\Services\Http\BinaryResponse;
use App\Services\I18n\ContentI18n;
use App\Services\Pagination\Paginator;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Админка: записи — список, создание, правка и автосохранение.
 * Массовые действия, корзина и экспорт — в EntryActionsController.
 */
final class EntryController extends Controller
{
    use AdminHelpers;

    /** Список постов (админка). */
    public function index(): string
    {
        $limit = 50;
        $params = $this->adminListParams('post', $limit);
        $query = $params['query'];
        $status = $params['status'];
        $authorId = $params['authorId'];
        $sectionIds = $params['sectionIds'];
        $localeFilter = $this->adminLocaleFilter();
        $missing = $localeFilter === 'missing';
        $locale = $localeFilter === 'all' || $localeFilter === '' ? null : ($missing ? ContentI18n::defaultLocale() : $localeFilter);

        // «Удалённые» — та же страница, но из мягко удалённых записей.
        $deleted = $status === 'deleted';
        if ($deleted) {
            [$posts, $total] = $this->container->entryAdminQuery()->trashedPage($limit, $params['offset'], $authorId, 'post', $sectionIds, $locale, $missing);
        } else {
            [$posts, $total] = $this->container->entryAdminQuery()->adminPage('post', $query, $status, $limit, $params['offset'], $authorId, $sectionIds, $locale, $missing);
        }

        $scheduledUpcoming = $deleted ? [] : $this->container->entryAdminQuery()->scheduledUpcoming(7, 10, $authorId);
        foreach ($scheduledUpcoming as &$scheduledRow) {
            $scheduledRow['admin_url'] = EntryTypes::adminRecordUrl(
                (string) ($scheduledRow['type'] ?? 'post'),
                (int) $scheduledRow['id']
            );
        }
        unset($scheduledRow);

        return $this->adminRender('admin/entries/index', [
            'title' => $this->t('admin.posts_title'),
            'active' => 'posts',
            'posts' => $posts,
            'query' => $query,
            'status' => $status,
            'localeFilter' => $localeFilter,
            'contentLocales' => ContentI18n::contentLocales(),
            'translationsEnabled' => ContentI18n::enabled() && count(ContentI18n::contentLocales()) > 1,
            'counts' => $this->container->entryAdminQuery()->adminCounts('post', $authorId, $sectionIds, $locale, $missing),
            'translationLocalesByGroup' => $this->container->entryAdminQuery()->translationLocalesByGroup($posts, 'post'),
            'total' => $total,
            'page' => $params['page'],
            'last_page' => Paginator::lastPageFor($total, $limit),
            'hasMore' => count($posts) === $limit,
            'scheduledUpcoming' => $scheduledUpcoming,
            'csrf' => Csrf::token(),
        ]);
    }

    /** Форма создания поста. */
    public function create(): string
    {
        $this->authorizeCreate('post');

        $categoriesByLocale = [];
        foreach (ContentI18n::contentLocales() as $code) {
            $categoriesByLocale[$code] = array_map(
                static fn (array $cat): array => ['id' => (int) $cat['id'], 'name' => (string) $cat['name']],
                $this->container->taxonomy()->all(Taxonomy::CATEGORY, $code)
            );
        }
        $categories = $categoriesByLocale[ContentI18n::defaultLocale()] ?? [];

        return $this->adminRender('admin/entries/edit', [
            'title' => $this->t('admin.post_new_title'),
            'active' => 'posts',
            'post' => null,
            'categories' => $categories,
            'categoriesByLocale' => $categoriesByLocale,
            'mediaList' => $this->mediaListForForm(),
            'currentCover' => 0,
            'paid_posts_enabled' => BlogMode::paidPostsEnabled(),
            ...$this->contentFormContext(),
            ...$this->translationContext(),
        ]);
    }

    /** Сохранение нового поста (POST). */
    public function store(): void
    {
        $this->authorizeCreate('post');

        if (!$this->allowCreateRate('post', route('admin.entries.create'))) {
            return;
        }

        $data = $this->forms()->validatePostData();
        $data['cover_id'] = $this->filterCoverId(isset($data['cover_id']) ? (int) $data['cover_id'] : null);
        $authorId = (int) ($this->container->auth())->id();

        $id = (new EntryAdminService($this->forms(), $this->container->entryPersistence()))->create($data, $authorId);

        $this->container->entrySaveEvents()->dispatch($id, $data, true, webmention: true);

        $this->container->appSession()->setFlash('admin', $this->t('admin.post_created'));
        $this->forms()->flashSchedule($data);
        $this->container->appRedirect()->to(route('admin.entries.edit', ['id' => $id]));
    }

    /** Форма редактирования поста. */
    public function edit(int $id): string
    {
        $post = $this->container->entryAdminQuery()->findForEdit($id);

        if ($post === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $type = (string) ($post['type'] ?? '');
        if ($type !== 'post') {
            $this->authorizePost($post);
            $this->container->appRedirect()->to(match ($type) {
                'page' => route('admin.pages.edit', ['id' => $id]),
                default => route('admin.type.edit', ['type' => $type, 'id' => $id]),
            });

            return '';
        }

        $this->authorizePost($post);

        $currentCategory = null;
        $postLocale = (string) ($post['locale'] ?? '');
        $allCategories = $this->container->taxonomy()->all(Taxonomy::CATEGORY, $postLocale);

        // Возвращаем в форму категорию и теги (MPTT/плоские связи).
        $postTaxIds = $this->forms()->postTaxonomyIds($id);
        $resolvedCategoryIds = [];
        foreach ($postTaxIds['categories'] as $catId) {
            $resolved = $this->container->taxonomy()->categoryForLocale((int) $catId, $postLocale);
            if ($resolved !== null) {
                $resolvedCategoryIds[] = $resolved;
            }
        }
        foreach ($allCategories as $cat) {
            if (in_array((int) $cat['id'], $resolvedCategoryIds, true)) {
                $currentCategory = $cat['id'];
                break;
            }
        }

        return $this->adminRender('admin/entries/edit', [
            'title' => $this->t('admin.post_edit_title'),
            'active' => 'posts',
            'post' => $post,
            'categories' => $allCategories,
            'currentCategory' => $currentCategory,
            'postTags' => $postTaxIds['tags'],
            'mediaList' => $this->mediaListForForm(),
            'currentCover' => (int) ($post['cover_id'] ?? 0),
            'paid_posts_enabled' => BlogMode::paidPostsEnabled(),
            'revisions' => $this->container->entryRevision()->forPost($id, 10),
            'autosave' => $this->container->entryAutosave()->get($id, ($this->container->auth())->id()),
            'preview_url' => $this->container->entry()->previewUrl($id),
            ...$this->contentFormContext($id),
            ...$this->translationContext($post),
        ]);
    }

    /** Обновление поста (POST). */
    public function update(int $id): void
    {
        $post = $this->container->entryAdminQuery()->findForEdit($id);

        if ($post === null || (string) ($post['type'] ?? '') !== 'post') {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->authorizePost($post);

        $forms = $this->forms();
        $data = $forms->validatePostData($id);
        $data['cover_id'] = $this->filterCoverId(isset($data['cover_id']) ? (int) $data['cover_id'] : null, $post);

        // Если поле редактора вообще не передано, сохраняем прежнее тело.
        // Пустой ответ и явную очистку разбирает EntryFormService.
        if ($forms->contentState() === 'absent' && (string) ($post['content_json'] ?? '') !== '') {
            $data['content_json'] = $post['content_json'];
        }

        $versionField = trim((string) $this->request()->post('version')->asString());
        $expectedVersion = $versionField !== '' ? (int) $versionField : null;
        $userId = (int) ($this->container->auth())->id();
        $service = new EntryAdminService($forms, $this->container->entryPersistence());

        $updated = $service->update($id, $post, $data, $expectedVersion, $userId);

        if (!$updated) {
            // Присланный вариант сохраняем в автосохранении этого редактора,
            // чтобы его можно было сравнить с новой версией и восстановить.
            $service->saveConflictAutosave($id, $data, $userId);
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.post_version_conflict'));
            $this->container->appRedirect()->to(route('admin.entries.edit', ['id' => $id]));

            return;
        }

        // Очищаем только черновик этого редактора — чужие автосохранения не трогаем.
        $this->container->entryAutosave()->clear($id, $userId);

        $this->container->entrySaveEvents()->dispatch($id, $data, false, webmention: true);

        Audit::log('post.update', 'post', $id);

        $savedMessage = $this->t('admin.post_saved');
        if ($forms->contentState() === 'clear') {
            $savedMessage .= ' ' . $this->t('admin.content_cleared');
        }
        $this->container->appSession()->setFlash('admin', $savedMessage);
        $forms->flashSchedule($data);
        $this->container->appRedirect()->to(route('admin.entries.edit', ['id' => $id]));
    }

    /** Создать черновик перевода записи (POST). */
    public function translate(int $id): void
    {
        $post = $this->container->entryAdminQuery()->findForEdit($id);
        if ($post === null || (string) ($post['type'] ?? '') !== 'post') {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }
        $this->authorizePost($post);
        $this->authorizeCreate('post');

        $locale = trim((string) $this->request()->post('locale')->asString());
        if (!\App\Services\I18n\ContentI18n::enabled()) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.translations_disabled'));
            $this->container->appRedirect()->to(route('admin.entries.edit', ['id' => $id]));

            return;
        }

        try {
            $result = (new EntryAdminService($this->forms(), $this->container->entryPersistence()))->createTranslation($id, $locale, (int) ($this->container->auth())->id());
        } catch (\InvalidArgumentException) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.translation_locale_invalid'));
            $this->container->appRedirect()->to(route('admin.entries.edit', ['id' => $id]));

            return;
        }

        if ($result['id'] < 1) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }
        Audit::log('post.translate', 'post', $result['id'], ['source_id' => $id, 'locale' => $locale, 'created' => $result['created']]);
        $this->container->appSession()->setFlash('admin', $this->t($result['created'] ? 'admin.translation_created' : 'admin.translation_exists'));
        $this->container->appRedirect()->to(route('admin.entries.edit', ['id' => $result['id']]));
    }

    /** Автосохранение черновика из редактора (JSON). */
    public function autosave(int $id): string
    {
        $this->response()->setHeader('Content-Type', 'application/json; charset=utf-8');

        $autosaveRow = $this->container->entryAdminQuery()->accessRow($id);
        if ($autosaveRow === null) {
            return (string) json_encode(['ok' => 0, 'message' => $this->t('error.404.title')]);
        }
        if (!$this->canManagePost($autosaveRow)) {
            return (string) json_encode(['ok' => 0, 'message' => $this->t('error.403.title')]);
        }

        return (string) json_encode($this->forms()->autosave($id, (int) ($this->container->auth())->id()));
    }

    /** Сменить секретную ссылку предпросмотра (POST). Старый токен перестаёт действовать. */
    public function rotatePreview(int $id): void
    {
        $post = $this->container->entryAdminQuery()->findForEdit($id);

        if ($post === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->authorizePost($post);

        $this->container->entry()->rotatePreviewToken($id);
        Audit::log('post.preview_rotate', 'post', $id);
        $this->container->appSession()->setFlash('admin', $this->t('admin.preview_rotated'));

        $type = (string) ($post['type'] ?? 'post');
        if ($type === 'post') {
            $this->container->appRedirect()->to(route('admin.entries.edit', ['id' => $id]));
        } elseif ($type === 'page') {
            $this->container->appRedirect()->to(route('admin.pages.edit', ['id' => $id]));
        } else {
            $this->container->appRedirect()->to(route('admin.type.edit', ['type' => $type, 'id' => $id]));
        }
    }

    /** Данные карточки статьи по ссылке для блока EditorJS (JSON). */
    public function linkPreview(): void
    {
        $this->authorizeCreate('post');

        $param = $this->request()->get('url');
        $url = $param !== null ? $param->value() : '';
        $url = is_string($url) ? $url : (is_scalar($url) ? (string) $url : '');

        if (trim($url) === '') {
            $payload = ['ok' => false, 'error' => 'invalid'];
        } else {
            $post = (new EntryLinkResolver())->resolve($url);
            $payload = $post === null
                ? ['ok' => false, 'error' => 'not_found']
                : ['ok' => true, 'post' => $post];
        }

        // BinaryResponse: в режиме отладки фреймворк не допишет панель в JSON.
        BinaryResponse::send(
            $this->json($payload),
            'application/json; charset=utf-8',
            ['Cache-Control' => 'no-store']
        );
    }

    /** GET /admin/entries/embed-preview?url=... — параметры iframe для блока «Встройка» (JSON). */
    public function embedPreview(): void
    {
        $this->authorizeCreate('post');

        $param = $this->request()->get('url');
        $url = $param !== null ? $param->value() : '';
        $url = is_string($url) ? $url : (is_scalar($url) ? (string) $url : '');

        if (trim($url) === '') {
            $payload = ['ok' => false, 'error' => 'invalid'];
        } else {
            $embed = (new EmbedResolver())->resolve($url);
            $payload = $embed === null
                ? ['ok' => false, 'error' => 'unsupported']
                : ['ok' => true, 'embed' => $embed];
        }

        BinaryResponse::send(
            $this->json($payload),
            'application/json; charset=utf-8',
            ['Cache-Control' => 'no-store']
        );
    }
}
