<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Одно поле запроса (POST/GET) с безопасным приведением типа.
 *
 * Повторяет минимум API Hleb DataType, который используют сервисы и валидаторы,
 * но без связи с фреймворком: value()/asString()/asPositiveInt().
 */
final class RequestField
{
    public function __construct(private readonly mixed $value)
    {
    }

    /** Сырое значение как есть. */
    public function value(): mixed
    {
        return $this->value;
    }

    /**
     * Строковое значение с HTML-очисткой (как Hleb DataType::asString()).
     *
     * Повторяет hl_clear_tags: экранирует спецсимволы, защищая от XSS при выводе.
     * Для паролей и текста, где важна исходная последовательность, используйте value().
     */
    public function asString(): string
    {
        if (!is_scalar($this->value)) {
            return '';
        }

        return htmlspecialchars((string) $this->value, ENT_QUOTES, 'UTF-8');
    }

    /** Неотрицательное целое: невалидное/пустое → 0. */
    public function asPositiveInt(): int
    {
        if (is_int($this->value)) {
            return max(0, $this->value);
        }
        if (is_numeric($this->value)) {
            return max(0, (int) $this->value);
        }

        return 0;
    }
}
