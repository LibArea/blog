<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\Comment;
use App\Models\Notification;
use App\Models\Subscription;
use App\Services\Http\Url;
use App\Services\Security\Gate;

/**
 * Постановка уведомлений на сайте (колокольчик).
 *
 * Адресные события — ответ на комментарий, комментарий к статье,
 * одобрение. Ролевые — агрегированные уведомления о модерации.
 * Ошибки уведомлений не должны ломать основной сценарий.
 */
final class Notify
{
    /**
     * Уведомления для уже опубликованного (одобренного) комментария.
     *
     * @param array<string, mixed> $comment
     * @param array<string, mixed> $post
     */
    public function publishedComment(array $comment, array $post): void
    {
        $this->safe(function () use ($comment, $post): void {
            $commentId = (int) ($comment['id'] ?? 0);
            $postId = (int) ($post['id'] ?? 0);
            $slug = (string) ($post['slug'] ?? '');
            if ($commentId <= 0 || $postId <= 0 || $slug === '') {
                return;
            }

            $actorId = (int) ($comment['user_id'] ?? 0);
            $url = Url::post($slug) . '#comment-' . $commentId;
            $title = (string) ($post['title'] ?? '');
            $data = [
                'title' => $title,
                'author' => $this->actorName($comment),
                'excerpt' => $this->excerpt((string) ($comment['content'] ?? '')),
            ];

            // Собираем получателей по приоритету: личный ответ выше явной
            // подписки на ветку, она выше общего уведомления о комментарии.
            /** @var array<int, array{type:string,target_type:string,target_id:int}> $recipients */
            $recipients = [];

            $parentId = (int) ($comment['parent_id'] ?? 0);
            if ($parentId > 0) {
                $parent = \App\Bootstrap\BaseContainer::instance()->comment()->find($parentId);
                $recipient = (int) ($parent['user_id'] ?? 0);
                if ($recipient > 0 && $recipient !== $actorId) {
                    $recipients[$recipient] = ['type' => Notification::REPLY, 'target_type' => 'comment', 'target_id' => $commentId];
                }
            }

            if ($parentId > 0) {
                $rootId = \App\Bootstrap\BaseContainer::instance()->comment()->rootId($parentId);
                foreach (\App\Bootstrap\BaseContainer::instance()->subscription()->subscriberIds(Subscription::COMMENT_THREAD, $rootId) as $recipient) {
                    if ($recipient > 0 && $recipient !== $actorId && !isset($recipients[$recipient])) {
                        $recipients[$recipient] = [
                            'type' => Notification::THREAD_REPLY,
                            'target_type' => 'comment',
                            'target_id' => $commentId,
                        ];
                    }
                }
            }

            $postAuthor = (int) ($post['author_id'] ?? 0);
            if ($postAuthor > 0 && $postAuthor !== $actorId && !isset($recipients[$postAuthor]) && $this->activityAllowed($postAuthor)) {
                $recipients[$postAuthor] = ['type' => Notification::POST_COMMENT, 'target_type' => 'post', 'target_id' => $postId];
            }

            foreach (\App\Bootstrap\BaseContainer::instance()->postAuthor()->forPost($postId) as $coauthor) {
                $recipient = (int) $coauthor['id'];
                if ($recipient > 0 && $recipient !== $actorId && !isset($recipients[$recipient]) && $this->activityAllowed($recipient)) {
                    $recipients[$recipient] = ['type' => Notification::POST_COMMENT, 'target_type' => 'post', 'target_id' => $postId];
                }
            }

            foreach ($recipients as $recipient => $spec) {
                \App\Bootstrap\BaseContainer::instance()->notification()->add(
                    $recipient,
                    $spec['type'],
                    $url,
                    $data,
                    $actorId,
                    $spec['target_type'],
                    $spec['target_id']
                );
            }
        });
    }

    /**
     * Комментарий ушёл на модерацию — агрегат для админов и модераторов.
     *
     * @param array<string, mixed> $comment
     */
    public function commentPending(array $comment): void
    {
        $this->safe(function () use ($comment): void {
            $post = \App\Bootstrap\BaseContainer::instance()->postAdminQuery()->findById((int) ($comment['post_id'] ?? 0));
            $title = (string) ($post['title'] ?? '');

            foreach (\App\Bootstrap\BaseContainer::instance()->userQuery()->idsByRole(['admin', 'moderator']) as $userId) {
                \App\Bootstrap\BaseContainer::instance()->notification()->bumpAggregate(
                    $userId,
                    Notification::PENDING_COMMENTS,
                    route('admin.comments.index') . '?status=pending',
                    ['title' => $title]
                );
            }
        });
    }

    /**
     * Комментарий одобрен: уведомить автора комментария и участников ветки.
     */
    public function commentApproved(int $commentId): void
    {
        $this->safe(function () use ($commentId): void {
            $comment = \App\Bootstrap\BaseContainer::instance()->comment()->find($commentId);
            if ($comment === null || (string) ($comment['status'] ?? '') !== Comment::STATUS_APPROVED) {
                return;
            }

            $post = \App\Bootstrap\BaseContainer::instance()->postAdminQuery()->findById((int) ($comment['post_id'] ?? 0));
            if ($post === null) {
                return;
            }

            $this->publishedComment($comment, $post);

            $authorId = (int) ($comment['user_id'] ?? 0);
            if ($authorId > 0) {
                \App\Bootstrap\BaseContainer::instance()->notification()->add(
                    $authorId,
                    Notification::APPROVED,
                    Url::post((string) ($post['slug'] ?? '')) . '#comment-' . $commentId,
                    ['title' => (string) ($post['title'] ?? '')],
                    null,
                    'comment',
                    $commentId
                );
            }
        });
    }

