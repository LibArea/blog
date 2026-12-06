<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Пустая миграция-заглушка.
 *
 * Изначально здесь создавались таблицы `throttle` и `audit_log`, но в схеме уже
 * есть `rate_limits` и `audit_logs` (миграция 20261205164725), поэтому дубли
 * удалены миграцией 20261206120000, а новые установки их не создают.
 */
final class CreateThrottleAndAudit extends AbstractMigration
{
    public function change(): void
    {
    }
}
