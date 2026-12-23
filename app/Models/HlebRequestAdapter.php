<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Request as RequestContract;
use App\Http\RequestField;
use App\Http\RequestUri;
use Hleb\Reference\RequestInterface as HlebRequest;

/**
 * Адаптер Hleb2 → App\Contracts\Request.
 *
 * Тонкая обёртка над Hleb-запросом: ничего не заменяет и не переписывает,
 * только делегирует методы и оборачивает значения в App\Http\RequestField
 * (value/asString/asPositiveInt), чтобы бизнес-логика не знала о Hleb.
 * Используется в контроллерах: там, где создаётся сервис или валидатор,
 * Hleb-request оборачивается этим адаптером.
 */
final class HlebRequestAdapter implements RequestContract
{
    public function __construct(private readonly HlebRequest $request)
    {
    }

    public function post(string $name): RequestField
    {
        return new RequestField($this->request->post($name)->value());
    }

    public function get(string $name): ?RequestField
    {
        $value = $this->request->get($name);

        return $value === null ? null : new RequestField($value->value());
    }

    public function allPost(bool $cleared = true): array
    {
        return $this->request->allPost($cleared);
    }

    public function param(string $name): RequestField
    {
        return new RequestField($this->request->param($name)->value());
    }

    public function getMethod(): string
    {
        return $this->request->getMethod();
    }

    public function isMethod(string $name): bool
    {
        return $this->request->isMethod($name);
    }

    public function getUri(): RequestUri
    {
        return new RequestUri($this->request->getUri()->getPath());
    }

    public function getHeaderLine(string $name): string
    {
        return $this->request->getHeaderLine($name);
    }

    public function server(string $name): mixed
    {
        return $this->request->server($name);
    }

    public function isAjax(): bool
    {
        return $this->request->isAjax();
    }

    public function acceptsJson(): bool
    {
        return $this->request->acceptsJson();
    }

    /** @return array<mixed>|object|null */
    public function getFiles(string|int|null $name = null): null|array|object
    {
        return $this->request->getFiles($name);
    }
}
