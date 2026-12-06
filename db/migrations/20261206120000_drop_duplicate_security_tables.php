<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Дублирующие таблицы (audit_log, throttle) больше не нужны:
 * аудит и лимиты живут в `audit_logs` и `rate_limits` из миграции 20261205164725.
 */
final class DropDuplicateSecurityTables extends AbstractMigration
{
    public function up(): void
    {
        if ($this->hasTable('audit_log')) {
            $this->table('audit_log')->drop()->save();
        }
        if ($this->hasTable('throttle')) {
            $this->table('throttle')->drop()->save();
        }

        $rates = $this->table('rate_limits');
        if (!$rates->hasIndexByName('rate_limits_lookup')) {
            $rates->addIndex(['identifier', 'endpoint_action', 'window_start'], ['name' => 'rate_limits_lookup'])
                ->update();
        }

        $audit = $this->table('audit_logs');
        if (!$audit->hasIndexByName('audit_logs_created')) {
            $audit->addIndex(['created_at'], ['name' => 'audit_logs_created'])->update();
        }
    }

    public function down(): void
    {
        // Восстанавливать дубли не нужно.
    }
}
