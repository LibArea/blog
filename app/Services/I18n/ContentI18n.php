<?php

declare(strict_types=1);

namespace App\Services\I18n;

use App\Repositories\SettingsLocator;

/**
 * Конфигурация перевода контента (config/content_i18n.php и настройки админки).
 *
 * Класс читает настройки и отвечает на вопросы о модели переводов:
 * какие типы и таксономии переводятся, какая стратегия URL, включён ли
 * fallback. В тестах конфиг подменяется через useConfig() без обращения к БД.
 */
final class ContentI18n
{
    /** @var array<string, mixed>|null */
    private static ?array $config = null;

    private static bool $settingsEnabled = true;

    /** @return array<string, mixed> */
    public static function config(): array
    {
        if (self::$config === null) {
            $file = dirname(__DIR__, 3) . '/config/content_i18n.php';
            $data = is_file($file) ? require $file : [];
            self::$config = is_array($data) ? $data : [];
        }

        return self::$config;
    }

    public static function enabled(): bool
    {
        return self::settingBool('content_i18n.enabled', (bool) (self::config()['enabled'] ?? false));
    }

    /**
     * Языки, доступные для перевода контента.
     *
     * @return list<string>
     */
    public static function contentLocales(): array
    {
        $configured = self::config()['locales'] ?? null;
        $raw = self::setting('content_i18n.locales', $configured);
        if (is_string($raw)) {
            $raw = trim($raw) !== '' ? json_decode($raw, true) : null;
        }

        $source = is_array($raw) && $raw !== [] ? $raw : Locales::supported();
        $locales = [];
        foreach ($source as $item) {
            if (!is_string($item)) {
                continue;
            }
            $canonical = Locales::canonical($item);
            if ($canonical !== null && !in_array($canonical, $locales, true)) {
                $locales[] = $canonical;
            }
        }
        if ($locales === []) {
            $locales = Locales::supported();
        }

        $default = self::defaultLocale();
        if (!in_array($default, $locales, true)) {
            array_unshift($locales, $default);
        }

        return $locales;
    }

    public static function defaultLocale(): string
    {
        $configured = self::config()['default_locale'] ?? null;
        if (is_string($configured)) {
            $canonical = Locales::canonical($configured);
            if ($canonical !== null) {
                return $canonical;
            }
        }

        return LocaleResolver::defaultLocale();
    }

    /** @return list<string> */
    public static function translatableTypes(): array
    {
        return self::stringList(self::section('translatable')['types'] ?? []);
    }

    /** @return list<string> */
    public static function translatableTaxonomies(): array
    {
        return self::stringList(self::section('translatable')['taxonomies'] ?? []);
    }

    public static function isTranslatableType(string $type): bool
    {
        return in_array($type, self::translatableTypes(), true);
    }

    public static function isTranslatableTaxonomy(string $taxonomy): bool
    {
        return in_array($taxonomy, self::translatableTaxonomies(), true);
    }

    public static function fallbackEnabled(): bool
    {
        return (bool) (self::config()['fallback'] ?? true);
    }

    public static function groupKey(): string
    {
        $key = trim((string) (self::config()['group_key'] ?? 'translation_group'));

        return $key !== '' ? $key : 'translation_group';
    }

    public static function urlStrategy(): string
    {
        $default = (string) (self::section('url')['strategy'] ?? 'none');
        $strategy = strtolower(trim((string) self::setting('content_i18n.url_strategy', $default)));

        return in_array($strategy, ['none', 'prefix'], true) ? $strategy : 'none';
    }

    public static function prefixEnabled(): bool
    {
        return self::urlStrategy() === 'prefix';
    }

    public static function defaultLocalePrefix(): bool
    {
        $default = (bool) (self::section('url')['default_locale_prefix'] ?? false);

        return self::settingBool('content_i18n.default_locale_prefix', $default);
    }

    /** @return list<string> */
    public static function ignoredPrefixes(): array
    {
        return self::stringList(self::section('url')['ignore_prefixes'] ?? []);
    }

    public static function hreflangEnabled(): bool
    {
        return (bool) (self::section('hreflang')['enabled'] ?? false)
            || (self::enabled() && count(self::contentLocales()) > 1);
    }

    public static function xDefaultEnabled(): bool
    {
        return (bool) (self::section('hreflang')['x_default'] ?? true);
    }

    /**
     * Подменить конфигурацию (тесты); null — снова читать файл.
     * В тестовом режиме настройки из БД не читаются.
     *
     * @param array<string, mixed>|null $config
     */
    public static function useConfig(?array $config): void
    {
        self::$config = $config;
        self::$settingsEnabled = false;
    }

    public static function clear(): void
    {
        self::$config = null;
        self::$settingsEnabled = true;
    }

    /** Пометить кэш маршрутов устаревшим после смены языковых настроек. */
    public static function refreshRoutesCache(): void
    {
        $file = dirname(__DIR__, 3) . '/routes/map.php';
        if (is_file($file)) {
            @touch($file);
        }
    }

    private static function setting(string $key, mixed $default): mixed
    {
        if (!self::$settingsEnabled) {
            return $default;
        }

        try {
            $value = SettingsLocator::get()->get($key, $default);

            return $value ?? $default;
        } catch (\Throwable) {
            return $default;
        }
    }

    private static function settingBool(string $key, bool $default): bool
    {
        $value = self::setting($key, $default ? '1' : '0');

        return is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOL);
    }

    /** @return array<string, mixed> */
    private static function section(string $key): array
    {
        $section = self::config()[$key] ?? [];

        return is_array($section) ? $section : [];
    }

    /**
     * @param mixed $value
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $list = [];
        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $list[] = $item;
            }
        }

        return array_values(array_unique($list));
    }
}
