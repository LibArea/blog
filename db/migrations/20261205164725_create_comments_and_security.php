<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateCommentsAndSecurity extends AbstractMigration
{
    public function change(): void
    {
        $this->table('comments', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('post_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('parent_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('author_name', 'string', ['limit' => 100])
            ->addColumn('author_email', 'string', ['limit' => 150, 'null' => true])
            ->addColumn('content', 'text')
            ->addColumn('status', 'string', ['limit' => 20, 'default' => 'pending'])
            ->addColumn('ip_address', 'string', ['limit' => 45, 'null' => true])
            ->addColumn('user_agent', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['post_id', 'status', 'created_at'])
            ->addIndex(['status', 'created_at'])
            ->addIndex(['parent_id'])
            ->addIndex(['user_id'])
            ->addForeignKey('post_id', 'posts', 'id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('parent_id', 'comments', 'id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->addForeignKey('user_id', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();

        // menu_items: редактируемое меню
        $this->table('menu_items', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['identity' => true, 'signed' => false])
            ->addColumn('menu', 'string', ['limit' => 50, 'default' => 'main'])
            ->addColumn('label', 'string', ['limit' => 100, 'null' => true])
            ->addColumn('url', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('page_id', 'biginteger', ['signed' => false, 'null' => true])
            ->addColumn('target', 'string', ['limit' => 10, 'default' => '_self'])
            ->addColumn('sort_order', 'integer', ['default' => 0])
            ->addColumn('is_active', 'boolean', ['default' => true])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['menu', 'sort_order'])
            ->addIndex(['page_id'])
            ->addForeignKey('page_id', 'posts', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();

        // Хранение версий записей
        $this->table('post_revisions', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('post_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('title', 'string', ['limit' => 255])
            ->addColumn('excerpt', 'text', ['null' => true])
            ->addColumn('content_json', 'text', ['null' => true])
            ->addColumn('seo_title', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('seo_description', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('created_by', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['post_id', 'created_at'])
            ->addForeignKey('post_id', 'posts', 'id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();

        // Безопасность: аудит, rate limit, бан IP и пользователей
        $this->table('audit_logs', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['identity' => true, 'signed' => false])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('username', 'string', ['limit' => 100, 'default' => 'Guest'])
            ->addColumn('role', 'string', ['limit' => 20, 'default' => 'guest'])
            ->addColumn('ip_address', 'string', ['limit' => 45])
            ->addColumn('action', 'string', ['limit' => 100])
            ->addColumn('description', 'text')
            ->addColumn('category', 'string', ['limit' => 50, 'default' => 'general'])
            ->addColumn('payload', 'text', ['null' => true])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['user_id'])
            ->addIndex(['created_at'])
            ->addIndex(['category', 'created_at'])
            ->addIndex(['action', 'ip_address', 'created_at'])
            ->addForeignKey('user_id', 'users', 'id', ['delete' => 'SET_NULL', 'update' => 'CASCADE'])
            ->create();

        $this->table('rate_limits', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('identifier', 'string', ['limit' => 255])
            ->addColumn('endpoint_action', 'string', ['limit' => 100])
            ->addColumn('window_start', 'timestamp')
            ->addColumn('request_count', 'integer', ['signed' => false, 'default' => 1])
            ->addIndex(['identifier', 'endpoint_action', 'window_start'], ['unique' => true])
            ->addIndex(['window_start'])
            ->create();

        $this->table('user_bans', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['identity' => true, 'signed' => false])
            ->addColumn('user_id', 'integer', ['signed' => false, 'null' => false])
            ->addColumn('banned_by', 'integer', ['signed' => false, 'null' => true])
            ->addColumn('reason', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('expires_at', 'timestamp', ['null' => true])
            ->addColumn('unbanned_at', 'timestamp', ['null' => true])
            ->addColumn('unbanned_by', 'integer', ['signed' => false, 'null' => true])
            ->addIndex(['user_id'])
            ->addForeignKey('user_id', 'users', 'id', ['delete' => 'CASCADE', 'update' => 'CASCADE'])
            ->create();

        $this->table('banned_ips', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'integer', ['identity' => true, 'signed' => false])
            ->addColumn('ip_address', 'string', ['limit' => 45])
            ->addColumn('reason', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['ip_address'], ['unique' => true])
            ->create();

        // Сессии авторизации (для управления активными сессиями)
        $this->table('auth_attempts', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('ip_address', 'string', ['limit' => 45])
            ->addColumn('email', 'string', ['limit' => 150, 'null' => true])
            ->addColumn('success', 'boolean', ['default' => false])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['ip_address', 'created_at'])
            ->addIndex(['email', 'created_at'])
            ->create();
    }
}