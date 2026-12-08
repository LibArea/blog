<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Comment;
use App\Models\Media;
use App\Models\MenuItem;
use App\Models\Post;
use App\Models\PostAutosave;
use App\Models\PostRevision;
use App\Models\Settings;
use App\Models\Taxonomy;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Http\BinaryResponse;
use App\Services\I18n\TranslatorService;
use App\Services\Markdown\EditorJsToMarkdown;
use App\Services\Backup\BackupService;
use App\Services\Content\ContentAudit;
use App\Services\EditorJsRenderer;
use App\Services\Maintenance\Maintenance;
use App\Services\Security\Audit;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;
use App\Services\Security\Csrf;
use Hleb\Static\DB;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Админ-панель: управление постами блога.
 *
 * Все методы защищены middleware AdminMiddleware (только администратор).
 */
final class AdminController extends Controller
{
    /** Перевод строки интерфейса. */
    private function t(string $key, array $params = []): string
    {
        return TranslatorService::instance()->t($key, $params);
    }

    /**
     * Список постов (админка).
     */
    public function index(): string
    {
        $limit = 50;
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $offset = ($page - 1) * $limit;

        $query = trim((string) $this->request()->get('q')?->asString() ?? '');
        $status = (string) ($this->request()->get('status')?->asString() ?: 'all');
        $status = in_array($status, ['all', 'published', 'scheduled', 'draft'], true) ? $status : 'all';

        $posts = Post::adminList($query, $status, $limit, $offset);
        $total = Post::countAdmin($query, $status);

        return $this->adminRender('admin/posts/index', [
            'title' => $this->t('admin.posts_title'),
            'active' => 'posts',
            'posts' => $posts,
            'query' => $query,
            'status' => $status,
            'counts' => Post::adminCounts(),
            'total' => $total,
            'page' => $page,
            'last_page' => max(1, (int) ceil($total / $limit)),
            'hasMore' => count($posts) === $limit,
            'scheduledUpcoming' => Post::scheduledUpcoming(7, 10),
            'csrf' => Csrf::token(),
        ]);
    }

    /**
     * Форма создания поста.
     */
    public function create(): string
    {
        return $this->adminRender('admin/posts/edit', [
            'title' => $this->t('admin.post_new_title'),
            'active' => 'posts',
            'post' => null,
            'csrf' => Csrf::token(),
            'categories' => Taxonomy::all(Taxonomy::CATEGORY),
            'mediaList' => Media::all(200),
            'currentCover' => 0,
        ]);
    }

    /**
     * Сохранение нового поста (POST).
     */
    public function store(): void
    {
        $data = $this->validatePostData();

        $authorId = (new AuthService())->id();
        $id = Post::createPost(array_merge($data, ['author_id' => $authorId]));

        $this->syncTaxonomies($id, $data['category_id'], $data['tags']);

        $this->container->hooks()->doAction('post.saved', $id, $data, false);

        Session::setFlash('admin', $this->t('admin.post_created'));
        $this->flashSchedule($data);
        Redirect::to('/admin/posts/' . $id . '/edit');
    }

