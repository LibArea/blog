<?php

declare(strict_types=1);

namespace App\Services\I18n;

/**
 * Реестр локалей из config/i18n.php.
 *
 * Отвечает за чтение конфигурации, нормализацию тегов BCP 47 и получение
 * Locale-объекта. Никаких запросов к БД и фреймворку здесь нет.
 */
final class Locales
{
    /** @var array<string, mixed>|null */
    private static ?array $config = null;

    /** @return array<string, mixed> */
    public static function config(): array
    {
        if (self::$config === null) {
            $file = dirname(__DIR__, 3) . '/config/i18n.php';
            $data = is_file($file) ? require $file : [];
            self::$config = is_array($data) ? $data : [];
        }

        return self::$config;
    }

    /** @return array<string, array<string, mixed>> */
    public static function definitions(): array
    {
        $locales = self::config()['locales'] ?? [];

        return is_array($locales) ? $locales : [];
    }

    /** @return list<string> */
    public static function supported(): array
    {
        $codes = [];
        foreach (array_keys(self::definitions()) as $code) {
            if (is_string($code) && $code !== '') {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    public static function has(string $code): bool
    {
        $canonical = self::canonical($code);

        return $canonical !== null && isset(self::definitions()[$canonical]);
    }

    /**
     * Задан ли явный код языка: не null и не пустая строка.
     *
     * Общая проверка для необязательных фильтров по языку в моделях.
     */
    public static function isProvided(?string $locale): bool
    {
        return $locale !== null && $locale !== '';
    }

    public static function default(): string
    {
        $definitions = self::definitions();
        $configured = trim((string) (self::config()['default'] ?? ''));

        if ($configured !== '' && isset($definitions[$configured])) {
            return $configured;
        }

        foreach (array_keys($definitions) as $code) {
            if (is_string($code) && $code !== '') {
                return $code;
            }
        }

        return 'ru';
    }

    public static function get(string $code): Locale
    {
        $canonical = self::canonical($code) ?? self::default();
        $definitions = self::definitions();
        $config = $definitions[$canonical] ?? [];

        return new Locale($canonical, $config);
    }

    /**
     * Найти поддерживаемую локаль по тегу: en-US → en, ru_RU → ru.
     */
    public static function canonical(string $tag): ?string
    {
        $normalized = self::normalizeTag($tag);
        if ($normalized === '') {
            return null;
        }

        $definitions = self::definitions();
        if (isset($definitions[$normalized])) {
            return $normalized;
        }

        $language = strtolower(explode('-', $normalized)[0]);
        foreach (array_keys($definitions) as $code) {
            if (!is_string($code)) {
                continue;
            }
            if (strtolower($code) === $language) {
                return $code;
            }
        }

        return null;
    }

    /**
     * Нормализовать тег BCP 47: en_us → en-US, RU-ru → ru-RU.
     *
     * Некорректный тег возвращает пустую строку.
     */
    public static function normalizeTag(string $tag): string
    {
        $tag = trim(str_replace('_', '-', $tag));
        if ($tag === '') {
            return '';
        }

        $parts = explode('-', $tag);
        $language = strtolower((string) array_shift($parts));
        if (preg_match('/^[a-z]{2,3}$/', $language) !== 1) {
            return '';
        }

        $normalized = [$language];
        foreach ($parts as $part) {
            if (preg_match('/^[a-z]{4}$/i', $part) === 1) {
                $normalized[] = ucfirst(strtolower($part));
            } elseif (preg_match('/^[a-z]{2}$/i', $part) === 1) {
                $normalized[] = strtoupper($part);
            } elseif (preg_match('/^\d{3}$/', $part) === 1) {
                $normalized[] = $part;
            } else {
                return '';
            }
        }

        return implode('-', $normalized);
    }

    public static function cookieName(): string
    {
        $name = trim((string) (self::config()['cookie'] ?? 'lang'));

        return $name !== '' ? $name : 'lang';
    }

    public static function userMetaKey(): string
    {
        $key = trim((string) (self::config()['user_meta_key'] ?? 'locale'));

        return $key !== '' ? $key : 'locale';
    }

    public static function acceptsAcceptLanguage(): bool
    {
        return (bool) (self::config()['accept_language'] ?? true);
    }

    /**
     * Варианты для переключателя/формы профиля: код => родное название.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::supported() as $code) {
            $options[$code] = self::get($code)->nativeName();
        }

        return $options;
    }

    /** Сбросить кэш конфигурации (тесты). */
    public static function clear(): void
    {
        self::$config = null;
    }
}
