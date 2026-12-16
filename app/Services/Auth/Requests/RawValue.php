<?php

declare(strict_types=1);

namespace App\Services\Auth\Requests;

/**
 * Чтение значения из формы без HTML-преобразования DataType::asString().
 *
 * Нужно для паролей и других строк, где важна исходная последовательность
 * символов: htmlspecialchars() изменил бы «&», кавычки и «<» на сущности.
 */
trait RawValue
{
    private static function rawString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
