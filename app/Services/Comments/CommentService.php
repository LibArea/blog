<?php

declare(strict_types=1);

namespace App\Services\Comments;

use App\Services\Hooks\Hooks;
use App\Models\Comment;
use App\Models\EntryQuery;
use App\Models\User;
use App\Models\UserQuery;
use App\Services\Auth\AuthService;
use App\Services\Http\Url;
use App\Services\Hooks\HookManager;
use App\Services\Mail\Mailer;
use App\Services\Notifications\Notify;
use App\Services\Comments\NotificationRules;
use App\Services\Security\Captcha;
use App\Services\Security\SpamChecker;
use App\Services\Security\Csrf;
use App\Services\Security\Throttle;
use App\Contracts\Request;
use App\Services\Content\ContentNotFoundException;
use App\Services\Content\EntryAccess;
use App\Services\Content\EntryTypes;
use App\Services\Settings\TypedSettings;

/**
 * Приём комментариев: проверки, анти-спам, выбор родителя, сохранение
 * и уведомление администратора.
 */
final class CommentService
{
    /** @var \Closure(string, array<string, mixed>=): string */
    private \Closure $t;

    /**
     * @param \Closure(string, array<string, mixed>=): string $translator
     */
    public function __construct(
        private readonly Request $request,
        private readonly HookManager $hooks,
        private readonly EntryQuery $entryQuery,
        private readonly AuthService $auth,
        private readonly User $userModel,
        private readonly Comment $comment,
        private readonly Notify $notify,
        private readonly UserQuery $userQuery,
        private readonly EntryAccess $entryAccess,
        private readonly Throttle $throttle,
        private readonly TypedSettings $settings,
        private readonly \App\Services\Security\SpamChecker $spamChecker,
        private readonly \App\Services\Security\Captcha $captcha,
        private readonly \App\Services\Mail\Mailer $mailer,
        \Closure $translator,
    ) {
        $this->t = $translator;
    }

