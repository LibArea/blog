<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Дополнительные поля профиля: пары «ключ — значение» для пользователя.
 *
 * Ключ задаётся в админке (см. App\Services\Profile\ProfileFields), значение —
 * обычная строка. Пустые значения не хранятся.
 */
final class UserMeta
{
    private const TABLE = 'user_meta';

    /** Ключ должен подходить для имён полей формы и настроек. */
    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{1,31}$/';

    public function __construct(private readonly Database $db)
    {
    }

    public function get(int $userId, string $key, mixed $default = null): mixed
    {
        if (!self::isValidKey($key)) {
            return $default;
        }

        $value = $this->db->run(
            'SELECT `meta_value` FROM `' . self::TABLE . '` WHERE `user_id` = ? AND `meta_key` = ? LIMIT 1',
            [$userId, $key]
        )->fetchColumn();

        return $value === false || $value === null ? $default : (string) $value;
    }

    public function set(int $userId, string $key, ?string $value): void
    {
        if (!self::isValidKey($key)) {
            throw new \InvalidArgumentException('Недопустимый ключ поля профиля: ' . $key);
        }

        if ($value === null || $value === '') {
            $this->delete($userId, $key);

            return;
        }

        $this->db->run(
            'INSERT INTO `' . self::TABLE . '` (`user_id`, `meta_key`, `meta_value`)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE `meta_value` = VALUES(`meta_value`)',
            [$userId, $key, $value]
        );
    }

    /**
     * @return array<string, string> ключ => значение
     */
    public function all(int $userId): array
    {
        $rows = $this->db->run(
            'SELECT `meta_key`, `meta_value` FROM `' . self::TABLE . '` WHERE `user_id` = ?',
            [$userId]
        )->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = (string) ($row['meta_key'] ?? '');
            if ($key !== '') {
                $result[$key] = (string) ($row['meta_value'] ?? '');
            }
        }

        return $result;
    }

    public function delete(int $userId, ?string $key = null): void
    {
        if ($key === null) {
            $this->db->run('DELETE FROM `' . self::TABLE . '` WHERE `user_id` = ?', [$userId]);

            return;
        }

        if (!self::isValidKey($key)) {
            return;
        }

        $this->db->run('DELETE FROM `' . self::TABLE . '` WHERE `user_id` = ? AND `meta_key` = ?', [$userId, $key]);
    }

    /** Удалить значение ключа у всех пользователей (поле убрали из схемы). */
    public function deleteWhereKey(string $key): void
    {
        if (!self::isValidKey($key)) {
            return;
        }

        $this->db->run('DELETE FROM `' . self::TABLE . '` WHERE `meta_key` = ?', [$key]);
    }

    public static function isValidKey(string $key): bool
    {
        return (bool) preg_match(self::KEY_PATTERN, $key);
    }
}
