<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Общие фрагменты SELECT по таблице `posts`.
 *
 * Публичные и админские выборки отличаются условиями видимости, но список
 * полей и JOIN'ы у них одни и те же — держим их здесь, чтобы не расходились.
 */
final class PostSelect
{
    public const COLUMNS_AUTHOR_COVER = "p.*, u.username AS author_name, m.`path` AS cover_path";

    public const COLUMNS_AUTHOR = "p.*, u.username AS author_name";

    public const COLUMNS_COVER = "p.*, m.`path` AS cover_path";

    public const JOINS_AUTHOR_COVER = "FROM `posts` p
        LEFT JOIN `users` u ON u.`id` = p.`author_id`
        LEFT JOIN `media` m ON m.`id` = p.`cover_id`";

    public const JOINS_AUTHOR = "FROM `posts` p
        LEFT JOIN `users` u ON u.`id` = p.`author_id`";

    public const JOINS_COVER = "FROM `posts` p
        LEFT JOIN `media` m ON m.`id` = p.`cover_id`";
}
