<?php

declare(strict_types=1);

namespace App\Services\I18n;

use App\Bootstrap\ContainerFactory;
use App\Services\Settings\TypedSettings;

/**
 * Сервис переводов многоязычного интерфейса.
 *
 * Язык определяется LocaleResolver (выбор пользователя → cookie →
 * Accept-Language → язык сайта). Словари хранятся в app/Lang/{locale}.php
 * или в каталогах app/Lang/{locale}/*.php; плагины — в своих lang-файлах.
 *
 * Поддерживает ключи, подстановку {placeholder} и плюральные формы.
 *
 * Функции поверх этого сервиса доступны в шаблонах Twig:
 *   {{ t('nav.home') }}
 *   {{ t('post.count', {count: n}) }}
 *   {{ n('post.items', n) }}          // плюрализация
 */
final class TranslatorService
{
    /**
     * Прежние константы оставлены для совместимости плагинов и тем.
     * Новый код должен использовать supported(), defaultLocale(), cookieName().
     *
     * @var list<string>
     */
    public const SUPPORTED = ['ru', 'en'];

    public const DEFAULT = 'ru';

    /** Имя cookie выбора языка (историческое значение по умолчанию). */
    public const COOKIE = 'lang';

    private static ?string $current = null;

    /** @var array<string, array<string, mixed>> кэш словарей по локали */
    private static array $messages = [];

    private static ?self $singleton = null;

    public function __construct(
        private readonly TypedSettings $settings,
    ) {
    }

    /**
     * Единый экземпляр сервиса (совместимый статический доступ до 1.0).
     */
    public static function instance(): self
    {
        if (self::$singleton === null) {
            $service = ContainerFactory::getSingleton(self::class);
            if (!$service instanceof self) {
                throw new \RuntimeException('TranslatorService is not configured');
            }
            self::$singleton = $service;
        }

        return self::$singleton;
    }

    /** @return list<string> */
    public function supported(): array
    {
        return Locales::supported();
    }

    public function defaultLocale(): string
    {
        return LocaleResolver::defaultLocale();
    }

    public function cookieName(): string
    {
        return Locales::cookieName();
    }

    /**
     * Текущий язык: выбор пользователя, cookie, Accept-Language или язык сайта.
     */
    public function locale(): string
    {
        if (self::$current === null) {
            self::$current = LocaleResolver::resolve(LocaleResolver::currentUserId());
        }

        return self::$current;
    }

    /**
     * Принудительно переключить язык в рамках текущего процесса
     * (тесты, письма, фоновые задачи). Для публичного переключателя
     * используйте LocaleResolver::saveUserPreference() и cookie.
     */
    public function setLocale(string $locale): void
    {
        self::$current = Locales::canonical($locale) ?? $this->defaultLocale();
        self::$messages = [];
    }

    /**
     * Перевод по ключу с подстановкой переменных.
     *
     * Если значение ключа — плюральная форма (содержит «|») и передан `params['count']`,
     * форма выбирается по правилам выбранной локали (как в n()).
     *
     * `$locale` позволяет получить перевод на явном языке (письма, уведомления,
     * рендер перевода), не меняя язык интерфейса текущего запроса.
     *
     * @param array<string, scalar> $params
     */
    public function t(string $key, array $params = [], ?string $locale = null): string
    {
        $resolved = $this->resolveLocale($locale);
        $text = $this->messages($resolved)[$key] ?? $key;

        if (is_string($text) && str_contains($text, '|') && array_key_exists('count', $params)) {
            $text = $this->pickPlural($text, (int) $params['count'], $resolved);
        }

        if ($params !== []) {
            $text = $this->format($text, $params);
        }

        return $text;
    }

    /**
     * Перевод с поддержкой плюральных форм.
     *
     * Формы задаются в словаре через pipe: '1 статья|2-4 статьи|5+ статей',
     * либо в виде массива форм. Число выбирается по правилам выбранной локали.
     *
     * @param array<string, scalar> $params
     */
    public function n(string $key, int $count, array $params = [], ?string $locale = null): string
    {
        $resolved = $this->resolveLocale($locale);
        $raw = $this->messages($resolved)[$key] ?? null;
        $forms = $this->explodePlural($raw) ?? [$key];
        $index = $this->pluralIndex($count, $resolved);

        $text = $forms[$index] ?? $forms[count($forms) - 1] ?? $key;
        $params = array_merge(['count' => $count], $params);

        return $this->format($text, $params);
    }

