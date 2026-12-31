<?php

declare(strict_types=1);

namespace Plugins\FrontendPosts;

use App\Services\Content\EntryAccess;
use App\Services\Content\EntryCreator;
use App\Services\Content\EntryTypes;
use App\Services\Content\EntryUpdater;
use App\Services\EditorJs\EmbedResolver;
use App\Services\EditorJs\EntryLinkResolver;
use App\Services\Hooks\Hooks;
use App\Services\Http\BinaryResponse;
use App\Services\I18n\ContentI18n;
use App\Services\Plugins\PluginController;
use App\Services\Security\Audit;
use App\Services\Security\RoleRegistry;
use App\Services\Security\Throttle;
use App\Services\Settings\BlogMode;
use Plugins\FrontendPosts\Concerns\PublishAccessTrait;
use Plugins\FrontendPosts\Concerns\PublishFormTrait;
use Plugins\FrontendPosts\Concerns\PublishPageTrait;

/**
 * Публикация записей с фронта: маршруты, форма, проверка прав и сохранение.
 *
 * Создание записи выполняет общий сервис ядра EntryCreator; собственных таблиц нет.
 * Разбор полей формы — PublishFormTrait, проверки доступа и сохранение —
 * PublishAccessTrait, подписи и рендер страницы — PublishPageTrait.
 */
final class PublishController extends PluginController
{
    use PublishAccessTrait;
    use PublishFormTrait;
    use PublishPageTrait;

    private const FLASH_ERROR = 'frontend_posts_error';
    private const FLASH_SUCCESS = 'frontend_posts_success';

    protected function pluginSlug(): string
    {
        return 'frontend-posts';
    }

    public function index(): string
    {
        $user = $this->requirePublisher();
        if (is_string($user)) {
            return $user;
        }

        $flashError = $this->flashed(self::FLASH_ERROR);
        $publishedSlug = null;
        $publishedId = (int) ($this->request()->get('published')?->asPositiveInt() ?? 0);
        if ($publishedId > 0) {
            $row = $this->container->entryAdminQuery()->findById($publishedId);
            if (
                $row !== null
                && (int) ($row['author_id'] ?? 0) === (int) ($user['id'] ?? 0)
                && (string) ($row['status'] ?? '') === 'published'
                && !$this->isScheduledRow($row)
            ) {
                $publishedSlug = (string) ($row['slug'] ?? '');
            }
        }

        return $this->renderPage(array_merge($this->pageData($user), [
            'errors' => $flashError !== null ? [$flashError] : [],
            'success' => $this->flashed(self::FLASH_SUCCESS),
            'published_slug' => $publishedSlug,
        ]));
    }

