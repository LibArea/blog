<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Services\Hooks\Hooks;
use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Comment;
use App\Models\HlebRequestAdapter;
use App\Models\Settings;
use App\Services\Auth\AuthService;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Админка: список комментариев, модерация, правка текста, удаление.
 */
final class CommentController extends Controller
{
    use AdminHelpers;

    /**
     * Комментарии: список с фильтром по статусу.
     */
    public function comments(): string
    {
        $status = trim((string) ($this->request()->get('status')?->asString() ?? '')) ?: null;
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $limit = 50;
        $offset = ($page - 1) * $limit;

        return $this->adminRender('admin/comments/index', [
            'title' => $this->t('admin.comments_title'),
            'active' => 'comments',
            'comments' => Comment::forAdmin($status, $limit, $offset),
            'status_filter' => $status,
            'counts' => Comment::counts(),
            'deleted_count' => Comment::countDeleted(),
            'page' => $page,
            'csrf' => Csrf::token(),
        ]);
    }



    /**
     * Корзина: удалённые комментарии. Доступна только администратору.
     */
    public function commentsDeleted(): string
    {
        if (!Gate::allowsCurrent('comment.view_deleted')) {
            Redirect::to('/admin/comments');
        }

        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $limit = 50;
        $offset = ($page - 1) * $limit;

        return $this->adminRender('admin/comments/deleted', [
            'title' => $this->t('admin.comments_deleted'),
            'active' => 'comments',
            'comments' => Comment::forAdminDeleted($limit, $offset),
            'total' => Comment::countDeleted(),
            'counts' => Comment::counts(),
            'page' => $page,
            'csrf' => Csrf::token(),
        ]);
    }

    /** Вернуть комментарий из корзины. */
    public function commentRestore(): void
    {
        if (!Gate::allowsCurrent('comment.view_deleted')) {
            Redirect::to('/admin/comments');
        }

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/comments/deleted');
            return;
        }

        $id = $this->request()->post('id')->asPositiveInt();

        if ($id > 0) {
            Comment::restore($id);
            Audit::log('comment.restore', 'comment', $id);
            Session::setFlash('admin', $this->t('admin.comment_restored'));
        }

        Redirect::to('/admin/comments/deleted');
    }

    /** Изменить статус комментария (approve/pending/spam). */
    public function commentStatus(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/comments');
            return;
        }

        $id = $this->request()->post('id')->asPositiveInt();
        $status = trim((string) $this->request()->post('status')->asString());

        $existing = $id > 0 ? Comment::find($id) : null;
        $wasApproved = $existing !== null && (string) ($existing['status'] ?? '') === Comment::STATUS_APPROVED;

        if ($id > 0 && Comment::setStatus($id, $status)) {
            Audit::log('comment.status', 'comment', $id, ['status' => $status]);

            // Одобрение — сообщаем автору и участникам ветки (на сайте).
            if ($status === Comment::STATUS_APPROVED) {
                (new \App\Services\Notifications\Notify())->commentApproved($id);

                // Письмо о первом ответе уходит только при фактическом переходе
                // в approved: у ожидавшего модерации комментария оно не отправлялось.
                if (!$wasApproved) {
                    (new \App\Services\Comments\CommentService(
                        new HlebRequestAdapter($this->request()),
                        $this->container->hooks(),
                        fn (string $key, array $params = []): string => $this->t($key, $params)
                    ))->notifyApproved($id);
                }
            }

            $this->container->hooks()->doAction(Hooks::COMMENT_STATUS_CHANGED, $id, $status);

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
            return;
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
            return;
        }

        $id = $this->request()->post('id')->asPositiveInt();

        if ($id > 0) {
            Comment::delete($id);
            Audit::log('comment.delete', 'comment', $id);
            $this->container->hooks()->doAction(Hooks::COMMENT_DELETED, $id, 'admin');
            Session::setFlash('admin', $this->t('admin.comment_deleted'));
        }

        Redirect::to('/admin/comments');
    }
}
