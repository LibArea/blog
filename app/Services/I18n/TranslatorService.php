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
            self::$messages = is_file($file) ? (array) require $file : [];
        }

        return self::$messages;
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
