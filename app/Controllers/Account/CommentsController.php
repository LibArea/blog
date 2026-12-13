<?php

declare(strict_types=1);

namespace App\Controllers\Account;

use App\Controllers\Concerns\AccountHelpers;
use App\Controllers\Concerns\Translates;
use App\Models\Comment;
use App\Models\Settings;
use App\Services\Comments\CommentActions;
use App\Services\Comments\CommentPolicy;
use App\Services\Pagination\Paginator;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Кабинет: мои комментарии — список, правка и удаление своих записей.
 */
final class CommentsController extends Controller
{
    use AccountHelpers;
    use Translates;

    /** Период, в течение которого автор может править свой комментарий. */
    private const COMMENT_EDIT_MINUTES = CommentPolicy::EDIT_MINUTES;

    /**
     * Мои комментарии: список, правка и удаление своих записей.
     */
    public function accountComments(): string
    {
        $user = $this->requireUser();
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $limit = 20;
        $offset = ($page - 1) * $limit;
        $total = Comment::countForUser((int) $user['id']);

        return $this->container->viewFinder()->render('auth/comments', [
            'hide_sidebar' => true,
            'title' => $this->t('auth.comments_title'),
            'user' => $user,
            'comments' => Comment::forUser((int) $user['id'], $limit, $offset),
            'total' => $total,
            'page' => $page,
            'last_page' => Paginator::lastPageFor($total, $limit),
            'csrf' => Csrf::token(),
            'now' => time(),
            'edit_window' => self::COMMENT_EDIT_MINUTES * 60,
        ]);
    }

    /** Изменить текст своего комментария (POST). */
    public function commentEdit(int $id): void
    {
        $user = $this->requireUser();
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('account_error', $this->t('error.session_expired'), '/account/comments');
        }

        $comment = Comment::findOwned($id, (int) $user['id']);
        if ($comment === null) {
            $this->backWithError('account_error', $this->t('auth.comment_not_found'), '/account/comments');
        }

        if (!$this->commentWithinWindow($comment)) {
            $this->backWithError('account_error', $this->t('auth.comment_edit_expired'), '/account/comments');
        }

        $result = (new CommentActions(new CommentPolicy($user)))->edit(
            $comment,
            (string) $this->request()->post('content')->asString(),
            Settings::number('comments.min_length', 1, 500)
        );

        if ($result['status'] === 'error') {
            $this->backWithError('account_error', $this->t((string) ($result['error'] ?? 'error.action_failed')), '/account/comments');
        }

        Session::setFlash('account_success', $this->t('auth.comment_updated'));
        Redirect::to('/account/comments');
    }

    /** Удалить свой комментарий (POST). */
    public function commentDelete(int $id): void
    {
        $user = $this->requireUser();
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            $this->backWithError('account_error', $this->t('error.session_expired'), '/account/comments');
        }

        $comment = Comment::findOwned($id, (int) $user['id']);
        if ($comment === null) {
            $this->backWithError('account_error', $this->t('auth.comment_not_found'), '/account/comments');
        }

        if (!$this->commentWithinWindow($comment)) {
            $this->backWithError('account_error', $this->t('auth.comment_edit_expired'), '/account/comments');
        }

        $result = (new CommentActions(new CommentPolicy($user)))->delete($comment);

        if ($result['status'] === 'error') {
            $this->backWithError('account_error', $this->t((string) ($result['error'] ?? 'error.action_failed')), '/account/comments');
        }

        Session::setFlash('account_success', $this->t('auth.comment_deleted'));
        Redirect::to('/account/comments');
    }

    /** Можно ли ещё править комментарий по времени создания.
     * @param array<string, mixed> $comment */
    private function commentWithinWindow(array $comment): bool
    {
        $created = strtotime((string) ($comment['created_at'] ?? ''));
        if ($created === false) {
            return false;
        }

        return $created + self::COMMENT_EDIT_MINUTES * 60 >= time();
    }

}
