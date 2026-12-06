<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Удаление мёртвых/дублирующих колонок и таблиц:
 *  - posts: content_md, content_html, category_id, parent_id, og_image
 *  - post_revisions: content_html, og_image
 *  - таблицы: post_translations, post_meta
 *
 * Контент рендерится на лету из content_json, категории хранятся через
 * term_relationships, вложенность есть только у комментариев (comments.parent_id).
 */
final class RemoveDeadPostColumns extends AbstractMigration
{
    public function up(): void
    {
        $posts = $this->table('posts');

        if ($posts->hasForeignKey('parent_id')) {
            $posts->dropForeignKey('parent_id');
        }

        if ($posts->hasIndexByName('parent_id')) {
            $posts->removeIndexByName('parent_id');
        }
        if ($posts->hasIndexByName('category_id')) {
            $posts->removeIndexByName('category_id');
        }

        foreach (['content_md', 'content_html', 'category_id', 'parent_id', 'og_image'] as $column) {
            if ($posts->hasColumn($column)) {
                $posts->removeColumn($column);
            }
        }

        $posts->save();

        $revisions = $this->table('post_revisions');
        if ($revisions->hasColumn('content_html')) {
            $revisions->removeColumn('content_html');
        }
        if ($revisions->hasColumn('og_image')) {
            $revisions->removeColumn('og_image');
        }
        $revisions->save();

        if ($this->hasTable('post_translations')) {
            $this->table('post_translations')->drop()->save();
        }
        if ($this->hasTable('post_meta')) {
            $this->table('post_meta')->drop()->save();
        }
    }

    public function down(): void
    {
        // no-op: удаление мёртвых колонок не откатывается
    }
}
