<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Откуда зарегистрирован пользователь: email / telegram / yandex.
 */
final class AddRegisteredViaToUsers extends AbstractMigration
{
    public function change(): void
    {
        $this->table('users')
            ->addColumn('registered_via', 'string', [
                'limit' => 20,
                'null' => true,
                'default' => null,
                'after' => 'last_login_ip',
            ])
            ->update();

        // Обратно наполняем: все существующие аккаунты регистрировались по email.
        $this->getAdapter()->execute(
            "UPDATE `users` SET `registered_via` = 'email' WHERE `registered_via` IS NULL"
        );
    }
}