    /** Подсказки существующих тегов для формы публикации с фронта (JSON). */
    public function tagsSuggest(): string
    {
        $user = $this->currentUser();
        if ($user === null || !$this->canPublish($user)) {
            http_response_code(403);
            BinaryResponse::send(
                '{"items":[]}',
                'application/json; charset=utf-8',
                ['Cache-Control' => 'no-store']
            );
        }

        $query = trim((string) ($this->request()->get('q')?->asString() ?? ''));
        $locale = ContentI18n::enabled() ? ContentI18n::defaultLocale() : null;
        $items = [];

        foreach ($this->container->taxonomy()->suggestTags($query, 8, $locale) as $row) {
            $items[] = [
                'name' => (string) $row['name'],
                'slug' => (string) $row['slug'],
                'count' => (int) $row['cnt'],
            ];
        }

        $body = json_encode(['items' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        BinaryResponse::send(
            $body !== false ? $body : '{"items":[]}',
            'application/json; charset=utf-8',
            ['Cache-Control' => 'no-store']
        );
    }

    /** Подсказки пользователей для поля «Соавторы» на форме публикации (JSON). */
    public function coauthorsSuggest(): string
    {
        $user = $this->currentUser();
        if ($user === null || !$this->canPublish($user)) {
            http_response_code(403);
            BinaryResponse::send(
                '{"items":[]}',
                'application/json; charset=utf-8',
                ['Cache-Control' => 'no-store']
            );
        }

        $query = trim((string) ($this->request()->get('q')?->asString() ?? ''));
        $items = [];

        foreach ($this->container->userQuery()->suggestCoauthors($query, 20) as $row) {
            $items[] = [
                'id' => $row['id'],
                'username' => $row['username'],
                'role' => RoleRegistry::label($row['role']),
            ];
        }

        $body = json_encode(['items' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        BinaryResponse::send(
            $body !== false ? $body : '{"items":[]}',
            'application/json; charset=utf-8',
            ['Cache-Control' => 'no-store']
        );
    }

    /**
     * Карточка внутренней статьи для блока «postLink» в редакторе (JSON).
     *
     * GET /publish/link-preview?url=... — доступно авторам с правом публикации.
     */
    public function linkPreview(): void
    {
        $user = $this->currentUser();
        if ($user === null || !$this->canPublish($user)) {
            http_response_code(403);
            BinaryResponse::send(
                '{"ok":false,"error":"forbidden"}',
                'application/json; charset=utf-8',
                ['Cache-Control' => 'no-store']
            );
        }

        $url = $this->request()->get('url')?->asString() ?? '';

        if (trim($url) === '') {
            $payload = ['ok' => false, 'error' => 'invalid'];
        } else {
            $post = $this->container->entryLinkResolver()->resolve($url);
            $payload = $post === null
                ? ['ok' => false, 'error' => 'not_found']
                : ['ok' => true, 'post' => $post];
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        BinaryResponse::send(
            $body !== false ? $body : '{"ok":false,"error":"network"}',
            'application/json; charset=utf-8',
            ['Cache-Control' => 'no-store']
        );
    }

    /**
     * Параметры iframe для блока «Встройка» (JSON).
     *
     * GET /publish/embed-preview?url=... — доступно авторам с правом публикации.
     */
    public function embedPreview(): void
    {
        $user = $this->currentUser();
        if ($user === null || !$this->canPublish($user)) {
            http_response_code(403);
            BinaryResponse::send(
                '{"ok":false,"error":"forbidden"}',
                'application/json; charset=utf-8',
                ['Cache-Control' => 'no-store']
            );
        }

        $url = $this->request()->get('url')?->asString() ?? '';

        if (trim($url) === '') {
            $payload = ['ok' => false, 'error' => 'invalid'];
        } else {
            $embed = $this->container->embedResolver()->resolve($url);
            $payload = $embed === null
                ? ['ok' => false, 'error' => 'unsupported']
                : ['ok' => true, 'embed' => $embed];
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        BinaryResponse::send(
            $body !== false ? $body : '{"ok":false,"error":"network"}',
            'application/json; charset=utf-8',
            ['Cache-Control' => 'no-store']
        );
    }

    public function store(): string
    {
        $user = $this->requirePublisher();
        if (is_string($user)) {
            return $user;
        }

        $labels = $this->labels();
        if (!$this->validateCsrfOrRedirect(route('plugin.frontend-posts.index'), self::FLASH_ERROR, $labels['errors']['csrf'])) {
            return '';
        }

        $userId = (int) ($user['id'] ?? 0);
        if ($userId < 1 || !$this->container->throttle()->attempt('content.create.post:' . $userId, 20, 600)) {
            $this->flash(self::FLASH_ERROR, $labels['errors']['rate_limited']);
            $this->redirect(route('plugin.frontend-posts.index'));

            return '';
        }

        $input = $this->inputFromRequest();
        $input['category_id'] = $this->normalizeCategoryId((int) $input['category_id'], ContentI18n::defaultLocale());
        if (!BlogMode::paidPostsEnabled()) {
            $input['price'] = 0;
            $input['currency'] = 'RUB';
        }
        if (!$this->canMedia($user)) {
            unset($input['cover_id']);
        } elseif (array_key_exists('cover_id', $input)) {
            $input['cover_id'] = $this->allowedCoverId($user, (int) $input['cover_id']);
        }
        $state = $this->formState($input);
        $result = $this->executeSave(
            fn (): array => $this->container->entryCreator()->create($input, $userId),
            fn (array $messages): string => $this->renderPage(array_merge($this->pageData($user), $state, [
                'errors' => $messages,
            ])),
            $labels['errors'],
            'frontend-posts.create'
        );
        if (is_string($result)) {
            return $result;
        }

        $id = (int) ($result['id'] ?? 0);
        $status = (string) ($result['status'] ?? 'draft');
        $row = $this->container->entryAdminQuery()->findById($id);
        $scheduled = $row !== null && $this->isScheduledRow($row);
        $slug = trim((string) ($row['slug'] ?? ''));

        // Опубликованную запись показываем сразу; черновик и отложенную
        // публикацию — в редакторе, чтобы не терять сохранённый текст.
        if ($status === 'published' && !$scheduled && $slug !== '') {
            $this->redirect(EntryTypes::url('post', $slug));

            return '';
        }

        $successKey = $status === 'published' ? 'success_scheduled' : 'success_draft';
        $this->flash(self::FLASH_SUCCESS, $labels[$successKey]);
        $this->redirect(route('plugin.frontend-posts.edit', ['id' => $id]) . '?saved=1');

        return '';
    }

    /** Форма редактирования записи: /publish/edit/{id}. */
    public function edit(int $id): string
    {
        $user = $this->requirePublisher();
        if (is_string($user)) {
            return $user;
        }

        $labels = $this->labels();
        $post = $this->findEditablePost($id, $user, $labels);

        return $this->renderPage($this->editPageParams($post, $user, $labels, [
            'form' => $this->formFromPost($post),
            'cover_url' => $this->coverUrlFromPath((string) ($post['cover_path'] ?? '')),
            'initial_json' => $this->initialJson((string) ($post['content_json'] ?? '')),
            'success' => $this->flashed(self::FLASH_SUCCESS),
            'published_slug' => (string) ($post['status'] ?? '') === 'published'
                && !$this->isScheduledRow($post)
                ? (string) ($post['slug'] ?? '')
                : null,
        ]));
    }

    /** Сохранение изменений записи: POST /publish/edit/{id}. */
    public function update(int $id): string
    {
        $user = $this->requirePublisher();
        if (is_string($user)) {
            return $user;
        }

        $labels = $this->labels();
        $post = $this->findEditablePost($id, $user, $labels);

        if (!$this->validateCsrfOrRedirect(route('plugin.frontend-posts.edit', ['id' => $id]), self::FLASH_ERROR, $labels['errors']['csrf'])) {
            return '';
        }

        $input = $this->inputFromRequest();
        $postLocale = (string) ($post['locale'] ?? '');
        if ($postLocale === '') {
            $postLocale = ContentI18n::defaultLocale();
        }
        $existingCategory = (int) $this->formFromPost($post)['category_id'];
        $input['category_id'] = $this->normalizeCategoryId((int) $input['category_id'], $postLocale, $existingCategory);
        if (!BlogMode::paidPostsEnabled()) {
            $input['price'] = EntryAccess::price($post);
            $input['currency'] = EntryAccess::currency($post);
        }
        if (!$this->canMedia($user)) {
            unset($input['cover_id']);
        } elseif (array_key_exists('cover_id', $input)) {
            $input['cover_id'] = $this->allowedCoverId($user, (int) $input['cover_id'], $post);
        }
        $state = $this->formState($input);
        $version = $this->request()->post('version')->asPositiveInt();
        $expectedVersion = $version > 0 ? $version : null;
        // Версия, которую видел редактор при открытии формы. При ошибке
        // возвращаем именно её, а не свежую из БД: иначе повторная отправка
        // исправленной формы молча затрёт чужую сохранённую версию.
        $formVersion = $expectedVersion ?? (int) ($post['version'] ?? 1);
        $userId = (int) ($user['id'] ?? 0);

        $result = $this->executeSave(
            fn (): array => $this->container->entryUpdater()->update($id, $input, $userId, $expectedVersion),
            fn (array $messages): string => $this->renderPage($this->editPageParams($post, $user, $labels, array_merge($state, [
                'errors' => $messages,
                'post_version' => $formVersion,
            ]))),
            $labels['errors'],
            'frontend-posts.update'
        );
        if (is_string($result)) {
            return $result;
        }

        $this->flash(self::FLASH_SUCCESS, $labels['success_updated']);
        $this->redirect(route('plugin.frontend-posts.edit', ['id' => $id]) . '?saved=1');

        return '';
    }

    /** Удалить свою запись в корзину: POST /publish/edit/{id}/delete. */
    public function destroy(int $id): string
    {
        $user = $this->requirePublisher();
        if (is_string($user)) {
            return $user;
        }

        $labels = $this->labels();
        $this->findEditablePost($id, $user, $labels);

        if (!$this->validateCsrfOrRedirect(route('plugin.frontend-posts.edit', ['id' => $id]), self::FLASH_ERROR, $labels['errors']['csrf'])) {
            return '';
        }

        $this->container->entry()->softDelete($id);
        $this->container->auditService()->log('post.delete', 'post', $id);
        $this->container->hooks()->doAction(Hooks::ENTRY_DELETED, $id);
        $this->flash(self::FLASH_SUCCESS, $labels['success_deleted']);
        $this->redirect(route('plugin.frontend-posts.index'));

        return '';
    }

    /** Рубрика должна принадлежать языку записи (или её переводу). */
    private function normalizeCategoryId(int $categoryId, string $locale, int $fallback = 0): int
    {
        if ($categoryId < 1) {
            return 0;
        }
        $resolved = $this->container->taxonomy()->categoryForLocale($categoryId, $locale);

        return $resolved ?? $fallback;
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $user
     * @param array<string, mixed> $labels
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function editPageParams(array $post, array $user, array $labels, array $extra = []): array
    {
        $coAuthorIds = is_array($extra['form']['co_author_ids'] ?? null)
            ? array_map('intval', $extra['form']['co_author_ids'])
            : array_map(
                static fn (array $row): int => (int) $row['id'],
                $this->container->entryAuthor()->forPost((int) ($post['id'] ?? 0))
            );

        return array_merge($this->pageData($user, (string) ($post['locale'] ?? '')), [
            'co_author_users' => $this->coauthorUsers($coAuthorIds),
            'has_password' => $this->hasPostPassword((int) ($post['id'] ?? 0)),
            'mode' => 'edit',
            'post_id' => (int) ($post['id'] ?? 0),
            'post_version' => (int) ($post['version'] ?? 1),
            'title' => $labels['edit_heading'],
            'heading' => $labels['edit_heading'],
            'intro' => $labels['edit_intro'],
            'seo' => [
                'title' => $labels['edit_heading'],
                'description' => $labels['edit_intro'],
                'robots' => 'noindex, nofollow',
            ],
            'preview_url' => $this->container->entry()->previewUrl((int) ($post['id'] ?? 0)),
        ], $extra);
    }
}
