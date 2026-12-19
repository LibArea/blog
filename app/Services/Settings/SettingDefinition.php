<?php

declare(strict_types=1);

namespace App\Services\Settings;

/**
 * Описание одной настройки: тип, значение по умолчанию и допустимые варианты.
 */
final readonly class SettingDefinition
{
    /** @param list<string> $options */
    public function __construct(
        public string $key,
        public SettingType $type,
        public string $default,
        public array $options = [],
    ) {
    }

    public function normalize(mixed $value): string
    {
        $normalized = $this->type->normalize($value);

        if ($this->type === SettingType::Enum && $this->options !== [] && !in_array($normalized, $this->options, true)) {
            return $this->default;
        }

        return $normalized;
    }
}
