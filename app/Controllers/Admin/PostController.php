<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Media;
use App\Models\Post;
use App\Models\PostAdminQuery;
use App\Models\PostAuthor;
use App\Models\UserQuery;
use App\Models\PostAutosave;
use App\Models\PostRevision;
use App\Models\Taxonomy;
use App\Services\Admin\PostFormService;
use App\Services\Auth\AuthService;
use App\Services\Content\PostTypes;
use App\Services\Export\PostMarkdown;
use App\Services\Http\BinaryResponse;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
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
            $this->request(),
            fn (string $key, array $params = []): string => $this->t($key, $params)
        );
    }
    /**
     * Список постов (админка).
     */
    public function index(): string
    {
        $limit = 50;
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $offset = ($page - 1) * $limit;

        $query = trim((string) ($this->request()->get('q')?->asString() ?? ''));
        $status = (string) ($this->request()->get('status')?->asString() ?: 'all');
        $status = in_array($status, ['all', 'published', 'scheduled', 'draft', 'deleted'], true) ? $status : 'all';

// «Удалённые» — та же страница, но из мягко удалённых записей.
        $deleted = $status === 'deleted';
        $managesAll = Gate::allowsCurrent(PostTypes::capability('post'));
        $authorId = $managesAll ? null : (new AuthService())->id();
        if ($deleted) {
            [$posts, $total] = PostAdminQuery::trashedPage($limit, $offset, $authorId, 'post');
        } else {
            [$posts, $total] = PostAdminQuery::adminPage('post', $query, $status, $limit, $offset, $authorId);
        }

        return $this->adminRender('admin/posts/index', [
            'title' => $this->t('admin.posts_title'),
            'active' => 'posts',
            'posts' => $posts,
            'query' => $query,
            'status' => $status,
            'counts' => PostAdminQuery::adminCounts('post', $authorId),
            'total' => $total,
            'page' => $page,
            'last_page' => Paginator::lastPageFor($total, $limit),
            'hasMore' => count($posts) === $limit,
            'scheduledUpcoming' => $deleted ? [] : PostAdminQuery::scheduledUpcoming(7, 10, $authorId),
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
            'csrf' => Csrf::token(),
            'categories' => Taxonomy::all(Taxonomy::CATEGORY),
            'mediaList' => Media::all(200),
            'currentCover' => 0,
            'coAuthorUsers' => UserQuery::forAdminPage('', 500, 0)[0],
            'coAuthorIds' => [],
        ]);
    }

    /**
     * Сохранение нового поста (POST).
     */
    public function store(): void
    {
        $this->authorizeCreate('post');

        $data = $this->forms()->validatePostData();

        $authorId = (new AuthService())->id();
        $id = Post::createPost(array_merge($data, ['author_id' => $authorId]));

        $this->forms()->syncTaxonomies($id, $data['category_id'], $data['tags']);
        PostAuthor::sync($id, (array) ($_POST['co_authors'] ?? []), (int) $authorId);

        $this->container->hooks()->doAction('post.saved', $id, $data, false);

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

        if ($post === null) {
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
            'csrf' => Csrf::token(),
            'categories' => $allCategories,
            'currentCategory' => $currentCategory,
            'postTags' => $postTaxIds['tags'],
            'mediaList' => Media::all(200),
            'currentCover' => (int) ($post['cover_id'] ?? 0),
            'revisions' => PostRevision::forPost($id, 10),
            'autosave' => PostAutosave::get($id),
            'preview_url' => '/preview/' . $id . '/' . Post::previewToken($id),
            'coAuthorUsers' => UserQuery::forAdminPage('', 500, 0)[0],
            'coAuthorIds' => array_map(static fn (array $a): int => (int) $a['id'], PostAuthor::forPost($id)),
        ]);
    }

    /**
     * Обновление поста (POST).
     */
    public function update(int $id): void
    {
        $post = PostAdminQuery::findForEdit($id);

        if ($post === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->authorizePost($post);

        $data = $this->forms()->validatePostData($id);

        // Пустое или повреждённое тело из формы не должно затирать сохранённый контент.
        if ($data['content_json'] === null && (string) ($post['content_json'] ?? '') !== '') {
            $data['content_json'] = $post['content_json'];
        }

        Post::updatePost($id, $data);
        $this->forms()->syncTaxonomies($id, $data['category_id'], $data['tags']);
        PostAuthor::sync($id, (array) ($_POST['co_authors'] ?? []), (int) ($post['author_id'] ?? 0));

        // История версий: снимок сохранённого состояния + очистка автосохранения.
        $saved = PostAdminQuery::findForEdit($id);
        if ($saved !== null) {
            PostRevision::snapshot($id, $saved, (new AuthService())->id(), 'save');
        }
        PostAutosave::clear($id);

        $this->container->hooks()->doAction('post.saved', $id, $data, true);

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
            return (string) json_encode(['ok' => 0, 'message' => $this->t('admin.autosave_empty')]);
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

        if (!$this->validCsrf('/admin')) {
            return;
        }

        $action = trim((string) $this->request()->post('action')->asString());
        $raw = $_POST['ids'] ?? [];
        $ids = is_array($raw) ? array_slice(array_map('intval', $raw), 0, 200) : [];
        $ids = array_values(array_filter($ids));

        if ($ids === []) {
            Session::setFlash('admin_error', $this->t('admin.no_posts_selected'));
            Redirect::to('/admin');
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

        Redirect::to($back !== '' && str_starts_with($back, '/admin') ? $back : '/admin');
    }

    /**
     * Восстановить версию поста из истории.
     */

    /**
     * Мягкое удаление поста (POST).
     */
    public function destroy(int $id): void
    {
        $post = PostAdminQuery::findForEdit($id);

        if ($post === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->authorizePost($post);

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin');
            return;
        }

        Post::softDelete($id);

        Audit::log('post.delete', 'post', $id);
        $this->container->hooks()->doAction('post.deleted', $id);
        Session::setFlash('admin', $this->t('admin.post_moved_trash'));
        Redirect::to('/admin');
    }

    /** Восстановить мягко удалённый пост (POST). */
    public function restorePost(int $id): void
    {
        $this->authorizeRecord($id);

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
