<?php

declare(strict_types=1);

namespace App\Http;

use App\Contracts\Request as RequestContract;

/**
 * Доменный HTTP-запрос как чистые данные.
 *
 * Не зависит от фреймворка: наполняется из массива (форма, тест, CLI-вызов).
 * read().post($name) возвращает RequestField с безопасным приведением типа.
 * В проде контроллер оборачивает Hleb-запрос в App\Models\HlebRequestAdapter,
 * в тестах — создаёт new Request($post, $get).
 */
final class Request implements RequestContract
{
    /**
     * @param array<string, mixed> $post поля формы
     * @param array<string, mixed> $get  query-параметры
     */
    public function __construct(
        private readonly array $post = [],
        private readonly array $get = [],
    ) {
    }

    public function post(string $name): RequestField
    {
        return new RequestField($this->post[$name] ?? null);
    }

    public function get(string $name, mixed $default = null): mixed
    {
        return $this->get[$name] ?? $default;
    }
}
