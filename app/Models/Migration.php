<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Применённые миграции базы.
 *
 * Версия схемы — последняя применённая миграция: по ней видно, догнал ли
 * `console migrate` файлы движка после обновления. Известна и админке, и
 * `/healthz`, и ручному обновлению.
 */
final class Migration
{
    private const TABLE = 'migrations';

    /**
     * Последняя применённая миграция или null, если таблицы ещё нет.
     *
     * Метка миграции выглядит как 20261210200000 (YmdHis). Файла миграций
     * может не быть в старой сборке — тогда честно возвращаем null.
     */
    public static function latest(): ?string
    {
        try {
            $label = Db::run('SELECT MAX(`label`) FROM `' . self::TABLE . '`')->fetchColumn();
        } catch (\Throwable) {
            return null;
        }

        return $label === null || $label === false ? null : (string) $label;
    }
}
