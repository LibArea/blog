<?php

declare(strict_types=1);

namespace Plugins\FrontendPosts;

use App\Models\Media;
use App\Models\Post;
use App\Models\PostAdminQuery;
use App\Models\PostAuthor;
use App\Models\Taxonomy;
use App\Services\Content\ContentAccess;
use App\Services\Content\PostCreator;
use App\Services\Content\PostTypes;
use App\Services\Content\PostUpdater;
use App\Services\Hooks\Hooks;
use App\Services\Plugins\PluginController;
use App\Services\Security\Audit;
use App\Services\Security\Gate;
use App\Services\Security\Throttle;
use Hleb\Http403ForbiddenException;
use Hleb\Http404NotFoundException;
use Hleb\Static\Log;

/**
 * Публикация записей с фронта: форма, проверка прав и сохранение.
 *
 * Создание записи выполняет общий сервис ядра PostCreator; собственных таблиц нет.
 */
final class PublishController extends PluginController
{
    private const FLASH_ERROR = 'frontend_posts_error';
    private const FLASH_SUCCESS = 'frontend_posts_success';

    private const LABEL_KEYS = [
        'heading_default',
        'intro_default',
        'edit_heading',
        'edit_intro',
        'new_post',
        'home',
        'auth_notice_title',
        'auth_notice_text',
        'login',
        'no_rights_title',
        'no_rights_text',
        'title_label',
        'title_placeholder',
        'slug_label',
        'slug_placeholder',
        'slug_hint',
        'excerpt_label',
        'excerpt_placeholder',
        'excerpt_hint',
        'content_label',
        'content_hint',
        'status_label',
        'status_draft',
        'status_published',
        'status_hint',
        'category_label',
        'no_category',
        'tags_label',
        'tags_placeholder',
        'tags_hint',
        'submit',
        'save_changes',
        'saving',
        'my_title',
        'my_empty',
        'badge_draft',
        'badge_published',
        'edit',
        'open',
        'success_draft',
        'success_published',
        'success_updated',
        'error_title',
        'posts_title',
        'posts_intro',
        'my_all',
        'pager_prev',
        'pager_next',
        'pager_info',
        'seo_label',
        'seo_title_label',
        'seo_title_placeholder',
        'seo_description_label',
        'seo_description_placeholder',
        'seo_description_hint',
        'cover_label',
        'cover_upload',
        'cover_remove',
        'cover_hint',
        'published_at_label',
        'published_at_hint',
        'preview',
        'delete',
        'delete_confirm',
        'success_scheduled',
        'success_deleted',
        'badge_scheduled',
    ];

    private const ERROR_KEYS = [
        'author_required',
        'not_found',
        'version_conflict',
        'csrf',
        'title_required',
        'title_too_long',
        'content_empty',
        'content_invalid',
        'content_too_big',
        'content_too_many_blocks',
        'content_no_blocks',
        'rate_limited',
        'seo_title_too_long',
        'seo_description_too_long',
        'cover_not_found',
        'published_at_invalid',
        'save_failed',
    ];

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
            $row = PostAdminQuery::findById($publishedId);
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

