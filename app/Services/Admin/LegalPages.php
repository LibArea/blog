<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Services\Security\Captcha;

/**
 * Связь аналитики, капчи и согласий с опубликованной страницей политики.
 *
 * Страницу создаёт и публикует пользователь; сервис только проверяет,
 * что выбранная страница существует и доступна публично.
 */
final class LegalPages
{
    /** @return array{id:int, title:string, slug:string, locale:string}|null */
    public static function privacyPage(): ?array
    {
        $id = (int) \App\Repositories\SettingsLocator::get()->get('legal.privacy_page', 0);

        return $id > 0 ? \App\Bootstrap\BaseContainer::instance()->entryQuery()->publishedPage($id) : null;
    }

    public static function analyticsEnabled(): bool
    {
        return trim((string) \App\Repositories\SettingsLocator::get()->get('analytics.metrika_id', '')) !== ''
            || trim((string) \App\Repositories\SettingsLocator::get()->get('analytics.google_id', '')) !== '';
    }

    public static function captchaEnabled(): bool
    {
        return Captcha::enabled();
    }

    public static function analyticsNeedsPolicy(): bool
    {
        return self::analyticsEnabled() && self::privacyPage() === null;
    }

    public static function captchaNeedsPolicy(): bool
    {
        return self::captchaEnabled() && self::privacyPage() === null;
    }

    /** Нужна ли страница политики при включённых сторонних сервисах. */
    public static function needsPolicy(): bool
    {
        if (self::privacyPage() !== null) {
            return false;
        }

        return self::analyticsEnabled() || self::captchaEnabled();
    }

    /** @return array<int, array{id:int, title:string, slug:string}> */
    public static function publishedPages(): array
    {
        return \App\Bootstrap\BaseContainer::instance()->entryQuery()->publishedPages();
    }
}
