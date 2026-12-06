<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Пункты меню сайта.
 *
 * Таблица уже присутствует в базе, созданной из исходной схемы, поэтому
 * миграция создаёт её только при отсутствии — на чистой установке.
 */
final class CreateMenuItems extends AbstractMigration
{
    public function change(): void
    {
        if ($this->hasTable('menu_items')) {
            return;
        }

        $this->table('menu_items')
            ->addColumn('menu', 'string', ['limit' => 50, 'default' => 'main'])
            ->addColumn('label', 'string', ['limit' => 100, 'default' => ''])
            ->addColumn('url', 'string', ['limit' => 255, 'default' => ''])
            ->addColumn('page_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('target', 'string', ['limit' => 10, 'default' => '_self'])
            ->addColumn('sort_order', 'integer', ['default' => 0])
            ->addColumn('is_active', 'boolean', ['default' => true])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['menu', 'sort_order'])
            ->create();
    }
}
