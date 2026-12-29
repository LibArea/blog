<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Общие фрагменты SELECT по таблице `entries`.
 *
 * Публичные и админские выборки отличаются условиями видимости, но список
 * полей и JOIN'ы у них одни и те же — держим их здесь, чтобы не расходились.
 */
final class EntrySelect
{
    /** Явный список колонок `entries`: запросы не зависят от `p.*` и порядка колонок. */
    public const ENTRY_COLUMNS = 'p.`id`, p.`type`, p.`status`, p.`visibility`, p.`password_hash`, p.`price`, p.`currency`, p.`locale`, p.`translation_group`, p.`title`, p.`slug`, p.`excerpt`, p.`content_json`, p.`cover_id`, p.`author_id`, p.`seo_title`, p.`seo_description`, p.`published_at`, p.`created_at`, p.`updated_at`, p.`deleted_at`, p.`reading_minutes`, p.`views`, p.`in_sitemap`, p.`comments_closed`, p.`is_pinned`, p.`version`';

    public const COLUMNS_AUTHOR_COVER = self::ENTRY_COLUMNS . ', u.username AS author_name, m.`path` AS cover_path, m.`bytes` AS cover_bytes';

    public const COLUMNS_AUTHOR = self::ENTRY_COLUMNS . ', u.username AS author_name';

    public const COLUMNS_COVER = self::ENTRY_COLUMNS . ', m.`path` AS cover_path';

    public const JOINS_AUTHOR_COVER = "FROM `entries` p
        LEFT JOIN `users` u ON u.`id` = p.`author_id`
        LEFT JOIN `media` m ON m.`id` = p.`cover_id`";

    public const JOINS_AUTHOR = "FROM `entries` p
        LEFT JOIN `users` u ON u.`id` = p.`author_id`";

    public const JOINS_COVER = "FROM `entries` p
        LEFT JOIN `media` m ON m.`id` = p.`cover_id`";
}
