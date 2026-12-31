<?php

declare(strict_types=1);

namespace App\Services\Comments;

use App\Models\EntryAuthor;
use App\Models\User;
use App\Services\Security\Gate;

/**
 * Кто что может делать с комментарием.
 *
 * Правила:
 *  - гость (без аккаунта) не правит и не удаляет свои комментарии;
 *  - автор-пользователь правит и удаляет свои 15 минут с момента публикации;
 *  - модератор, редактор и администратор правят и удаляют любые комментарии всегда;
 *  - удалённый комментарий не редактируется и повторно не удаляется.
 */
final class CommentPolicy
{
    /** Сколько минут автор может править свой комментарий. */
    public const EDIT_MINUTES = 15;

    /** @param array<string, mixed>|null $viewer текущий пользователь или null для гостя */
    public function __construct(
        private readonly ?array $viewer,
        private readonly User $user,
        private readonly EntryAuthor $entryAuthor,
        private readonly Gate $gate,
    ) {
    }

    /** Есть ли у зрителя право модерации комментариев. */
    public function canModerate(): bool
    {
        if ($this->viewer === null) {
            return false;
        }

        $id = (int) ($this->viewer['id'] ?? 0);

        return $id > 0 && $this->gate->allows($id, 'comment.moderate', $this->viewer);
    }

    /** Администратор. */
    public function isAdmin(): bool
    {
        return $this->viewer !== null && $this->user->isAdmin($this->viewer);
    }

    /**
     * Может ли зритель отметить комментарий лучшим ответом записи.
     *
     * Право есть у модераторов, автора и соавторов записи, а для записи
     * с внешним автором по почте (например, вопроса гостя) — у пользователя
     * с совпадающим адресом почты.
     *
     * @param array<string, mixed> $post
     */
    public function canMarkBest(array $post, string $authorEmail = ''): bool
    {
        if ($this->viewer === null) {
            return false;
        }
        if ($this->canModerate()) {
            return true;
        }

        $viewerId = (int) ($this->viewer['id'] ?? 0);
        if ($viewerId <= 0) {
            return false;
        }

        if ((int) ($post['author_id'] ?? 0) === $viewerId) {
            return true;
        }

        $postId = (int) ($post['id'] ?? 0);
        if ($postId > 0) {
            $coAuthors = $this->entryAuthor->forPost($postId);
            foreach ($coAuthors as $author) {
                if ((int) $author['id'] === $viewerId) {
                    return true;
                }
            }
        }

        $viewerEmail = trim((string) ($this->viewer['email'] ?? ''));

        return $authorEmail !== '' && $viewerEmail !== '' && strcasecmp($viewerEmail, $authorEmail) === 0;
    }

    /**
     * Автор комментария.
     *
     * @param array<string, mixed> $comment
     */
    public function isAuthor(array $comment): bool
    {
        if ($this->viewer === null || empty($comment['user_id'])) {
            return false;
        }

        return (int) $comment['user_id'] === (int) ($this->viewer['id'] ?? 0);
    }

    /**
     * Можно ли изменить текст.
     *
     * @param array<string, mixed> $comment
     */
    public function canEdit(array $comment): bool
    {
        if ($this->isDeleted($comment)) {
            return false;
        }

        if ($this->canModerate()) {
            return true;
        }

        return $this->isAuthor($comment) && $this->withinEditWindow($comment);
    }

    /**
     * Можно ли удалить комментарий (без учёта ответов).
     *
     * @param array<string, mixed> $comment
     */
    public function canDelete(array $comment): bool
    {
        if ($this->isDeleted($comment)) {
            return false;
        }

        if ($this->canModerate()) {
            return true;
        }

        return $this->isAuthor($comment) && $this->withinEditWindow($comment);
    }

    /**
     * Автор не может удалить комментарий, на который уже ответили:
     * ответы остались бы без родителя. Модераторам это не мешает.
     *
     * @param array<string, mixed> $comment
     * @param array<int, array<string, mixed>> $allComments плоский список комментариев поста
     */
    public function authorDeleteBlockedByReplies(array $comment, array $allComments): bool
    {
        if ($this->canModerate()) {
            return false;
        }

        $id = (int) ($comment['id'] ?? 0);
        foreach ($allComments as $row) {
            if ((int) ($row['parent_id'] ?? 0) === $id && !$this->isDeleted($row)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $comment
     */
    private function withinEditWindow(array $comment): bool
    {
        $created = (string) ($comment['created_at'] ?? '');
        if ($created === '') {
            return false;
        }

        $time = strtotime($created);
        if ($time === false) {
            return false;
        }

        return time() <= $time + self::EDIT_MINUTES * 60;
    }

    /**
     * @param array<string, mixed> $comment
     */
    private function isDeleted(array $comment): bool
    {
        return !empty($comment['deleted_at']);
    }
}
