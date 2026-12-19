<?php

declare(strict_types=1);

namespace App\Services\Settings;

/**
 * Типы значений настроек.
 */
enum SettingType: string
{
    case String = 'string';
    case Bool = 'bool';
    case Int = 'int';
    case List = 'list';
    case Json = 'json';
    case Enum = 'enum';

    public static function fromConfig(mixed $value): self
    {
        if (!is_string($value)) {
            return self::String;
        }

        return self::tryFrom(strtolower(trim($value))) ?? self::String;
    }

    /** Привести значение к строковому виду для хранения. */
    public function normalize(mixed $value): string
    {
        return match ($this) {
            self::Bool => self::toBool($value) ? '1' : '0',
            self::Int => (string) (is_numeric($value) ? (int) $value : 0),
            self::List => is_array($value)
                ? implode(',', array_values(array_filter(array_map(static fn (mixed $v): string => trim((string) $v), $value), static fn (string $v): bool => $v !== '')))
                : self::normalizeListString($value),
            self::Json => is_string($value)
                ? trim($value)
                : (json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: ''),
            default => is_scalar($value) ? trim((string) $value) : '',
        };
    }

    public static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'on', 'yes'], true);
        }

        return (bool) $value;
    }

    private static function normalizeListString(mixed $value): string
    {
        if (!is_scalar($value)) {
            return '';
        }

        $items = array_map(static fn (string $item): string => trim($item), explode(',', (string) $value));

        return implode(',', array_values(array_filter($items, static fn (string $item): bool => $item !== '')));
    }
}
