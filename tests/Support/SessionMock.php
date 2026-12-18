<?php

declare(strict_types=1);

use App\Contracts\Session as SessionContract;

/**
 * In-memory заглушка сессии для юнит-тестов.
 *
 * Сервисы ходят через фасад App\Models\Session; тест подставляет этот адаптер
 * вызовом Session::setAdapter($mock). Хранит в памяти ключи и flash; set(key, null)
 * удаляет ключ — поведение совпадает с Hleb.
 */
final class SessionMock implements SessionContract
{
    /** @var array<string, mixed> */
    private array $data = [];

    /** @var array<string, mixed> */
    private array $flash = [];

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }

    public function set(string $key, mixed $value): void
    {
        if ($value === null) {
            unset($this->data[$key]);
        } else {
            $this->data[$key] = $value;
        }
    }

    public function getFlash(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->flash) ? $this->flash[$key] : $default;
    }

    public function setFlash(string $key, mixed $value): void
    {
        $this->flash[$key] = $value;
    }

    public function clear(): void
    {
        $this->data = [];
        $this->flash = [];
    }

    /** Все ключи текущей сессии (для assert). */
    public function dump(): array
    {
        return $this->data;
    }
}
