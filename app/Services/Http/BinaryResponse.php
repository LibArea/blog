<?php

declare(strict_types=1);

namespace App\Services\Http;

/**
 * Отдача файла без участия шаблонизатора.
 *
 * Нужна для картинок, архивов и Markdown: фреймворк в режиме отладки
 * дописывает отладочную панель в тело любого GET-ответа, и бинарный файл
 * после этого ломается. Здесь ответ отправляется и выполнение завершается
 * до того, как панель будет добавлена.
 */
final class BinaryResponse
{
    /**
     * @param array<string, string> $headers дополнительные заголовки
     */
    public static function send(string $content, string $mime, array $headers = []): never
    {
        if (!headers_sent()) {
            header('Content-Type: ' . $mime);
            header('X-Content-Type-Options: nosniff');

            foreach ($headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }

        echo $content;

        exit;
    }
}
