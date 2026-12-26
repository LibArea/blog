<?php

declare(strict_types=1);

namespace App\Services\I18n;

/**
 * Язык контента. Отдельный от языка интерфейса (LocaleResolver).
 *
 * Сейчас переводы контента выключены, поэтому язык контента — язык сайта по
 * умолчанию (или язык из префикса URL, когда стратегия url.strategy = prefix).
 * Контроллеры и плагины могут явно задать язык на время запроса через set().
 *
 * Правило: интерфейс использует TranslatorService и LocaleResolver, а
 * контент, SEO-разметка, ленты и язык страницы (<html lang>) — этот класс.
 */
final class ContentLocale
{
    private static ?string $override = null;

    public static function current(): string
    {
        if (self::$override !== null) {
            return self::$override;
        }

        if (ContentI18n::prefixEnabled()) {
            $fromPath = self::fromRequest();
            if ($fromPath !== null) {
                return $fromPath;
            }
        }

        return self::defaultLocale();
    }

    public static function defaultLocale(): string
    {
        return ContentI18n::defaultLocale();
    }

    /** Явно задать язык контента (рендер перевода, CLI, тесты). */
    public static function set(?string $locale): void
    {
        if ($locale === null || trim($locale) === '') {
            self::$override = null;

            return;
        }

        self::$override = Locales::canonical($locale) ?? self::defaultLocale();
    }

    public static function clear(): void
    {
        self::$override = null;
    }

    /**
     * Строка контента на другом языке, чем текущий (fallback).
     *
     * Пустой или неизвестный код считается языком по умолчанию.
     */
    public static function isFallbackLocale(?string $locale): bool
    {
        $resolved = Locales::canonical((string) ($locale ?? '')) ?? self::defaultLocale();

        return $resolved !== self::current();
    }

    /**
     * Определить язык из пути URL: /en/search → en, путь → /search.
     *
     * Работает только при стратегии prefix; для неподдерживаемого первого
     * сегмента возвращает null и исходный путь.
     *
     * @return array{locale: string|null, path: string}
     */
    public static function parsePath(string $path): array
    {
        if (!ContentI18n::prefixEnabled()) {
            return ['locale' => null, 'path' => $path];
        }

        $query = '';
        $pos = strpos($path, '?');
        if ($pos !== false) {
            $query = substr($path, $pos);
            $path = substr($path, 0, $pos);
        }

        $normalized = '/' . ltrim($path, '/');
        if ($normalized === '/') {
            return ['locale' => null, 'path' => $path];
        }

        foreach (ContentI18n::ignoredPrefixes() as $prefix) {
            if ($normalized === $prefix || str_starts_with($normalized, rtrim($prefix, '/') . '/')) {
                return ['locale' => null, 'path' => $path];
            }
        }

        $trimmed = ltrim($normalized, '/');
        $segments = explode('/', $trimmed, 2);
        $first = $segments[0] ?? '';
        if (preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $first) !== 1) {
            return ['locale' => null, 'path' => $path];
        }

        $locale = Locales::canonical($first);
        if ($locale === null || !self::shouldPrefix($locale)) {
            return ['locale' => null, 'path' => $path];
        }

        $tail = trim((string) ($segments[1] ?? ''), '/');
        $rest = $tail === '' ? '/' : '/' . $tail;

        return ['locale' => $locale, 'path' => $rest . $query];
    }

    /**
     * Добавить языковой префикс к пути контента (с учётом стратегии URL).
     *
     * Идемпотентна: путь, уже начинающийся с поддерживаемого префикса языка,
     * остаётся как есть.
     */
    public static function prefixPath(string $path, ?string $locale = null): string
    {
        if (!ContentI18n::prefixEnabled()) {
            return $path;
        }

        $locale = Locales::canonical($locale ?? self::current()) ?? self::defaultLocale();
        if (!self::shouldPrefix($locale)) {
            return $path;
        }

        if ($path !== '' && $path[0] !== '/') {
            $path = '/' . $path;
        }

        $parts = parse_url($path);
        $rawPath = is_array($parts) && isset($parts['path']) ? (string) $parts['path'] : $path;
        $suffix = '';
        if (is_array($parts)) {
            if (isset($parts['query']) && $parts['query'] !== '') {
                $suffix .= '?' . $parts['query'];
            }
            if (isset($parts['fragment']) && $parts['fragment'] !== '') {
                $suffix .= '#' . $parts['fragment'];
            }
        }

        $rawPath = '/' . ltrim($rawPath, '/');
        if (self::hasLocalePrefix($rawPath)) {
            return $rawPath . $suffix;
        }

        $prefixed = $rawPath === '/' ? '/' . $locale : '/' . $locale . $rawPath;

        return $prefixed . $suffix;
    }

    /**
     * Языки, для которых публичные маршруты получают префикс:
     * все поддерживаемые, кроме языка по умолчанию (при скрытом префиксе).
     *
     * @return list<string>
     */
    public static function prefixedLocales(): array
    {
        if (!ContentI18n::prefixEnabled()) {
            return [];
        }

        $locales = [];
        foreach (ContentI18n::contentLocales() as $code) {
            if (self::shouldPrefix($code)) {
                $locales[] = $code;
            }
        }

        return $locales;
    }

    /**
     * Имя маршрута с учётом языкового префикса:
     * en.search для английского, search — для языка по умолчанию.
     */
    public static function routeName(string $name, ?string $locale = null): string
    {
        $locale = Locales::canonical($locale ?? self::current()) ?? self::defaultLocale();

        return self::shouldPrefix($locale) ? $locale . '.' . $name : $name;
    }

    /** Префикс URL для языка: пустая строка, если префикс не нужен. */
    public static function urlPrefix(?string $locale = null): string
    {
        if (!ContentI18n::prefixEnabled()) {
            return '';
        }

        $locale = Locales::canonical($locale ?? self::current()) ?? self::defaultLocale();

        return self::shouldPrefix($locale) ? '/' . $locale : '';
    }

    /** Нужно ли добавлять префикс для этого языка. */
    public static function shouldPrefix(string $locale): bool
    {
        if (!ContentI18n::prefixEnabled()) {
            return false;
        }

        $canonical = Locales::canonical($locale);
        if ($canonical === null || !in_array($canonical, ContentI18n::contentLocales(), true)) {
            return false;
        }

        return ContentI18n::defaultLocalePrefix() || $canonical !== self::defaultLocale();
    }

    private static function fromRequest(): ?string
    {
        if (PHP_SAPI === 'cli') {
            return null;
        }

        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
        $parsed = self::parsePath($path);

        return $parsed['locale'];
    }

    private static function hasLocalePrefix(string $path): bool
    {
        $trimmed = ltrim($path, '/');
        if ($trimmed === '') {
            return false;
        }

        $first = explode('/', $trimmed, 2)[0];
        $locale = Locales::canonical($first);

        return $locale !== null && self::shouldPrefix($locale);
    }
}
