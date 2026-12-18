<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Media;
use App\Models\Post;
use App\Models\PostAdminQuery;
use App\Models\PostAutosave;
use App\Models\PostRevision;
use App\Models\Taxonomy;
use App\Services\Admin\PostAdminService;
use App\Services\Auth\AuthService;
use App\Services\Content\PostTypes;
use App\Services\Hooks\Hooks;
use App\Services\Pagination\Paginator;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Webmention\WebmentionOutgoingService;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Админка: записи — список, создание, правка и автосохранение.
 * Массовые действия, корзина и экспорт — в PostActionsController.
 */
final class PostController extends Controller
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

        // «Удалённые» — та же страница, но из мягко удалённых записей.
        $deleted = $status === 'deleted';
        if ($deleted) {
            [$posts, $total] = PostAdminQuery::trashedPage($limit, $params['offset'], $authorId, 'post', $sectionIds);
        } else {
            [$posts, $total] = PostAdminQuery::adminPage('post', $query, $status, $limit, $params['offset'], $authorId, $sectionIds);
        }

        $scheduledUpcoming = $deleted ? [] : PostAdminQuery::scheduledUpcoming(7, 10, $authorId);
        foreach ($scheduledUpcoming as &$scheduledRow) {
            $base = PostTypes::adminUrl((string) ($scheduledRow['type'] ?? 'post')) ?? '/admin/posts';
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

    /** Форма создания поста. */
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

    /** Сохранение нового поста (POST). */
    public function store(): void
    {
        $this->authorizeCreate('post');

        if (!$this->allowCreateRate('post', '/admin/posts/create')) {
            return;
        }

        $data = $this->forms()->validatePostData();
        $authorId = (int) (new AuthService())->id();

        $id = (new PostAdminService($this->forms()))->create($data, $authorId);

        $this->container->hooks()->doAction(Hooks::POST_SAVED, $id, $data, true);

        if (($data['status'] ?? '') === 'published') {
            (new WebmentionOutgoingService())->enqueueForPost(array_merge($data, ['id' => $id]));
        }

        Session::setFlash('admin', $this->t('admin.post_created'));
        $this->forms()->flashSchedule($data);
        Redirect::to('/admin/posts/' . $id . '/edit');
    }

    /** Форма редактирования поста. */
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

    /** Обновление поста (POST). */
    public function update(int $id): void
    {
        $post = PostAdminQuery::findForEdit($id);

        if ($post === null || (string) ($post['type'] ?? '') !== 'post') {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->authorizePost($post);

        $forms = $this->forms();
        $data = $forms->validatePostData($id);

        // Если поле редактора вообще не передано, сохраняем прежнее тело.
        // Пустой ответ и явную очистку разбирает PostFormService.
        if ($forms->contentState() === 'absent' && (string) ($post['content_json'] ?? '') !== '') {
            $data['content_json'] = $post['content_json'];
        }

        $versionField = trim((string) $this->request()->post('version')->asString());
        $expectedVersion = $versionField !== '' ? (int) $versionField : null;
        $userId = (int) (new AuthService())->id();
        $service = new PostAdminService($forms);

        $updated = $service->update($id, $post, $data, $expectedVersion, $userId);

        if (!$updated) {
            // Присланный вариант сохраняем в автосохранении этого редактора,
            // чтобы его можно было сравнить с новой версией и восстановить.
            $service->saveConflictAutosave($id, $data, $userId);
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

        $savedMessage = $this->t('admin.post_saved');
        if ($forms->contentState() === 'clear') {
            $savedMessage .= ' ' . $this->t('admin.content_cleared');
        }
        Session::setFlash('admin', $savedMessage);
        $forms->flashSchedule($data);
        Redirect::to('/admin/posts/' . $id . '/edit');
    }

    /** Автосохранение черновика из редактора (JSON). */
    public function autosave(int $id): string
    {
        $this->response()->setHeader('Content-Type', 'application/json; charset=utf-8');

        $autosaveRow = PostAdminQuery::accessRow($id);
        if ($autosaveRow === null) {
            return (string) json_encode(['ok' => 0, 'message' => $this->t('error.404.title')]);
        }
        if (!$this->canManagePost($autosaveRow)) {
            return (string) json_encode(['ok' => 0, 'message' => $this->t('error.403.title')]);
        }

        return (string) json_encode($this->forms()->autosave($id, (int) (new AuthService())->id()));
    }
}