    /**
     * Обработать отправку формы.
     *
     * @return array{status: 'ok'|'error'|'silent', error: ?string, slug: string, moderation: bool, type: string, entry_id: int}
     */
    public function submit(): array
    {
        $slug = trim((string) $this->request->post('slug')->asString());

        // Комментировать можно любой тип записи, у которого в реестре включены
        // комментарии. Запись ищем сразу: даже при ошибке формы возврат должен
        // вести на страницу того типа, где была форма (у вопроса свой маршрут).
        $post = $slug !== ''
            ? $this->entryQuery->findPublishedAnyVisibilityAmong(EntryTypes::commentableTypes(), $slug)
            : null;
        $type = (string) ($post['type'] ?? 'post');
        $postId = (int) ($post['id'] ?? 0);

        if (!$this->settings->flag('comments.enabled')) {
            return ['status' => 'error', 'error' => ($this->t)('comment.disabled'), 'slug' => $slug, 'moderation' => false, 'type' => $type, 'entry_id' => $postId];
        }
        $result = ['status' => 'silent', 'error' => null, 'slug' => $slug, 'moderation' => false, 'type' => $type, 'entry_id' => $postId];

        if (!Csrf::validate($this->request->post('csrf')->asString())) {
            return ['status' => 'error', 'error' => ($this->t)('error.session_expired')] + $result;
        }

        // Скрытое поле-ловушка: заполнено — точно бот.
        $honeypot = trim((string) $this->request->post('website')->asString());
        if ($this->settings->flag('antispam.honeypot') && $honeypot !== '') {
            return $result;
        }

        $auth = $this->auth;
        $user = $auth->check() ? $auth->user() : null;

        // Капча — только гостям: вошедший пользователь уже подтвердил себя входом.
        if ($user === null && $this->captcha->enabledFor('comment') && !$this->captcha->verify((string) $this->request->post($this->captcha->fieldName())->asString())) {
            return ['status' => 'error', 'error' => ($this->t)('error.not_robot')] + $result;
        }

        // Лимит частоты: настраивается в разделе «Антиспам».
        $rateCount = $this->settings->number('antispam.rate_count', 1, 100);
        $rateWindow = $this->settings->number('antispam.rate_window', 60, 86400);
        if (!$this->throttle->attempt('comment:' . Throttle::ip(), $rateCount, $rateWindow)) {
            return ['status' => 'error', 'error' => ($this->t)('comment.too_many')] + $result;
        }

        $content = trim((string) $this->request->post('content')->asString());
        $minLength = $this->settings->number('comments.min_length', 1, 500);
        if (mb_strlen($content) < $minLength) {
            return ['status' => 'error', 'error' => ($this->t)('comment.too_short')] + $result;
        }
        $content = mb_substr($content, 0, Comment::MAX_LENGTH);

        if ($post === null || !EntryTypes::isPublic($type) || !$this->entryAccess->canView($post, $user)) {
            throw new ContentNotFoundException(($this->t)('error.404.title'));
        }

        if ((int) ($post['comments_closed'] ?? 0) === 1) {
            return ['status' => 'error', 'error' => ($this->t)('comment.closed'), 'slug' => $slug, 'moderation' => false, 'type' => $type, 'entry_id' => $postId];
        }


        if ($user === null && !$this->settings->flag('comments.guests_allowed')) {
            return ['status' => 'error', 'error' => ($this->t)('comment.reg_only')] + $result;
        }

        if ($user !== null && !$this->userModel->isEmailVerified($user)) {
            return ['status' => 'error', 'error' => ($this->t)('auth.email_not_verified')] + $result;
        }

        $authorName = $user['username'] ?? trim((string) $this->request->post('author_name')->asString());
        $authorEmail = $user['email'] ?? trim((string) $this->request->post('author_email')->asString());

        if ($authorName === '' || ($user === null && !filter_var($authorEmail, FILTER_VALIDATE_EMAIL))) {
            return ['status' => 'error', 'error' => ($this->t)('comment.need_name_email')] + $result;
        }

        // Где можно отвечать: гости пишут только в саму запись, ответы — для вошедших.
        $parentId = $this->normalizeParent(
            $this->request->post('parent_id')->asPositiveInt(),
            (int) $post['id'],
            $user !== null
        );

        if ($parentId === -1) {
            return ['status' => 'error', 'error' => ($this->t)('comment.guest_reply_forbidden')] + $result;
        }

        // Плагин может пометить комментарий спамом: true — не сохраняем.
        $isSpam = (bool) $this->hooks->applyFilters(Hooks::FILTER_COMMENT_SPAM_CHECK, false, [
            'entry_id' => (int) $post['id'],
            'author_name' => $authorName,
            'author_email' => $authorEmail,
            'content' => $content,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
        ]);

        if ($isSpam) {
            return ['status' => 'error', 'error' => ($this->t)('comment.spam_rejected')] + $result;
        }

        // Эвристики антиспама: ловушка, скорость заполнения, ссылки, стоп-слова.
        $started = $this->request->post('comment_started')->asPositiveInt();
        $spam = $this->spamChecker->check([
            'content' => $content,
            'is_guest' => $user === null,
            'seconds' => $started > 0 ? max(0, time() - $started) : null,
            'honeypot' => $honeypot,
            'links' => SpamChecker::linkCount($content),
        ]);

        // Премодерация нужна для гостей: у авторизованных есть аккаунт,
        // их проще забанить, чем проверять каждое сообщение вручную.
        $moderation = $spam['verdict'] !== SpamChecker::HAM
            || ($user === null && $this->settings->flag('comments.moderation'));
        $status = $spam['verdict'] === SpamChecker::SPAM
            ? Comment::STATUS_SPAM
            : ($moderation ? Comment::STATUS_PENDING : Comment::STATUS_APPROVED);

        $commentId = $this->comment->create([
            'entry_id' => (int) $post['id'],
            'parent_id' => $parentId > 0 ? $parentId : null,
            'user_id' => $user['id'] ?? null,
            'author_name' => mb_substr($authorName, 0, 100),
            'author_email' => mb_substr((string) $authorEmail, 0, 150),
            'content' => $content,
            'status' => $status,
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
            'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        ]);

        if ($status !== Comment::STATUS_SPAM) {
            $this->hooks->doAction(Hooks::COMMENT_CREATED, (int) $post['id'], $content);

            // Письмо автору родителя — только после фактической публикации:
            // ожидающий модерации ответ не должен уходить читателю заранее.
            if ($status === Comment::STATUS_APPROVED) {
                $this->notifyReply($commentId, $post, $parentId, $authorName, $content, isset($user['id']) ? (int) $user['id'] : null);
            }

            $this->notifyAdmin($post, $authorName, $content, $authorEmail, isset($user['id']) ? (int) $user['id'] : null);

            // Уведомления на сайте: опубликованный комментарий — участникам,
            // ожидающий модерации — агрегат для админов и модераторов.
            $newComment = [
                'id' => $commentId,
                'entry_id' => (int) $post['id'],
                'parent_id' => $parentId > 0 ? $parentId : null,
                'user_id' => $user['id'] ?? null,
                'user_name' => $user['username'] ?? null,
                'author_name' => $authorName,
                'author_email' => $authorEmail,
                'content' => $content,
                'status' => $status,
            ];

            $notify = $this->notify;
            if ($status === Comment::STATUS_APPROVED) {
                $notify->publishedComment($newComment, $post);
                if (EntryTypes::notifyFirstComment($type)) {
                    $notify->firstComment((int) $post['id'], $newComment);
                }
            } elseif ($status === Comment::STATUS_PENDING) {
                $notify->commentPending($newComment);
            }
        }

        return [
            'status' => 'ok',
            'error' => null,
            'slug' => $slug,
            'moderation' => $moderation,
            'type' => $type,
            'entry_id' => (int) $post['id'],
        ];
    }

    /**
     * Уведомления после одобрения ранее ожидавшего комментария.
     *
     * Письмо уходит автору родителя (если это ответ), а для вопроса —
     * уведомление автору вопроса о первом ответе.
     */
    public function notifyApproved(int $commentId): void
    {
        $comment = $this->comment->find($commentId);
        if ($comment === null
            || !empty($comment['deleted_at'])
            || (string) ($comment['status'] ?? '') !== Comment::STATUS_APPROVED
        ) {
            return;
        }

        $post = $this->entryQuery->findPublishedAnyVisibilityById((int) ($comment['entry_id'] ?? 0), null);
        if ($post === null) {
            return;
        }

        if ((int) ($comment['parent_id'] ?? 0) > 0) {
            $this->notifyReply(
                $commentId,
                $post,
                (int) $comment['parent_id'],
                trim((string) ($comment['author_name'] ?? '')),
                (string) ($comment['content'] ?? ''),
                (int) ($comment['user_id'] ?? 0) > 0 ? (int) $comment['user_id'] : null
            );
        }

        $type = (string) ($post['type'] ?? '');
        if (EntryTypes::notifyFirstComment($type)) {
            $this->notify->firstComment((int) $post['id'], $comment);
        }
    }

    /**
     * Определить родителя нового комментария с учётом режима и глубины.
     *
     * @return int 0 — корневой комментарий, >0 — id родителя, -1 — действие запрещено
     */
    private function normalizeParent(int $parentId, int $postId, bool $isRegistered): int
    {
        if ($parentId <= 0) {
            return 0;
        }

        // Обычный (плоский) режим — вся переписка одним списком.
        if ($this->settings->value('comments.mode') === 'flat') {
            return 0;
        }

        // Гости отвечают только на саму запись.
        if (!$isRegistered) {
            return -1;
        }

        $parent = $this->comment->find($parentId);
        if ($parent === null || (int) $parent['entry_id'] !== $postId) {
            return 0;
        }

        $maxDepth = $this->settings->number('comments.max_depth', 1, 5);
        $parentDepth = $this->comment->depth($parentId);

        // Ответ глубже лимита крепим к последнему разрешённому уровню
        // (глубина от корня — как у Comment::depth(), корень = 1).
        if ($parentDepth + 1 > $maxDepth) {
            $targetRootDepth = $maxDepth - 1;
            if ($targetRootDepth < 1) {
                return 0;
            }
            $stepsUp = $parentDepth - $targetRootDepth + 1;

            return $this->comment->ancestorAtDepth($parentId, $stepsUp) ?? 0;
        }

        return $parentId;
    }

    /**
     * Письмо автору родительского комментария о новом ответе.
     *
     * @param array<string, mixed> $post
     */
    private function notifyReply(int $commentId, array $post, int $parentId, string $author, string $content, ?int $userId): void
    {
        if ($parentId <= 0) {
            return;
        }

        $parent = $this->comment->find($parentId);
        if ($parent === null) {
            return;
        }

        $recipientId = (int) ($parent['user_id'] ?? 0);
        if ($recipientId <= 0 || $recipientId === (int) ($userId ?? 0)) {
            return;
        }

        $recipient = $this->userQuery->findById($recipientId);
        if ($recipient === null) {
            return;
        }

        $email = (string) ($recipient['email'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || (int) ($recipient['notify_replies'] ?? 1) !== 1) {
            return;
        }
        if (!$this->mailer->configured()) {
            return;
        }

        try {
            $locale = isset($post['locale']) && (string) $post['locale'] !== '' ? (string) $post['locale'] : null;
            $link = Url::absoluteFromApp(
                EntryTypes::url((string) ($post['type'] ?? 'post'), (string) $post['slug'], $locale) . '#comment-' . $commentId
            );
            $title = htmlspecialchars((string) $post['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $authorName = htmlspecialchars($author, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $bodyText = nl2br(htmlspecialchars(mb_substr($content, 0, 1000), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            $linkHtml = '<a href="' . htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                . htmlspecialchars(($this->t)('comment.mail_reply_open'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</a>';
            $body = ($this->t)('comment.mail_reply_intro', ['title' => '«' . $title . '»'])
                . '<p><b>' . $authorName . ':</b><br>' . $bodyText . '</p><p>' . $linkHtml . '</p>';
            $this->mailer->send($email, ($this->t)('comment.mail_reply_subject'), $body);
        } catch (\Throwable) {
            // Уведомление не должно мешать публикации комментария.
        }
    }

    /**
     * Учётная запись, которой принадлежит адрес уведомлений.
     *
     * Нужна, чтобы не слать письмо о собственном комментарии, даже если
     * человек пишет не с того адреса, куда приходят уведомления.
     */
    private function ownerIdOf(string $email): ?int
    {
        $user = $this->userQuery->findByEmail($email);

        return $user !== null ? (int) ($user['id'] ?? 0) : null;
    }

    /**
     * Письмо администратору о новом комментарии (если почта настроена).
     *
     * О собственном комментарии письма нет: на одиночном блоге автор и админ —
     * один человек, и получать уведомление о том, что он сам написал, бессмысленно.
     *
     * @param array<string, mixed> $post
     */
    private function notifyAdmin(array $post, string $author, string $content, string $authorEmail = '', ?int $authorId = null): void
    {
        if (!$this->settings->flag('mail.notify_comments')) {
            return;
        }

        $to = $this->settings->value('mail.notify_email');
        if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !$this->mailer->configured()) {
            return;
        }

        // Комментарий написал сам получатель — по адресу или по учётной записи.
        $recipientOwnerId = $authorId !== null ? $this->ownerIdOf((string) $to) : null;

        if (NotificationRules::isOwnComment($authorEmail, $authorId, (string) $to, $recipientOwnerId)) {
            return;
        }

        try {
            $link = Url::absolute(route('admin.comments.index'));
            $title = htmlspecialchars((string) $post['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $authorName = htmlspecialchars($author, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $bodyText = nl2br(htmlspecialchars(mb_substr($content, 0, 1000), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
            $linkHtml = '<a href="' . htmlspecialchars($link, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
                . htmlspecialchars(($this->t)('comment.mail_open_moderation'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                . '</a>';
            $body = ($this->t)('comment.mail_intro', ['title' => '«' . $title . '»'])
                . '<p><b>' . $authorName . ':</b><br>' . $bodyText . '</p><p>' . $linkHtml . '</p>';

            $this->mailer->send($to, ($this->t)('comment.mail_subject'), $body);
        } catch (\Throwable) {
            // Уведомление не должно мешать публикации комментария.
        }
    }
}
