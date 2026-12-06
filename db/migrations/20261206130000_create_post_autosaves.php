<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Черновики автосохранения: одна актуальная копия на пост.
 */
final class CreatePostAutosaves extends AbstractMigration
{
    public function change(): void
    {
        $table = $this->table('post_autosaves', ['id' => false, 'primary_key' => ['post_id']]);
        $table
            ->addColumn('post_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('user_id', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('title', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('excerpt', 'text', ['null' => true])
            ->addColumn('content_json', 'text', ['null' => true])
            ->addColumn('updated_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->create();
    }
}
