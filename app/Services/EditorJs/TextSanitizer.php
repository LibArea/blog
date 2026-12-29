<?php

declare(strict_types=1);

namespace App\Services\EditorJs;

/**
 * Нормализация текста и адресов в контенте EditorJS перед сохранением.
 */
final class TextSanitizer
{
    /** Очистить текст: убрать управляющие символы, обрезать длину. */
    public static function text(string $value, int $limit): string
    {
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';
        $value = str_replace("\r\n", "\n", $value);

        $nbsp = "\u{00A0}";
        $value = preg_replace('/&nbsp;|&#0*160;|&#x0*a0;/iu', $nbsp, $value) ?? '';
        $value = trim($value, " \t\n\r\0\x0B");
        $value = preg_replace('/^\x{00A0}+|\x{00A0}+$/u', '', $value) ?? '';

        return mb_substr($value, 0, $limit);
    }

    /**
     * Текст блока кода: сохранить отступы, пробелы и буквальные сущности.
     *
     * Убираются только управляющие символы, недопустимые в исходнике;
     * переводы строк приводятся к \n, как в textarea/редакторе.
     */
    public static function code(string $value, int $limit): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';

        return mb_substr($value, 0, $limit);
    }

    /** Разрешены только http(s) и относительные адреса. */
    public static function url(string $value): string
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 2048) {
            return '';
        }

        $value = htmlspecialchars_decode($value, ENT_QUOTES);

        // Управляющие символы (включая перевод строки и табуляцию) браузер
        // вырезает из URL: «/\t/host» превращается в «//host».
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return '';
        }

        // Протокол-относительные адреса (//host/path) и обход через обратный
        // слэш (/\host) ведут на чужой домен: разрешаем только пути от одного /.
        if (preg_match('#^/[/\\\\]#', $value) === 1) {
            return '';
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $value) && !preg_match('#^https?://#i', $value)) {
            return '';
        }

        if (!preg_match('#^(/|\.\.?/|https?://)#i', $value)) {
            return '';
        }

        return $value;
    }
}
