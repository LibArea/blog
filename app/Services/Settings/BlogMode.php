<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Repositories\SettingsLocator;

/**
 * Режим блога (`site.blog_mode`):
 * personal — личный блог, платные статьи разрешены;
 * collective — коллективный блог, платные статьи отключены, донаты идут
 * по внешней ссылке из профиля автора.
 */
final class BlogMode
{
    public const PERSONAL = 'personal';
    public const COLLECTIVE = 'collective';

    /** @var list<string> */
    public const MODES = [self::PERSONAL, self::COLLECTIVE];

    public static function normalize(string $mode): string
    {
        $mode = trim($mode);

        return in_array($mode, self::MODES, true) ? $mode : self::PERSONAL;
    }

    public static function mode(): string
    {
        try {
            $value = SettingsLocator::get()->get('site.blog_mode', self::PERSONAL);
        } catch (\Throwable) {
            return self::PERSONAL;
        }

        return self::normalize((string) $value);
    }

    public static function isCollective(): bool
    {
        return self::mode() === self::COLLECTIVE;
    }

    /** Платные статьи доступны только в личном режиме. */
    public static function paidPostsEnabled(): bool
    {
        return self::mode() === self::PERSONAL;
    }
}
