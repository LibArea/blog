<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Session as SessionContract;
use Hleb\Static\Session as HlebSession;

/**
 * Адаптер Hleb2 → App\Contracts\Session.
 *
 * Реализует интерфейс Session instance-методами, делегируя Hleb\Static\Session.
 * Прикладной код ходит через фасад App\Models\Session (см.), который держит
 * этот адаптер; юнит-тесты подставляют SessionMock.
 */
final class HlebSessionAdapter implements SessionContract
{
    public function get(string $key, mixed $default = null): mixed
    {
        return HlebSession::get($key, $default);
    }

    public function set(string $key, mixed $value): void
    {
        HlebSession::set($key, $value);
    }

    public function getFlash(string $key, mixed $default = null): mixed
    {
        return HlebSession::getFlash($key, $default);
    }

    public function setFlash(string $key, mixed $value): void
    {
        HlebSession::setFlash($key, $value);
    }

    public function clear(): void
    {
        HlebSession::clear();
    }
}
