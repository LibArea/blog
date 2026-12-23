<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Http\RequestField;
use App\Http\RequestUri;

/**
 * HTTP-запрос без привязки к фреймворку.
 *
 * Бизнес-логика (сервисы, валидаторы) читает параметры, заголовки и файлы
 * через этот контракт, не зная, что запрос пришёл из Hleb. Доменный DTO
 * (App\Http\Request) и адаптер (App\Models\HlebRequestAdapter) реализуют
 * интерфейс; адаптер — тонкая обёртка над Hleb-запросом без замены его логики.
 */
interface Request
{
    /** POST-поле с безопасным приведением типа. */
    public function post(string $name): RequestField;

    /** GET-параметр или null, если его нет. */
    public function get(string $name): ?RequestField;

    /**
     * Все POST-поля.
     *
     * @return array<string, mixed>
     */
    public function allPost(bool $cleared = true): array;

    /** Параметр динамического маршрута (например, {slug}). */
    public function param(string $name): RequestField;

    /** HTTP-метод запроса: GET, POST и т. д. */
    public function getMethod(): string;

    /** Совпадает ли метод запроса с указанным (без учёта регистра). */
    public function isMethod(string $name): bool;

    /** Путь запроса (обёртка над URI фреймворка). */
    public function getUri(): RequestUri;

    /** Значение заголовка строкой или пустая строка. */
    public function getHeaderLine(string $name): string;

    /** Значение из $_SERVER (например, REMOTE_ADDR). */
    public function server(string $name): mixed;

    /** Запрос отправлен как AJAX. */
    public function isAjax(): bool;

    /** Клиент ожидает JSON-ответ. */
    public function acceptsJson(): bool;

    /**
     * Загруженный файл (или все файлы, если имя не указано) как есть.
     *
     * @return array<mixed>|object|null
     */
    public function getFiles(string|int|null $name = null): null|array|object;
}
