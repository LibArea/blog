<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateUsersAndContentSupport extends AbstractMigration
{
    public function change(): void
    {
        $this->table('users', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['identity' => true, 'signed' => false])
            ->addColumn('username', 'string', ['limit' => 100])
            ->addColumn('email', 'string', ['limit' => 150])
            ->addColumn('password', 'string', ['limit' => 255])
            ->addColumn('role', 'enum', ['values' => ['user', 'moderator', 'admin'], 'default' => 'user'])
            ->addColumn('is_active', 'boolean', ['default' => false])
            ->addColumn('privacy_accepted_at', 'timestamp', ['null' => true])
            ->addColumn('privacy_accepted_ip', 'string', ['limit' => 45, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addColumn('deleted_at', 'timestamp', ['null' => true])
            ->addIndex(['email'], ['unique' => true])
            ->create();

        // user_meta: расширяемые поля профиля и плагинов
        $this->table('user_meta', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('meta_key', 'string', ['limit' => 191])
            ->addColumn('meta_value', 'text', ['null' => true])
            ->addIndex(['user_id'])
            ->addIndex(['user_id', 'meta_key'], ['unique' => true])
            ->create();

        // Аутентификация: remember me / активация email / сброс пароля
        $this->table('remember_tokens', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['identity' => true, 'signed' => false])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('selector', 'string', ['limit' => 32])
            ->addColumn('validator_hash', 'string', ['limit' => 255])
            ->addColumn('expires_at', 'timestamp')
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['selector'], ['unique' => true])
            ->addIndex(['user_id'])
            ->create();

        $this->table('email_activations', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['identity' => true, 'signed' => false])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('selector', 'string', ['limit' => 24])
            ->addColumn('token_hash', 'string', ['limit' => 64])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['selector'], ['unique' => true])
            ->addIndex(['user_id'])
            ->create();

        $this->table('password_resets', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['identity' => true, 'signed' => false])
            ->addColumn('email', 'string', ['limit' => 191])
            ->addColumn('selector', 'string', ['limit' => 24])
            ->addColumn('token_hash', 'string', ['limit' => 64])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['selector'], ['unique' => true])
            ->addIndex(['email'])
            ->create();

        // Настройки сайта и медиатека
        $this->table('settings', ['id' => false, 'primary_key' => ['setting_key']])
            ->addColumn('setting_key', 'string', ['limit' => 100, 'null' => false])
            ->addColumn('setting_value', 'text', ['null' => true])
            ->addColumn('updated_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->create();

        $this->table('media', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('disk', 'string', ['limit' => 30, 'default' => 'local'])
            ->addColumn('path', 'string', ['limit' => 255])
            ->addColumn('mime', 'string', ['limit' => 100])
            ->addColumn('width', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('height', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('bytes', 'biginteger', ['null' => true, 'signed' => false])
            ->addColumn('alt', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['mime'])
            ->create();

        // Внешние ключи к posts (автор, обложка)
        $this->table('posts')
            ->addForeignKey('author_id', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->addForeignKey('cover_id', 'media', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->update();

        $this->table('term_relationships')
            ->addForeignKey('post_id', 'posts', 'id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('taxonomy_id', 'taxonomies', 'id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->update();
    }
}