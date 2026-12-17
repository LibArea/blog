<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Models\PostAuthor;
use App\Services\Security\Gate;
use Hleb\Static\Session;

/**
 * Доступ к записи с учётом видимости: public, unlisted, members, private, password.
 */
final class PostAccess
{
    public const PUBLIC = 'public';

    public const UNLISTED = 'unlisted';

    public const MEMBERS = 'members';

    public const PRIVATE = 'private';

    public const PASSWORD = 'password';

    /** @var list<string> */
    public const VISIBILITIES = [
        self::PUBLIC,
        self::UNLISTED,
        self::MEMBERS,
        self::PRIVATE,
        self::PASSWORD,
    ];

    public static function normalizeVisibility(string $visibility): string
    {
        $visibility = trim($visibility);

        return in_array($visibility, self::VISIBILITIES, true) ? $visibility : self::PUBLIC;
    }

    /**
     * Можно ли посетителю смотреть запись.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed>|null $user
     */
    public static function canView(array $post, ?array $user): bool
    {
        $visibility = self::normalizeVisibility((string) ($post['visibility'] ?? self::PUBLIC));

        if ($visibility === self::PUBLIC || $visibility === self::UNLISTED) {
            return true;
        }

        if ($visibility === self::MEMBERS) {
            return $user !== null && (int) ($user['id'] ?? 0) > 0;
        }

        if ($visibility === self::PRIVATE) {
            return $user !== null && self::canManage($post, $user);
        }

        if ($visibility === self::PASSWORD) {
            if ($user !== null && self::canManage($post, $user)) {
                return true;
            }

            $hash = (string) ($post['password_hash'] ?? '');
            $id = (int) ($post['id'] ?? 0);
            $stored = Session::get('post_unlock_' . $id);

            return $id > 0 && $hash !== '' && is_string($stored)
                && hash_equals(self::token($hash), $stored);
        }

        return false;
    }

    /** @param array<string, mixed> $post */
    public static function needsPassword(array $post): bool
    {
        return self::normalizeVisibility((string) ($post['visibility'] ?? self::PUBLIC)) === self::PASSWORD
            && (string) ($post['password_hash'] ?? '') !== '';
    }

    /** @param array<string, mixed> $post */
    public static function verifyPassword(array $post, string $password): bool
    {
        $hash = (string) ($post['password_hash'] ?? '');

        return $hash !== '' && $password !== '' && password_verify($password, $hash);
    }

    /** @param array<string, mixed> $post */
    public static function unlock(array $post): void
    {
        $id = (int) ($post['id'] ?? 0);
        $hash = (string) ($post['password_hash'] ?? '');
        if ($id > 0 && $hash !== '') {
            Session::set('post_unlock_' . $id, self::token($hash));
        }
    }

    public static function lock(int $postId): void
    {
        if ($postId > 0) {
            Session::set('post_unlock_' . $postId, null);
        }
    }

    /**
     * Автор, соавтор или носитель права типа.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $user
     */
    public static function canManage(array $post, array $user): bool
    {
        $userId = (int) ($user['id'] ?? 0);
        if ($userId < 1) {
            return false;
        }

        if ((int) ($post['author_id'] ?? 0) === $userId) {
            return true;
        }

        $postId = (int) ($post['id'] ?? 0);
        if ($postId > 0 && PostAuthor::isCoAuthor($postId, $userId)) {
            return true;
        }

        $type = (string) ($post['type'] ?? 'post');
        if (PostTypes::exists($type) && Gate::allows($userId, PostTypes::capability($type), $user)) {
            return true;
        }

        return Gate::allows($userId, 'content.edit', $user);
    }

    private static function token(string $hash): string
    {
        return hash('sha256', $hash);
    }
}
