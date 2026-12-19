<?php

declare(strict_types=1);

namespace App\Services\I18n;

/**
 * Конфигурация будущего перевода контента (config/content_i18n.php).
 *
 * Класс только читает настройки и отвечает на вопросы о модели переводов:
 * какие типы и таксономии переводятся, какая стратегия URL, включён ли
 * fallback. Никаких запросов к БД и фреймворку здесь нет.
 */
final class ContentI18n
{
    /** @var array<string, mixed>|null */
    private static ?array $config = null;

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
        return (bool) (self::config()['enabled'] ?? false);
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
        $strategy = strtolower(trim((string) (self::section('url')['strategy'] ?? 'none')));

        return in_array($strategy, ['none', 'prefix'], true) ? $strategy : 'none';
    }

    public static function prefixEnabled(): bool
    {
        return self::urlStrategy() === 'prefix';
    }

    public static function defaultLocalePrefix(): bool
    {
        return (bool) (self::section('url')['default_locale_prefix'] ?? false);
    }

    /** @return list<string> */
    public static function ignoredPrefixes(): array
    {
        return self::stringList(self::section('url')['ignore_prefixes'] ?? []);
    }

    public static function hreflangEnabled(): bool
    {
        return (bool) (self::section('hreflang')['enabled'] ?? false);
    }

    public static function xDefaultEnabled(): bool
    {
        return (bool) (self::section('hreflang')['x_default'] ?? true);
    }

    /**
     * Подменить конфигурацию (тесты); null — снова читать файл.
     *
     * @param array<string, mixed>|null $config
     */
    public static function useConfig(?array $config): void
    {
        self::$config = $config;
    }

    public static function clear(): void
    {
        self::$config = null;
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