    /** Полный список записей автора с пагинацией: /publish/posts. */
    public function posts(): string
    {
        $user = $this->requirePublisher();
        if (is_string($user)) {
            return $user;
        }

        $labels = $this->labels();
        $userId = (int) ($user['id'] ?? 0);
        $limit = 20;
        $page = max(1, (int) ($this->request()->get('page')?->asPositiveInt() ?? 1));

        [$rows, $total] = PostAdminQuery::adminPage('post', '', 'all', $limit, ($page - 1) * $limit, $userId);
        $pages = max(1, (int) ceil($total / $limit));
        if ($page > $pages) {
            $page = $pages;
            [$rows, $total] = PostAdminQuery::adminPage('post', '', 'all', $limit, ($page - 1) * $limit, $userId);
        }

        $flashError = $this->flashed(self::FLASH_ERROR);

        return $this->renderPage(array_merge($this->pageData($user), [
            'mode' => 'list',
            'title' => $labels['posts_title'],
            'heading' => $labels['posts_title'],
            'intro' => $labels['posts_intro'],
            'seo' => [
                'title' => $labels['posts_title'],
                'description' => $labels['posts_intro'],
                'robots' => 'noindex, nofollow',
            ],
            'my_posts_all' => $this->postsForList($rows),
            'pager' => ['page' => $page, 'pages' => $pages, 'total' => $total],
            'success' => $this->flashed(self::FLASH_SUCCESS),
            'errors' => $flashError !== null ? [$flashError] : [],
        ]));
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
        if ($userId < 1 || !Throttle::attempt('content.create.post:' . $userId, 20, 600)) {
            $this->flash(self::FLASH_ERROR, $labels['errors']['rate_limited']);
            $this->redirect(route('plugin.frontend-posts.index'));

            return '';
        }

        $input = $this->inputFromRequest();
        $state = $this->formState($input);
        $result = $this->executeSave(
            static fn (): array => (new PostCreator())->create($input, $userId),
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
        $row = PostAdminQuery::findById($id);
        $scheduled = $row !== null && $this->isScheduledRow($row);
        $successKey = $status === 'published'
            ? ($scheduled ? 'success_scheduled' : 'success_published')
            : 'success_draft';
        $this->flash(self::FLASH_SUCCESS, $labels[$successKey]);
        $this->redirect(route('plugin.frontend-posts.index') . '?' . ($status === 'published' ? 'published=' . $id : 'draft=' . $id));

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
        $state = $this->formState($input);
        $version = $this->request()->post('version')->asPositiveInt();
        $expectedVersion = $version > 0 ? $version : null;
        // Версия, которую видел редактор при открытии формы. При ошибке
        // возвращаем именно её, а не свежую из БД: иначе повторная отправка
        // исправленной формы молча затрёт чужую сохранённую версию.
        $formVersion = $expectedVersion ?? (int) ($post['version'] ?? 1);
        $userId = (int) ($user['id'] ?? 0);

        $result = $this->executeSave(
            static fn (): array => (new PostUpdater())->update($id, $input, $userId, $expectedVersion),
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

        Post::softDelete($id);
        Audit::log('post.delete', 'post', $id);
        $this->container->hooks()->doAction(Hooks::POST_DELETED, $id);
        $this->flash(self::FLASH_SUCCESS, $labels['success_deleted']);
        $this->redirect(route('plugin.frontend-posts.posts'));

        return '';
    }

    /**
     * Пользователь с правом публикации или готовая страница-уведомление.
     *
     * @return array<string, mixed>|string
     */
    private function requirePublisher(): array|string
    {
        return $this->authorizeUser(
            fn (array $user): bool => $this->canPublish($user),
            fn (?array $user): string => $this->renderPage([
                'logged_in' => $user !== null,
                'can_publish' => false,
            ])
        );
    }

    /**
     * Выполнить сохранение и превратить ошибки сервиса в готовые сообщения.
     *
     * @param callable(): array<string, mixed> $action
     * @param callable(list<string>): string $onFailure
     * @param array<string, string> $errorLabels
     * @return array<string, mixed>|string
     */
    private function executeSave(callable $action, callable $onFailure, array $errorLabels, string $logContext): array|string
    {
        try {
            $result = $action();
        } catch (\Throwable $e) {
            Log::error($logContext . ': ' . $e->getMessage());

            return $onFailure([$errorLabels['save_failed'] ?? 'save_failed']);
        }

        if (($result['ok'] ?? false) !== true) {
            $errors = is_array($result['errors'] ?? null) ? $result['errors'] : [];

            return $onFailure($this->errorMessages($errors, $errorLabels));
        }

        return $result;
    }

    /**
     * Найти запись и проверить право её редактировать.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $labels
     * @return array<string, mixed>
     */
    private function findEditablePost(int $id, array $user, array $labels): array
    {
        $post = PostAdminQuery::findForEdit($id);
        if ($post === null || (string) ($post['type'] ?? '') !== 'post') {
            throw new Http404NotFoundException($labels['errors']['not_found']);
        }

        if (!$this->canManagePost($post, $user)) {
            throw new Http403ForbiddenException($labels['no_rights_title']);
        }

        return $post;
    }

    /** @param array<string, mixed> $post */
    private function canManagePost(array $post, array $user): bool
    {
        $userId = (int) ($user['id'] ?? 0);

        return $userId > 0 && ContentAccess::canManage(
            $post,
            $userId,
            Gate::allows($userId, PostTypes::capability('post'), $user),
            Gate::allows($userId, 'content.create', $user),
            PostAuthor::isCoAuthor((int) ($post['id'] ?? 0), $userId)
        );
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
        return array_merge($this->pageData($user), [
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
            'preview_url' => Post::previewUrl((int) ($post['id'] ?? 0)),
        ], $extra);
    }

    /**
     * @param array<string, mixed> $post
     * @return array{title:string,slug:string,excerpt:string,status:string,category_id:int,tags:string,cover_id:int,seo_title:string,seo_description:string,published_at:string}
     */
    private function formFromPost(array $post): array
    {
        $categoryId = 0;
        $tags = [];

        foreach (Taxonomy::forPostAllTypes((int) ($post['id'] ?? 0)) as $row) {
            if ((string) ($row['taxonomy'] ?? '') === Taxonomy::CATEGORY) {
                $categoryId = (int) ($row['id'] ?? 0);
            } else {
                $tags[] = (string) ($row['name'] ?? '');
            }
        }

        return [
            'title' => (string) ($post['title'] ?? ''),
            'slug' => (string) ($post['slug'] ?? ''),
            'excerpt' => (string) ($post['excerpt'] ?? ''),
            'status' => (string) ($post['status'] ?? 'draft') === 'published' ? 'published' : 'draft',
            'category_id' => $categoryId,
            'tags' => implode(', ', $tags),
            'cover_id' => (int) ($post['cover_id'] ?? 0),
            'seo_title' => (string) ($post['seo_title'] ?? ''),
            'seo_description' => (string) ($post['seo_description'] ?? ''),
            'published_at' => $this->datetimeLocal((string) ($post['published_at'] ?? '')),
        ];
    }

    /**
     * Данные формы и начальный JSON редактора из входных полей.
     *
     * @param array{title:string,slug:string,excerpt:string,status:string,category_id:int,tags:string,content_json:string,cover_id:int,seo_title:string,seo_description:string,published_at:string} $input
     * @return array{form: array{title:string,slug:string,excerpt:string,status:string,category_id:int,tags:string,cover_id:int,seo_title:string,seo_description:string,published_at:string}, initial_json:string, cover_url:string}
     */
    private function formState(array $input): array
    {
        return [
            'form' => [
                'title' => $input['title'],
                'slug' => $input['slug'],
                'excerpt' => $input['excerpt'],
                'status' => $input['status'],
                'category_id' => $input['category_id'],
                'tags' => $input['tags'],
                'cover_id' => $input['cover_id'],
                'seo_title' => $input['seo_title'],
                'seo_description' => $input['seo_description'],
                'published_at' => $this->datetimeLocal($input['published_at']),
            ],
            'initial_json' => $this->initialJson($input['content_json']),
            'cover_url' => $this->coverUrl($input['cover_id']),
        ];
    }

    /** @param array<string, mixed> $row */
    private function isScheduledRow(array $row): bool
    {
        $publishedAt = (string) ($row['published_at'] ?? '');
        if ($publishedAt === '') {
            return false;
        }

        $timestamp = strtotime($publishedAt);

        return $timestamp !== false && $timestamp > time();
    }

    private function datetimeLocal(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? '' : date('Y-m-d\TH:i', $timestamp);
    }

    private function coverUrlFromPath(string $path): string
    {
        $path = trim($path);

        return $path === '' ? '' : '/' . ltrim($path, '/');
    }

    private function coverUrl(int $coverId): string
    {
        if ($coverId < 1) {
            return '';
        }

        $media = Media::find($coverId);

        return $this->coverUrlFromPath((string) ($media['path'] ?? ''));
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<array{id:int,title:string,slug:string,status:string,scheduled:bool,published_at:string,created_at:string,preview_url:string}>
     */
    private function postsForList(array $rows): array
    {
        $posts = [];

        foreach ($rows as $row) {
            $status = (string) ($row['status'] ?? 'draft');
            $id = (int) ($row['id'] ?? 0);
            $posts[] = [
                'id' => $id,
                'title' => (string) ($row['title'] ?? ''),
                'slug' => (string) ($row['slug'] ?? ''),
                'status' => $status,
                'scheduled' => $status === 'published' && $this->isScheduledRow($row),
                'published_at' => (string) ($row['published_at'] ?? ''),
                'created_at' => (string) ($row['created_at'] ?? ''),
                'preview_url' => $id > 0 ? Post::previewUrl($id) : '',
            ];
        }

        return $posts;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function renderPage(array $params = []): string
    {
        $settings = $this->pluginSettings();
        $labels = $this->labels();

        $heading = trim((string) $settings->get('heading', ''));
        if ($heading === '') {
            $heading = $labels['heading_default'];
        }

        $intro = trim((string) $settings->get('intro', ''));
        if ($intro === '') {
            $intro = $labels['intro_default'];
        }

        $defaults = [
            'title' => $heading,
            'heading' => $heading,
            'intro' => $intro,
            'labels' => $labels,
            'seo' => ['title' => $heading, 'description' => $intro, 'robots' => 'noindex, nofollow'],
            'csrf' => $this->csrfToken(),
            'logged_in' => false,
            'can_publish' => false,
            'can_media' => false,
            'categories' => [],
            'my_posts' => [],
            'my_posts_all' => [],
            'pager' => ['page' => 1, 'pages' => 1, 'total' => 0],
            'form' => [
                'title' => '',
                'slug' => '',
                'excerpt' => '',
                'status' => 'draft',
                'category_id' => 0,
                'tags' => '',
                'cover_id' => 0,
                'seo_title' => '',
                'seo_description' => '',
                'published_at' => '',
            ],
            'cover_url' => '',
            'initial_json' => '{"time":0,"blocks":[]}',
            'errors' => [],
            'success' => null,
            'published_slug' => null,
            'preview_url' => null,
            'mode' => 'create',
            'post_id' => 0,
            'post_version' => 1,
            // Редактор занимает всю ширину основной колонки: боковая колонка темы
            // не нужна, а ограничение ширины одиночной страницы снимается.
            'hide_sidebar' => true,
            'wide_content' => true,
        ];

        $data = array_merge($defaults, $params);
        $template = ($data['mode'] ?? 'create') === 'list' ? 'my-posts' : 'publish';

        return $this->renderPlugin($template, $data);
    }

    /**
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private function pageData(array $user): array
    {
        return [
            'logged_in' => true,
            'can_publish' => $this->canPublish($user),
            'can_media' => $this->canMedia($user),
            'categories' => $this->categories(),
            'my_posts' => $this->postsForList($this->recentPostRows((int) ($user['id'] ?? 0))),
        ];
    }

    /** @param array<string, mixed> $user */
    private function canPublish(array $user): bool
    {
        $id = (int) ($user['id'] ?? 0);

        return $id > 0
            && (Gate::allows($id, 'content.create', $user) || Gate::allows($id, 'content.edit', $user));
    }

    /** @param array<string, mixed> $user */
    private function canMedia(array $user): bool
    {
        $id = (int) ($user['id'] ?? 0);

        return $id > 0 && Gate::allows($id, 'media.manage', $user);
    }

    /** @return list<array{id:int,name:string}> */
    private function categories(): array
    {
        $categories = [];

        foreach (Taxonomy::all(Taxonomy::CATEGORY) as $category) {
            $categories[] = [
                'id' => (int) ($category['id'] ?? 0),
                'name' => (string) ($category['name'] ?? ''),
            ];
        }

        return $categories;
    }

    /** @return array<int, array<string, mixed>> */
    private function recentPostRows(int $userId): array
    {
        if ($userId < 1) {
            return [];
        }

        [$rows] = PostAdminQuery::adminPage('post', '', 'all', 8, 0, $userId);

        return is_array($rows) ? $rows : [];
    }

    /** @return array{title:string,slug:string,excerpt:string,status:string,category_id:int,tags:string,content_json:string,cover_id:int,seo_title:string,seo_description:string,published_at:string} */
    private function inputFromRequest(): array
    {
        $request = $this->request();
        $rawContent = $request->post('content_json')->value();
        $raw = static function (string $field) use ($request): string {
            $value = $request->post($field)->value();

            return is_scalar($value) ? (string) $value : '';
        };

        return [
            // Обычный текст читаем без HTML-преобразования: экранирует шаблон.
            'title' => trim($raw('title')),
            'slug' => trim($raw('slug')),
            'excerpt' => trim($raw('excerpt')),
            'status' => $raw('status') === 'published' ? 'published' : 'draft',
            'category_id' => $request->post('category_id')->asPositiveInt(),
            'tags' => trim($raw('tags')),
            'content_json' => is_string($rawContent) ? trim($rawContent) : '',
            'cover_id' => $request->post('cover_id')->asPositiveInt(),
            'seo_title' => trim($raw('seo_title')),
            'seo_description' => trim($raw('seo_description')),
            'published_at' => trim($raw('published_at')),
        ];
    }

    private function initialJson(string $raw): string
    {
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && isset($decoded['blocks']) && is_array($decoded['blocks'])) {
                $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (is_string($encoded)) {
                    return $encoded;
                }
            }
        }

        return '{"time":0,"blocks":[]}';
    }

    /**
     * @return array<string, mixed>
     */
    private function labels(): array
    {
        $labels = $this->translateKeys(self::LABEL_KEYS);
        $labels['errors'] = $this->translateKeys(self::ERROR_KEYS, 'errors');

        return $labels;
    }
}
