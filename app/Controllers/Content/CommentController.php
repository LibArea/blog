<?php

declare(strict_types=1);

namespace App\Controllers\Content;

use App\Models\Comment;
use App\Models\HlebRequestAdapter;
use App\Models\Subscription;
use App\Services\Auth\AuthService;
use App\Services\Cache\CacheInvalidator;
use App\Services\Cache\PageCache;
use App\Services\Comments\CommentActions;
use App\Services\Comments\CommentPolicy;
use App\Services\Pagination\Paginator;
use App\Services\Comments\CommentService;
use App\Services\Content\ContentNotFoundException;
use App\Services\Content\Shortcodes;
use App\Services\EditorJsRenderer;
use App\Services\Http\Url;
use App\Services\I18n\ContentLocale;
use App\Services\I18n\Locales;
use App\Controllers\Concerns\FiltersSeo;
use App\Controllers\Concerns\Translates;
use App\Services\Reactions\ActorKey;
use App\Services\Reactions\ReactionSettings;
use App\Services\Security\Audit;
use App\Services\Seo\ListingSchema;
use App\Services\Seo\ListingSeo;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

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
        $this->applyPostedContentLocale();

        try {
            $result = $this->container->commentService(
                new HlebRequestAdapter($this->request()),
                fn (string $key, array $params = []): string => $this->t($key, $params)
            )->submit();
        } catch (ContentNotFoundException $e) {
            throw new Http404NotFoundException($e->getMessage());
        }

        $back = $this->container->entryTypes()->url((string) $result['type'], (string) $result['slug']) . '#comments';

        if ($result['status'] === 'error') {
            $this->container->appSession()->setFlash('comment_error', (string) $result['error']);
            $this->container->appRedirect()->to($back);
        }

        if ($result['status'] === 'ok') {
            $this->container->appSession()->setFlash(
                'comment_success',
                $this->t($result['moderation'] ? 'comment.done_pending' : 'comment.done_published')
            );

            $this->invalidateAfterComment((int) $result['entry_id'], (string) $result['type']);
        }

        $this->container->appRedirect()->to($back);
    }

    /**
     * Комментарий меняет страницу поста, счётчики на главной, в архиве
     * и на страницах его категорий и тегов — пересчитывать их будем заново.
     */
    private function invalidateAfterComment(int $postId, string $type = ''): void
    {
        $id = $postId > 0 ? $postId : null;
        $terms = $id !== null ? $this->container->taxonomy()->forPostAllTypes($id) : [];

        PageCache::forgetTags(CacheInvalidator::forComment($id, $terms, $type !== '' ? $type : null));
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
        $this->applyPostedContentLocale();

        $auth = $this->container->auth();
        $user = $auth->check() ? $auth->user() : null;

        if ($user === null) {
            $this->container->appRedirect()->to(route('login'));

            return;
        }

        $comment = $this->container->comment()->find($id);
        if ($comment === null || !empty($comment['deleted_at']) || (string) ($comment['status'] ?? '') !== Comment::STATUS_APPROVED) {
            $this->container->appSession()->setFlash('comment_error', $this->t('comment.edit_not_found'));
            $this->container->appRedirect()->to(content_route('homepage'));

            return;
        }

        $back = $this->commentBackUrl($comment);


        $rootId = $this->container->comment()->rootId($id);
        if ($rootId < 1) {
            $this->container->appSession()->setFlash('comment_error', $this->t('comment.edit_not_found'));
            $this->container->appRedirect()->to($back);

            return;
        }

        $subscribed = $this->container->subscription()->toggle((int) $user['id'], Subscription::COMMENT_THREAD, $rootId);
        $this->container->appSession()->setFlash(
            'comment_success',
            $this->t($subscribed ? 'comment.follow_ok' : 'comment.unfollow_ok')
        );

        $this->container->appRedirect()->to($back);
    }

    /**
     * Отметить комментарий лучшим ответом или снять отметку (POST).
     *
     * Доступно только у типа записи со свойством `best_answer`; лучшим может
     * быть один одобренный комментарий на запись.
     */
    public function bestComment(int $id): void
    {
        $this->applyPostedContentLocale();

        $auth = $this->container->auth();
        $viewer = $auth->check() ? $auth->user() : null;

        if ($viewer === null) {
            $this->container->appRedirect()->to(route('login'));

            return;
        }

        $comment = $this->container->comment()->find($id);
        if ($comment === null || !empty($comment['deleted_at']) || (string) ($comment['status'] ?? '') !== Comment::STATUS_APPROVED) {
            $this->container->appSession()->setFlash('comment_error', $this->t('comment.edit_not_found'));
            $this->container->appRedirect()->to(content_route('homepage'));

            return;
        }

        $post = $this->container->entryQuery()->findPublishedAnyVisibilityById((int) ($comment['entry_id'] ?? 0), null);
        if (!is_array($post)) {
            $this->container->appSession()->setFlash('comment_error', $this->t('comment.edit_not_found'));
            $this->container->appRedirect()->to(content_route('homepage'));

            return;
        }

        $back = $this->commentBackUrl($comment);
        $type = (string) ($post['type'] ?? 'post');
        if (!$this->container->entryTypes()->hasBestAnswer($type)) {
            $this->container->appSession()->setFlash('comment_error', $this->t('comment.best_denied'));
            $this->container->appRedirect()->to($back);

            return;
        }

        $emailMeta = $this->container->entryTypes()->authorEmailMeta($type);
        $authorEmail = $emailMeta !== '' ? (string) $this->container->entryMeta()->get((int) $post['id'], $emailMeta, '') : '';
        $policy = $this->container->commentPolicy($viewer);
        if (!$policy->canMarkBest($post, $authorEmail)) {
            $this->container->appSession()->setFlash('comment_error', $this->t('comment.best_denied'));
            $this->container->appRedirect()->to($back);

            return;
        }

        $postId = (int) $post['id'];
        if (!empty($comment['is_best'])) {
            $this->container->comment()->clearBest($postId);
            $this->container->auditService()->log('comment.best.clear', 'comment', $id);
        } elseif ($this->container->comment()->setBest($postId, $id)) {
            $this->container->auditService()->log('comment.best.set', 'comment', $id);
            $this->container->notify()->commentBest($comment, $post, (int) ($viewer['id'] ?? 0) ?: null);
        }

        $terms = $this->container->taxonomy()->forPostAllTypes($postId);
        PageCache::forgetTags(CacheInvalidator::forComment($postId, $terms, $type));

        $this->container->appRedirect()->to($back);
    }

    /**
     * Общая обработка правки и удаления: проверка CSRF, прав из CommentPolicy,
     * затем возврат к комментарию на странице записи.
     */
    private function applyCommentAction(int $id, string $action): void
    {
        $this->applyPostedContentLocale();

        $auth = $this->container->auth();
        $viewer = $auth->check() ? $auth->user() : null;

        if ($viewer === null) {
            $this->container->appRedirect()->to(route('login'));

            return;
        }

        $comment = $this->container->comment()->find($id);
        if ($comment === null || !empty($comment['deleted_at'])) {
            $this->container->appSession()->setFlash('comment_error', $this->t('comment.edit_not_found'));
            $this->container->appRedirect()->to(content_route('homepage'));

            return;
        }

        $back = $this->commentBackUrl($comment);


        $actions = $this->container->commentActionsService($this->container->commentPolicy($viewer));

        if ($action === 'delete') {
            $result = $actions->delete($comment);
        } else {
            $result = $actions->edit(
                $comment,
                (string) $this->request()->post('content')->asString(),
                $this->container->typedSettings()->number('comments.min_length', 1, 500)
            );
        }

        if ($result['status'] === 'error') {
            $this->container->appSession()->setFlash('comment_error', $this->t((string) ($result['error'] ?? 'error.action_failed')));
            $this->container->appRedirect()->to($back);
        }

        $this->container->appSession()->setFlash(
            'comment_success',
            $this->t($action === 'delete' ? 'comment.delete_ok' : 'comment.edit_ok')
        );

        // Страница поста в кэше ещё содержит прежний текст комментария.
        $post = $this->container->entryQuery()->findPublishedById((int) ($comment['entry_id'] ?? 0), null);
        if (is_array($post)) {
            $this->invalidateAfterComment((int) ($post['id'] ?? 0), (string) ($post['type'] ?? ''));
        }

        $this->container->appRedirect()->to($back);
    }

    /**
     * Ссылка на комментарий: страница записи плюс якорь.
     *
     * @param array<string, mixed> $comment
     */
    private function commentBackUrl(array $comment): string
    {
        $post = $this->container->entryQuery()->findPublishedById((int) ($comment['entry_id'] ?? 0), null);
        if (is_array($post) && (string) ($post['slug'] ?? '') !== '') {
            $locale = isset($post['locale']) && (string) $post['locale'] !== '' ? (string) $post['locale'] : null;
            $page = $this->container->entryTypes()->url((string) ($post['type'] ?? 'post'), (string) $post['slug'], $locale);
        } else {
            $page = content_route('homepage');
        }

        return $page . '#comment-' . (int) ($comment['id'] ?? 0);
    }

    private function applyPostedContentLocale(): void
    {
        $locale = trim((string) $this->request()->post('content_locale')->asString());
        if ($locale !== '' && Locales::has($locale)) {
            ContentLocale::set($locale);
        }
    }
}
