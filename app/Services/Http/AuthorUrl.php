<?php

declare(strict_types=1);

namespace App\Services\Http;

use App\Repositories\SettingsLocator;

/**
 * Адреса публичных страниц авторов.
 *
 * Канонический адрес всегда строится по никнейму. Формат задаётся одной
 * настройкой `seo.author_url_format`: `/author/{username}` или `/@{username}`.
 */
final class AuthorUrl
{
    public const FORMAT_AUTHOR = 'author';

    public const FORMAT_AT = 'at';

    /** Текущий формат канонических адресов автора. */
    public static function format(): string
    {
        try {
            $value = SettingsLocator::get()->get('seo.author_url_format', self::FORMAT_AUTHOR);
        } catch (\Throwable) {
            $value = self::FORMAT_AUTHOR;
        }

        return self::normalizeFormat($value);
    }

    public static function normalizeFormat(mixed $value): string
    {
        return trim((string) $value) === self::FORMAT_AT ? self::FORMAT_AT : self::FORMAT_AUTHOR;
    }

    /** Канонический путь автора без языкового префикса. */
    public static function canonicalPath(string $username): string
    {
        $encoded = rawurlencode($username);

        return self::format() === self::FORMAT_AT ? '/@' . $encoded : '/author/' . $encoded;
    }

    /** Канонический URL автора с учётом языка контента. */
    public static function canonical(string $username, ?string $locale = null): string
    {
        return Url::content(self::canonicalPath($username), $locale);
    }

    /** Старый адрес `/author/{username}` — всегда доступен для 301-редиректа. */
    public static function legacy(string $username, ?string $locale = null): string
    {
        return Url::content('/author/' . rawurlencode($username), $locale);
    }

    /** Адрес формата `/@{username}` — всегда доступен для 301-редиректа. */
    public static function at(string $username, ?string $locale = null): string
    {
        return Url::content('/@' . rawurlencode($username), $locale);
    }
}
