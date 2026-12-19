<?php

declare(strict_types=1);

namespace App\Services\Settings;

/**
 * Схема настроек из config/settings.php.
 *
 * Отвечает за типы, значения по умолчанию и допустимые варианты, не обращаясь
 * к базе данных. Неизвестные ключи (например, plugin.*) получают тип string
 * и пустое значение по умолчанию, переданное вызывающим кодом.
 */
final class SettingsSchema
{
    /** @var array<string, mixed>|null */
    private static ?array $raw = null;

    /** @var array<string, SettingDefinition>|null */
    private static ?array $definitions = null;

    public function definition(string $key): ?SettingDefinition
    {
        return $this->definitions()[$key] ?? null;
    }

    public function has(string $key): bool
    {
        return isset($this->definitions()[$key]);
    }

    public function default(string $key, string $fallback = ''): string
    {
        return $this->definitions()[$key]->default ?? $fallback;
    }

    public function type(string $key): SettingType
    {
        return $this->definition($key)?->type ?? SettingType::String;
    }

    /**
     * @return array<string, SettingDefinition>
     */
    public function definitions(): array
    {
        if (self::$definitions === null) {
            self::$definitions = [];
            foreach (self::rawConfig() as $key => $item) {
                if (!is_string($key) || $key === '') {
                    continue;
                }
                $data = is_array($item) ? $item : [];
                $options = [];
                if (isset($data['options']) && is_array($data['options'])) {
                    foreach ($data['options'] as $option) {
                        if (is_scalar($option)) {
                            $options[] = (string) $option;
                        }
                    }
                }
                self::$definitions[$key] = new SettingDefinition(
                    $key,
                    SettingType::fromConfig($data['type'] ?? 'string'),
                    is_scalar($data['default'] ?? '') ? (string) ($data['default'] ?? '') : '',
                    $options,
                );
            }
        }

        return self::$definitions;
    }

    /** @return array<string, string> */
    public function defaults(): array
    {
        $defaults = [];
        foreach ($this->definitions() as $key => $definition) {
            $defaults[$key] = $definition->default;
        }

        return $defaults;
    }

    public static function clear(): void
    {
        self::$raw = null;
        self::$definitions = null;
    }

    /** @return array<string, mixed> */
    private static function rawConfig(): array
    {
        if (self::$raw === null) {
            $file = dirname(__DIR__, 3) . '/config/settings.php';
            $data = is_file($file) ? require $file : [];
            self::$raw = is_array($data) ? $data : [];
        }

        return self::$raw;
    }
}
