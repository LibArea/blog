<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\PostQuery;
use App\Models\Settings;

/**
 * Связь аналитики с опубликованной страницей политики.
 *
 * Страницу создаёт и публикует пользователь; сервис только проверяет,
 * что выбранная страница существует и доступна публично.
 */
final class LegalPages
{
    /** @return array{id:int, title:string, slug:string}|null */
    public static function privacyPage(): ?array
    {
        $id = (int) Settings::get('legal.privacy_page', 0);

        return $id > 0 ? PostQuery::publishedPage($id) : null;
    }

    public static function analyticsEnabled(): bool
    {
        return trim((string) Settings::get('analytics.metrika_id', '')) !== ''
            || trim((string) Settings::get('analytics.google_id', '')) !== '';
    }

    public static function needsPolicy(): bool
    {
        return self::analyticsEnabled() && self::privacyPage() === null;
    }

    /** @return array<int, array{id:int, title:string, slug:string}> */
    public static function publishedPages(): array
    {
        return PostQuery::publishedPages();
    }
}
