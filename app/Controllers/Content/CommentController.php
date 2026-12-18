<?php

declare(strict_types=1);

namespace App\Controllers\Content;

use App\Models\Comment;
use App\Models\HlebRequestAdapter;
use App\Models\Post;
use App\Models\Subscription;
use App\Models\Settings;
use App\Models\Taxonomy;
use App\Models\User;
use App\Models\UserQuery;
use App\Models\Reaction;
use App\Models\PostQuery;
use App\Models\Webmention;
use App\Models\PostAdminQuery;
use App\Models\PostContent;
use App\Services\Auth\AuthService;
use App\Services\Cache\CacheInvalidator;
use App\Services\Cache\PageCache;
use App\Services\Comments\CommentActions;
use App\Services\Comments\CommentPolicy;
use App\Services\Pagination\Paginator;
use App\Services\Comments\CommentService;
use App\Services\Content\ContentNotFoundException;
use App\Services\Content\PostTypes;
use App\Services\Content\Shortcodes;
use App\Services\EditorJsRenderer;
use App\Controllers\Concerns\FiltersSeo;
use App\Controllers\Concerns\Translates;
use App\Services\Reactions\ActorKey;
use App\Services\Reactions\ReactionSettings;
use App\Services\Security\Csrf;
use App\Services\Seo\ListingSchema;
use App\Services\Seo\ListingSeo;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Комментарии на странице записи: отправка, правка и удаление.
 */
final class CommentController extends Controller
{
    use Translates;

    /**
     * Отправка комментария (POST).
     *
     * Гостям — имя/email, авторизованным — из учётной записи. Новый комментарий
     * уходит на модерацию (status=pending).
     */
    public function storeComment(): void
    {
        try {
            $result = (new CommentService(
                new HlebRequestAdapter($this->request()),
                $this->container->hooks(),
                fn (string $key, array $params = []): string => $this->t($key, $params)
            ))->submit();
        } catch (ContentNotFoundException $e) {
            throw new Http404NotFoundException($e->getMessage());
        }

        $back = '/' . ltrim($result['slug'], '/') . '#comments';

        if ($result['status'] === 'error') {
            Session::setFlash('comment_error', (string) $result['error']);
            Redirect::to($back);
        }

        if ($result['status'] === 'ok') {
            Session::setFlash(
                'comment_success',
                $this->t($result['moderation'] ? 'comment.done_pending' : 'comment.done_published')
            );

            $this->invalidateAfterComment((string) $result['slug']);
        }

        Redirect::to($back);
    }

    /**
     * Комментарий меняет страницу поста, счётчики на главной, в архиве
     * и на страницах его категорий и тегов — пересчитывать их будем заново.
     */
    private function invalidateAfterComment(string $slug): void
    {
        $slug = ltrim($slug, '/');
        $post = $slug !== '' ? PostQuery::findBySlug($slug) : null;

        $terms = $post !== null ? Taxonomy::forPostAllTypes((int) $post['id']) : [];

        PageCache::forget(CacheInvalidator::forComment($slug, $terms));
    }

    /** Изменить комментарий автором или модератором (POST). */
    public function updateComment(int $id): void
    {
        $this->applyCommentAction($id, 'edit');
    }

    /** Мягко удалить комментарий автором или модератором (POST). */
    public function deleteComment(int $id): void
    {
        $this->applyCommentAction($id, 'delete');
    }

    /** Подписаться на ветку комментария или отписаться (POST). */
    public function toggleSubscription(int $id): void
    {
        $auth = new AuthService();
        $user = $auth->check() ? $auth->user() : null;

        if ($user === null) {
            Redirect::to('/login');

            return;
        }

        $comment = Comment::find($id);
        if ($comment === null || !empty($comment['deleted_at']) || (string) ($comment['status'] ?? '') !== Comment::STATUS_APPROVED) {
            Session::setFlash('comment_error', $this->t('comment.edit_not_found'));
            Redirect::to('/');

            return;
        }

        $back = $this->commentBackUrl($comment);

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('comment_error', $this->t('error.session_expired'));
            Redirect::to($back);

            return;
        }

        $rootId = Comment::rootId($id);
        if ($rootId < 1) {
            Session::setFlash('comment_error', $this->t('comment.edit_not_found'));
            Redirect::to($back);

            return;
        }

        $subscribed = Subscription::toggle((int) $user['id'], Subscription::COMMENT_THREAD, $rootId);
        Session::setFlash(
            'comment_success',
            $this->t($subscribed ? 'comment.follow_ok' : 'comment.unfollow_ok')
        );

        Redirect::to($back);
    }

    /**
     * Общая обработка правки и удаления: проверка CSRF, прав из CommentPolicy,
     * затем возврат к комментарию на странице записи.
     */
    private function applyCommentAction(int $id, string $action): void
    {
        $auth = new AuthService();
        $viewer = $auth->check() ? $auth->user() : null;

        if ($viewer === null) {
            Redirect::to('/login');

            return;
        }

        $comment = Comment::find($id);
        if ($comment === null || !empty($comment['deleted_at'])) {
            Session::setFlash('comment_error', $this->t('comment.edit_not_found'));
            Redirect::to('/');

            return;
        }

        $back = $this->commentBackUrl($comment);

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('comment_error', $this->t('error.session_expired'));
            Redirect::to($back);
            return;
        }

        $actions = new CommentActions(new CommentPolicy($viewer));

        if ($action === 'delete') {
            $result = $actions->delete($comment);
        } else {
            $result = $actions->edit(
                $comment,
                (string) $this->request()->post('content')->asString(),
                Settings::number('comments.min_length', 1, 500)
            );
        }

        if ($result['status'] === 'error') {
            Session::setFlash('comment_error', $this->t((string) ($result['error'] ?? 'error.action_failed')));
            Redirect::to($back);
        }

        Session::setFlash(
            'comment_success',
            $this->t($action === 'delete' ? 'comment.delete_ok' : 'comment.edit_ok')
        );

        // Страница поста в кэше ещё содержит прежний текст комментария.
        $post = PostQuery::findPublishedById((int) ($comment['post_id'] ?? 0));
        if (is_array($post)) {
            $this->invalidateAfterComment((string) ($post['slug'] ?? ''));
        }

        Redirect::to($back);
    }

    /**
     * Ссылка на комментарий: страница записи плюс якорь.
     *
     * @param array<string, mixed> $comment
     */
    private function commentBackUrl(array $comment): string
    {
        $post = PostQuery::findPublishedById((int) ($comment['post_id'] ?? 0));
        $slug = is_array($post) ? (string) ($post['slug'] ?? '') : '';

        return ($slug !== '' ? '/' . ltrim($slug, '/') : '/') . '#comment-' . (int) ($comment['id'] ?? 0);
    }
}
