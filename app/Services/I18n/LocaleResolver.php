<?php

declare(strict_types=1);

namespace App\Services\I18n;

use App\Models\Db;
use App\Models\UserMeta;
use App\Services\Auth\AuthService;

/**
 * Определение языка интерфейса из запроса и настроек пользователя.
 *
 * Порядок: явный язык (если передан) → выбор в профиле → cookie → HTTP
 * Accept-Language → язык сайта по умолчанию. Теги нормализуются, поэтому
 * `en-US` и `ru_RU` корректно сводятся к поддерживаемым локалям.
 */
final class LocaleResolver
{
    /**
     * @param array<string, mixed>|null $server
     * @param array<string, mixed>|null $cookies
     */
    public static function resolve(
        ?int $userId = null,
        ?array $server = null,
        ?array $cookies = null,
        ?string $explicit = null
    ): string {
        if ($explicit !== null) {
            $canonical = Locales::canonical($explicit);
            if ($canonical !== null) {
                return $canonical;
            }
        }

        if ($userId !== null && $userId > 0) {
            $preference = self::userPreference($userId);
            if ($preference !== null) {
                return $preference;
            }
        }

        $cookies ??= $_COOKIE;
        $cookie = $cookies[Locales::cookieName()] ?? null;
        if (is_string($cookie)) {
            $canonical = Locales::canonical($cookie);
            if ($canonical !== null) {
                return $canonical;
            }
        }

        if (Locales::acceptsAcceptLanguage()) {
            $server ??= $_SERVER;
            $header = $server['HTTP_ACCEPT_LANGUAGE'] ?? '';
            if (is_string($header)) {
                $resolved = self::fromAcceptLanguage($header);
                if ($resolved !== null) {
                    return $resolved;
                }
            }
        }

        return self::defaultLocale();
    }

    /**
     * Разобрать Accept-Language с q-весами и выбрать поддерживаемую локаль.
     */
    public static function fromAcceptLanguage(string $header): ?string
    {
        $candidates = [];

        foreach (explode(',', $header) as $order => $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            $segments = explode(';', $part);
            $tag = trim((string) array_shift($segments));
            if ($tag === '' || $tag === '*') {
                continue;
            }

            $quality = 1.0;
            foreach ($segments as $segment) {
                $segment = trim($segment);
                if (preg_match('/^q\s*=\s*(0(?:\.\d+)?|1(?:\.0+)?|\.\d+)$/i', $segment, $m) === 1) {
                    $quality = (float) $m[1];
                }
            }
            if ($quality <= 0.0) {
                continue;
            }

            $canonical = Locales::canonical($tag);
            if ($canonical === null) {
                continue;
            }

            $candidates[] = [
                'locale' => $canonical,
                'quality' => $quality,
                'order' => $order,
            ];
        }

        if ($candidates === []) {
            return null;
        }

        usort($candidates, static function (array $a, array $b): int {
            $byQuality = $b['quality'] <=> $a['quality'];

            return $byQuality !== 0 ? $byQuality : $a['order'] <=> $b['order'];
        });

        return (string) $candidates[0]['locale'];
    }

    /** Язык сайта по умолчанию: настройка site.default_lang, иначе config/i18n.php. */
    public static function defaultLocale(): string
    {
        try {
            $default = \App\Repositories\SettingsLocator::get()->value('site.default_lang');
        } catch (\Throwable) {
            $default = '';
        }

        if (is_string($default)) {
            $canonical = Locales::canonical($default);
            if ($canonical !== null) {
                return $canonical;
            }
        }

        return Locales::default();
    }

    public static function userPreference(int $userId): ?string
    {
        if ($userId < 1) {
            return null;
        }

        try {
            $value = (new UserMeta(Db::adapter()))->get($userId, Locales::userMetaKey());
        } catch (\Throwable) {
            return null;
        }

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return Locales::canonical($value);
    }

    public static function saveUserPreference(int $userId, string $locale): bool
    {
        $canonical = Locales::canonical($locale);
        if ($userId < 1 || $canonical === null) {
            return false;
        }

        try {
            (new UserMeta(Db::adapter()))->set($userId, Locales::userMetaKey(), $canonical);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Id текущего пользователя или null (безопасно вне HTTP-запроса). */
    public static function currentUserId(): ?int
    {
        try {
            $id = AuthService::currentId();
        } catch (\Throwable) {
            return null;
        }

        return $id !== null && $id > 0 ? (int) $id : null;
    }
}
