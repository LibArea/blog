<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Session as SessionContract;

/**
 * Адаптер контракта Session к переходному фасаду App\Models\Session.
 *
 * Нужен на время миграции: тесты продолжают подменять Session::setAdapter(),
 * а прикладной код получает контракт из контейнера.
 */
final class RuntimeSessionAdapter implements SessionContract
{
    public function get(string $key, mixed $default = null): mixed
    {
        return \App\Models\Session::adapter()->get($key, $default);
    }

    public function set(string $key, mixed $value): void
    {
        \App\Models\Session::adapter()->set($key, $value);
    }

    public function getFlash(string $key, mixed $default = null): mixed
    {
        return \App\Models\Session::adapter()->getFlash($key, $default);
    }

    public function setFlash(string $key, mixed $value): void
    {
        \App\Models\Session::adapter()->setFlash($key, $value);
    }

    public function clear(): void
    {
        \App\Models\Session::adapter()->clear();
    }
}
