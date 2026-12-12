<?php

declare(strict_types=1);

namespace App\Services\Content;

/**
 * Разметка внутри абзаца: белый список тегов и обрезка анонса.
 *
 * EditorJS хранит выделения прямо в тексте блока (`<b>`, `<i>`, `<a>`),
 * и в ленте их можно показывать — но только из белого списка и только
 * с закрытыми тегами на границе обрезки. Всё остальное вырезается:
 * атрибуты (включая обработчики событий), `<script>`, любые ссылки.
 */
final class InlineHtml
{
    /** Что разрешено показывать в анонсе. */
    private const ALLOWED = ['b', 'strong', 'i', 'em', 'u', 's', 'code', 'br'];

    /**
     * Оставить только безопасную разметку и текст, выровнять парные теги.
     */
    public static function sanitize(string $html): string
    {
        $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $parts = preg_split('/(<[^>]*>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        if ($parts === false) {
            return self::escape($html);
        }

        $out = '';
        $open = [];

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            if ($part[0] !== '<') {
                // Текст блока: сущности уже раскодированы, экранируем заново.
                $out .= self::escape($part);

                continue;
            }

            $name = self::tagName($part);

            if ($name === null) {
                // Не тег, а символ «<» в тексте («a < b»).
                $out .= self::escape($part);

                continue;
            }

            if (!in_array($name, self::ALLOWED, true)) {
                // Тег выброшен целиком, его текст останется и будет экранирован.
                continue;
            }

            $closing = str_starts_with($part, '</');

            if ($name === 'br') {
                if (!$closing) {
                    $out .= '<br>';
                }

                continue;
            }

            if ($closing) {
                if (!in_array($name, $open, true)) {
                    continue;
                }

                while (($last = array_pop($open)) !== null) {
                    $out .= '</' . $last . '>';

                    if ($last === $name) {
                        break;
                    }
                }

                continue;
            }

            $out .= '<' . $name . '>';
            $open[] = $name;
        }

        while ($open !== []) {
            $out .= '</' . array_pop($open) . '>';
        }

        return $out;
    }

    /**
     * Анонс: безопасная разметка, обрезка по видимому тексту (~$limit знаков)
     * по границе слова, с закрытием открытых тегов и многоточием.
     */
    public static function excerpt(string $html, int $limit = 170): string
    {
        $safe = trim(self::sanitize($html));
        $plain = trim(html_entity_decode(strip_tags($safe), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if ($limit <= 0 || mb_strlen($plain) <= $limit) {
            return $safe;
        }

        $cut = mb_substr($plain, 0, $limit);
        $space = mb_strrpos($cut, ' ');

        if ($space !== false && $space > 0) {
            $cut = mb_substr($cut, 0, $space);
        }

        return self::cut($safe, mb_strlen(rtrim($cut))) . '…';
    }

    /**
     * Обрезать готовый HTML по количеству видимых символов, закрыв открытые теги.
     */
    private static function cut(string $html, int $budget): string
    {
        $parts = preg_split('/(<[^>]*>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        if ($parts === false) {
            return '';
        }

        $out = '';
        $open = [];
        $left = $budget;

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            if ($part[0] === '<') {
                $name = self::tagName($part);

                if ($name === null) {
                    continue;
                }

                if ($name === 'br') {
                    $out .= '<br>';

                    continue;
                }

                if (str_starts_with($part, '</')) {
                    if ($open !== [] && end($open) === $name) {
                        array_pop($open);
                        $out .= '</' . $name . '>';
                    }

                    continue;
                }

                $out .= '<' . $name . '>';
                $open[] = $name;

                continue;
            }

            $text = html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $length = mb_strlen($text);

            if ($length <= $left) {
                $out .= $part;
                $left -= $length;

                if ($left <= 0) {
                    break;
                }

                continue;
            }

            $out .= self::escape(mb_substr($text, 0, $left));
            break;
        }

        while ($open !== []) {
            $out .= '</' . array_pop($open) . '>';
        }

        return $out;
    }

    private static function tagName(string $tag): ?string
    {
        if (!preg_match('/^<\s*\/?\s*([a-zA-Z][a-zA-Z0-9]*)/', $tag, $m)) {
            return null;
        }

        return strtolower($m[1]);
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
