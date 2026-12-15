<?php

declare(strict_types=1);

namespace Plugins\FrontendPosts;

use App\Models\PostAdminQuery;
use App\Models\PostAuthor;
use App\Models\Taxonomy;
use App\Services\Auth\AuthService;
use App\Services\Content\ContentAccess;
use App\Services\Content\PostCreator;
use App\Services\Content\PostTypes;
use App\Services\Content\PostUpdater;
use App\Services\I18n\TranslatorService;
use App\Services\Plugins\PluginSettings;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use App\Services\Security\Throttle;
use Hleb\Base\Controller;
use Hleb\Http403ForbiddenException;
use Hleb\Http404NotFoundException;
use Hleb\Static\Log;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Публикация записей с фронта: форма, проверка прав и сохранение.
 *
 * Создание записи выполняет общий сервис ядра PostCreator; собственных таблиц нет.
 */
final class PublishController extends Controller
{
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
        'save_failed',
    ];

    public function index(): string
    {
        $auth = new AuthService();
        $user = $auth->user();

        if ($user === null) {
            return $this->renderPage([
                'logged_in' => false,
                'can_publish' => false,
            ]);
        }

        if (!$this->canPublish($user)) {
            return $this->renderPage([
                'logged_in' => true,
                'can_publish' => false,
            ]);
        }

        $flashError = Session::getFlash('frontend_posts_error');
        $errors = is_string($flashError) && $flashError !== '' ? [$flashError] : [];
        $success = Session::getFlash('frontend_posts_success');

        $publishedSlug = null;
        $publishedId = (int) ($this->request()->get('published')?->asPositiveInt() ?? 0);
        if ($publishedId > 0) {
            $row = PostAdminQuery::findById($publishedId);
            if (
                $row !== null
                && (int) ($row['author_id'] ?? 0) === (int) ($user['id'] ?? 0)
                && (string) ($row['status'] ?? '') === 'published'
            ) {
                $publishedSlug = (string) ($row['slug'] ?? '');
            }
        }

        return $this->renderPage(array_merge($this->pageData($user), [
            'errors' => $errors,
            'success' => is_string($success) && $success !== '' ? $success : null,
            'published_slug' => $publishedSlug,
        ]));
    }

    public function store(): string
    {
        $auth = new AuthService();
        $user = $auth->user();
        $labels = $this->labels();

        if ($user === null) {
            return $this->renderPage([
                'logged_in' => false,
                'can_publish' => false,
            ]);
        }

        if (!$this->canPublish($user)) {
            return $this->renderPage([
                'logged_in' => true,
                'can_publish' => false,
            ]);
        }

        if (!Csrf::validate((string) $this->request()->post('csrf')->asString())) {
            Session::setFlash('frontend_posts_error', $labels['errors']['csrf']);
            Redirect::to('/publish');

            return '';
        }

        $userId = (int) ($user['id'] ?? 0);
        if ($userId < 1 || !Throttle::attempt('content.create.post:' . $userId, 20, 600)) {
            Session::setFlash('frontend_posts_error', $labels['errors']['rate_limited']);
            Redirect::to('/publish');

            return '';
        }

        $input = $this->inputFromRequest();
        $form = [
            'title' => $input['title'],
            'slug' => $input['slug'],
            'excerpt' => $input['excerpt'],
            'status' => $input['status'],
            'category_id' => $input['category_id'],
            'tags' => $input['tags'],
        ];
        $initialJson = $this->initialJson($input['content_json']);

        try {
            $result = (new PostCreator())->create($input, $userId);
        } catch (\Throwable $e) {
            Log::error('frontend-posts.create: ' . $e->getMessage());

            return $this->renderPage(array_merge($this->pageData($user), [
                'form' => $form,
                'initial_json' => $initialJson,
                'errors' => [$labels['errors']['save_failed']],
            ]));
        }

        if (!$result['ok']) {
            $messages = [];
            foreach ($result['errors'] as $code) {
                $key = is_string($code) ? $code : 'save_failed';
                $messages[] = $labels['errors'][$key] ?? $labels['errors']['save_failed'];
            }

            return $this->renderPage(array_merge($this->pageData($user), [
                'form' => $form,
                'initial_json' => $initialJson,
                'errors' => $messages,
            ]));
        }

        $id = (int) $result['id'];
        $status = (string) $result['status'];

        Session::setFlash(
            'frontend_posts_success',
            $status === 'published' ? $labels['success_published'] : $labels['success_draft']
        );

        Redirect::to('/publish?' . ($status === 'published' ? 'published=' . $id : 'draft=' . $id));

        return '';
    }

    /** Форма редактирования записи: /publish/edit/{id}. */
    public function edit(int $id): string
    {
        $auth = new AuthService();
        $user = $auth->user();
        $labels = $this->labels();

        if ($user === null) {
            return $this->renderPage([
                'logged_in' => false,
                'can_publish' => false,
            ]);
        }

        if (!$this->canPublish($user)) {
            return $this->renderPage([
                'logged_in' => true,
                'can_publish' => false,
            ]);
        }

        $post = $this->findEditablePost($id, $user, $labels);
        $success = Session::getFlash('frontend_posts_success');

        return $this->renderPage($this->editPageParams($post, $user, $labels, [
            'form' => $this->formFromPost($post),
            'initial_json' => $this->initialJson((string) ($post['content_json'] ?? '')),
            'success' => is_string($success) && $success !== '' ? $success : null,
            'published_slug' => (string) ($post['status'] ?? '') === 'published'
                ? (string) ($post['slug'] ?? '')
                : null,
        ]));
    }

    /** Сохранение изменений записи: POST /publish/edit/{id}. */
    public function update(int $id): string
    {
        $auth = new AuthService();
        $user = $auth->user();
        $labels = $this->labels();

        if ($user === null) {
            return $this->renderPage([
                'logged_in' => false,
                'can_publish' => false,
            ]);
        }

        if (!$this->canPublish($user)) {
            return $this->renderPage([
                'logged_in' => true,
                'can_publish' => false,
            ]);
        }

        $post = $this->findEditablePost($id, $user, $labels);

        if (!Csrf::validate((string) $this->request()->post('csrf')->asString())) {
            Session::setFlash('frontend_posts_error', $labels['errors']['csrf']);
            Redirect::to('/publish/edit/' . $id);

            return '';
        }

        $input = $this->inputFromRequest();
        $form = [
            'title' => $input['title'],
            'slug' => $input['slug'],
            'excerpt' => $input['excerpt'],
            'status' => $input['status'],
            'category_id' => $input['category_id'],
            'tags' => $input['tags'],
        ];
        $initialJson = $this->initialJson($input['content_json']);
        $version = $this->request()->post('version')->asPositiveInt();
        $expectedVersion = $version > 0 ? $version : null;
        $userId = (int) ($user['id'] ?? 0);

        try {
            $result = (new PostUpdater())->update($id, $input, $userId, $expectedVersion);
        } catch (\Throwable $e) {
            Log::error('frontend-posts.update: ' . $e->getMessage());

            return $this->renderPage($this->editPageParams($post, $user, $labels, [
                'form' => $form,
                'initial_json' => $initialJson,
                'errors' => [$labels['errors']['save_failed']],
            ]));
        }

        if (!$result['ok']) {
            $messages = [];
            foreach ($result['errors'] as $code) {
                $key = is_string($code) ? $code : 'save_failed';
                $messages[] = $labels['errors'][$key] ?? $labels['errors']['save_failed'];
            }

            return $this->renderPage($this->editPageParams($post, $user, $labels, [
                'form' => $form,
                'initial_json' => $initialJson,
                'errors' => $messages,
            ]));
        }

        Session::setFlash('frontend_posts_success', $labels['success_updated']);
        Redirect::to('/publish/edit/' . $id . '?saved=1');

        return '';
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
        ], $extra);
    }

    /**
     * @param array<string, mixed> $post
     * @return array{title:string,slug:string,excerpt:string,status:string,category_id:int,tags:string}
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
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function renderPage(array $params = []): string
    {
        $settings = PluginSettings::for('frontend-posts');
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
            'csrf' => Csrf::token(),
            'logged_in' => false,
            'can_publish' => false,
            'can_media' => false,
            'categories' => [],
            'my_posts' => [],
            'form' => [
                'title' => '',
                'slug' => '',
                'excerpt' => '',
                'status' => 'draft',
                'category_id' => 0,
                'tags' => '',
            ],
            'initial_json' => '{"time":0,"blocks":[]}',
            'errors' => [],
            'success' => null,
            'published_slug' => null,
            'mode' => 'create',
            'post_id' => 0,
            'post_version' => 1,
        ];

        return $this->container->viewFinder()->render(
            '@plugin-frontend-posts/publish',
            array_merge($defaults, $params)
        );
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
            'my_posts' => $this->myPosts((int) ($user['id'] ?? 0)),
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

    /** @return list<array{id:int,title:string,slug:string,status:string,created_at:string}> */
    private function myPosts(int $userId): array
    {
        if ($userId < 1) {
            return [];
        }

        [$rows] = PostAdminQuery::adminPage('post', '', 'all', 8, 0, $userId);
        $posts = [];

        foreach ($rows as $row) {
            $posts[] = [
                'id' => (int) ($row['id'] ?? 0),
                'title' => (string) ($row['title'] ?? ''),
                'slug' => (string) ($row['slug'] ?? ''),
                'status' => (string) ($row['status'] ?? 'draft'),
                'created_at' => (string) ($row['created_at'] ?? ''),
            ];
        }

        return $posts;
    }

    /** @return array{title:string,slug:string,excerpt:string,status:string,category_id:int,tags:string,content_json:string} */
    private function inputFromRequest(): array
    {
        $request = $this->request();
        $rawContent = $request->post('content_json')->value();

        return [
            'title' => trim((string) $request->post('title')->asString()),
            'slug' => trim((string) $request->post('slug')->asString()),
            'excerpt' => trim((string) $request->post('excerpt')->asString()),
            'status' => $request->post('status')->asString() === 'published' ? 'published' : 'draft',
            'category_id' => $request->post('category_id')->asPositiveInt(),
            'tags' => trim((string) $request->post('tags')->asString()),
            'content_json' => is_string($rawContent) ? trim($rawContent) : '',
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

    /** @return array<string, mixed> */
    private function labels(): array
    {
        $translator = TranslatorService::instance();
        $prefix = 'plugin.frontend-posts.';
        $labels = [];

        foreach (self::LABEL_KEYS as $key) {
            $labels[$key] = $translator->t($prefix . $key);
        }

        $labels['errors'] = [];
        foreach (self::ERROR_KEYS as $key) {
            $labels['errors'][$key] = $translator->t($prefix . 'errors.' . $key);
        }

        return $labels;
    }
}
