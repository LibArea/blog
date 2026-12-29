<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\UrlRouter as UrlRouterContract;
use Hleb\Static\Router as HlebRouter;

/**
 * Адаптер Hleb2 → App\Contracts\UrlRouter.
 *
 * Оборачивает Hleb\Static\Router::url(): третий аргумент true — вернуть путь
 * с ведущим «/», метод маршрута регистронезависим.
 */
final class HlebUrlRouterAdapter implements UrlRouterContract
{
    public function route(string $name, array $params = [], string $method = 'get'): string
    {
        return HlebRouter::url($name, $params, true, strtolower($method));
    }

    public function warmCache(): void
    {
        if (class_exists(\Hleb\Constructor\Actions\UpdateRouteCacheAction::class)) {
            (new \Hleb\Constructor\Actions\UpdateRouteCacheAction())->run();
        }
    }
}
