<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Единое SQL-условие «запись опубликована».
 *
 * Собирает в одном месте статус, видимость, дату публикации и удаление,
 * чтобы лента, поиск, архив, карта сайта и счётчики таксономий не разошлись
 * в наборе условий. Тип записи можно задать здесь или связать параметром
 * в вызывающем запросе ($type = null).
 */
final class PublishedScope
{
    private const ALIAS_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*$/';
    private const TYPE_PATTERN = '/^[A-Za-z0-9_-]+$/';

    /**
     * @param string $alias псевдоним таблицы `posts` (например, 'p'); пустая строка — без псевдонима
     * @param string|null $type тип записи (post, page, ...); null — условие по типу не добавляется
     * @param bool $publicVisibility только публичная видимость (visibility = EntryAccess::PUBLIC)
     */
    public static function where(string $alias = 'p', ?string $type = 'post', bool $publicVisibility = true): string
    {
        if ($alias !== '' && preg_match(self::ALIAS_PATTERN, $alias) !== 1) {
            throw new \InvalidArgumentException('Недопустимый псевдоним таблицы.');
        }
        $p = $alias === '' ? '' : $alias . '.';
        $parts = [];

        if ($type !== null && $type !== '') {
            if (preg_match(self::TYPE_PATTERN, $type) !== 1) {
                throw new \InvalidArgumentException('Недопустимый тип записи.');
            }
            $parts[] = $p . '`type` = ' . Db::adapter()->quote($type);
        }

        $parts[] = $p . "`status` = 'published'";

        if ($publicVisibility) {
            $parts[] = $p . '`visibility` = \'' . \App\Services\Content\EntryAccess::PUBLIC . '\'';
        }

        $parts[] = $p . '`published_at` IS NOT NULL AND ' . $p . '`published_at` <= NOW()';
        $parts[] = $p . '`deleted_at` IS NULL';

        return implode(' AND ', $parts);
    }
}
