<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Bootstrap\BaseContainer;

/**
 * Режим доступа ко всему публичному сайту: open, members или password.
 */
final class SiteAccess
{
    public const MODE_OPEN = 'open';

    public const MODE_MEMBERS = 'members';

    public const MODE_PASSWORD = 'password';

    /** @var list<string> */
    public const MODES = [self::MODE_OPEN, self::MODE_MEMBERS, self::MODE_PASSWORD];

    private const SESSION_KEY = 'site_access_ok';

    private const EXCEPTION_PATHS = [
        '/access',
        '/login',
        '/logout',
        '/admin',
        '/assets',
        '/uploads',
        '/favicon',
        '/install.php',
        '/healthz',
        '/cron/',
        '/robots.txt',
        '/maintenance',
        '/theme-asset',
        '/theme.css',
        '/webmention',
        '/lang/',
        '/preview',
        // Машинные маршруты: платёжные уведомления и ссылки из писем должны
        // работать при закрытом сайте, подлинность проверяют контроллеры.
        '/plugin/robokassa/result',
        '/plugin/yookassa/webhook',
        '/newsletter/unsubscribe',
        '/newsletter/confirm',
    ];

    public static function mode(): string
    {
        try {
            $mode = trim((string) \App\Repositories\SettingsLocator::get()->get('site.access_mode', self::MODE_OPEN));
        } catch (\Throwable) {
            return self::MODE_OPEN;
        }

        return in_array($mode, self::MODES, true) ? $mode : self::MODE_OPEN;
    }

    public static function normalizedMode(string $mode): string
    {
        $mode = trim($mode);

        return in_array($mode, self::MODES, true) ? $mode : self::MODE_OPEN;
    }

    public static function passwordHash(): string
    {
        try {
            return trim((string) \App\Repositories\SettingsLocator::get()->get('site.access_password_hash', ''));
        } catch (\Throwable) {
            return '';
        }
    }

    public static function version(): int
    {
        try {
            return max(1, (int) \App\Repositories\SettingsLocator::get()->get('site.access_version', '1'));
        } catch (\Throwable) {
            return 1;
        }
    }

    /** Закрывать сайт от поисковиков: явный флаг или любой закрытый режим. */
    public static function noindex(): bool
    {
        try {
            if (\App\Repositories\SettingsLocator::get()->flag('site.noindex')) {
                return true;
            }
        } catch (\Throwable) {
            // ниже проверим режим
        }

        return self::mode() !== self::MODE_OPEN;
    }

    public static function unlocked(): bool
    {
        $hash = self::passwordHash();
        if ($hash === '') {
            return false;
        }

        $stored = (string) BaseContainer::instance()->appSession()->get(self::SESSION_KEY);

        return $stored !== '' && hash_equals(self::token(), $stored);
    }

    public static function verifyPassword(string $password): bool
    {
        $hash = self::passwordHash();

        return $hash !== '' && $password !== '' && password_verify($password, $hash);
    }

    public static function unlock(): void
    {
        if (self::passwordHash() !== '') {
            BaseContainer::instance()->appSession()->set(self::SESSION_KEY, self::token());
        }
    }

    public static function pathAllowed(string $path): bool
    {
        $path = '/' . ltrim($path, '/');
        if ($path === '/') {
            return false;
        }

        if (str_starts_with($path, '/favicon')) {
            return true;
        }

        // Статика плагинов: /plugin/{slug}/assets/...
        if (preg_match('#^/plugin/[^/]+/assets/#', $path) === 1) {
            return true;
        }

        foreach (self::EXCEPTION_PATHS as $prefix) {
            if (str_ends_with($prefix, '/')) {
                if (str_starts_with($path, $prefix)) {
                    return true;
                }
                continue;
            }
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /** API, ленты и sitemap при закрытом сайте получают 403, а не редирект. */
    public static function isMachinePath(string $path): bool
    {
        $path = '/' . ltrim($path, '/');

        return str_starts_with($path, '/api/')
            || str_starts_with($path, '/feed')
            || $path === '/sitemap.xml';
    }

    /** Нужно ли заблокировать запрос к публичной части. */
    public static function blocks(string $path, bool $authenticated): bool
    {
        $mode = self::mode();
        if ($mode === self::MODE_OPEN) {
            return false;
        }
        if (self::pathAllowed($path)) {
            return false;
        }
        if ($mode === self::MODE_MEMBERS) {
            return !$authenticated;
        }

        return $mode === self::MODE_PASSWORD && !self::unlocked();
    }

    private static function token(): string
    {
        return hash('sha256', self::passwordHash() . '|' . self::version());
    }
}
