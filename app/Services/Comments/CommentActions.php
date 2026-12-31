<?php

declare(strict_types=1);

namespace App\Services\Comments;

use App\Models\Comment;
use App\Services\Hooks\HookManager;
use App\Services\Hooks\Hooks;
use App\Services\Security\Audit;

/**
 * Правка и удаление комментария по правилам CommentPolicy.
 *
 * Возвращает ключ языка для сообщения об ошибке — переводит контроллер.
 */
final class CommentActions
{
    public function __construct(
        private readonly CommentPolicy $policy,
        private readonly Comment $comment,
        private readonly HookManager $hooks,
        private readonly Audit $audit,
    ) {
    }

    public function policy(): CommentPolicy
    {
        return $this->policy;
    }

    /**
     * Изменить текст комментария. Статус модерации не меняется.
     *
     * @param array<string, mixed> $comment
     * @return array{status: string, error?: string}
     */
    public function edit(array $comment, string $content, int $minLength): array
    {
        if (!$this->policy->canEdit($comment)) {
            return ['status' => 'error', 'error' => 'comment.edit_denied'];
        }

        $content = trim($content);
        if (mb_strlen($content) < max(1, $minLength)) {
            return ['status' => 'error', 'error' => 'comment.too_short'];
        }

        if (!$this->comment->update((int) $comment['id'], $content)) {
            return ['status' => 'error', 'error' => 'comment.edit_denied'];
        }

        $this->audit->log('comment.update', 'comment', (int) $comment['id'], [
            'by' => $this->policy->canModerate() ? 'moderator' : 'author',
        ]);

        return ['status' => 'ok'];
    }

    /**
     * Мягко удалить комментарий.
     *
     * @param array<string, mixed> $comment
     * @return array{status: string, error?: string}
     */
    public function delete(array $comment): array
    {
        if (!$this->policy->canDelete($comment)) {
            return ['status' => 'error', 'error' => 'comment.delete_denied'];
        }

        $id = (int) $comment['id'];

        if (!$this->policy->canModerate() && $this->comment->hasReplies($id)) {
            return ['status' => 'error', 'error' => 'comment.delete_has_replies'];
        }

        $this->comment->delete($id);

        $this->audit->log('comment.delete', 'comment', $id, [
            'by' => $this->policy->canModerate() ? 'moderator' : 'author',
        ]);

        $this->hooks->doAction(
            Hooks::COMMENT_DELETED,
            $id,
            $this->policy->canModerate() ? 'moderator' : 'author'
        );

        return ['status' => 'ok'];
    }
}