    /** Webmention на модерации — агрегат для админов и модераторов. */
    public function webmentionPending(string $postTitle): void
    {
        $this->safe(function () use ($postTitle): void {
            foreach (\App\Bootstrap\BaseContainer::instance()->userQuery()->idsByRole(['admin', 'moderator']) as $userId) {
                if (!Gate::allows((int) $userId, 'webmention.moderate')) {
                    continue;
                }

                \App\Bootstrap\BaseContainer::instance()->notification()->bumpAggregate(
                    $userId,
                    Notification::PENDING_WEBMENTIONS,
                    route('admin.webmentions.index') . '?status=pending',
                    ['title' => $postTitle]
                );
            }
        });
    }

    /**
     * Пост упомянули — уведомить его автора.
     *
     * @param array<string, mixed> $post
     */
    public function webmentionReceived(array $post, string $source, ?string $authorName, string $type): void
    {
        $this->safe(function () use ($post, $source, $authorName, $type): void {
            $authorId = (int) ($post['author_id'] ?? 0);
            if ($authorId <= 0 || !$this->activityAllowed($authorId)) {
                return;
            }

            $name = $authorName !== null && $authorName !== '' ? $authorName : $source;
            $slug = trim((string) ($post['slug'] ?? ''), '/');
            $url = $slug !== '' ? Url::post($slug) . '#mentions' : route('notifications.index');

            \App\Bootstrap\BaseContainer::instance()->notification()->add(
                $authorId,
                Notification::WEBMENTION,
                $url,
                [
                    'title' => (string) ($post['title'] ?? ''),
                    'author' => mb_substr($name, 0, 150),
                    'kind' => $type,
                    'source' => $source,
                ],
                null,
                'post',
                (int) ($post['id'] ?? 0)
            );
        });
    }

    /**
     * Системное уведомление администраторам (агрегируется).
     *
     * @param array<string, mixed> $data
     */
    public function systemToAdmins(string $type, array $data): void
    {
        $this->safe(function () use ($type, $data): void {
            foreach (\App\Bootstrap\BaseContainer::instance()->userQuery()->idsByRole(['admin']) as $userId) {
                \App\Bootstrap\BaseContainer::instance()->notification()->bumpAggregate($userId, $type, route('admin.status.index'), $data);
            }
        });
    }

    /** Не удалось создать резервную копию. */
    public function backupFailed(string $error): void
    {
        $this->systemToAdmins(Notification::SYSTEM_BACKUP, [
            'error' => mb_substr($error !== '' ? $error : '—', 0, 300),
        ]);
    }

    /** Сбой автоматического обслуживания. */
    public function maintenanceFailed(string $error): void
    {
        $this->systemToAdmins(Notification::SYSTEM_MAINTENANCE, [
            'error' => mb_substr($error !== '' ? $error : '—', 0, 300),
        ]);
    }

    /**
     * Новый вопрос читателя — агрегат для редакторов и администраторов.
     *
     * Адресаты берутся по роли: у редактора есть `content.edit`,
     * у модератора — нет, поэтому модераторам не шлём.
     */
    public function questionPending(int $id, string $title): void
    {
        $this->safe(function () use ($id, $title): void {
            if ($id <= 0) {
                return;
            }

            $data = ['title' => mb_substr($title, 0, 200), 'count' => 1];

            foreach (\App\Bootstrap\BaseContainer::instance()->userQuery()->idsByRole(['admin', 'editor']) as $userId) {
                \App\Bootstrap\BaseContainer::instance()->notification()->bumpAggregate($userId, Notification::QUESTION_PENDING, route('admin.questions.index') . '?status=pending', $data);
            }
        });
    }

    /**
     * Новое сообщение с формы обратной связи — админам и модераторам.
     *
     * @param array<string, mixed> $message
     */
    public function contactMessage(array $message): void
    {
        $this->safe(function () use ($message): void {
            $id = (int) ($message['id'] ?? 0);
            if ($id <= 0) {
                return;
            }

            $name = trim((string) ($message['name'] ?? ''));
            $data = [
                'name' => mb_substr($name !== '' ? $name : '—', 0, 100),
                'subject' => mb_substr((string) ($message['subject'] ?? ''), 0, 200),
            ];

            foreach (\App\Bootstrap\BaseContainer::instance()->userQuery()->idsByRole(['admin', 'moderator']) as $userId) {
                if (!Gate::allows((int) $userId, 'message.manage')) {
                    continue;
                }

                \App\Bootstrap\BaseContainer::instance()->notification()->add($userId, Notification::CONTACT_MESSAGE, route('admin.messages.index'), $data, null, 'contact', $id);
            }
        });
    }

    /** Разрешены ли уведомления о своих статьях и упоминаниях. */
    private function activityAllowed(int $userId): bool
    {
        $user = \App\Bootstrap\BaseContainer::instance()->userQuery()->findById($userId);

        return $user !== null && \App\Bootstrap\BaseContainer::instance()->user()->notifyActivity($user);
    }

    /** @param array<string, mixed> $comment */
    private function actorName(array $comment): string
    {
        $name = trim((string) ($comment['user_name'] ?? ''));

        return $name !== '' ? mb_substr($name, 0, 100) : (string) ($comment['author_name'] ?? '');
    }

    private function excerpt(string $text): string
    {
        $plain = trim((string) preg_replace('/\s+/u', ' ', strip_tags($text)));

        return mb_substr($plain, 0, 160);
    }

    private function safe(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable) {
            // Уведомление не должно мешать публикации.
        }
    }
}
