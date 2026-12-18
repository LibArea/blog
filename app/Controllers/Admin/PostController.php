<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Services\Hooks\Hooks;
use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Db;
use App\Models\HlebRequestAdapter;
use App\Models\Media;
use App\Models\Post;
use App\Models\PostAdminQuery;
use App\Models\PostAuthor;
use App\Models\PostAutosave;
use App\Models\PostRevision;
use App\Models\PostSlug;
use App\Models\Taxonomy;
use App\Services\Admin\PostFormService;
use App\Services\Auth\AuthService;
use App\Services\Export\PostMarkdown;
use App\Services\Http\BinaryResponse;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Pagination\Paginator;
use App\Services\Webmention\WebmentionOutgoingService;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Админка: записи — список, создание, правка, автосохранение,
 * массовые действия, корзина, экспорт в Markdown.
 */
final class PostController extends Controller
{
    use AdminHelpers;

    /** Разбор форм записи: валидация, таксономии, контент. */
    private function forms(): PostFormService
    {
        return new PostFormService(
            new HlebRequestAdapter($this->request()),
            fn (string $key, array $params = []): string => $this->t($key, $params)
        );
    }
    /**
     * Список постов (админка).
     */
    public function index(): string
    {
        $limit = 50;
        $params = $this->adminListParams('post', $limit);
        $query = $params['query'];
        $status = $params['status'];
        $authorId = $params['authorId'];
        $sectionIds = $params['sectionIds'];

        // «Удалённые» — та же страница, но из мягко удалённых записей.
        $deleted = $status === 'deleted';
        if ($deleted) {
            [$posts, $total] = PostAdminQuery::trashedPage($limit, $params['offset'], $authorId, 'post', $sectionIds);
        } else {
            [$posts, $total] = PostAdminQuery::adminPage('post', $query, $status, $limit, $params['offset'], $authorId, $sectionIds);
        }

        $scheduledUpcoming = $deleted ? [] : PostAdminQuery::scheduledUpcoming(7, 10, $authorId);
        foreach ($scheduledUpcoming as &$scheduledRow) {
            $base = \App\Services\Content\PostTypes::adminUrl((string) ($scheduledRow['type'] ?? 'post')) ?? '/admin/posts';
            $scheduledRow['admin_url'] = rtrim($base, '/') . '/' . (int) $scheduledRow['id'] . '/edit';
        }
        unset($scheduledRow);

        return $this->adminRender('admin/posts/index', [
            'title' => $this->t('admin.posts_title'),
            'active' => 'posts',
            'posts' => $posts,
            'query' => $query,
            'status' => $status,
            'counts' => PostAdminQuery::adminCounts('post', $authorId, $sectionIds),
            'total' => $total,
            'page' => $params['page'],
            'last_page' => Paginator::lastPageFor($total, $limit),
            'hasMore' => count($posts) === $limit,
            'scheduledUpcoming' => $scheduledUpcoming,
            'csrf' => Csrf::token(),
        ]);
    }

    /**
     * Форма создания поста.
     */
    public function create(): string
    {
        $this->authorizeCreate('post');

        return $this->adminRender('admin/posts/edit', [
            'title' => $this->t('admin.post_new_title'),
            'active' => 'posts',
            'post' => null,
            'categories' => Taxonomy::all(Taxonomy::CATEGORY),
            'mediaList' => Media::all(200),
            'currentCover' => 0,
            ...$this->contentFormContext(),
        ]);
    }

    /**
     * Сохранение нового поста (POST).
     */
    public function store(): void
    {
        $this->authorizeCreate('post');

        if (!$this->allowCreateRate('post', '/admin/posts/create')) {
            return;
        }

        $data = $this->forms()->validatePostData();

        $authorId = (new AuthService())->id();
        $id = Db::transaction(function () use ($data, $authorId): int {
            $id = Post::createPost(array_merge($data, ['author_id' => $authorId]));
            $this->forms()->syncTaxonomies($id, $data['category_id'], $data['tags']);
            PostAuthor::sync($id, (array) ($_POST['co_authors'] ?? []), (int) $authorId);

            // Начальная версия записи сразу попадает в историю.
            $created = PostAdminQuery::findForEdit($id);
            if ($created !== null) {
                PostRevision::snapshot($id, $created, $authorId, 'create');
            }

            return $id;
        });

        $this->container->hooks()->doAction(Hooks::POST_SAVED, $id, $data, true);

        if (($data['status'] ?? '') === 'published') {
            (new WebmentionOutgoingService())->enqueueForPost(array_merge($data, ['id' => $id]));
        }

        Session::setFlash('admin', $this->t('admin.post_created'));
        $this->forms()->flashSchedule($data);
        Redirect::to('/admin/posts/' . $id . '/edit');
    }

