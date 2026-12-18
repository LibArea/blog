<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\RuntimeConfig as RuntimeConfigContract;

/**
 * Статический фасад над App\Models\HlebConfigAdapter (RuntimeConfig).
 *
 * Держит конфиг-параметры фреймворка за интерфейсом. Юнит-тесты подставляют
 * конфиг-мок вызовом RuntimeConfig::setAdapter($mock). Переходный слой: при
 * появлении DI-контейнера фасад можно снять.
 */
final class RuntimeConfig
{
    private static ?RuntimeConfigContract $adapter = null;

    /** Точка подмены для тестов; null сбрасывает к продакшен-адаптеру. */
    public static function setAdapter(?RuntimeConfigContract $adapter): void
    {
        self::$adapter = $adapter;
    }

    /** Возвращает адаптер (ленивая инициализация). */
    public static function adapter(): RuntimeConfigContract
    {
        return self::$adapter ??= new HlebConfigAdapter();
    }

    public static function param(string $name, string $key): mixed
    {
        return self::adapter()->param($name, $key);
    }

    public static function main(string $key): mixed
    {
        return self::adapter()->main($key);
    }
}
