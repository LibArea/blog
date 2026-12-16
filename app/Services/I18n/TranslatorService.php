<?php

declare(strict_types=1);

namespace App\Services\I18n;

use Hleb\Static\Cookies;
use Hleb\Static\Request;

/**
 * Сервис переводов многоязычного интерфейса.
 *
 * Источник переводов — PHP-массивы в app/Lang/{locale}.php.
 * Поддерживает ключи, подстановку {placeholder} и плюральные формы.
 *
 * Функции поверх этого сервиса доступны в шаблонах Twig:
 *   {{ t('nav.home') }}
 *   {{ t('post.count', {count: n}) }}
 *   {{ n('post.items', n) }}          // плюрализация
 *
 * Выбор языка: cookie `lang` → Accept-Language → дефолт (ru).
 */
final class TranslatorService
{
    /** Допустимые локали. Порядок = приоритет фолбэка. */
    public const SUPPORTED = ['ru', 'en'];

    public const DEFAULT = 'ru';

    /** Имя cookie выбора языка. */
    public const COOKIE = 'lang';

    private static ?string $current = null;

    /** @var array<string, mixed>|null */
    private static ?array $messages = null;

    private static ?self $singleton = null;

    public function __construct()
    {
    }

    /**
     * Единый экземпляр сервиса (для кода вне Twig, например контроллеров).
     */
    public static function instance(): self
    {
        return self::$singleton ??= new self();
    }

    /**
     * Текущий язык (инициализируется по cookie/браузеру при первом вызове).
     */
    public function locale(): string
    {
        if (self::$current === null) {
            self::$current = $this->detectLocale();
        }

        return self::$current;
    }

    /**
     * Переключает язык (например, по выбору пользователя).
     */
    public function setLocale(string $locale): void
    {
        self::$current = in_array($locale, self::SUPPORTED, true) ? $locale : $this->defaultLocale();
        self::$messages = null;
    }

    /**
     * Перевод по ключу с подстановкой переменных.
     *
     * Если значение ключа — плюральная форма (содержит «|») и передан `params['count']`,
     * форма выбирается по правилам текущей локали (как в n()).
     *
     * @param array<string, scalar> $params
     */
    public function t(string $key, array $params = []): string
    {
        $text = $this->messages()[$key] ?? $key;

        if (is_string($text) && str_contains($text, '|') && array_key_exists('count', $params)) {
            $text = $this->pickPlural($text, (int) $params['count']);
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
     * либо в виде массива форм. Число выбирается по правилам текущей локали.
     *
     * @param array<string, scalar> $params
     */
    public function n(string $key, int $count, array $params = []): string
    {
        $raw = $this->messages()[$key] ?? null;
        $forms = $this->explodePlural($raw) ?? [$key];
        $index = $this->pluralIndex($count);

        $text = $forms[$index] ?? $forms[count($forms) - 1] ?? $key;
        $params = array_merge(['count' => $count], $params);

        return $this->format($text, $params);
    }

    // ------------------------------------------------------------------
    // Внутреннее.
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function messages(): array
    {
        if (self::$messages === null) {
            $locale = $this->locale();
            $file = $this->langPath($locale);
            $messages = is_file($file) ? (array) require $file : [];

            // Переводы активных плагинов: plugins/{slug}/lang/{locale}.php,
            // ключи доступны как plugin.{slug}.key.
            $messages = array_merge($messages, $this->pluginMessages($locale));

            // Если в текущей локали ключа плагина нет — берём из языка по умолчанию.
            if ($locale !== self::DEFAULT) {
                foreach ($this->pluginMessages(self::DEFAULT) as $key => $value) {
                    if (!array_key_exists($key, $messages)) {
                        $messages[$key] = $value;
                    }
                }
            }

            self::$messages = $messages;
        }

        return self::$messages;
    }

    /**
     * Переводы включённых плагинов для локали.
     *
     * Файл плагина возвращает плоский массив «ключ => строка»; префикс
     * plugin.{slug}. добавляется здесь. Битый или отсутствующий файл
     * игнорируется и не роняет сайт.
     *
     * @return array<string, mixed>
     */
    private function pluginMessages(string $locale): array
    {
        $pluginsDir = dirname(__DIR__, 3) . '/plugins';
        if (!is_dir($pluginsDir)) {
            return [];
        }

        $messages = [];
        foreach ($this->enabledPluginSlugs() as $slug) {
            if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $slug)) {
                continue;
            }

            $file = $pluginsDir . '/' . $slug . '/lang/' . $locale . '.php';
            if (!is_file($file)) {
                continue;
            }

            try {
                $data = require $file;
            } catch (\Throwable) {
                continue;
            }

            if (!is_array($data)) {
                continue;
            }

            foreach ($data as $key => $value) {
                if (!is_string($key) || $key === '') {
                    continue;
                }
                $messages['plugin.' . $slug . '.' . ltrim($key, '.')] = $value;
            }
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
    public function pluginText(string $slug, string $key, array $params = []): string
    {
        $key = trim($key);
        if ($key === '') {
            return '';
        }

        $full = str_starts_with($key, 'plugin.') ? $key : 'plugin.' . $slug . '.' . ltrim($key, '.');
        $text = $this->messages()[$full] ?? null;

        if (!is_string($text)) {
            $text = $this->readPluginMessages($slug, $this->locale())[$full] ?? null;
        }
        if (!is_string($text) && $this->locale() !== self::DEFAULT) {
            $text = $this->readPluginMessages($slug, self::DEFAULT)[$full] ?? null;
        }
        if (!is_string($text)) {
            return $key;
        }

        if (str_contains($text, '|') && array_key_exists('count', $params)) {
            $text = $this->pickPlural($text, (int) $params['count']);
        }
        if ($params !== []) {
            $text = $this->format($text, $params);
        }

        return $text;
    }

    /**
     * @return array<string, mixed>
     */
    private function readPluginMessages(string $slug, string $locale): array
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $slug)) {
            return [];
        }

