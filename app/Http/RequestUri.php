<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Адрес запроса (путь) без привязки к фреймворку.
 *
 * Обёртка над URI Hleb-запроса: контракту App\Contracts\Request нужен только путь.
 */
final class RequestUri
{
    public function __construct(private readonly string $path = '/')
    {
    }

    public function getPath(): string
    {
        return $this->path;
    }
}
