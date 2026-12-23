<?php

declare(strict_types=1);

namespace App\Services\Content;

use App\Services\Hooks\HookManager;

/**
 * Шорткоды в тексте записи: `[name]` и `[name key=value key2="два слова"]`.
 *
 * Плагин регистрирует фильтр `shortcode.{name}` и возвращает HTML. Раскрываются
 * только имена, для которых фильтр действительно есть: квадратные скобки в коде
 * статьи (`[0]`, `[code]`) остаются как были, если обработчика нет.
 *
 * Обработчик отвечает за безопасность возвращённого HTML — текст приходит уже
 * после EditorJsRenderer, повторной очистки здесь нет.
 */
final class Shortcodes
{
    /** Сколько шорткодов раскрываем за один вызов. Дальше текст остаётся как есть. */
    public const LIMIT = 100;

    /** Допустимое имя: латиница, цифры, дефис, подчёркивание. */
    private const NAME = '[a-z0-9][a-z0-9_-]{0,39}';

    /**
     * Аргумент: key=value, key="value", key='value'.
     *
     * В HTML из редактора кавычки экранированы (`&quot;…&quot;`, `&#039;…&#039;`),
     * поэтому такие значения тоже считаются аргументом.
     */
    private const ATTR = '[a-z0-9_-]+=(?:"[^"]*"|\'[^\']*\'|&quot;[^"]*&quot;|&#0*39;[^"]*&#0*39;|[^\s"\']+)';

    public function __construct(private readonly HookManager $hooks)
    {
    }

    /**
     * Раскрыть шорткоды в готовом HTML.
     *
     * @param array<string, mixed> $context пост, если известен (передаётся обработчику)
     */
    public function expand(string $html, array $context = []): string
    {
        if ($html === '' || !str_contains($html, '[')) {
            return $html;
        }

        $available = [];
        foreach ($this->hooks->filterNames() as $hook) {
            if (str_starts_with($hook, 'shortcode.')) {
                $available[substr($hook, 10)] = true;
            }
        }

        if ($available === []) {
            return $html;
        }

        $pattern = '/\[(' . self::NAME . ')((?:\s+' . self::ATTR . ')*)\s*\]/i';
        $count = 0;

        $result = preg_replace_callback(
            $pattern,
            function (array $match) use ($available, $context, &$count): string {
                $name = strtolower($match[1]);

                if ($count >= self::LIMIT || !isset($available[$name])) {
                    return $match[0];
                }

                $count++;

                $value = $this->hooks->applyFilters(
                    'shortcode.' . $name,
                    null,
                    $this->attributes($match[2]),
                    $context
                );

                // null — обработчик не взялся за работу, текст оставляем видимым.
                return $value === null ? $match[0] : (string) $value;
            },
            $html
        );

        return $result ?? $html;
    }

    /**
     * Разобрать строку аргументов в ассоциативный массив.
     *
     * Значения в кавычках сохраняются как есть, без кавычек.
     *
     * @return array<string, string>
     */
    public function attributes(string $raw): array
    {
        // В HTML из редактора кавычки экранированы: label=&quot;два слова&quot;.
        $raw = trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($raw === '') {
            return [];
        }

        preg_match_all(
            '/([a-z0-9_-]+)=(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))/i',
            $raw,
            $matches,
            PREG_SET_ORDER
        );

        $attributes = [];
        foreach ($matches as $match) {
            $value = '';
            for ($i = 2; $i <= 4; $i++) {
                if (isset($match[$i]) && $match[$i] !== '') {
                    $value = $match[$i];
                    break;
                }
            }

            $attributes[strtolower($match[1])] = $value;
        }

        return $attributes;
    }
}
