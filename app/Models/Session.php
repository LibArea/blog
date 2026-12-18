<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Session as SessionContract;

/**
 * Статический фасад над App\Models\HlebSessionAdapter (Session).
 *
 * Сохраняет прежний API Session::get()/set()/getFlash()/setFlash(), на который
 * опираются сервисы и контроллеры. Внутри — ленивый адаптер, реализующий
 * App\Contracts\Session. Юнит-тесты подставляют SessionMock вызовом
 * Session::setAdapter($mock).
 *
 * Переходный слой: при появлении DI-контейнера фасад можно снять.
 */
final class Session
{
    private static ?SessionContract $adapter = null;

    /** Точка подмены для тестов; null сбрасывает к продакшен-адаптеру. */
    public static function setAdapter(?SessionContract $adapter): void
    {
        self::$adapter = $adapter;
    }

    /** Возвращает адаптер (ленивая инициализация). */
    public static function adapter(): SessionContract
    {
        return self::$adapter ??= new HlebSessionAdapter();
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::adapter()->get($key, $default);
    }

    public static function set(string $key, mixed $value): void
    {
        self::adapter()->set($key, $value);
    }

    public static function getFlash(string $key, mixed $default = null): mixed
    {
        return self::adapter()->getFlash($key, $default);
    }

    public static function setFlash(string $key, mixed $value): void
    {
        self::adapter()->setFlash($key, $value);
    }

    public static function clear(): void
    {
        self::adapter()->clear();
    }
}
