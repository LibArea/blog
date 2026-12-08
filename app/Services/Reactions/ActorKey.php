<?php

declare(strict_types=1);

namespace App\Services\Reactions;

use App\Services\Security\SigningKey;

/**
 * Ключ посетителя для реакций: пользователь или анонимный отпечаток IP+UA.
 */
final class ActorKey
{
    public static function forVisitor(?int $userId): string
    {
        if ($userId !== null && $userId > 0) {
            return 'u:' . $userId;
        }

        return 'g:' . substr(hash_hmac(
            'sha256',
            (string) ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
            SigningKey::get()
        ), 0, 32);
    }
}