        $file = dirname(__DIR__, 3) . '/plugins/' . $slug . '/lang/' . $locale . '.php';
        if (!is_file($file)) {
            return [];
        }

        try {
            $data = require $file;
        } catch (\Throwable) {
            return [];
        }

        if (!is_array($data)) {
            return [];
        }

        $messages = [];
        foreach ($data as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }
            $messages['plugin.' . $slug . '.' . ltrim($key, '.')] = $value;
        }

        return $messages;
    }

    /** @return list<string> */
    private function enabledPluginSlugs(): array
    {
        try {
            $raw = \App\Models\Settings::get('plugins.enabled', '');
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
    private function pickPlural(string $raw, int $count): string
    {
        $forms = $this->explodePlural($raw) ?? [$raw];
        $index = $this->pluralIndex($count);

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

    private function pluralIndex(int $count): int
    {
        // Русские правила: 1 → 0; 2–4 → 1; 5–20 → 2; склоняются последние 1–2 цифры.
        if ($this->locale() === 'ru') {
            $n100 = $count % 100;
            $n10 = $count % 10;
            if ($n10 === 1 && $n100 !== 11) {
                return 0;
            }
            if ($n10 >= 2 && $n10 <= 4 && ($n100 < 12 || $n100 > 14)) {
                return 1;
            }

            return 2;
        }

        // English и прочие: 1 → 0, остальное → 1.
        return $count === 1 ? 0 : 1;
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

    private function detectLocale(): string
    {
        // Вне HTTP-запроса (консоль, cron) ни cookie, ни заголовков нет:
        // обращение к Request упало бы, поэтому язык берём по умолчанию.
        try {
            // Сначала сырое значение: фреймворковая обёртка может не отдать cookie,
            // выставленную обычным Set-Cookie (переключатель языка).
            $raw = (string) ($_COOKIE[self::COOKIE] ?? '');
            if (in_array($raw, self::SUPPORTED, true)) {
                return $raw;
            }

            $cookie = Cookies::get(self::COOKIE)->asString();
            if ($cookie !== null && $cookie !== '' && in_array($cookie, self::SUPPORTED, true)) {
                return $cookie;
            }

            $accept = Request::getSingleHeader('Accept-Language')->asString();
            if ($accept !== null && $accept !== '') {
                foreach (explode(',', $accept) as $part) {
                    $base = strtolower(trim(explode(';', $part)[0]));
                    if ($base !== '' && in_array($base, self::SUPPORTED, true)) {
                        return $base;
                    }
                }
            }
        } catch (\Throwable) {
            // Нет HTTP-контекста — работаем с языком по умолчанию.
        }

        return $this->defaultLocale();
    }

    /**
     * Язык по умолчанию: настройка сайта site.default_lang,
     * при недоступности или невалидном значении — ru.
     */
    private function defaultLocale(): string
    {
        try {
            $default = \App\Models\Settings::value('site.default_lang');
        } catch (\Throwable) {
            $default = '';
        }

        return in_array($default, self::SUPPORTED, true) ? $default : self::DEFAULT;
    }

    private function langPath(string $locale): string
    {
        return dirname(__DIR__, 3) . '/app/Lang/' . $locale . '.php';
    }
}
