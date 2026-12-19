<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Прежние адреса записей: при смене slug старый адрес запоминается и
 * отвечает 301 на текущий, а новый контент не занимает чужой прежний адрес.
 */
final class PostSlug
{
    private const TABLE = 'post_slugs';

    /** Запомнить прежний slug записи после смены адреса в её языке. */
    public static function remember(int $postId, string $oldSlug, string $newSlug, ?string $locale = null): void
    {
        $oldSlug = trim($oldSlug);
        $newSlug = trim($newSlug);

        if ($postId < 1 || $oldSlug === '' || $oldSlug === $newSlug) {
            return;
        }

        $locale = self::resolveLocale($postId, $locale);

        // Возврат к прежнему адресу: он снова текущий, редиректить с него не нужно.
        Db::run(
            'DELETE FROM `' . self::TABLE . '` WHERE `post_id` = ? AND `locale` = ? AND `slug` = ?',
            [$postId, $locale, $newSlug]
        );
        Db::run(
            'INSERT INTO `' . self::TABLE . '` (`locale`, `slug`, `post_id`, `created_at`) VALUES (?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE `post_id` = VALUES(`post_id`)',
            [$locale, $oldSlug, $postId]
        );
    }

    /** Занят ли адрес в истории прежних slug этого языка. */
    public static function exists(string $slug, ?int $ownerId = null, ?string $locale = null): bool
    {
        $locale = self::normalizeLocale($locale);
        if ($ownerId !== null) {
            return Db::run(
                'SELECT 1 FROM `' . self::TABLE . '` WHERE `locale` = ? AND `slug` = ? AND `post_id` <> ? LIMIT 1',
                [$locale, $slug, $ownerId]
            )->fetch() !== false;
        }

        return Db::run(
            'SELECT 1 FROM `' . self::TABLE . '` WHERE `locale` = ? AND `slug` = ? LIMIT 1',
            [$locale, $slug]
        )->fetch() !== false;
    }

    /**
     * Опубликованная запись, которой раньше принадлежал адрес в этом языке.
     *
     * @return array{id:int,type:string,slug:string}|null
     */
    public static function target(string $slug, ?string $locale = null): ?array
    {
        $locale = self::normalizeLocale($locale);
        $row = Db::run(
            'SELECT p.`id`, p.`type`, p.`slug`
               FROM `' . self::TABLE . '` s
               JOIN `posts` p ON p.`id` = s.`post_id`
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

    private static function resolveLocale(int $postId, ?string $locale): string
    {
        if ($locale !== null && trim($locale) !== '') {
            return self::normalizeLocale($locale);
        }

        $saved = Db::run('SELECT `locale` FROM `posts` WHERE `id` = ? LIMIT 1', [$postId])->fetchColumn();

        return self::normalizeLocale(is_string($saved) ? $saved : null);
    }

    private static function normalizeLocale(?string $locale): string
    {
        return \App\Services\I18n\Locales::canonical((string) ($locale ?? ''))
            ?? \App\Services\I18n\ContentI18n::defaultLocale();
    }
}
