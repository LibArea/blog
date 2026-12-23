<?php

declare(strict_types=1);

namespace App\Services\Http;

/**
 * Ранняя проверка размера тела запроса.
 *
 * Если Content-Length больше post_max_size, PHP ещё до старта скрипта
 * отбрасывает $_POST и $_FILES и пишет предупреждение в вывод. Проверка
 * вызывается в точке входа до фреймворка и отвечает понятным 413.
 */
final class PayloadLimit
{
    /** Размер тела запроса в байтах из CONTENT_LENGTH или null, если нет/не число. */
    public static function contentLength(mixed $raw): ?int
    {
        if (!is_scalar($raw)) {
            return null;
        }

        $value = trim((string) $raw);

        return $value !== '' && ctype_digit($value) ? (int) $value : null;
    }

    /** Превышен ли post_max_size из php.ini. */
    public static function exceedsPostMaxSize(int $contentLength): bool
    {
        $limit = self::iniBytes((string) ini_get('post_max_size'));

        return $limit > 0 && $contentLength > $limit;
    }

    /** Значение php.ini вида "8M", "512K", "1G" в байтах; 0 — без ограничения. */
    public static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '') {
            return 0;
        }

        $unit = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1024 * 1024 * 1024,
            'm' => $number * 1024 * 1024,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /** Понятный ответ 413 до старта фреймворка и выход. */
    public static function respondTooLarge(bool $json = false): never
    {
        if (!headers_sent()) {
            http_response_code(413);
            header('Content-Type: ' . ($json ? 'application/json; charset=utf-8' : 'text/html; charset=utf-8'));
            header('Cache-Control: no-store');
        }

        if ($json) {
            echo (string) json_encode(
                ['ok' => false, 'error' => 'too_large', 'message' => 'Файл слишком большой.'],
                JSON_UNESCAPED_UNICODE
            );
        } else {
            echo '<!DOCTYPE html><html lang="ru"><head><meta charset="utf-8">'
                . '<meta name="viewport" content="width=device-width, initial-scale=1">'
                . '<title>Файл слишком большой</title></head>'
                . '<body style="font-family:sans-serif;max-width:34rem;margin:12vh auto;padding:0 20px;">'
                . '<h1 style="font-size:1.4rem;">Файл слишком большой</h1>'
                . '<p>Размер запроса превышает допустимый на сервере. Уменьшите файл и попробуйте снова.</p>'
                . '<p><a href="/">Вернуться на сайт</a></p>'
                . '</body></html>';
        }

        exit;
    }
}
