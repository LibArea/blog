<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Произвольные метаданные записи: хранилище плагинов.
 *
 * Таблица post_meta держит пары «ключ — значение» для одного поста.
 * Ключ — латиница, цифры, дефис, подчёркивание; значение — любой JSON:
 * строка, число, массив, объект.
 */
final class EntryMeta
{
    private const TABLE = 'entry_meta';

    /** Ключ должен подходить для Twig-вызова post_meta(post.id, 'ключ'). */
    public const KEY_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,99}$/i';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Прочитать значение одного ключа.
     *
     * @param mixed $default что вернуть, если ключа нет
     */
    public function get(int $postId, string $key, mixed $default = null): mixed
    {
        if (!self::isValidKey($key)) {
            return $default;
        }

        $raw = $this->db->run(
            'SELECT `meta_value` FROM `' . self::TABLE . '` WHERE `entry_id` = ? AND `meta_key` = ? LIMIT 1',
            [$postId, $key]
        )->fetchColumn();

        if ($raw === false || $raw === null) {
            return $default;
        }

        $decoded = json_decode((string) $raw, true);

        return $decoded === null && trim((string) $raw) !== 'null' ? (string) $raw : $decoded;
    }

    /**
     * Записать значение. null удаляет ключ.
     */
    public function set(int $postId, string $key, mixed $value): void
    {
        if (!self::isValidKey($key)) {
            throw new \InvalidArgumentException('Недопустимый ключ метаданных: ' . $key);
        }

        if ($value === null) {
            $this->delete($postId, $key);

            return;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new \InvalidArgumentException('Значение метаданных не кодируется в JSON: ' . $key);
        }

        $this->db->run(
            'INSERT INTO `' . self::TABLE . '` (`entry_id`, `meta_key`, `meta_value`)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE `meta_value` = VALUES(`meta_value`)',
            [$postId, $key, $encoded]
        );
    }

    /**
     * Все метаданные поста.
     *
     * @return array<string, mixed> ключ => раскодированное значение
     */
    public function all(int $postId): array
    {
        $rows = $this->db->run(
            'SELECT `meta_key`, `meta_value` FROM `' . self::TABLE . '` WHERE `entry_id` = ?',
            [$postId]
        )->fetchAll();

        $result = [];
        foreach ((array) $rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $key = (string) ($row['meta_key'] ?? '');
            if ($key === '') {
                continue;
            }

            $result[$key] = json_decode((string) ($row['meta_value'] ?? ''), true);
        }

        return $result;
    }

    /**
     * Метаданные сразу для списка постов (лента, API) — одним запросом.
     *
     * @param array<int, int> $postIds
     * @return array<int, array<string, mixed>> postId => [ключ => значение]
     */
    public function forPosts(array $postIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $postIds)));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));

        $rows = $this->db->run(
            'SELECT `entry_id` AS `entry_id`, `meta_key`, `meta_value` FROM `' . self::TABLE . '`
             WHERE `entry_id` IN (' . $placeholders . ')',
            $ids
        )->fetchAll();

        $result = [];
        foreach ((array) $rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            $postId = (int) ($row['entry_id'] ?? 0);
            $key = (string) ($row['meta_key'] ?? '');
            if ($postId === 0 || $key === '') {
                continue;
            }

            $result[$postId][$key] = json_decode((string) ($row['meta_value'] ?? ''), true);
        }

        return $result;
    }

    /**
     * id записей, у которых ключ равен значению.
     *
     * Нужен выборкам «все части серии»: значение хранится в JSON, сравнение
     * идёт по той же кодировке, что и запись.
     *
     * @return array<int, int>
     */
    public function findIds(string $key, mixed $value): array
    {
        if (!self::isValidKey($key)) {
            return [];
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            return [];
        }

        $rows = $this->db->run(
            'SELECT `entry_id` AS `entry_id` FROM `' . self::TABLE . '` WHERE `meta_key` = ? AND `meta_value` = ?',
            [$key, $encoded]
        )->fetchAll();

        $ids = [];
        foreach ((array) $rows as $row) {
            $id = (int) ($row['entry_id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** Удалить все метаданные поста или один ключ. */
    public function delete(int $postId, ?string $key = null): void
    {
        if ($key === null) {
            $this->db->run('DELETE FROM `' . self::TABLE . '` WHERE `entry_id` = ?', [$postId]);

            return;
        }

        if (!self::isValidKey($key)) {
            return;
        }

        $this->db->run('DELETE FROM `' . self::TABLE . '` WHERE `entry_id` = ? AND `meta_key` = ?', [$postId, $key]);
    }

    public static function isValidKey(string $key): bool
    {
        return (bool) preg_match(self::KEY_PATTERN, $key);
    }

    /**
     * Все метаданные без фильтра по посту — для экспорта контента.
     *
     * @return array<int, array<string, mixed>>
     */
    public function allForExport(): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->db->run(
            'SELECT `entry_id` AS `entry_id`, `meta_key`, `meta_value` FROM `' . self::TABLE . '` ORDER BY `id` ASC'
        )->fetchAll();

        return $rows;
    }
}
