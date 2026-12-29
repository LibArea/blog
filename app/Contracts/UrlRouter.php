<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Генератор адресов по имени маршрута без привязки к фреймворку.
 *
 * Хелперы route(), content_route(), plugin_route() и Twig-шаблоны зависят от этого
 * контракта, а не от Hleb\Static\Router. Реализация по умолчанию —
 * App\Models\HlebUrlRouterAdapter.
 */
interface UrlRouter
{
    /**
     * Адрес по имени маршрута.
     *
     * @param array<string, scalar> $params
     * @param string $method HTTP-метод маршрута (get, post, ...)
     */
    public function route(string $name, array $params = [], string $method = 'get'): string;

    /** Прогреть кэш маршрутов перед работой вне HTTP-запроса. */
    public function warmCache(): void;
}
