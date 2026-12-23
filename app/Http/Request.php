<?php

declare(strict_types=1);

namespace App\Http;

use App\Contracts\Request as RequestContract;

/**
 * Доменный HTTP-запрос как чистые данные.
 *
 * Не зависит от фреймворка: наполняется из массива (форма, тест, CLI-вызов).
 * post()/get()/param() возвращают RequestField с безопасным приведением типа.
 * В проде контроллер оборачивает Hleb-запрос в App\Models\HlebRequestAdapter,
 * в тестах — создаёт new Request($post, $get, ...).
 */
final class Request implements RequestContract
{
    /**
     * @param array<string, mixed>  $post    поля формы
     * @param array<string, mixed>  $get     query-параметры
     * @param array<string, mixed>  $params  параметры динамического маршрута
     * @param array<string, string> $headers заголовки запроса
     * @param array<string, mixed>  $server  значения $_SERVER
     * @param array<string, mixed>  $files   загруженные файлы
     */
    public function __construct(
        private readonly array $post = [],
        private readonly array $get = [],
        private readonly array $params = [],
        private readonly string $method = 'GET',
        private readonly string $path = '/',
        private readonly array $headers = [],
        private readonly array $server = [],
        private readonly array $files = [],
        private readonly bool $ajax = false,
        private readonly bool $json = false,
    ) {
    }

    public function post(string $name): RequestField
    {
        return new RequestField($this->post[$name] ?? null);
    }

    public function get(string $name): ?RequestField
    {
        return array_key_exists($name, $this->get) ? new RequestField($this->get[$name]) : null;
    }

    public function allPost(bool $cleared = true): array
    {
        return $this->post;
    }

    public function param(string $name): RequestField
    {
        return new RequestField($this->params[$name] ?? null);
    }

    public function getMethod(): string
    {
        return strtoupper($this->method);
    }

    public function isMethod(string $name): bool
    {
        return strtoupper($name) === $this->getMethod();
    }

    public function getUri(): RequestUri
    {
        return new RequestUri($this->path);
    }

    public function getHeaderLine(string $name): string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return (string) $value;
            }
        }

        return '';
    }

    public function server(string $name): mixed
    {
        return $this->server[$name] ?? null;
    }

    public function isAjax(): bool
    {
        return $this->ajax;
    }

    public function acceptsJson(): bool
    {
        return $this->json;
    }

    /** @return array<mixed>|object|null */
    public function getFiles(string|int|null $name = null): null|array|object
    {
        if ($name === null) {
            return $this->files;
        }

        return $this->files[$name] ?? null;
    }
}
