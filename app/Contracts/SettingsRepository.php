<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Хранилище настроек сайта.
 *
 * Домен и сервисы зависят от контракта, а не от таблицы `settings` и не от
 * конкретного способа хранения. Реализация по умолчанию — DbSettingsRepository.
 */
interface SettingsRepository
{
    /** @return array<string, string> */
    public function all(): array;

    public function get(string $key, mixed $default = null): mixed;

    public function set(string $key, string $value): void;

    /** @param array<string, scalar> $values */
    public function setMany(array $values): void;

    public function removePrefix(string $prefix): int;

    public function clearCache(): void;
}
