<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Models\Db;

/**
 * Версия движка и версия схемы базы.
 *
 * Версия движка лежит в файле VERSION в корне проекта: её поднимают при
 * выпуске, и она нужна и в админке, и в ответе `/healthz`, и при ручном
 * обновлении — сверить, что на сервере распакован нужный архив.
 *
 * Версия схемы — последняя применённая миграция: по ней видно, догнал ли
 * `console migrate` файлы движка после обновления.
 */
final class Version
{
    /** Кэш на запрос: файл читается один раз. */
    private static ?string $current = null;

    /** Версия движка, например 0.6.3. */
    public static function current(): string
    {
        if (self::$current !== null) {
            return self::$current;
        }

        $file = dirname(__DIR__, 3) . '/VERSION';
        $value = is_file($file) ? trim((string) file_get_contents($file)) : '';

        // Файла нет (старая сборка) — честно показываем прочерк, а не выдуманную версию.
        return self::$current = $value !== '' ? $value : '0.0.0';
    }

    /** Последняя применённая миграция или null, если таблицы ещё нет. */
    public static function schema(): ?string
    {
        try {
            $label = Db::run('SELECT MAX(`label`) FROM `migrations`')->fetchColumn();
        } catch (\Throwable) {
            return null;
        }

        return $label === null || $label === false ? null : (string) $label;
    }

    /**
     * Метка миграции выглядит как 20261210200000 (YmdHis).
     * Возвращает «10.12.2026», а для нестандартной метки — её саму.
     */
    public static function schemaDate(?string $label): ?string
    {
        if ($label === null || strlen($label) < 8 || !ctype_digit(substr($label, 0, 8))) {
            return $label;
        }

        $stamp = substr($label, 0, 8);

        return substr($stamp, 6, 2) . '.' . substr($stamp, 4, 2) . '.' . substr($stamp, 0, 4);
    }
}
