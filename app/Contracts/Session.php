<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Сессионное хранилище.
 *
 * Единственный интерфейс, через который бизнес-логика касается сессии
 * (вход, флеш-сообщения, разблокировки). Hleb-адаптер (App\Models\HlebSessionAdapter)
 * реализует интерфейс; юнит-тесты подставляют SessionMock. Сервисы не знают,
 * кто именно хранит сессию.
 */
interface Session
{
    /**
     * Значение из сессии по ключу или $default.
     */
    public function get(string $key, mixed $default = null): mixed;

    /**
     * Записать значение в сессию. null удаляет ключ.
     */
    public function set(string $key, mixed $value): void;

    /**
     * Прочитать и одноразово удалить флеш-сообщение.
     */
    public function getFlash(string $key, mixed $default = null): mixed;

    /**
     * Записать флеш-сообщение (показывается один раз).
     */
    public function setFlash(string $key, mixed $value): void;

    /**
     * Очистить сессию (выход из аккаунта).
     */
    public function clear(): void;
}
