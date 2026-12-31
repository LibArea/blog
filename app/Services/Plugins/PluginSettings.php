<?php

declare(strict_types=1);

namespace App\Services\Plugins;

use App\Bootstrap\ContainerFactory;
use App\Services\Settings\TypedSettings;

/**
 * Настройки одного плагина.
 *
 * Значения хранятся в общей таблице `settings` с префиксом `plugin.{slug}.`,
 * поэтому дополнительных таблиц плагину не нужно. Типы и значения по
 * умолчанию берутся из секции `settings.fields` манифеста.
 */
final class PluginSettings
{
    public const PREFIX = 'plugin.';

    /**
     * @param array<string, array<string, mixed>> $fields описание полей из манифеста
     */
    public function __construct(
        private readonly string $slug,
        private readonly array $fields,
        private readonly TypedSettings $settings,
    ) {
    }

    /** Совместимый статический доступ для плагинов до 1.0; зависимости берутся из контейнера. */
    public static function for(string $slug): self
    {
        $manager = ContainerFactory::getSingleton(PluginManager::class);
        $settings = ContainerFactory::getSingleton(TypedSettings::class);
        if (!$settings instanceof TypedSettings) {
            throw new \RuntimeException('TypedSettings is not configured');
        }
        $manifest = $manager instanceof PluginManager ? $manager->manifest($slug) : null;

        return new self($slug, (array) ($manifest['settings']['fields'] ?? []), $settings);
    }

    /** @return array<string, array<string, mixed>> */
    public function fields(): array
    {
        $fields = [];
        foreach ($this->fields as $name => $field) {
            $field['label'] = PluginText::translate($this->slug, (string) ($field['label'] ?? $name));
            $field['help'] = PluginText::translate($this->slug, (string) ($field['help'] ?? ''));
            if (isset($field['options']) && is_array($field['options'])) {
                foreach ($field['options'] as $key => $label) {
                    $field['options'][$key] = PluginText::translate($this->slug, (string) $label);
                }
            }
            $fields[$name] = $field;
        }

        return $fields;
    }

    public function hasFields(): bool
    {
        return $this->fields !== [];
    }

    /**
     * Все значения: сохранённые поверх значений по умолчанию.
     *
     * @return array<string, mixed>
     */
    public function values(): array
    {
        $stored = $this->settings->all();
        $values = [];

        foreach ($this->fields as $name => $field) {
            $key = $this->key($name);
            $values[$name] = array_key_exists($key, $stored)
                ? $this->cast($field, $stored[$key])
                : $this->cast($field, $field['default']);
        }

        return $values;
    }

    /** Одно значение с приведением к типу поля. */
    public function get(string $name, mixed $default = null): mixed
    {
        $field = $this->fields[$name] ?? null;
        if ($field === null) {
            return $default;
        }

        $value = $this->settings->get($this->key($name));

        return $value === null ? $this->cast($field, $field['default']) : $this->cast($field, $value);
    }

    /**
     * Сохранить присланные значения. Проверяется только то, что объявлено
     * в манифесте: посторонние ключи формы игнорируются.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed> сохранённые значения
     */
    public function save(array $input): array
    {
        $saved = [];

        foreach ($this->fields as $name => $field) {
            $raw = $input[$name] ?? null;
            $value = $this->sanitize($field, $raw);
            $this->settings->set($this->key($name), $this->toStorage($field, $value));
            $saved[$name] = $value;
        }

        return $saved;
    }

    /** Вернуть все поля к значениям по умолчанию. */
    public function reset(): void
    {
        foreach (array_keys($this->fields) as $name) {
            $this->settings->set($this->key($name), $this->toStorage($this->fields[$name], $this->fields[$name]['default']));
        }
    }

    private function key(string $name): string
    {
        return self::PREFIX . $this->slug . '.' . $name;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function cast(array $field, mixed $value): mixed
    {
        return match ($field['type']) {
            'int' => (int) $value,
            'bool' => (string) $value === '1',
            default => $this->resolveText((string) $value),
        };
    }

    private function resolveText(string $value): string
    {
        if (!str_starts_with(trim($value), 'plugin.')) {
            return $value;
        }

        return PluginText::translate($this->slug, $value);
    }

    /**
     * @param array<string, mixed> $field
     */
    private function sanitize(array $field, mixed $raw): mixed
    {
        return match ($field['type']) {
            'int' => $this->clamp((int) $raw, $field['min'], $field['max']),
            'bool' => $raw === '1' || $raw === true || $raw === 1,
            'select' => array_key_exists((string) $raw, (array) $field['options'])
                ? (string) $raw
                : (string) $field['default'],
            'text' => mb_substr(trim((string) $raw), 0, 20000),
            default => mb_substr(trim((string) $raw), 0, 255),
        };
    }

    private function clamp(int $value, ?int $min, ?int $max): int
    {
        if ($min !== null) {
            $value = max($min, $value);
        }
        if ($max !== null) {
            $value = min($max, $value);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $field
     */
    private function toStorage(array $field, mixed $value): string
    {
        return match ($field['type']) {
            'bool' => $value ? '1' : '0',
            default => (string) $value,
        };
    }
}
