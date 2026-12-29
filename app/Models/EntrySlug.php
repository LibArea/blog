<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Прежние адреса записей: при смене slug старый адрес запоминается и
 * отвечает 301 на текущий, а новый контент не занимает чужой прежний адрес.
 *
 * Получает Database через конструктор (DI-миграция моделей), поэтому
 * не зависит от статического фасада Db.
 */
final class EntrySlug
{
    private const TABLE = 'entry_slugs';

    public function __construct(private readonly Database $db)
    {
    }

    /** Запомнить прежний slug записи после смены адреса в её языке. */
    public function remember(int $postId, string $oldSlug, string $newSlug, ?string $locale = null): void
    {
        $oldSlug = trim($oldSlug);
        $newSlug = trim($newSlug);

        if ($postId < 1 || $oldSlug === '' || $oldSlug === $newSlug) {
            return;
        }

        $locale = $this->resolveLocale($postId, $locale);

        // Возврат к прежнему адресу: он снова текущий, редиректить с него не нужно.
        $this->db->run(
            'DELETE FROM `' . self::TABLE . '` WHERE `entry_id` = ? AND `locale` = ? AND `slug` = ?',
            [$postId, $locale, $newSlug]
        );
        $this->db->run(
            'INSERT INTO `' . self::TABLE . '` (`locale`, `slug`, `entry_id`, `created_at`) VALUES (?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE `entry_id` = VALUES(`entry_id`)',
            [$locale, $oldSlug, $postId]
        );
    }

    /** Занят ли адрес в истории прежних slug этого языка. */
    public function exists(string $slug, ?int $ownerId = null, ?string $locale = null): bool
    {
        $locale = self::normalizeLocale($locale);
        if ($ownerId !== null) {
            return $this->db->run(
                'SELECT 1 FROM `' . self::TABLE . '` WHERE `locale` = ? AND `slug` = ? AND `entry_id` <> ? LIMIT 1',
                [$locale, $slug, $ownerId]
            )->fetch() !== false;
        }

        return $this->db->run(
            'SELECT 1 FROM `' . self::TABLE . '` WHERE `locale` = ? AND `slug` = ? LIMIT 1',
            [$locale, $slug]
        )->fetch() !== false;
    }

    /**
     * Опубликованная запись, которой раньше принадлежал адрес в этом языке.
     *
     * @return array{id:int,type:string,slug:string}|null
     */
    public function target(string $slug, ?string $locale = null): ?array
    {
        $locale = self::normalizeLocale($locale);
        $row = $this->db->run(
            'SELECT p.`id`, p.`type`, p.`slug`
               FROM `' . self::TABLE . '` s
               JOIN `entries` p ON p.`id` = s.`entry_id`
              WHERE s.`locale` = ? AND s.`slug` = ? AND p.`status` = \'published\'
                AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
                AND p.`deleted_at` IS NULL
              LIMIT 1',
            [$locale, $slug]
        )->fetch();

        if (!is_array($row) || $row === [] || (string) ($row['slug'] ?? '') === $slug) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'type' => (string) $row['type'],
            'slug' => (string) $row['slug'],
        ];
    }

    private function resolveLocale(int $postId, ?string $locale): string
    {
        if ($locale !== null && trim($locale) !== '') {
            return self::normalizeLocale($locale);
        }

        $saved = $this->db->run('SELECT `locale` FROM `entries` WHERE `id` = ? LIMIT 1', [$postId])->fetchColumn();

        return self::normalizeLocale(is_string($saved) ? $saved : null);
    }

    private static function normalizeLocale(?string $locale): string
    {
        return \App\Services\I18n\Locales::canonical((string) ($locale ?? ''))
            ?? \App\Services\I18n\ContentI18n::defaultLocale();
    }
}
