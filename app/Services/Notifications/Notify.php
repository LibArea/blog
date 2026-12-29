<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\Comment;
use App\Models\Notification;
use App\Models\Subscription;
use App\Services\Content\EntryTypes;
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
     * Комментарий отмечен лучшим ответом — уведомляем его автора.
     *
     * Зарегистрированный автор получает уведомление на сайте; гостю с почтой
     * отправляется письмо. Собственную отметку не уведомляем.
     *
     * @param array<string, mixed> $comment
     * @param array<string, mixed> $post
     */
    public function commentBest(array $comment, array $post, ?int $actorId = null): void
    {
        $this->safe(function () use ($comment, $post, $actorId): void {
            $commentId = (int) ($comment['id'] ?? 0);
            $postId = (int) ($post['id'] ?? 0);
            if ($commentId <= 0 || $postId <= 0) {
                return;
            }

            $title = (string) ($post['title'] ?? '');
            $url = $this->commentUrl($post, $commentId);

            $authorId = (int) ($comment['user_id'] ?? 0);
            if ($authorId > 0) {
                if ($actorId !== null && $authorId === $actorId) {
                    return;
                }
                \App\Bootstrap\BaseContainer::instance()->notification()->add(
                    $authorId,
                    Notification::COMMENT_BEST,
                    $url,
                    ['title' => mb_substr($title, 0, 200)],
                    $actorId,
                    'comment',
                    $commentId
                );

                return;
            }

            $email = trim((string) ($comment['author_email'] ?? ''));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || !\App\Services\Mail\Mailer::configured()) {
                return;
            }

            $translator = \App\Services\I18n\TranslatorService::instance();
            $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeLink = htmlspecialchars(\App\Services\Http\Url::absoluteFromApp($url), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $button = htmlspecialchars($translator->t('comment.best_mail_button'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $subject = $translator->t('comment.best_mail_subject', ['title' => $title]);
            $body = $translator->t('comment.best_mail_intro', ['title' => $safeTitle])
                . '<p><a href="' . $safeLink . '">' . $button . '</a></p>';

            \App\Services\Mail\Mailer::send($email, $subject, $body);
        });
    }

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
            $url = $this->commentUrl($post, $commentId);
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
                $recipients[$postAuthor] = ['type' => Notification::POST_COMMENT, 'target_type' => 'entry', 'target_id' => $postId];
            }

            foreach (\App\Bootstrap\BaseContainer::instance()->entryAuthor()->forPost($postId) as $coauthor) {
                $recipient = (int) $coauthor['id'];
                if ($recipient > 0 && $recipient !== $actorId && !isset($recipients[$recipient]) && $this->activityAllowed($recipient)) {
                    $recipients[$recipient] = ['type' => Notification::POST_COMMENT, 'target_type' => 'entry', 'target_id' => $postId];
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
            $post = \App\Bootstrap\BaseContainer::instance()->entryAdminQuery()->findById((int) ($comment['entry_id'] ?? 0));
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

            $post = \App\Bootstrap\BaseContainer::instance()->entryAdminQuery()->findById((int) ($comment['entry_id'] ?? 0));
            if ($post === null) {
                return;
            }

            $this->publishedComment($comment, $post);

            $authorId = (int) ($comment['user_id'] ?? 0);
            if ($authorId > 0) {
                \App\Bootstrap\BaseContainer::instance()->notification()->add(
                    $authorId,
                    Notification::APPROVED,
                    $this->commentUrl($post, $commentId),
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
     * На запись ответили (одобрен первый комментарий): уведомление
     * в кабинет зарегистрированному автору или письмо внешнему автору.
     *
     * Включается свойством типа `notify_first_comment`; почта внешнего автора
     * берётся из post_meta, имя ключа задаёт `author_email_meta`.
     * Отправляется один раз — метка question_notified_at в post_meta;
     * собственный комментарий автора записи уведомлением не считается.
     *
     * @param array<string, mixed> $comment одобренный комментарий к записи
     */
    public function firstComment(int $postId, array $comment = []): void
    {
        $this->safe(function () use ($postId, $comment): void {
            if ($postId <= 0) {
                return;
            }

            $container = \App\Bootstrap\BaseContainer::instance();
            $meta = $container->entryMeta();
            if ((string) $meta->get($postId, 'question_notified_at', '') !== '') {
                return;
            }

            $post = $container->entryAdminQuery()->findById($postId);
            $type = (string) ($post['type'] ?? '');
            if ($post === null || !EntryTypes::notifyFirstComment($type)) {
                return;
            }

            $slug = trim((string) ($post['slug'] ?? ''));
            if ($slug === '') {
                return;
            }

            $emailMeta = EntryTypes::authorEmailMeta($type);
            $authorEmail = $emailMeta !== '' ? trim((string) $meta->get($postId, $emailMeta, '')) : '';

            $actorId = (int) ($comment['user_id'] ?? 0);
            $actorEmail = trim((string) ($comment['author_email'] ?? ''));
            $postAuthorId = (int) ($post['author_id'] ?? 0);

            // Автор записи сам ответил — не уведомляем его о собственном ответе.
            if ($actorId > 0 && $actorId === $postAuthorId) {
                return;
            }
            if ($actorId <= 0 && $actorEmail !== '' && $authorEmail !== '' && strcasecmp($actorEmail, $authorEmail) === 0) {
                return;
            }

            $commentId = (int) ($comment['id'] ?? 0);
            $title = (string) ($post['title'] ?? '');
            $locale = isset($post['locale']) && (string) $post['locale'] !== '' ? (string) $post['locale'] : null;
            $url = EntryTypes::url($type, $slug, $locale) . ($commentId > 0 ? '#comment-' . $commentId : '');

            $notified = false;

            if ($postAuthorId > 0) {
                $container->notification()->add(
                    $postAuthorId,
                    Notification::QUESTION_ANSWERED,
                    $url,
                    ['title' => mb_substr($title, 0, 200)],
                    $actorId > 0 ? $actorId : null,
                    'post',
                    $postId
                );
                $notified = true;
            } elseif ($authorEmail !== '' && filter_var($authorEmail, FILTER_VALIDATE_EMAIL) && \App\Services\Mail\Mailer::configured()) {
                $notified = $this->sendAnswerMail($authorEmail, $title, $url, $type);
            }

            if ($notified) {
                $meta->set($postId, 'question_notified_at', date('Y-m-d H:i:s'));
            }
        });
    }

    /**
     * Ссылка на комментарий с учётом типа записи: у вопросов свой маршрут.
     *
     * @param array<string, mixed> $post
     */
    private function commentUrl(array $post, int $commentId): string
    {
        $locale = isset($post['locale']) && (string) $post['locale'] !== '' ? (string) $post['locale'] : null;
        $url = EntryTypes::url((string) ($post['type'] ?? 'post'), (string) ($post['slug'] ?? ''), $locale);

        return $url . '#comment-' . $commentId;
    }

    /** Письмо внешнему автору: запись получила первый ответ. */
    private function sendAnswerMail(string $email, string $title, string $url, string $type = 'post'): bool
    {
        $translator = \App\Services\I18n\TranslatorService::instance();
        $link = \App\Services\Http\Url::absoluteFromApp($url);
        $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeLink = htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $button = htmlspecialchars($translator->t(EntryTypes::notifyMailButtonKey($type)), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $subject = $translator->t(EntryTypes::notifyMailSubjectKey($type), ['title' => $title]);
        $body = $translator->t(EntryTypes::notifyMailIntroKey($type), ['title' => $safeTitle])
            . '<p><a href="' . $safeLink . '">' . $button . '</a></p>';

        return \App\Services\Mail\Mailer::send($email, $subject, $body);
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
