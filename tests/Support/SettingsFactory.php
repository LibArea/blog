<?php

declare(strict_types=1);

use App\Contracts\SettingsRepository;
use App\Services\Settings\SettingsSchema;
use App\Services\Settings\TypedSettings;

/**
 * TypedSettings поверх хранилища в памяти — для юнит-тестов сервисов без БД.
 */
final class SettingsFactory
{
    public static function make(): TypedSettings
    {
        return new TypedSettings(new class () implements SettingsRepository {
            /** @var array<string, string> */
            private array $values = [];

            public function all(): array
            {
                return $this->values;
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return array_key_exists($key, $this->values) ? $this->values[$key] : $default;
            }

            public function set(string $key, string $value): void
            {
                $this->values[$key] = $value;
            }

            /** @param array<string, scalar> $values */
            public function setMany(array $values): void
            {
                foreach ($values as $key => $value) {
                    $this->values[(string) $key] = (string) $value;
                }
            }

            public function removePrefix(string $prefix): int
            {
                $removed = 0;
                foreach (array_keys($this->values) as $key) {
                    if (str_starts_with((string) $key, $prefix)) {
                        unset($this->values[$key]);
                        $removed++;
                    }
                }

                return $removed;
            }

            public function clearCache(): void
            {
            }
        }, new SettingsSchema());
    }
}
