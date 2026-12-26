<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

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

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Последняя применённая миграция или null, если таблицы ещё нет.
     *
     * Метка миграции выглядит как 20261210200000 (YmdHis). Файла миграций
     * может не быть в старой сборке — тогда честно возвращаем null.
     */
    public function latest(): ?string
    {
        try {
            $label = $this->db->run('SELECT MAX(`label`) FROM `' . self::TABLE . '`')->fetchColumn();
        } catch (\Throwable) {
            return null;
        }

        return $label === null || $label === false ? null : (string) $label;
    }
}
