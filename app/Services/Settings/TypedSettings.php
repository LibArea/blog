<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Contracts\SettingsRepository;

/**
 * Типизированный доступ к настройкам сайта.
 *
 * Зависит от контракта хранилища и схемы; создаётся через DI-контейнер.
 * Статический фасад App\Models\Settings оставлен для совместимости и
 * делегирует сюда.
 */
final class TypedSettings
{
    public function __construct(
        private readonly SettingsRepository $repository,
        private readonly SettingsSchema $schema,
    ) {
    }

    /** @return array<string, string> */
    public function all(): array
    {
        return $this->repository->all();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->repository->get($key, $default);
    }

    /** Строковое значение с учётом значения по умолчанию из схемы. */
    public function value(string $key): string
    {
        $value = $this->repository->get($key, $this->schema->default($key));

        return is_scalar($value) ? (string) $value : '';
    }

    public function string(string $key, string $fallback = ''): string
    {
        $value = $this->repository->get($key, $this->schema->default($key, $fallback));

        return is_scalar($value) ? (string) $value : $fallback;
    }

    public function bool(string $key): bool
    {
        return SettingType::toBool($this->value($key));
    }

    /** Совместимый синоним bool(). */
    public function flag(string $key): bool
    {
        return $this->bool($key);
    }

    /** Целое значение в заданных границах. */
    public function int(string $key, ?int $min = null, ?int $max = null): int
    {
        $value = (int) $this->value($key);
        if ($min !== null) {
            $value = max($min, $value);
        }
        if ($max !== null) {
            $value = min($max, $value);
        }

        return $value;
    }

    /** Совместимый синоним int() с обязательными границами. */
    public function number(string $key, int $min, int $max): int
    {
        return $this->int($key, $min, $max);
    }

    /** @return list<string> */
    public function list(string $key): array
    {
        $raw = $this->value($key);
        $items = array_map('trim', explode(',', $raw));

        return array_values(array_filter($items, static fn (string $item): bool => $item !== ''));
    }

    /** @return array<string, mixed> */
    public function json(string $key): array
    {
        $raw = $this->value($key);
        if (trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Все настройки вместе со значениями по умолчанию.
     *
     * @return array<string, string>
     */
    public function withDefaults(): array
    {
        return array_merge($this->schema->defaults(), $this->repository->all());
    }

    public function set(string $key, mixed $value): void
    {
        $definition = $this->schema->definition($key);
        $normalized = $definition !== null
            ? $definition->normalize($value)
            : (is_scalar($value) ? (string) $value : '');

        $this->repository->set($key, $normalized);
    }

    /** @param array<string, mixed> $values */
    public function setMany(array $values): void
    {
        $normalized = [];
        foreach ($values as $key => $value) {
            $definition = $this->schema->definition((string) $key);
            $normalized[(string) $key] = $definition !== null
                ? $definition->normalize($value)
                : (is_scalar($value) ? (string) $value : '');
        }
        $this->repository->setMany($normalized);
    }

    public function removePrefix(string $prefix): int
    {
        return $this->repository->removePrefix($prefix);
    }

    public function clearCache(): void
    {
        $this->repository->clearCache();
    }
}
