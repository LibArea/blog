<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\EntryQuery;
use App\Services\Security\Captcha;
use App\Services\Settings\TypedSettings;

/**
 * Связь аналитики, капчи и согласий с опубликованной страницей политики.
 *
 * Страницу создаёт и публикует пользователь; сервис только проверяет,
 * что выбранная страница существует и доступна публично.
 */
final class LegalPages
{
    public function __construct(
        private readonly EntryQuery $entryQuery,
        private readonly TypedSettings $settings,
        private readonly \App\Services\Security\Captcha $captcha,
    ) {
    }

    /** @return array{id:int, title:string, slug:string, locale:string}|null */
    public function privacyPage(): ?array
    {
        $id = (int) $this->settings->get('legal.privacy_page', 0);

        return $id > 0 ? $this->entryQuery->publishedPage($id) : null;
    }

    public function analyticsEnabled(): bool
    {
        return trim((string) $this->settings->get('analytics.metrika_id', '')) !== ''
            || trim((string) $this->settings->get('analytics.google_id', '')) !== '';
    }

    public function captchaEnabled(): bool
    {
        return $this->captcha->enabled();
    }

    public function analyticsNeedsPolicy(): bool
    {
        return $this->analyticsEnabled() && $this->privacyPage() === null;
    }

    public function captchaNeedsPolicy(): bool
    {
        return $this->captchaEnabled() && $this->privacyPage() === null;
    }

    /** Нужна ли страница политики при включённых сторонних сервисах. */
    public function needsPolicy(): bool
    {
        if ($this->privacyPage() !== null) {
            return false;
        }

        return $this->analyticsEnabled() || $this->captchaEnabled();
    }

    /** @return array<int, array{id:int, title:string, slug:string}> */
    public function publishedPages(): array
    {
        return $this->entryQuery->publishedPages();
    }
}
