<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreatePostsAndTaxonomy extends AbstractMigration
{
    public function change(): void
    {
        $posts = $this->table('posts', ['id' => false, 'primary_key' => ['id']]);
        $posts->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('type', 'string', ['limit' => 50, 'default' => 'post'])
            ->addColumn('status', 'string', ['limit' => 20, 'default' => 'draft'])
            ->addColumn('title', 'string', ['limit' => 255])
            ->addColumn('slug', 'string', ['limit' => 191])
            ->addColumn('excerpt', 'text', ['null' => true])
            ->addColumn('content_json', 'text', ['null' => true])
            ->addColumn('cover_id', 'biginteger', ['null' => true, 'signed' => false])
            ->addColumn('author_id', 'integer', ['null' => true, 'signed' => false])
            ->addColumn('seo_title', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('seo_description', 'string', ['limit' => 500, 'null' => true])
            ->addColumn('published_at', 'datetime', ['null' => true])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addColumn('updated_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP', 'update' => 'CURRENT_TIMESTAMP'])
            ->addColumn('deleted_at', 'timestamp', ['null' => true])
            ->addIndex(['slug'], ['unique' => true])
            ->addIndex(['type'])
            ->addIndex(['status', 'published_at'])
            ->addIndex(['author_id'])
            ->create();

        $this->table('taxonomies', ['id' => false, 'primary_key' => ['id']])
            ->addColumn('id', 'biginteger', ['identity' => true, 'signed' => false])
            ->addColumn('taxonomy', 'string', ['limit' => 50])
            ->addColumn('name', 'string', ['limit' => 100])
            ->addColumn('slug', 'string', ['limit' => 191])
            ->addColumn('description', 'string', ['limit' => 255, 'null' => true])
            ->addColumn('created_at', 'timestamp', ['default' => 'CURRENT_TIMESTAMP'])
            ->addIndex(['taxonomy'])
            ->addIndex(['slug'], ['unique' => true])
            ->create();

        $this->table('term_relationships', ['id' => false, 'primary_key' => ['post_id', 'taxonomy_id']])
            ->addColumn('post_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addColumn('taxonomy_id', 'biginteger', ['signed' => false, 'null' => false])
            ->addIndex(['taxonomy_id'])
            ->create();
    }
}