    /**
     * Форма редактирования поста.
     */
    public function edit(int $id): string
    {
        $post = PostAdminQuery::findForEdit($id);

        if ($post === null || (string) ($post['type'] ?? '') !== 'post') {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->authorizePost($post);

        $currentCategory = null;
        $allCategories = Taxonomy::all(Taxonomy::CATEGORY);

        // Возвращаем в форму категорию и теги (MPTT/плоские связи).
        $postTaxIds = $this->forms()->postTaxonomyIds($id);
        foreach ($allCategories as $cat) {
            if (in_array((int) $cat['id'], $postTaxIds['categories'], true)) {
                $currentCategory = $cat['id'];
                break;
            }
        }

        return $this->adminRender('admin/posts/edit', [
            'title' => $this->t('admin.post_edit_title'),
            'active' => 'posts',
            'post' => $post,
            'categories' => $allCategories,
            'currentCategory' => $currentCategory,
            'postTags' => $postTaxIds['tags'],
            'mediaList' => Media::all(200),
            'currentCover' => (int) ($post['cover_id'] ?? 0),
            'revisions' => PostRevision::forPost($id, 10),
            'autosave' => PostAutosave::get($id, (new AuthService())->id()),
            'preview_url' => '/preview/' . $id . '/' . Post::previewToken($id),
            ...$this->contentFormContext($id),
        ]);
    }

    /**
     * Обновление поста (POST).
     */
    public function update(int $id): void
    {
        $post = PostAdminQuery::findForEdit($id);

        if ($post === null || (string) ($post['type'] ?? '') !== 'post') {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->authorizePost($post);

        $data = $this->forms()->validatePostData($id);

        // Пустое или повреждённое тело из формы не должно затирать сохранённый контент.
        if ($data['content_json'] === null && (string) ($post['content_json'] ?? '') !== '') {
            $data['content_json'] = $post['content_json'];
        }

        $versionField = trim((string) $this->request()->post('version')->asString());
        $expectedVersion = $versionField !== '' ? (int) $versionField : null;
        $userId = (int) (new AuthService())->id();

        $updated = Db::transaction(function () use ($id, $data, $post, $expectedVersion, $userId): bool {
            // Устаревшая версия — запись уже сохранил кто-то другой.
            if (!Post::updatePost($id, $data, $expectedVersion)) {
                return false;
            }

            PostSlug::remember($id, (string) ($post['slug'] ?? ''), (string) ($data['slug'] ?? ''));

            $this->forms()->syncTaxonomies($id, $data['category_id'], $data['tags']);
            PostAuthor::sync($id, (array) ($_POST['co_authors'] ?? []), (int) ($post['author_id'] ?? 0));

            // История версий — в той же транзакции, что и само сохранение.
            $saved = PostAdminQuery::findForEdit($id);
            if ($saved !== null) {
                PostRevision::snapshot($id, $saved, $userId, 'save');
            }

            return true;
        });

        if (!$updated) {
            // Присланный вариант сохраняем в автосохранении этого редактора,
            // чтобы его можно было сравнить с новой версией и восстановить.
            if (is_string($data['content_json'] ?? null) && $data['content_json'] !== '') {
                PostAutosave::save($id, [
                    'title' => (string) ($data['title'] ?? ''),
                    'excerpt' => $data['excerpt'] ?? null,
                    'content_json' => $data['content_json'],
                ], $userId);
            }
            Session::setFlash('admin_error', $this->t('admin.post_version_conflict'));
            Redirect::to('/admin/posts/' . $id . '/edit');

            return;
        }

        // Очищаем только черновик этого редактора — чужие автосохранения не трогаем.
        PostAutosave::clear($id, $userId);

        $this->container->hooks()->doAction(Hooks::POST_SAVED, $id, $data, false);

        if (($data['status'] ?? '') === 'published') {
            (new WebmentionOutgoingService())->enqueueForPost(array_merge($data, ['id' => $id]));
        }

        Audit::log('post.update', 'post', $id);

        Session::setFlash('admin', $this->t('admin.post_saved'));
        $this->forms()->flashSchedule($data);
        Redirect::to('/admin/posts/' . $id . '/edit');
    }

    /**
     * Автосохранение черновика из редактора (JSON).
     */
    public function autosave(int $id): string
    {
        $this->response()->setHeader('Content-Type', 'application/json; charset=utf-8');

        $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $this->request()->post('csrf')->asString());
        if (!Csrf::validate($token)) {
            return (string) json_encode(['ok' => 0, 'message' => $this->t('error.session_expired')]);
        }

        $autosaveRow = PostAdminQuery::accessRow($id);
        if ($autosaveRow === null) {
            return (string) json_encode(['ok' => 0, 'message' => $this->t('error.404.title')]);
        }
        if (!$this->canManagePost($autosaveRow)) {
            return (string) json_encode(['ok' => 0, 'message' => $this->t('error.403.title')]);
        }

        $contentJson = $this->forms()->contentJson();

        // Черновик без тела не сохраняем: иначе он перекрывает осмысленную версию.
        if ($contentJson === null) {
            $errorKey = match ($this->forms()->contentError()) {
                'too_big' => 'admin.content_too_big',
                'too_many_blocks' => 'admin.content_too_many_blocks',
                'invalid', 'no_blocks' => 'admin.content_invalid',
                default => 'admin.autosave_empty',
            };

            return (string) json_encode(['ok' => 0, 'message' => $this->t($errorKey)]);
        }

        PostAutosave::save($id, [
            'title' => (string) $this->request()->post('title')->asString(),
            'excerpt' => trim((string) $this->request()->post('excerpt')->asString()) ?: null,
            'content_json' => $contentJson,
        ], (new AuthService())->id());

        return (string) json_encode(['ok' => 1, 'saved_at' => date('H:i:s')]);
    }

    /**
     * Массовые действия над постами: publish, draft, trash.
     */
    public function bulk(): void
    {
        $this->authorizeType('post');

        if (!$this->validCsrf('/admin/posts')) {
            return;
        }

        $action = trim((string) $this->request()->post('action')->asString());
        $raw = $_POST['ids'] ?? [];
        $ids = is_array($raw) ? array_slice(array_map('intval', $raw), 0, 200) : [];
        $ids = array_values(array_filter($ids, function (int $id): bool {
            $row = PostAdminQuery::accessRow($id);

            return $row !== null
                && $row['type'] === 'post'
                && $this->canManagePost($row);
        }));

        if ($ids === []) {
            Session::setFlash('admin_error', $this->t('admin.no_posts_selected'));
            Redirect::to('/admin/posts');
        }

        $done = 0;

        if (in_array($action, ['publish', 'draft'], true)) {
            $done = Post::setStatusMany($ids, $action === 'publish' ? 'published' : 'draft');
            Audit::log('post.bulk_status', 'post', null, ['action' => $action, 'ids' => $ids]);
            Session::setFlash('admin', $this->t('admin.bulk_updated', ['count' => $done]));
        } elseif ($action === 'trash') {
            foreach ($ids as $id) {
                Post::softDelete($id);
                $done++;
            }
            Audit::log('post.bulk_trash', 'post', null, ['ids' => $ids]);
            Session::setFlash('admin', $this->t('admin.bulk_trashed', ['count' => $done]));
        } else {
            Session::setFlash('admin_error', $this->t('admin.unknown_action'));
        }

        $back = trim((string) $this->request()->post('back')->asString());

        Redirect::to($back !== '' && str_starts_with($back, '/admin') ? $back : '/admin/posts');
    }

    /**
     * Восстановить версию поста из истории.
     */

    /**
     * Мягкое удаление поста (POST).
     */
    public function destroy(int $id): void
    {
        $this->authorizeRecordOfType($id, 'post');

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin');
            return;
        }

        Post::softDelete($id);

        Audit::log('post.delete', 'post', $id);
        $this->container->hooks()->doAction(Hooks::POST_DELETED, $id);
        Session::setFlash('admin', $this->t('admin.post_moved_trash'));
        Redirect::to('/admin');
    }

    /** Восстановить мягко удалённый пост (POST). */
    public function restorePost(int $id): void
    {
        $this->authorizeRecordOfType($id, 'post');

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin?status=deleted');
            return;
        }

        Post::restore($id);
        Audit::log('post.restore', 'post', $id);
        Session::setFlash('admin', $this->t('admin.post_restored'));
        Redirect::to('/admin?status=deleted');
    }



    /** Экспорт записи в Markdown (GET). */
    public function exportMarkdown(string $id): string
    {
        $this->authorizeRecord((int) $id);

        $post = PostAdminQuery::findById((int) $id);
        if ($post === null) {
            throw new Http404NotFoundException();
        }

        $document = (new PostMarkdown())->render($post, Taxonomy::forPostAllTypes((int) $post['id']));

        $slug = (string) $post['slug'] !== '' ? (string) $post['slug'] : 'post-' . $post['id'];

        BinaryResponse::send($document, 'text/markdown; charset=utf-8', [
            'Content-Disposition' => 'attachment; filename="' . $slug . '.md"',
            'Cache-Control' => 'no-store',
        ]);
    }

}
