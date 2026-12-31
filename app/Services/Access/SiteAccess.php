<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Session;
use App\Services\Settings\TypedSettings;

/**
 * Режим доступа ко всему публичному сайту: open, members или password.
 */
final class SiteAccess
{
    public function __construct(
        private readonly Session $session,
        private readonly TypedSettings $settings,
    ) {
    }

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

    public function mode(): string
    {
        try {
            $mode = trim((string) $this->settings->get('site.access_mode', self::MODE_OPEN));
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

    public function passwordHash(): string
    {
        try {
            return trim((string) $this->settings->get('site.access_password_hash', ''));
        } catch (\Throwable) {
            return '';
        }
    }

    public function version(): int
    {
        try {
            return max(1, (int) $this->settings->get('site.access_version', '1'));
        } catch (\Throwable) {
            return 1;
        }
    }

    /** Закрывать сайт от поисковиков: явный флаг или любой закрытый режим. */
    public function noindex(): bool
    {
        try {
            if ($this->settings->flag('site.noindex')) {
                return true;
            }
        } catch (\Throwable) {
            // ниже проверим режим
        }

        return $this->mode() !== self::MODE_OPEN;
    }

    public function unlocked(): bool
    {
        $hash = $this->passwordHash();
        if ($hash === '') {
            return false;
        }

        $stored = (string) $this->session->get(self::SESSION_KEY);

        return $stored !== '' && hash_equals($this->token(), $stored);
    }

    public function verifyPassword(string $password): bool
    {
        $hash = $this->passwordHash();

        return $hash !== '' && $password !== '' && password_verify($password, $hash);
    }

    public function unlock(): void
    {
        if ($this->passwordHash() !== '') {
            $this->session->set(self::SESSION_KEY, $this->token());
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
    public function blocks(string $path, bool $authenticated): bool
    {
        $mode = $this->mode();
        if ($mode === self::MODE_OPEN) {
            return false;
        }
        if (self::pathAllowed($path)) {
            return false;
        }
        if ($mode === self::MODE_MEMBERS) {
            return !$authenticated;
        }

        return $mode === self::MODE_PASSWORD && !$this->unlocked();
    }

    private function token(): string
    {
        return hash('sha256', $this->passwordHash() . '|' . $this->version());
    }
}