    // ------------------------------------------------------------------
    // Внутреннее.
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function messages(?string $locale = null): array
    {
        $resolved = $this->resolveLocale($locale);
        if (!isset(self::$messages[$resolved])) {
            $chain = Locales::get($resolved)->fallbackChain();
            $messages = [];

            // Идём от дальнего fallback к основному языку: основной перекрывает.
            foreach (array_reverse($chain) as $item) {
                $messages = array_merge($messages, $this->messagesForLocale($item));
            }

            self::$messages[$resolved] = $messages;
        }

        return self::$messages[$resolved];
    }

    private function resolveLocale(?string $locale): string
    {
        if ($locale === null || trim($locale) === '') {
            return $this->locale();
        }

        return Locales::canonical($locale) ?? $this->defaultLocale();
    }

    /** @return array<string, mixed> */
    private function messagesForLocale(string $locale): array
    {
        $messages = CatalogLoader::loadCore($locale);

        foreach ($this->enabledPluginSlugs() as $slug) {
            $messages = array_merge($messages, CatalogLoader::loadPlugin($slug, $locale));
        }

        return $messages;
    }

    /**
     * Текст плагина по ключу из его lang-файла, даже если плагин выключен
     * (нужно для подписей манифеста в админке).
     *
     * Ключ можно передать полностью (`plugin.{slug}.key`) или коротко (`key`).
     * Если ключ не найден, возвращается исходная строка — её видно в админке.
     *
     * @param array<string, scalar> $params
     */
    public function pluginText(string $slug, string $key, array $params = [], ?string $locale = null): string
    {
        $key = trim($key);
        if ($key === '') {
            return '';
        }

        $resolved = $this->resolveLocale($locale);
        $full = str_starts_with($key, 'plugin.') ? $key : 'plugin.' . $slug . '.' . ltrim($key, '.');
        $text = $this->messages($resolved)[$full] ?? null;

        if (!is_string($text)) {
            foreach (Locales::get($resolved)->fallbackChain() as $fallbackLocale) {
                $candidate = CatalogLoader::loadPlugin($slug, $fallbackLocale)[$full] ?? null;
                if (is_string($candidate)) {
                    $text = $candidate;
                    break;
                }
            }
        }

        if (!is_string($text)) {
            return $key;
        }

        if (str_contains($text, '|') && array_key_exists('count', $params)) {
            $text = $this->pickPlural($text, (int) $params['count'], $resolved);
        }
        if ($params !== []) {
            $text = $this->format($text, $params);
        }

        return $text;
    }

    /** @return list<string> */
    private function enabledPluginSlugs(): array
    {
        try {
            $raw = $this->settings->get('plugins.enabled', '');
        } catch (\Throwable) {
            return [];
        }

        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $list = json_decode($raw, true);

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /**
     * Выбор плюральной формы по числу из строки с «|».
     */
    private function pickPlural(string $raw, int $count, string $locale): string
    {
        $forms = $this->explodePlural($raw) ?? [$raw];
        $index = $this->pluralIndex($count, $locale);

        return $forms[$index] ?? $forms[count($forms) - 1] ?? $raw;
    }

    /**
     * Разбиение значения (строка с «|» или массив) на массив форм.
     *
     * @return list<string>|null
     */
    private function explodePlural(mixed $raw): ?array
    {
        if (is_string($raw) && str_contains($raw, '|')) {
            $forms = array_map('trim', explode('|', $raw));

            return array_values($forms);
        }

        if (is_array($raw)) {
            return array_values(array_filter($raw, 'is_string'));
        }

        return null;
    }

    private function pluralIndex(int $count, ?string $locale = null): int
    {
        return PluralRules::index(Locales::get($this->resolveLocale($locale))->pluralRule(), $count);
    }

    /** @param array<string, scalar> $params */
    private function format(string $text, array $params): string
    {
        if ($params === []) {
            return $text;
        }

        foreach ($params as $k => $v) {
            $text = str_replace('{' . $k . '}', (string) $v, $text);
        }

        return $text;
    }
}
