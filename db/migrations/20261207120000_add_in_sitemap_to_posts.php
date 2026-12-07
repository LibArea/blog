<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Публичные страницы: флаг «показывать в sitemap».
 *
 *  - Добавляет колонку posts.in_sitemap (по умолчанию 1).
 *  - Для существующих записей значение не меняется — они остаются в sitemap.
 *
 * Отдельная колонка, а не настройка, потому что флаг у каждой страницы свой:
 * «Правила» в поиске нужны, «Политика обработки данных» — тоже, а какая-нибудь
 * техническая заглушка может быть и не нужна.
 */
final class AddInSitemapToPosts extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('posts');

        if (!$table->hasColumn('in_sitemap')) {
            $table->addColumn('in_sitemap', 'boolean', ['default' => true, 'null' => false])
                ->save();
        }
    }

    public function down(): void
    {
        $table = $this->table('posts');
        if ($table->hasColumn('in_sitemap')) {
            $table->removeColumn('in_sitemap');
            $table->save();
        }
    }
}
