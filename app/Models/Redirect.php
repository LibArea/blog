<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Redirect as RedirectContract;

/**
 * Статический фасад над App\Models\HlebRedirectAdapter (Redirect).
 *
 * Держит HTTP-редирект за интерфейсом. Юнит-тесты подставляют mock вызовом
 * Redirect::setAdapter($mock). Переходный слой: при появлении DI-контейнера
 * фасад можно снять.
 */
final class Redirect
{
    private static ?RedirectContract $adapter = null;

    /** Точка подмены для тестов; null сбрасывает к продакшен-адаптеру. */
    public static function setAdapter(?RedirectContract $adapter): void
    {
        self::$adapter = $adapter;
    }

    /** Возвращает адаптер (ленивая инициализация). */
    public static function adapter(): RedirectContract
    {
        return self::$adapter ??= new HlebRedirectAdapter();
    }

    public static function to(string $url): void
    {
        self::adapter()->to($url);
    }
}
