<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\UrlRouter as UrlRouterContract;

/**
 * Статический фасад над App\Models\HlebUrlRouterAdapter (UrlRouter).
 *
 * Сохраняет прежний API для хелперов и шаблонов; внутри — адаптер, реализующий
 * App\Contracts\UrlRouter. Юнит-тесты подставляют mock вызовом UrlRouter::setAdapter($mock).
 * Переходный слой: при появлении DI-контейнера фасад можно снять.
 */
final class UrlRouter
{
    private static ?UrlRouterContract $adapter = null;

    /** Точка подмены для тестов; null сбрасывает к продакшен-адаптеру. */
    public static function setAdapter(?UrlRouterContract $adapter): void
    {
        self::$adapter = $adapter;
    }

    /** Возвращает адаптер (ленивая инициализация). */
    public static function adapter(): UrlRouterContract
    {
        return self::$adapter ??= new HlebUrlRouterAdapter();
    }

    /**
     * Адрес по имени маршрута.
     *
     * @param array<string, scalar> $params
     */
    public static function route(string $name, array $params = [], string $method = 'get'): string
    {
        return self::adapter()->route($name, $params, $method);
    }
}
