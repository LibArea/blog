<?php

declare(strict_types=1);

namespace Plugins\FrontendPosts\Concerns;

use App\Services\Content\ContentAccess;
use App\Services\Content\EntryTypes;
use App\Services\Security\Gate;
use Hleb\Http403ForbiddenException;
use Hleb\Http404NotFoundException;
use Hleb\Static\Log;

/**
 * Доступ к публикации с фронта: права, проверка записи и выполнение сохранения.
 */
trait PublishAccessTrait
{
    /**
     * Пользователь с правом публикации или готовая страница-уведомление.
     *
     * @return array<string, mixed>|string
     */
    private function requirePublisher(): array|string
    {
        return $this->authorizeUser(
            fn (array $user): bool => $this->canPublish($user),
            fn (?array $user): string => $this->renderPage([
                'logged_in' => $user !== null,
                'can_publish' => false,
                'email_unverified' => $user !== null && $this->emailVerificationBlocksPublish($user),
            ])
        );
    }

    /**
     * Показывать ли уведомление о подтверждении почты вместо «Недостаточно прав».
     *
     * Только когда право на публикацию роли есть, но не действует до
     * подтверждения e-mail; обычному пользователю без прав это не поможет.
     *
     * @param array<string, mixed> $user
     */
    private function emailVerificationBlocksPublish(array $user): bool
    {
        if ($this->container->user()->isEmailVerified($user)) {
            return false;
        }

        $caps = Gate::roleCapabilities($this->container->user()->role($user));

        return in_array('content.create', $caps, true) || in_array('content.edit', $caps, true);
    }

    /**
     * Выполнить сохранение и превратить ошибки сервиса в готовые сообщения.
     *
     * @param callable(): array<string, mixed> $action
     * @param callable(list<string>): string $onFailure
     * @param array<string, string> $errorLabels
     * @return array<string, mixed>|string
     */
    private function executeSave(callable $action, callable $onFailure, array $errorLabels, string $logContext): array|string
    {
        try {
            $result = $action();
        } catch (\Throwable $e) {
            Log::error($logContext . ': ' . $e->getMessage());

            return $onFailure([$errorLabels['save_failed'] ?? 'save_failed']);
        }

        if (($result['ok'] ?? false) !== true) {
            $errors = is_array($result['errors'] ?? null) ? $result['errors'] : [];

            return $onFailure($this->errorMessages($errors, $errorLabels));
        }

        return $result;
    }

    /**
     * Найти запись и проверить право её редактировать.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed> $labels
     * @return array<string, mixed>
     */
    private function findEditablePost(int $id, array $user, array $labels): array
    {
        $post = $this->container->entryAdminQuery()->findForEdit($id);
        if ($post === null || (string) ($post['type'] ?? '') !== 'post') {
            throw new Http404NotFoundException($labels['errors']['not_found']);
        }

        if (!$this->canManagePost($post, $user)) {
            throw new Http403ForbiddenException($labels['no_rights_title']);
        }

        return $post;
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $user
     */
    private function canManagePost(array $post, array $user): bool
    {
        $userId = (int) ($user['id'] ?? 0);

        return $userId > 0 && ContentAccess::canManage(
            $post,
            $userId,
            $this->container->gate()->allows($userId, EntryTypes::capability('post'), $user),
            $this->container->gate()->allows($userId, 'content.create', $user),
            $this->container->entryAuthor()->isCoAuthor((int) ($post['id'] ?? 0), $userId)
        );
    }
}