    /**
     * Форма редактирования поста.
     */
    public function edit(int $id): string
    {
        $post = Post::findForEdit($id);

        if ($post === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $currentCategory = null;
        $allCategories = Taxonomy::all(Taxonomy::CATEGORY);

        // Возвращаем в форму категорию и теги (MPTT/плоские связи).
        $postTaxIds = $this->postTaxonomyIds($id);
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
        ]);
    }

    /**
     * Обновление поста (POST).
     */
    public function update(int $id): void
    {
        $post = Post::findForEdit($id);

        if ($post === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $data = $this->validatePostData($id);

        // Пустое или повреждённое тело из формы не должно затирать сохранённый контент.
        if ($data['content_json'] === null && (string) ($post['content_json'] ?? '') !== '') {
            $data['content_json'] = $post['content_json'];
        }

        Post::updatePost($id, $data);
        $this->syncTaxonomies($id, $data['category_id'], $data['tags']);

        // История версий: снимок сохранённого состояния + очистка автосохранения.
        $saved = Post::findForEdit($id);
        if ($saved !== null) {
            PostRevision::snapshot($id, $saved, (new AuthService())->id(), 'save');
        }
        PostAutosave::clear($id);

        $this->container->hooks()->doAction('post.saved', $id, $data, true);

        Audit::log('post.update', 'post', $id);

        Session::setFlash('admin', $this->t('admin.post_saved'));
        $this->flashSchedule($data);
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

        if (Post::findForEdit($id) === null) {
            return (string) json_encode(['ok' => 0, 'message' => $this->t('error.404.title')]);
        }

        $contentJson = $this->contentJsonFromRequest();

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
     * Предпросмотр версии: отрендеренный HTML без записи в пост.
     *
     * Отдаётся через BinaryResponse, иначе отладочная панель дописывается
     * в тело и фрагмент ломается.
     */
    public function revisionPreview(int $id, int $revisionId): string
    {
        $post = Post::findForEdit($id);
        $revision = PostRevision::find($revisionId);

        if ($post === null || $revision === null || (int) $revision['post_id'] !== $id) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $createdAt = (string) ($revision['created_at'] ?? '');
        $title = (string) ($revision['title'] ?? '');
        $excerpt = trim((string) ($revision['excerpt'] ?? ''));
        $content = (new EditorJsRenderer())->render((string) ($revision['content_json'] ?? ''));

        $html = '<div class="revision-preview">'
            . '<div class="text-secondary small mb-2">'
            . $e($this->t('admin.revision_view_meta', ['datetime' => $createdAt !== '' ? date('d.m.Y H:i:s', strtotime($createdAt)) : '—']))
            . '</div>'
            . '<h3 class="h5 mb-2">' . $e($title !== '' ? $title : $this->t('admin.revision_view_untitled')) . '</h3>'
            . ($excerpt !== '' ? '<p class="text-secondary">' . $e($excerpt) . '</p>' : '')
            . '<div class="m-content">' . $content . '</div>'
            . '</div>';

        BinaryResponse::send($html, 'text/html; charset=utf-8', ['Cache-Control' => 'no-store']);
    }

    /**
     * Сравнение версии с текущим состоянием поста (HTML для модалки).
     */
    public function revisionDiff(int $id, int $revisionId): string
    {
        $post = Post::findForEdit($id);
        $revision = PostRevision::find($revisionId);

        if ($post === null || $revision === null || (int) $revision['post_id'] !== $id) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $rows = (new \App\Services\RevisionDiff())->compare($revision, $post);

        $e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $labels = [
            'added' => $this->t('admin.diff_added'),
            'removed' => $this->t('admin.diff_removed'),
            'changed' => $this->t('admin.diff_changed'),
        ];
        $badges = [
            'added' => 'success',
            'removed' => 'danger',
            'changed' => 'warning',
        ];

        if ($rows === []) {
            $html = '<div class="alert alert-secondary mb-0">' . $e($this->t('admin.diff_empty')) . '</div>';
        } else {
            $html = '<div class="list-group list-group-flush">';
            foreach ($rows as $row) {
                $type = (string) $row['type'];
                $html .= '<div class="list-group-item px-0">'
                    . '<div class="d-flex justify-content-between align-items-center mb-1">'
                    . '<strong class="small">' . $e((string) $row['label']) . '</strong>'
                    . '<span class="badge text-bg-' . ($badges[$type] ?? 'secondary') . '">' . $e($labels[$type] ?? $type) . '</span>'
                    . '</div>';

                if ((string) $row['from'] !== '') {
                    $html .= '<div class="small text-danger text-break">− ' . $e((string) $row['from']) . '</div>';
                }
                if ((string) $row['to'] !== '') {
                    $html .= '<div class="small text-success text-break">+ ' . $e((string) $row['to']) . '</div>';
                }

                $html .= '</div>';
            }
            $html .= '</div>';
        }

        BinaryResponse::send(
            '<div class="revision-diff">' . $html . '</div>',
            'text/html; charset=utf-8',
            ['Cache-Control' => 'no-store']
        );
    }
    public function restoreRevision(int $id, int $revisionId): void
    {
        if (!$this->validCsrf('/admin/posts/' . $id . '/edit')) {
            return;
        }

        $post = Post::findForEdit($id);
        $revision = PostRevision::find($revisionId);

        if ($post === null || $revision === null || (int) $revision['post_id'] !== $id) {
            Session::setFlash('admin_error', $this->t('admin.revision_not_found'));
            Redirect::to('/admin/posts/' . $id . '/edit');
        }

        // Текущее состояние тоже сохраняем, чтобы восстановление было обратимым.
        PostRevision::snapshot($id, $post, (new AuthService())->id(), 'restore');
        Post::applyRevision($id, $revision);

        Audit::log('post.restore_revision', 'post', $id, ['revision' => $revisionId]);

        Session::setFlash('admin', $this->t('admin.revision_restored', ['datetime' => date('d.m.Y H:i', strtotime((string) $revision['created_at']))]));
        Redirect::to('/admin/posts/' . $id . '/edit');
    }

    /**
     * Мягкое удаление поста (POST).
     */
    public function destroy(int $id): void
    {
        $post = Post::findForEdit($id);

        if ($post === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin');
        }

        Post::softDelete($id);

        Audit::log('post.delete', 'post', $id);
        Session::setFlash('admin', $this->t('admin.post_moved_trash'));
        Redirect::to('/admin');
    }

    /**
     * Корзина: мягко удалённые посты.
     */
    public function trash(): string
    {
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $limit = 50;
        $offset = ($page - 1) * $limit;

        return $this->adminRender('admin/posts/trash', [
            'title' => $this->t('admin.trash_title'),
            'active' => 'trash',
            'posts' => Post::trashed($limit, $offset),
            'total' => Post::countTrashed(),
            'page' => $page,
            'csrf' => Csrf::token(),
        ]);
    }

    /** Восстановить пост из корзины (POST). */
    public function restorePost(int $id): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/trash');
        }

        Post::restore($id);
        Audit::log('post.restore', 'post', $id);
            Session::setFlash('admin', $this->t('admin.post_restored'));
        Redirect::to('/admin/trash');
    }

    /** Удалить пост из корзины окончательно (POST). */
    public function forceDeletePost(int $id): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/trash');
        }

        Post::forceDelete($id);
        Audit::log('post.force_delete', 'post', $id);
        Session::setFlash('admin', $this->t('admin.post_deleted_forever'));
        Redirect::to('/admin/trash');
    }

    /**
     * Список плагинов с возможностью включения/выключения.
     */
    public function plugins(): string
    {
        $manager = $this->container->plugins();

        return $this->adminRender('admin/plugins/index', [
            'title' => $this->t('admin.plugins_title'),
            'active' => 'plugins',
            'plugins' => $manager->all(),
            'enabled' => $manager->enabled(),
            'errors' => $manager->errors(),
            'csrf' => Csrf::token(),
        ]);
    }

    /** Включить плагин (POST). */
    public function activatePlugin(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/plugins');
        }

        $slug = trim((string) $this->request()->post('slug')->asString());

        if ($slug !== '' && $this->container->plugins()->activate($slug)) {
            Session::setFlash('admin', $this->t('admin.plugin_enabled_msg', ['slug' => $slug]));
        } else {
            Session::setFlash('admin_error', $this->t('admin.plugin_activate_failed'));
        }

        Redirect::to('/admin/plugins');
    }

    /** Выключить плагин (POST). */
    public function deactivatePlugin(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/plugins');
        }

        $slug = trim((string) $this->request()->post('slug')->asString());

        if ($slug !== '') {
            $this->container->plugins()->deactivate($slug);
            Session::setFlash('admin', $this->t('admin.plugin_disabled_msg', ['slug' => $slug]));
        }

        Redirect::to('/admin/plugins');
    }

    /**
     * Комментарии: список с фильтром по статусу.
     */
    public function comments(): string
    {
        $status = trim((string) $this->request()->get('status')?->asString() ?? '') ?: null;
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $limit = 50;
        $offset = ($page - 1) * $limit;

        return $this->adminRender('admin/comments/index', [
            'title' => $this->t('admin.comments_title'),
            'active' => 'comments',
            'comments' => Comment::forAdmin($status, $limit, $offset),
            'status_filter' => $status,
            'counts' => Comment::counts(),
            'page' => $page,
            'csrf' => Csrf::token(),
        ]);
    }

    /** Изменить статус комментария (approve/pending/spam). */
    public function commentStatus(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/comments');
        }

        $id = $this->request()->post('id')->asPositiveInt();
        $status = trim((string) $this->request()->post('status')->asString());

        if ($id > 0 && Comment::setStatus($id, $status)) {
            Audit::log('comment.status', 'comment', $id, ['status' => $status]);
            Session::setFlash('admin', $this->t('admin.comment_status_updated'));
        }

        Redirect::to('/admin/comments');
    }

    /** Изменить текст комментария. */
    public function commentUpdate(): void
    {
        $status = trim((string) $this->request()->post('status')->asString());
        $page = max(1, $this->request()->post('page')->asPositiveInt());

        $back = '/admin/comments';
        if (in_array($status, Comment::STATUSES, true)) {
            $back .= '?status=' . rawurlencode($status);
            if ($page > 1) {
                $back .= '&page=' . $page;
            }
        } elseif ($page > 1) {
            $back .= '?page=' . $page;
        }

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to($back);
        }

        $id = $this->request()->post('id')->asPositiveInt();
        $content = trim((string) $this->request()->post('content')->asString());

        if ($id <= 0) {
            Redirect::to($back);
        }

        $minLength = Settings::number('comments.min_length', 1, 500);
        if (mb_strlen($content) < $minLength) {
            Session::setFlash('admin_error', $this->t('admin.comment_edit_short'));
            Redirect::to($back);
        }

        if (Comment::update($id, $content)) {
            Audit::log('comment.update', 'comment', $id);
            Session::setFlash('admin', $this->t('admin.comment_edited'));
        }

        Redirect::to($back);
    }

    /** Удалить комментарий. */
    public function commentDelete(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/comments');
        }

        $id = $this->request()->post('id')->asPositiveInt();

        if ($id > 0) {
            Comment::delete($id);
            Audit::log('comment.delete', 'comment', $id);
            Session::setFlash('admin', $this->t('admin.comment_deleted'));
        }

        Redirect::to('/admin/comments');
    }

    /**
     * Медиабиблиотека.
     */
    public function media(): string
    {
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $limit = 60;
        $offset = ($page - 1) * $limit;

        return $this->adminRender('admin/media/index', [
            'title' => $this->t('admin.media_title'),
            'active' => 'media',
            'media' => Media::all($limit, $offset),
            'total' => Media::count(),
            'page' => $page,
            'hasMore' => Media::count() > $page * $limit,
            'csrf' => Csrf::token(),
            'posts' => Post::titlesForSelect(100),
        ]);
    }

    /**
     * Страница медиатеки для выбора обложки: JSON с миниатюрами.
     *
     * Ответ отдаётся через BinaryResponse: в режиме отладки фреймворк
     * дописывает панель в тело GET-ответа и JSON перестаёт разбираться.
     */
    public function mediaPicker(): string
    {
        $tab = (string) ($this->request()->get('tab')?->asString() ?: 'recent');
        $tab = in_array($tab, ['recent', 'all'], true) ? $tab : 'recent';

        $query = $tab === 'all' ? trim((string) $this->request()->get('q')?->asString()) : '';
        $requestedPage = (int) $this->request()->get('page')?->asPositiveInt();
        $page = $tab === 'all' && $requestedPage > 0 ? $requestedPage : 1;
        $limit = $tab === 'recent' ? 12 : 24;

        if ($tab === 'recent') {
            $rows = Media::all($limit);
            $total = count($rows);
            $pages = 1;
        } else {
            $rows = Media::search($query, $limit, ($page - 1) * $limit);
            $total = Media::countSearch($query);
            $pages = max(1, (int) ceil($total / $limit));
        }

        $items = [];

        foreach ($rows as $media) {
            $path = (string) ($media['path'] ?? '');
            if ($path === '') {
                continue;
            }

            $items[] = [
                'id' => (int) $media['id'],
                'path' => $path,
                'name' => basename($path),
                'alt' => (string) ($media['alt'] ?? ''),
                'thumb' => \App\Services\Images\ImageProcessor::variantPath($path, 480),
                'url' => '/' . ltrim($path, '/'),
                'width' => (int) ($media['width'] ?? 0),
                'height' => (int) ($media['height'] ?? 0),
            ];
        }

        $json = $this->json([
            'items' => $items,
            'tab' => $tab,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'csrf' => Csrf::token(),
            'upload_url' => '/admin/media/upload',
        ]);

        BinaryResponse::send($json, 'application/json; charset=utf-8', ['Cache-Control' => 'no-store']);
    }

    /**
     * Загрузка изображения (JSON для EditorJS image-tool и библиотеки).
     */
    public function uploadMedia(): string
    {
        $this->response()->setHeader('Content-Type', 'application/json; charset=utf-8');

        // CSRF: заголовок от кастомного загрузчика либо поле формы.
        $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $this->request()->post('csrf')->asString());
        if (!Csrf::validate($token)) {
            return $this->json(['success' => 0, 'message' => $this->t('error.session_short')]);
        }

        $file = $_FILES['file'] ?? null;
        if (!is_array($file)) {
            return $this->json(['success' => 0, 'message' => $this->t('admin.file_not_uploaded')]);
        }

        try {
            $image = (new \App\Services\Images\ImageProcessor())->storeUpload($file);
        } catch (\Throwable $e) {
            return $this->json(['success' => 0, 'message' => $e->getMessage()]);
        }

        $id = Media::create([
            'disk' => 'local',
            'path' => $image['path'],
            'mime' => $image['mime'],
            'width' => $image['width'],
            'height' => $image['height'],
            'bytes' => $image['bytes'],
        ]);

        $this->container->hooks()->doAction('media.uploaded', $id, $image);

        return $this->json([
            'success' => 1,
            'file' => [
                'url' => '/' . $image['path'],
                'size' => $image['bytes'],
                'name' => basename($image['path']),
                'id' => $id,
            ],
        ]);
    }

    /** Удалить медиафайл и запись. */
    public function deleteMedia(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/media');
        }

        $id = $this->request()->post('id')->asPositiveInt();
        $item = $id > 0 ? Media::find($id) : null;

        if ($item !== null) {
            if (Media::usedInPosts($id, (string) ($item['path'] ?? '')) > 0) {
                Session::setFlash('admin_error', $this->t('admin.file_in_use'));
                Redirect::to('/admin/media');
            }

            \App\Services\Images\ImageProcessor::deleteFiles((string) ($item['path'] ?? ''));
            Media::delete($id);
            Audit::log('media.delete', 'media', $id);
            Session::setFlash('admin', $this->t('admin.file_deleted'));
        }

        Redirect::to('/admin/media');
    }

    /** Обновить alt-текст медиафайла. */
    public function updateMediaAlt(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/media');
        }

        $id = $this->request()->post('id')->asPositiveInt();
        $alt = (string) $this->request()->post('alt')->asString();

        if ($id > 0 && Media::updateAlt($id, $alt)) {
            Audit::log('media.alt', 'media', $id);
            Session::setFlash('admin', $this->t('admin.media_alt_saved'));
        }

        Redirect::to('/admin/media');
    }

    /** Удалить несколько медиафайлов сразу (используемые пропускаются). */
    public function bulkDeleteMedia(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/media');
        }

        $raw = $this->request()->post('ids')->value();
        $ids = is_array($raw) ? array_values(array_unique(array_map('intval', $raw))) : [];
        $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));

        $deleted = 0;
        $skipped = 0;

        foreach (array_slice($ids, 0, 200) as $id) {
            $item = Media::find($id);
            if ($item === null) {
                continue;
            }
            if (Media::usedInPosts($id, (string) ($item['path'] ?? '')) > 0) {
                $skipped++;
                continue;
            }
            \App\Services\Images\ImageProcessor::deleteFiles((string) ($item['path'] ?? ''));
            Media::delete($id);
            $deleted++;
        }

        if ($deleted > 0) {
            Audit::log('media.bulk_delete', 'media', 0, ['deleted' => $deleted, 'skipped' => $skipped]);
            Session::setFlash('admin', $this->t('admin.media_bulk_deleted', ['count' => $deleted]));
        }

        if ($skipped > 0) {
            Session::setFlash('admin_error', $this->t('admin.media_bulk_skipped', ['count' => $skipped]));
        }

        Redirect::to('/admin/media');
    }

    /** Назначить медиафайл обложкой записи. */
    public function setMediaCover(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/media');
        }

        $mediaId = $this->request()->post('media_id')->asPositiveInt();
        $postId = $this->request()->post('post_id')->asPositiveInt();

        $media = $mediaId > 0 ? Media::find($mediaId) : null;
        $post = $postId > 0 ? Post::findById($postId) : null;

        if ($media === null || $post === null) {
            Session::setFlash('admin_error', $this->t('error.404.title'));
            Redirect::to('/admin/media');
        }

        DB::run("UPDATE `posts` SET `cover_id` = ?, `updated_at` = NOW() WHERE `id` = ?", [$mediaId, $postId]);
        Audit::log('media.cover', 'media', $mediaId, ['post' => $postId]);

        Session::setFlash('admin', $this->t('admin.media_cover_set', ['title' => (string) $post['title']]));
        Redirect::to('/admin/media');
    }
    /**
     * Состояние сайта: проверки готовности к работе в интернете.
     */
    public function status(): string
    {
        $checks = (new \App\Services\Health\Readiness())->checks();

        $errors = 0;
        $warnings = 0;

        foreach ($checks as $check) {
            if (!$check['ok']) {
                if ($check['severity'] === 'error') {
                    $errors++;
                } else {
                    $warnings++;
                }
            }
        }

        $maintenance = new Maintenance();

        $backups = [];
        foreach (glob(dirname(__DIR__, 2) . '/storage/backups/backup-*.tar.gz') ?: [] as $file) {
            $backups[] = [
                'name' => basename($file),
                'size' => (int) filesize($file),
                'time' => (int) filemtime($file),
            ];
        }
        usort($backups, static fn (array $a, array $b): int => $b['time'] <=> $a['time']);

        return $this->adminRender('admin/status/index', [
            'title' => $this->t('status.title'),
            'active' => 'status',
            'checks' => $checks,
            'errors' => $errors,
            'warnings' => $warnings,
            'cron_url' => '/cron/' . $maintenance->token(),
            'cron_last' => $maintenance->lastRunAt(),
            'backups' => $backups,
        ]);
    }

    public function audit(): string
    {
        $limit = 100;
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $offset = ($page - 1) * $limit;
        $total = Audit::count();

        return $this->adminRender('admin/audit/index', [
            'title' => $this->t('admin.audit_title'),
            'active' => 'audit',
            'rows' => Audit::latest($limit, $offset),
            'total' => $total,
            'page' => $page,
            'last_page' => max(1, (int) ceil($total / $limit)),
        ]);
    }

    /**
     * Пользователи: список, роли, баны.
     */
    public function users(): string
    {
        $limit = 30;
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $offset = ($page - 1) * $limit;
        $search = trim((string) $this->request()->get('q')?->asString() ?? '');

        $total = User::countForAdmin($search);

        return $this->adminRender('admin/users/index', [
            'title' => $this->t('admin.users_title'),
            'active' => 'users',
            'users' => User::forAdmin($search, $limit, $offset),
            'query' => $search,
            'total' => $total,
            'page' => $page,
            'last_page' => max(1, (int) ceil($total / $limit)),
            'me' => (int) (new AuthService())->id(),
            'csrf' => Csrf::token(),
        ]);
    }

    /** Сменить роль пользователя. */
    public function userRole(int $id): void
    {
        if (!$this->validCsrf('/admin/users')) {
            return;
        }

        $role = trim((string) $this->request()->post('role')->asString());
        $me = (int) (new AuthService())->id();
        $user = User::findById($id);

        if ($user === null) {
            Session::setFlash('admin_error', $this->t('admin.user_not_found'));
        } elseif ($id === $me) {
            Session::setFlash('admin_error', $this->t('admin.user_role_self'));
        } elseif (!in_array($role, User::ROLES, true)) {
            Session::setFlash('admin_error', $this->t('admin.unknown_role'));
        } elseif (User::role($user) === 'admin' && $role !== 'admin' && User::countAdmins() <= 1) {
            Session::setFlash('admin_error', $this->t('admin.cannot_demote_last_admin'));
        } elseif (User::setRole($id, $role)) {
            Audit::log('user.role', 'user', $id, ['role' => $role]);
            Session::setFlash('admin', $this->t('admin.role_updated'));
        }

        Redirect::to('/admin/users');
    }

    /** Забанить пользователя (срок в днях, 0 — бессрочно). */
    public function userBan(int $id): void
    {
        if (!$this->validCsrf('/admin/users')) {
            return;
        }

        $rawDays = trim((string) $this->request()->post('days')->asString());
        if ($rawDays !== '' && (!ctype_digit($rawDays) || (int) $rawDays > 3650)) {
            Session::setFlash('admin_error', $this->t('admin.invalid_ban_days'));
            Redirect::to('/admin/users');
        }

        $days = (int) $rawDays;
        $reason = trim((string) $this->request()->post('reason')->asString());
        $me = (int) (new AuthService())->id();
        $user = User::findById($id);

        if ($user === null) {
            Session::setFlash('admin_error', $this->t('admin.user_not_found'));
        } elseif ($id === $me) {
            Session::setFlash('admin_error', $this->t('admin.cannot_ban_self'));
        } elseif (User::role($user) === 'admin') {
            Session::setFlash('admin_error', $this->t('admin.cannot_ban_admin'));
        } else {
            $until = $days > 0 ? date('Y-m-d H:i:s', time() + $days * 86400) : null;
            User::ban($id, $reason !== '' ? $reason : null, $until, $me);
            Audit::log('user.ban', 'user', $id, ['days' => $days, 'reason' => $reason]);
            Session::setFlash('admin', $this->t('admin.user_banned'));
        }

        Redirect::to('/admin/users');
    }

    /** Снять бан. */
    public function userUnban(int $id): void
    {
        if (!$this->validCsrf('/admin/users')) {
            return;
        }

        User::unban($id, (int) (new AuthService())->id());
        Audit::log('user.unban', 'user', $id);
        Session::setFlash('admin', $this->t('admin.ban_lifted'));

        Redirect::to('/admin/users');
    }

    /** Удалить (скрыть) пользователя. */
    public function userDelete(int $id): void
    {
        if (!$this->validCsrf('/admin/users')) {
            return;
        }

        $me = (int) (new AuthService())->id();
        $user = User::findById($id);

        if ($user === null) {
            Session::setFlash('admin_error', $this->t('admin.user_not_found'));
        } elseif ($id === $me) {
            Session::setFlash('admin_error', $this->t('admin.cannot_delete_self'));
        } elseif (User::role($user) === 'admin' && User::countAdmins() <= 1) {
            Session::setFlash('admin_error', $this->t('admin.cannot_delete_last_admin'));
        } else {
            User::delete($id, $me);
            Audit::log('user.delete', 'user', $id);
            Session::setFlash('admin', $this->t('admin.user_deleted'));
        }

        Redirect::to('/admin/users');
    }

    /** Проверка CSRF для POST-действий админки: при провале — флеш и редирект. */
    private function validCsrf(string $back): bool
    {
        if (Csrf::validate($this->request()->post('csrf')->asString())) {
            return true;
        }

        Session::setFlash('admin_error', $this->t('error.session_short'));
        Redirect::to($back);

        return false;
    }

    /**
     * Проверка почты: отправить тестовое письмо на указанный адрес.
     */
    public function mailTest(): void
    {
        if (!$this->validCsrf('/admin/settings?tab=mail')) {
            return;
        }

        $to = trim((string) $this->request()->post('email')->asString());
        if ($to === '') {
            $to = \App\Models\Settings::value('mail.notify_email');
        }

        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            Session::setFlash('admin_error', $this->t('admin.invalid_test_email'));
            Redirect::to('/admin/settings?tab=mail');
        }

        if (!\App\Services\Mail\Mailer::configured()) {
            Session::setFlash('admin_error', $this->t('admin.mail_not_configured'));
            Redirect::to('/admin/settings?tab=mail');
        }

        $ok = \App\Services\Mail\Mailer::send(
            $to,
            $this->t('admin.mail_test_subject'),
            $this->t('admin.mail_test_body', ['site' => htmlspecialchars((string) Settings::value('site.name'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')])
        );

        Session::setFlash(
            $ok ? 'admin' : 'admin_error',
            $ok ? $this->t('admin.mail_test_sent', ['email' => $to]) : $this->t('admin.mail_test_failed')
        );

        Redirect::to('/admin/settings?tab=mail');
    }

    /** JSON-ответ. */
    private function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"success":0}';
    }

    /**
     * Настройки сайта.
     */
    public function settingsPage(): string
    {
        return $this->adminRender('admin/settings/index', [
            'title' => $this->t('settings.title'),
            'active' => 'settings',
            'csrf' => Csrf::token(),
            'values' => Settings::withDefaults(),
            'themes' => $this->container->themes()->themes(),
            'activeTheme' => $this->container->themes()->active(),
            'languages' => [
                'ru' => $this->t('nav.lang_ru'),
                'en' => $this->t('nav.lang_en'),
            ],
            'tab' => (string) ($this->request()->get('tab')?->asString() ?: 'site'),
        ]);
    }

    /** Создать резервную копию по кнопке (POST). */
    public function backupNow(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_expired'));
            Redirect::to('/admin/status');
        }

        $result = (new BackupService(dirname(__DIR__, 2)))->create();

        if ($result['ok']) {
            Session::setFlash('admin', $this->t('status.backup_created', ['name' => basename($result['path'] ?? '')]));
        } else {
            Session::setFlash('admin_error', $this->t('status.backup_failed', ['error' => $result['error'] ?? 'неизвестная ошибка']));
        }

        Redirect::to('/admin/status');
    }

    /** Скачать готовый архив (GET). */
    public function downloadBackup(string $file): string
    {
        $name = basename($file);

        if (!preg_match('/^backup-[A-Za-z0-9._-]+\.tar\.gz$/', $name)) {
            throw new Http404NotFoundException();
        }

        $path = dirname(__DIR__, 2) . '/storage/backups/' . $name;
        if (!is_file($path)) {
            throw new Http404NotFoundException();
        }

        BinaryResponse::send((string) file_get_contents($path), 'application/gzip', [
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Content-Length' => (string) filesize($path),
            'Cache-Control' => 'no-store',
        ]);
    }
    /** Картинка-превью темы для выбора оформления (GET). */
    public function themePreview(string $slug): string
    {
        $path = $this->container->themes()->previewPath($slug);

        if ($path === null || !is_file($path)) {
            throw new Http404NotFoundException();
        }

        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => null,
        };

        if ($mime === null) {
            throw new Http404NotFoundException();
        }

        BinaryResponse::send((string) file_get_contents($path), $mime, ['Cache-Control' => 'public, max-age=3600']);
    }
    /** Отчёт по качеству контента (GET). */
    public function content(): string
    {
        $report = (new ContentAudit())->report();

        return $this->adminRender('admin/content/index', [
            'title' => $this->t('admin.content_title'),
            'active' => 'content',
            'report' => $report,
        ]);
    }
    /** Список публичных страниц. */
    public function pagesList(): string
    {
        return $this->adminRender('admin/pages/index', [
            'title' => $this->t('admin.pages_title'),
            'active' => 'pages',
            'pages' => Post::pages(),
            'csrf' => Csrf::token(),
        ]);
    }

    /** Форма новой страницы. */
    public function pageCreate(): string
    {
        return $this->adminRender('admin/pages/edit', [
            'title' => $this->t('admin.page_create_title'),
            'active' => 'pages',
            'page' => null,
            'csrf' => Csrf::token(),
        ]);
    }

    /** Сохранить новую страницу. */
    public function pageStore(): void
    {
        $data = $this->validatePageData();

        $id = Post::createPost(array_merge($data, [
            'type' => 'page',
            'author_id' => (new AuthService())->id(),
        ]));

        $this->syncPageMenu($id, $data, null);

        Audit::log('page.create', 'post', $id);
        Session::setFlash('admin', $this->t('admin.page_created'));
        Redirect::to('/admin/pages/' . $id . '/edit');
    }

    /** Форма редактирования страницы. */
    public function pageEdit(int $id): string
    {
        $page = Post::findForEdit($id);

        if ($page === null || ($page['type'] ?? '') !== 'page') {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $this->adminRender('admin/pages/edit', [
            'title' => $this->t('admin.page_edit_title'),
            'active' => 'pages',
            'page' => $page,
            'in_menu' => MenuItem::findByUrl('/' . (string) $page['slug']) !== null,
            'csrf' => Csrf::token(),
        ]);
    }

    /** Обновить страницу. */
    public function pageUpdate(int $id): void
    {
        $page = Post::findForEdit($id);

        if ($page === null || ($page['type'] ?? '') !== 'page') {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $data = $this->validatePageData($id);

        if ($data['content_json'] === null && (string) ($page['content_json'] ?? '') !== '') {
            $data['content_json'] = $page['content_json'];
        }

        $oldSlug = (string) $page['slug'];
        Post::updatePost($id, array_merge($data, ['type' => 'page']));
        $this->syncPageMenu($id, $data, $oldSlug !== $data['slug'] ? $oldSlug : null);

        Audit::log('page.update', 'post', $id);
        Session::setFlash('admin', $this->t('admin.page_saved'));
        Redirect::to('/admin/pages/' . $id . '/edit');
    }

    /** Удалить страницу (в корзину). */
    public function pageDestroy(int $id): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/pages');
        }

        $page = Post::findForEdit($id);
        if ($page !== null) {
            $item = MenuItem::findByUrl('/' . (string) $page['slug']);
            if ($item !== null) {
                MenuItem::delete((int) $item['id']);
            }
        }

        Post::softDelete($id);
        Audit::log('page.delete', 'post', $id);
        Session::setFlash('admin', $this->t('admin.page_deleted'));
        Redirect::to('/admin/pages');
    }

    /**
     * Держать пункт меню в соответствии с галкой «добавить в меню».
     *
     * @param array<string, mixed> $data
     */
    private function syncPageMenu(int $id, array $data, ?string $oldSlug): void
    {
        $slug = (string) ($data['slug'] ?? '');
        if ($slug === '') {
            return;
        }

        $url = '/' . $slug;
        $wantsMenu = $this->request()->post('in_menu')->asString() === '1';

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
     * Проверка полей страницы.
     *
     * @return array<string, mixed>
     */
    private function validatePageData(?int $id = null): array
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_expired'));
            Redirect::to('/admin/pages');
        }

        $title = trim((string) $this->request()->post('title')->asString());
        if ($title === '') {
            Session::setFlash('admin_error', $this->t('admin.page_need_title'));
            Redirect::to($id === null ? '/admin/pages/create' : '/admin/pages/' . $id . '/edit');
        }

        $slugText = trim((string) $this->request()->post('slug')->asString());
        $slug = Post::uniqueSlug($slugText !== '' ? $slugText : $title, $id);

        $status = (string) $this->request()->post('status')->asString();
        $status = in_array($status, ['published', 'draft'], true) ? $status : 'draft';

        return [
            'title' => mb_substr($title, 0, 200),
            'slug' => $slug,
            'excerpt' => null,
            'content_json' => $this->contentJsonFromRequest(),
            'cover_id' => null,
            'seo_title' => null,
            'seo_description' => null,
            'in_sitemap' => $this->request()->post('in_sitemap')->asString() === '1' ? 1 : 0,
            'status' => $status,
            'published_at' => $this->publishedAtFromRequest($status),
        ];
    }
    /** Экспорт записи в Markdown (GET). */
    public function exportMarkdown(string $id): string
    {
        $post = Post::findById((int) $id);
        if ($post === null) {
            throw new Http404NotFoundException();
        }

        $md = (new EditorJsToMarkdown())->convert((string) ($post['content_json'] ?? ''));

        $category = '';
        $tags = [];
        foreach (Taxonomy::forPostAllTypes((int) $post['id']) as $term) {
            if (($term['taxonomy'] ?? '') === 'category') {
                $category = (string) $term['name'];
            } elseif (($term['taxonomy'] ?? '') === 'tag') {
                $tags[] = (string) $term['name'];
            }
        }

        $quote = static fn (string $value): string => '"' . str_replace('"', '\\"', $value) . '"';

        $front = ['---'];
        $front[] = 'title: ' . $quote((string) $post['title']);
        $front[] = 'slug: ' . (string) $post['slug'];
        $front[] = 'date: ' . (string) ($post['published_at'] ?? '');
        $front[] = 'status: ' . (string) $post['status'];
        if ($category !== '') {
            $front[] = 'category: ' . $quote($category);
        }
        if ($tags !== []) {
            $front[] = 'tags: [' . implode(', ', array_map($quote, $tags)) . ']';
        }
        if (!empty($post['excerpt'])) {
            $front[] = 'description: ' . $quote((string) $post['excerpt']);
        }
        if (!empty($post['cover_path'])) {
            $front[] = 'cover: ' . $quote((string) $post['cover_path']);
        }
        $front[] = '---';

        $document = implode("\n", $front)
            . "\n\n# " . trim((string) $post['title']) . "\n\n"
            . $md . "\n";

        $slug = (string) $post['slug'] !== '' ? (string) $post['slug'] : 'post-' . $post['id'];

        BinaryResponse::send($document, 'text/markdown; charset=utf-8', [
            'Content-Disposition' => 'attachment; filename="' . $slug . '.md"',
            'Cache-Control' => 'no-store',
        ]);
    }
    /** Сохранить настройки выбранного раздела (POST). */
    public function saveSettings(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_expired'));
            Redirect::to('/admin/settings');
        }

        $section = trim((string) $this->request()->post('section')->asString());

        $flag = fn (string $name): string =>
            trim((string) $this->request()->post($name)->asString()) === '1' ? '1' : '0';

        $values = match ($section) {
            'site' => [
                'site.name' => mb_substr(trim((string) $this->request()->post('site_name')->asString()), 0, 150),
                'site.description' => mb_substr(trim((string) $this->request()->post('site_description')->asString()), 0, 255),
                'site.posts_per_page' => (string) max(1, min(100, $this->request()->post('posts_per_page')->asPositiveInt() ?: 10)),
                'site.registration_enabled' => $flag('registration_enabled'),
                'site.default_lang' => in_array(
                    $lang = trim((string) $this->request()->post('default_lang')->asString()),
                    \App\Services\I18n\TranslatorService::SUPPORTED,
                    true
                ) ? $lang : \App\Services\I18n\TranslatorService::DEFAULT,
            ],
            'comments' => [
                'comments.enabled' => $flag('comments_enabled'),
                'comments.moderation' => $flag('comments_moderation'),
                'comments.guests_allowed' => $flag('comments_guests'),
                'comments.min_length' => (string) max(1, min(500, $this->request()->post('comments_min_length')->asPositiveInt() ?: 3)),
                'comments.mode' => trim((string) $this->request()->post('comments_mode')->asString()) === 'flat' ? 'flat' : 'threaded',
                'comments.max_depth' => (string) max(1, min(5, $this->request()->post('comments_max_depth')->asPositiveInt() ?: 3)),
            ],
            'media' => [
                'media.max_mb' => (string) max(1, min(64, $this->request()->post('media_max_mb')->asPositiveInt() ?: 12)),
                'media.quality' => (string) max(40, min(95, $this->request()->post('media_quality')->asPositiveInt() ?: 82)),
            ],
            'seo' => [
                'seo.title_template' => mb_substr(trim((string) $this->request()->post('seo_title_template')->asString()), 0, 120),
                'seo.description_default' => mb_substr(trim((string) $this->request()->post('seo_description_default')->asString()), 0, 255),
                'seo.og_image' => mb_substr(trim((string) $this->request()->post('seo_og_image')->asString()), 0, 255),
            ],
            'service' => [
                'service.maintenance' => $flag('maintenance'),
                'service.demo' => $flag('demo'),
            ],
            'captcha' => [
                'captcha.provider' => in_array($provider = trim((string) $this->request()->post('captcha_provider')->asString()), \App\Services\Security\Captcha::PROVIDERS, true) ? $provider : 'none',
                'captcha.recaptcha_site' => mb_substr(trim((string) $this->request()->post('captcha_recaptcha_site')->asString()), 0, 150),
                'captcha.recaptcha_secret' => mb_substr(trim((string) $this->request()->post('captcha_recaptcha_secret')->asString()), 0, 150),
                'captcha.smartcaptcha_site' => mb_substr(trim((string) $this->request()->post('captcha_smartcaptcha_site')->asString()), 0, 150),
                'captcha.smartcaptcha_secret' => mb_substr(trim((string) $this->request()->post('captcha_smartcaptcha_secret')->asString()), 0, 150),
                'captcha.on_register' => $flag('captcha_register'),
                'captcha.on_login' => $flag('captcha_login'),
                'captcha.on_comment' => $flag('captcha_comment'),
            ],
            'design' => [
                'site.theme' => $this->container->themes()->exists($theme = trim((string) $this->request()->post('theme')->asString())) ? $theme : 'default',
                'design.accent' => preg_match('/^#[0-9a-fA-F]{6}$/', $accent = trim((string) $this->request()->post('design_accent')->asString())) ? $accent : '#4f46e5',
                'design.font' => in_array($font = trim((string) $this->request()->post('design_font')->asString()), ['sans', 'serif'], true) ? $font : 'serif',
                'design.width' => in_array($width = trim((string) $this->request()->post('design_width')->asString()), ['narrow', 'normal', 'wide'], true) ? $width : 'normal',
                'design.header' => in_array($header = trim((string) $this->request()->post('design_header')->asString()), ['split', 'centered', 'bare'], true) ? $header : 'split',
                'design.show_masthead' => $flag('design_show_masthead'),
                'design.greeting' => mb_substr(trim((string) $this->request()->post('design_greeting')->asString()), 0, 600),
                'design.show_cover' => $flag('design_show_cover'),
                'design.show_progress' => $flag('design_show_progress'),
            ],
            'mail' => [
                'mail.transport' => in_array($transport = trim((string) $this->request()->post('mail_transport')->asString()), ['none', 'smtp', 'mail', 'log'], true) ? $transport : 'none',
                'mail.host' => mb_substr(trim((string) $this->request()->post('mail_host')->asString()), 0, 150),
                'mail.port' => (string) max(1, min(65535, $this->request()->post('mail_port')->asPositiveInt() ?: 587)),
                'mail.secure' => in_array($secure = trim((string) $this->request()->post('mail_secure')->asString()), ['tls', 'ssl', 'none'], true) ? $secure : 'tls',
                'mail.user' => mb_substr(trim((string) $this->request()->post('mail_user')->asString()), 0, 150),
                'mail.pass' => mb_substr((string) $this->request()->post('mail_pass')->asString(), 0, 150),
                'mail.from' => mb_substr(trim((string) $this->request()->post('mail_from')->asString()), 0, 150),
                'mail.from_name' => mb_substr(trim((string) $this->request()->post('mail_from_name')->asString()), 0, 150),
                'mail.notify_email' => mb_substr(trim((string) $this->request()->post('mail_notify_email')->asString()), 0, 150),
                'mail.notify_comments' => $flag('mail_notify_comments'),
            ],
            default => [],
        };

        if ($values === []) {
            Session::setFlash('admin_error', $this->t('admin.unknown_settings_section'));
            Redirect::to('/admin/settings');
        }

        if ($section === 'site' && ($values['site.name'] ?? '') === '') {
            Session::setFlash('admin_error', $this->t('admin.site_name_required'));
            Redirect::to('/admin/settings');
        }

        Settings::setMany($values);

        Audit::log('settings.save', 'settings', null, ['section' => $section]);
        Session::setFlash('admin', $this->t('admin.settings_saved'));
        Redirect::to('/admin/settings');
    }

    /**
     * Категории: список.
     */
    public function categories(): string
    {
        return $this->termIndex(Taxonomy::CATEGORY, '/admin/categories', 'categories', $this->t('admin.categories_title'), '/category');
    }

    /** Форма создания категории. */
    public function categoryCreate(): string
    {
        return $this->termForm(Taxonomy::CATEGORY, '/admin/categories', 'categories', $this->t('admin.category_new_title'), '/category', null);
    }

    /** Сохранить новую категорию (POST). */
    public function categoryStore(): void
    {
        $this->termStore(Taxonomy::CATEGORY, '/admin/categories');
    }

    /** Форма редактирования категории. */
    public function categoryEdit(int $id): string
    {
        return $this->termForm(Taxonomy::CATEGORY, '/admin/categories', 'categories', $this->t('admin.category_edit_title'), '/category', $id);
    }

    /** Обновить категорию (POST). */
    public function categoryUpdate(int $id): void
    {
        $this->termUpdate(Taxonomy::CATEGORY, '/admin/categories', $id);
    }

    /** Удалить категорию (POST). */
    public function categoryDelete(int $id): void
    {
        $this->termDelete(Taxonomy::CATEGORY, '/admin/categories', $id);
    }

    /**
     * Теги: список.
     */
    public function tags(): string
    {
        return $this->termIndex(Taxonomy::TAG, '/admin/tags', 'tags', $this->t('admin.tags_title'), '/tag');
    }

    /**
     * Подсказки тегов для поля ввода (JSON).
     */
    public function tagsSuggest(): string
    {
        $query = trim((string) $this->request()->get('q')?->asString());

        $items = [];
        foreach (Taxonomy::suggestTags($query, 8) as $row) {
            $items[] = [
                'name' => (string) $row['name'],
                'slug' => (string) $row['slug'],
                'count' => (int) $row['cnt'],
            ];
        }

        BinaryResponse::send(
            $this->json(['items' => $items]),
            'application/json; charset=utf-8',
            ['Cache-Control' => 'no-store']
        );
    }

    /** Форма создания тега. */
    public function tagCreate(): string
    {
        return $this->termForm(Taxonomy::TAG, '/admin/tags', 'tags', $this->t('admin.tag_new_title'), '/tag', null);
    }

    /** Сохранить новый тег (POST). */
    public function tagStore(): void
    {
        $this->termStore(Taxonomy::TAG, '/admin/tags');
    }

    /** Форма редактирования тега. */
    public function tagEdit(int $id): string
    {
        return $this->termForm(Taxonomy::TAG, '/admin/tags', 'tags', $this->t('admin.tag_edit_title'), '/tag', $id);
    }

    /** Обновить тег (POST). */
    public function tagUpdate(int $id): void
    {
        $this->termUpdate(Taxonomy::TAG, '/admin/tags', $id);
    }

    /** Удалить тег (POST). */
    public function tagDelete(int $id): void
    {
        $this->termDelete(Taxonomy::TAG, '/admin/tags', $id);
    }

    /** Список терминов таксономии. */
    private function termIndex(string $type, string $base, string $active, string $title, string $publicBase): string
    {
        return $this->adminRender('admin/taxonomy/index', [
            'title' => $title,
            'active' => $active,
            'base' => $base,
            'public_base' => $publicBase,
            'items' => Taxonomy::all($type),
            'csrf' => Csrf::token(),
        ]);
    }

    /** Форма создания/редактирования термина (id = null — создание). */
    private function termForm(string $type, string $base, string $active, string $formTitle, string $publicBase, ?int $id): string
    {
        $term = null;
        if ($id !== null) {
            $term = Taxonomy::find($id);
            if ($term === null || $term['taxonomy'] !== $type) {
                throw new Http404NotFoundException($this->t('error.404.title'));
            }
        }

        return $this->adminRender('admin/taxonomy/edit', [
            'title' => $formTitle,
            'active' => $active,
            'base' => $base,
            'public_base' => $publicBase,
            'term' => $term,
            'csrf' => Csrf::token(),
        ]);
    }

    /** Создать термин. */
    private function termStore(string $type, string $base): void
    {
        $data = $this->validateTermData($base, null);
        Taxonomy::createTaxonomy($type, $data['name'], $data['slug'], $data['description']);

        Session::setFlash('admin', $this->t('admin.term_created'));
        Redirect::to($base);
    }

    /** Обновить термин. */
    private function termUpdate(string $type, string $base, int $id): void
    {
        $term = Taxonomy::find($id);
        if ($term === null || $term['taxonomy'] !== $type) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $data = $this->validateTermData($base, $id);
        Taxonomy::updateTerm($id, $data['name'], $data['slug'], $data['description']);

        Session::setFlash('admin', $this->t('admin.term_saved'));
        Redirect::to($base);
    }

    /** Удалить термин. */
    private function termDelete(string $type, string $base, int $id): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to($base);
        }

        $term = Taxonomy::find($id);
        if ($term !== null && $term['taxonomy'] === $type) {
            Taxonomy::deleteTerm($id);
            Session::setFlash('admin', $this->t('admin.term_deleted'));
        }

        Redirect::to($base);
    }

    /**
     * Валидация данных термина таксономии из POST.
     *
     * @return array{name:string,slug:string,description:?string}
     */
    private function validateTermData(string $base, ?int $id): array
    {
        $formPath = $id === null ? $base . '/create' : $base . '/' . $id . '/edit';

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_expired'));
            Redirect::to($base);
        }

        $name = trim((string) $this->request()->post('name')->asString());
        $slug = trim((string) $this->request()->post('slug')->asString());
        $description = trim((string) $this->request()->post('description')->asString());

        if (mb_strlen($name) < 2) {
            Session::setFlash('admin_error', $this->t('admin.name_min_length'));
            Redirect::to($formPath);
        }

        $slug = Post::makeSlug($slug !== '' ? $slug : $name);
        if (Taxonomy::slugExists($slug, $id)) {
            Session::setFlash('admin_error', $this->t('admin.slug_taken'));
            Redirect::to($formPath);
        }

        return [
            'name' => mb_substr($name, 0, 100),
            'slug' => mb_substr($slug, 0, 180),
            'description' => $description === '' ? null : mb_substr($description, 0, 255),
        ];
    }

    /**
     * Валидация и сбор данных поста из POST.
     *
     * @return array{type:string,status:string,title:string,slug:string,excerpt:?string,
     *              content_json:?string,published_at:?string,
     *              category_id:?int,tags:array,seo_title:?string,seo_description:?string}
     */
    /**
     * JSON-контент EditorJS из POST.
     *
     * Значение берётся без HTML-экранирования: `asString()` прогоняет данные
     * через hl_clear_tags(), который превращает кавычки в `&quot;` и ломает JSON.
     * Возвращается только корректный JSON с массивом blocks, иначе null.
     */
    private function contentJsonFromRequest(): ?string
    {
        $field = $this->request()->post('content_json');
        $raw = $field === null ? null : $field->value();
        $value = trim(is_string($raw) ? $raw : '');

        if ($value === '') {
            return null;
        }

        $decoded = json_decode($value, true);
        if (!is_array($decoded) || !isset($decoded['blocks']) || !is_array($decoded['blocks'])) {
            return null;
        }

        // Нормализуем блоки до сохранения: неизвестные типы, опасные ссылки
        // и служебные поля в базу не попадают.
        return (new \App\Services\Content\EditorJsSanitizer())->sanitize($value);
    }

    /**
     * Дата публикации из формы: пустое значение при статусе «published» —
     * публикация сейчас; будущая дата — запись в расписании.
     */
    private function publishedAtFromRequest(string $status): ?string
    {
        if ($status !== 'published') {
            return null;
        }

        $input = trim((string) $this->request()->post('published_at')->asString());
        if ($input === '') {
            return date('Y-m-d H:i:s');
        }

        $timestamp = strtotime($input);

        return $timestamp === false ? date('Y-m-d H:i:s') : date('Y-m-d H:i:s', $timestamp);
    }
    /**
     * Подсказка после сохранения, если публикация отложена на будущую дату.
     *
     * @param array<string, mixed> $data
     */
    private function flashSchedule(array $data): void
    {
        if (($data['status'] ?? '') !== 'published' || empty($data['published_at'])) {
            return;
        }

        $timestamp = strtotime((string) $data['published_at']);
        if ($timestamp === false || $timestamp <= time()) {
            return;
        }

        Session::setFlash('admin', $this->t('admin.post_scheduled_flash', [
            'datetime' => date('d.m.Y H:i', $timestamp),
        ]));
    }
    private function validatePostData(?int $id = null): array
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_expired'));
            Redirect::to('/admin');
        }

        $title = trim((string) $this->request()->post('title')->asString());
        $slug = trim((string) $this->request()->post('slug')->asString());
        $status = (string) $this->request()->post('status')->asString();
        $contentJson = $this->contentJsonFromRequest();
        $tagsRaw = trim((string) $this->request()->post('tags')->asString());
        $categoryId = $this->request()->post('category_id')->asPositiveInt();
        $coverId = $this->request()->post('cover_id')->asPositiveInt();

        if ($title === '') {
            Session::setFlash('admin_error', $this->t('admin.title_required'));
            Redirect::to($id === null ? '/admin/posts/create' : '/admin/posts/' . $id . '/edit');
        }

        // Slug из заголовка, если не задан; системные пути и уникальность.
        $slug = Post::uniqueSlug($slug !== '' ? $slug : $title, $id);

        $status = in_array($status, ['draft', 'published'], true) ? $status : 'draft';
        $publishedAt = $this->publishedAtFromRequest($status);

        // Список тегов: строки через запятую.
        $tags = $tagsRaw === '' ? [] : array_values(array_filter(array_map(
            static fn (string $t) => trim($t),
            explode(',', $tagsRaw)
        )));

        return [
            'type' => 'post',
            'status' => $status,
            'title' => $title,
            'slug' => $slug,
            'excerpt' => trim((string) $this->request()->post('excerpt')->asString()) ?: null,
            'content_json' => $contentJson !== '' ? $contentJson : null,
            'published_at' => $publishedAt,
            'category_id' => $categoryId > 0 ? $categoryId : null,
            'cover_id' => $coverId > 0 ? $coverId : null,
            'tags' => $tags,
            'seo_title' => trim((string) $this->request()->post('seo_title')->asString()) ?: null,
            'seo_description' => trim((string) $this->request()->post('seo_description')->asString()) ?: null,
        ];
    }

    /** id таксономий поста: categories[] и массив имён тегов. */
    private function postTaxonomyIds(int $postId): array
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

    /** Синхронизация категории и тегов поста. */
    private function syncTaxonomies(int $postId, ?int $categoryId, array $tags): void
    {
        DB::run("DELETE FROM `term_relationships` WHERE `post_id` = ?", [$postId]);

        // Категория.
        if ($categoryId !== null) {
            DB::run(
                "INSERT INTO `term_relationships` (`post_id`, `taxonomy_id`) VALUES (?, ?)",
                [$postId, $categoryId]
            );
        }

        // Теги: создать при отсутствии и привязать.
        foreach ($tags as $tagName) {
            if ($tagName === '') {
                continue;
            }
            $tag = Taxonomy::findBySlug(Taxonomy::TAG, Post::makeSlug($tagName));
            if ($tag === null) {
                $tid = Taxonomy::createTaxonomy(Taxonomy::TAG, $tagName);
            } else {
                $tid = (int) $tag['id'];
            }
            DB::run(
                "INSERT INTO `term_relationships` (`post_id`, `taxonomy_id`) VALUES (?, ?)",
                [$postId, $tid]
            );
        }
    }

    /**
     * Меню сайта: пункты, которые тема выводит в шапке.
     */
    public function menu(): string
    {
        return $this->adminRender('admin/menu/index', [
            'title' => $this->t('admin.menu_title'),
            'active' => 'menu',
            'csrf' => Csrf::token(),
            'items' => MenuItem::all(),
            'fallback_links' => true,
        ]);
    }

    /** Добавить пункт меню. */
    public function menuStore(): void
    {
        if (!$this->validCsrf('/admin/menu')) {
            return;
        }

        $label = mb_substr(trim((string) $this->request()->post('label')->asString()), 0, 100);
        $url = mb_substr(trim((string) $this->request()->post('url')->asString()), 0, 255);

        if ($label === '') {
            Session::setFlash('admin_error', $this->t('admin.menu_label_required'));
        } else {
            $id = MenuItem::create($label, MenuItem::safeUrl($url));
            Audit::log('menu.create', 'menu', $id, ['label' => $label, 'url' => $url]);
            Session::setFlash('admin', $this->t('admin.menu_added'));
        }

        Redirect::to('/admin/menu');
    }

    /** Изменить пункт меню. */
    public function menuUpdate(int $id): void
    {
        if (!$this->validCsrf('/admin/menu')) {
            return;
        }

        $item = MenuItem::find($id);
        $label = mb_substr(trim((string) $this->request()->post('label')->asString()), 0, 100);
        $url = mb_substr(trim((string) $this->request()->post('url')->asString()), 0, 255);
        $active = trim((string) $this->request()->post('is_active')->asString()) === '1';

        if ($item === null) {
            Session::setFlash('admin_error', $this->t('admin.menu_item_not_found'));
        } elseif ($label === '') {
            Session::setFlash('admin_error', $this->t('admin.menu_label_empty'));
        } else {
            MenuItem::update($id, $label, MenuItem::safeUrl($url), $active);
            Audit::log('menu.update', 'menu', $id, ['label' => $label, 'active' => $active]);
            Session::setFlash('admin', $this->t('admin.menu_saved'));
        }

        Redirect::to('/admin/menu');
    }

    /** Удалить пункт меню. */
    public function menuDelete(int $id): void
    {
        if (!$this->validCsrf('/admin/menu')) {
            return;
        }

        MenuItem::delete($id);
        Audit::log('menu.delete', 'menu', $id);
        Session::setFlash('admin', $this->t('admin.menu_deleted'));

        Redirect::to('/admin/menu');
    }

    /** Передвинуть пункт меню выше или ниже. */
    public function menuMove(int $id): void
    {
        if (!$this->validCsrf('/admin/menu')) {
            return;
        }

        $direction = trim((string) $this->request()->post('direction')->asString()) === 'up' ? -1 : 1;
        MenuItem::move($id, $direction);

        Redirect::to('/admin/menu');
    }

    /** Рендер внутри layout админки с проверкой прав администратора. */
    private function adminRender(string $template, array $params = []): string
    {
        return $this->container->viewFinder()->render($template, $params);
    }
}