<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Services\Content\EntryTypes;

/**
 * Поля типа записи: чтение и сохранение без ручного кода в шаблонах.
 *
 * Описание полей живёт в `config/post_types.php` (секция `fields`), значения —
 * в таблице `post_meta` под теми же ключами. Благодаря этому новый тип не
 * требует ни своей формы в шаблоне, ни отдельного обработчика сохранения.
 */
final class TypeFields
{
    /**
     * Значения полей типа для одной записи.
     *
     * @return array<string, mixed> ключ => значение (с приведением типа)
     */
    public static function values(string $type, int $postId): array
    {
        $fields = EntryTypes::fields($type);
        if ($fields === []) {
            return [];
        }

        $raw = \App\Bootstrap\BaseContainer::instance()->entryMeta()->forPosts([$postId])[$postId] ?? [];
        $values = [];

        foreach ($fields as $name => $field) {
            $value = $raw[$name] ?? $field['default'];
            $values[$name] = self::cast($field['type'], $value);
        }

        return $values;
    }

    /**
     * Сохранить поля типа из отправленной формы.
     *
     * @param array<string, mixed> $input сырые значения из POST
     * @return array<string, mixed> что записали (пригодится для проверок)
     */
    public static function save(string $type, int $postId, array $input): array
    {
        $fields = EntryTypes::fields($type);
        $saved = [];

        foreach ($fields as $name => $field) {
            $value = self::cast($field['type'], $input[$name] ?? null);
            $saved[$name] = $value;

            if ($value === null || $value === '') {
                \App\Bootstrap\BaseContainer::instance()->entryMeta()->delete($postId, $name);

                continue;
            }

            \App\Bootstrap\BaseContainer::instance()->entryMeta()->set($postId, $name, $value);
        }

        return $saved;
    }

    /** Привести значение к типу поля. Пустое значение — null. */
    public static function cast(string $type, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $value = trim($value);
        }

        return match ($type) {
            'int' => $value === '' ? null : (int) $value,
            'bool' => in_array($value, [true, 1, '1', 'true', 'on'], true),
            'select' => (string) $value === '' ? null : (string) $value,
            'text' => $value === '' ? null : (string) $value,
            default => $value === '' ? null : (string) $value,
        };
    }
}
