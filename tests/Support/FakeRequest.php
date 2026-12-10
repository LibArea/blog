<?php

declare(strict_types=1);

use Hleb\HttpMethods\External\RequestUri;
use Hleb\HttpMethods\Specifier\DataType;
use Hleb\Reference\RequestInterface;

/**
 * Запрос-заглушка для юнит-тестов: отдаёт заданный POST и пустые остальные данные.
 */
final class FakeRequest implements RequestInterface
{
    /** @param array<string, mixed> $post */
    public function __construct(private array $post = [])
    {
    }

    public function getMethod(): string
    {
        return 'POST';
    }

    public function isMethod(string $name): bool
    {
        return strtoupper($name) === 'POST';
    }

    public function get(string|int $name): ?DataType
    {
        return null;
    }

    public function allGet(bool $cleared = true): array
    {
        return [];
    }

    public function post(string|int $name): DataType
    {
        return new DataType($this->post[$name] ?? null);
    }

    public function allPost(bool $cleared = true): array
    {
        return $this->post;
    }

    public function param(string $name): DataType
    {
        return new DataType(null);
    }

    public function data(): array
    {
        return $this->post;
    }

    public function input(): array
    {
        return $this->post;
    }

    public function rawData(): array
    {
        return $this->post;
    }

    public function getParsedBody(): array
    {
        return $this->post;
    }

    public function getUri(): RequestUri
    {
        throw new LogicException('Не используется в юнит-тестах');
    }

    public function getRawBody(): string
    {
        return '';
    }

    public function isAjax(): bool
    {
        return false;
    }

    public function isPjax(): bool
    {
        return false;
    }

    public function acceptsJson(): bool
    {
        return false;
    }

    public function getContentTypeFormat(): ?string
    {
        return null;
    }

    public function isSoap(): bool
    {
        return false;
    }

    public function getFiles(string|int|null $name = null): object|array|null
    {
        return null;
    }

    public function isHttpSecure(): bool
    {
        return false;
    }

    public function getHost(): string
    {
        return 'localhost';
    }

    public function getHostName(): string
    {
        return 'localhost';
    }

    public function getAddress(): string
    {
        return '127.0.0.1';
    }

    public function getProtocolVersion(): string
    {
        return '1.1';
    }

    public function getHttpScheme(): string
    {
        return 'http';
    }

    public function getSchemeAndHost(): string
    {
        return 'http://localhost';
    }

    public function getHeaders(): array
    {
        return [];
    }

    public function hasHeader($name): bool
    {
        return false;
    }

    public function getHeader($name): array
    {
        return [];
    }

    public function getSingleHeader($name): DataType
    {
        return new DataType(null);
    }

    public function getHeaderLine($name): string
    {
        return '';
    }

    public function server($name): mixed
    {
        return null;
    }

    public function isCurrent(string $uri): bool
    {
        return false;
    }

    public function getStreamBody(): ?object
    {
        return null;
    }
}
