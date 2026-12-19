<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Content\PostTypes;
use App\Services\Pagination\PageRows;

/**
 * Поиск по опубликованным записям: FULLTEXT и LIKE-ветка.
 */
final class PostSearch
{
    /**
     * Поиск записей вместе с общим числом совпадений — одним запросом.
     *
     * Список и total берутся из одного результата (`COUNT(*) OVER ()`),
     * поэтому не могут разойтись. Поддерживает и FULLTEXT, и LIKE-ветки.
     *
     * @param array{sql: string, params: array<int, mixed>}|null $condition условие видимости;
     *        null — только публичные записи
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public static function page(string $query, int $limit, int $offset = 0, ?array $condition = null): array
    {
        $select = 'SELECT ' . PostSelect::COLUMNS_AUTHOR_COVER . ",
                    COUNT(*) OVER () AS `total` "
            . PostSelect::JOINS_AUTHOR_COVER;

        // Поиск идёт только по публичным типам, у которых он включён в реестре.
        $types = [];
        foreach (PostTypes::publicTypes() as $type => $config) {
            if (PostTypes::inSearch($type)) {
                $types[] = $type;
            }
        }
        if ($types === []) {
            return [[], 0];
        }

        $typePlaceholders = implode(', ', array_fill(0, count($types), '?'));

        if ($condition !== null) {
            $where = "p.`type` IN (" . $typePlaceholders . ") AND " . $condition['sql'];
            $params = [...$types, ...$condition['params']];
        } else {
            $where = "p.`type` IN (" . $typePlaceholders . ") AND p.`status` = 'published'
               AND p.`visibility` = 'public'
               AND p.`published_at` IS NOT NULL AND p.`published_at` <= NOW()
               AND p.`deleted_at` IS NULL";
            $params = $types;
        }

        [$localeSql, $localeParams] = PostQuery::localeCondition();
        $where .= $localeSql;
        $params = [...$params, ...$localeParams];

        if (self::useFulltext($query)) {
            $where .= " AND MATCH(p.`search_text`) AGAINST (?)";
            $params[] = $query;
        } else {
            $like = '%' . self::escapeLike($query) . '%';
            $where .= " AND (p.`title` LIKE ? ESCAPE '\\\\' OR p.`excerpt` LIKE ? ESCAPE '\\\\')";
            $params[] = $like;
            $params[] = $like;
        }

        $rows = Db::run(
            $select . "
             WHERE " . $where . "
             ORDER BY p.`published_at` DESC, p.`id` DESC
             LIMIT ? OFFSET ?",
            [...$params, $limit, $offset]
        )->fetchAll();

        [$posts, $total] = PageRows::split((array) $rows);

        if ($posts === [] && $offset > 0) {
            $total = PostQuery::countPage($where, $params);
        }

        return [$posts, $total];
    }

    /**
     * Использовать ли FULLTEXT: ngram-парсер требует ≥2 символов.
     * Короткие запросы (1 символ) обрабатываются экранированным LIKE.
     */
    private static function useFulltext(string $query): bool
    {
        return mb_strlen(trim($query)) >= 2;
    }

    /**
     * Экранирует спецсимволы LIKE, чтобы «100%» искал дословно,
     * а не как любую строку.
     */
    private static function escapeLike(string $value): string
    {
        return addcslashes($value, "\\%_");
    }
}
