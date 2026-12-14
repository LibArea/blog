<?php

declare(strict_types=1);

namespace App\Services\Content;

/**
 * Право на конкретную запись: чужая — только с правом типа,
 * своя — ещё и с правом создания контента.
 *
 * Вынесено из контроллеров, чтобы правило проверялось тестами
 * без HTTP и базы.
 */
final class ContentAccess
{
    /** @param array<string, mixed> $post */
    public static function canManage(array $post, int $userId, bool $managesAll, bool $canCreate, bool $isCoAuthor = false): bool
    {
        if ($userId < 1) {
            return false;
        }

        if ($managesAll) {
            return true;
        }

        return $canCreate
            && ((int) ($post['author_id'] ?? 0) === $userId || $isCoAuthor);
    }
}
