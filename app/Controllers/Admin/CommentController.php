<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Services\Hooks\Hooks;
use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Comment;
use App\Models\HlebRequestAdapter;
use App\Services\Auth\AuthService;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use Hleb\Base\Controller;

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
        $page = $this->pageNumber();
        $limit = 50;
        $offset = ($page - 1) * $limit;

        return $this->adminRender('admin/comments/index', [
            'title' => $this->t('admin.comments_title'),
            'active' => 'comments',
            'comments' => $this->container->comment()->forAdmin($status, $limit, $offset),
            'status_filter' => $status,
            'counts' => $this->container->comment()->counts(),
            'deleted_count' => $this->container->comment()->countDeleted(),
            'page' => $page,
            'csrf' => Csrf::token(),
        ]);
    }



    /**
     * Корзина: удалённые комментарии. Доступна только администратору.
     */
    public function commentsDeleted(): string
    {
        if (!$this->container->gate()->allowsCurrent('comment.view_deleted')) {
            $this->container->appRedirect()->to(route('admin.comments.index'));
        }

        $page = $this->pageNumber();
        $limit = 50;
        $offset = ($page - 1) * $limit;

        return $this->adminRender('admin/comments/deleted', [
            'title' => $this->t('admin.comments_deleted'),
            'active' => 'comments',
            'comments' => $this->container->comment()->forAdminDeleted($limit, $offset),
            'total' => $this->container->comment()->countDeleted(),
            'counts' => $this->container->comment()->counts(),
            'page' => $page,
            'csrf' => Csrf::token(),
        ]);
    }

    /** Вернуть комментарий из корзины. */
    public function commentRestore(): void
    {
        if (!$this->container->gate()->allowsCurrent('comment.view_deleted')) {
            $this->container->appRedirect()->to(route('admin.comments.index'));
        }


        $id = $this->request()->post('id')->asPositiveInt();

        if ($id > 0) {
            $this->container->comment()->restore($id);
            $this->container->auditService()->log('comment.restore', 'comment', $id);
            $this->container->appSession()->setFlash('admin', $this->t('admin.comment_restored'));
        }

        $this->container->appRedirect()->to(route('admin.comments.deleted'));
    }

    /** Изменить статус комментария (approve/pending/spam). */
    public function commentStatus(): void
    {

        $id = $this->request()->post('id')->asPositiveInt();
        $status = trim((string) $this->request()->post('status')->asString());

        $existing = $id > 0 ? $this->container->comment()->find($id) : null;
        $wasApproved = $existing !== null && (string) ($existing['status'] ?? '') === Comment::STATUS_APPROVED;

        if ($id > 0 && $this->container->comment()->setStatus($id, $status)) {
            $this->container->auditService()->log('comment.status', 'comment', $id, ['status' => $status]);

            // Одобрение — сообщаем автору и участникам ветки (на сайте).
            if ($status === Comment::STATUS_APPROVED) {
                $this->container->notify()->commentApproved($id);

                // Письмо о первом ответе уходит только при фактическом переходе
                // в approved: у ожидавшего модерации комментария оно не отправлялось.
                if (!$wasApproved) {
                    $this->container->commentService(
                        new HlebRequestAdapter($this->request()),
                        fn (string $key, array $params = []): string => $this->t($key, $params)
                    )->notifyApproved($id);
                }
            }

            $this->container->hooks()->doAction(Hooks::COMMENT_STATUS_CHANGED, $id, $status);

            $this->container->appSession()->setFlash('admin', $this->t('admin.comment_status_updated'));
        }

        $this->container->appRedirect()->to(route('admin.comments.index'));
    }



    /** Изменить текст комментария. */
    public function commentUpdate(): void
    {
        $status = trim((string) $this->request()->post('status')->asString());
        $page = max(1, $this->request()->post('page')->asPositiveInt());

        $back = route('admin.comments.index');
        if (in_array($status, Comment::STATUSES, true)) {
            $back .= '?status=' . rawurlencode($status);
            if ($page > 1) {
                $back .= '&page=' . $page;
            }
        } elseif ($page > 1) {
            $back .= '?page=' . $page;
        }


        $id = $this->request()->post('id')->asPositiveInt();
        $content = trim((string) $this->request()->post('content')->asString());

        if ($id <= 0) {
            $this->container->appRedirect()->to($back);
        }

        $minLength = $this->container->typedSettings()->number('comments.min_length', 1, 500);
        if (mb_strlen($content) < $minLength) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.comment_edit_short'));
            $this->container->appRedirect()->to($back);
        }

        if ($this->container->comment()->update($id, $content)) {
            $this->container->auditService()->log('comment.update', 'comment', $id);
            $this->container->appSession()->setFlash('admin', $this->t('admin.comment_edited'));
        }

        $this->container->appRedirect()->to($back);
    }



    /** Удалить комментарий. */
    public function commentDelete(): void
    {

        $id = $this->request()->post('id')->asPositiveInt();

        if ($id > 0) {
            $this->container->comment()->delete($id);
            $this->container->auditService()->log('comment.delete', 'comment', $id);
            $this->container->hooks()->doAction(Hooks::COMMENT_DELETED, $id, 'admin');
            $this->container->appSession()->setFlash('admin', $this->t('admin.comment_deleted'));
        }

        $this->container->appRedirect()->to(route('admin.comments.index'));
    }
}
