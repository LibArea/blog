<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class AddLastLoginToUsers extends AbstractMigration
{
    public function change(): void
    {
        $this->table('users')
            ->addColumn('last_login_at', 'timestamp', ['null' => true, 'after' => 'updated_at'])
            ->addColumn('last_login_ip', 'string', ['limit' => 45, 'null' => true, 'after' => 'last_login_at'])
            ->update();
    }
}
