<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Поиск по тексту постов через MySQL FULLTEXT (ngram).
 *
 *  - Добавляет колонку posts.search_text (TEXT) — чистый текст поста
 *    (заголовок + данные EditorJS-блоков), без ключей структуры JSON.
 *  - Строит FULLTEXT-индекс с ngram-парсером (оптимален для русского:
 *    ngram_token_size = 2 покрывает частичные совпадения подстрок).
 *  - Backfill: заполняет search_text для существующих постов из content_json.
 */
final class AddPostFulltextSearch extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('posts');

        if (!$table->hasColumn('search_text')) {
            $table->addColumn('search_text', 'text', ['null' => true]);
            $table->save();
        }

        if (!$this->hasFulltextIndex('posts', 'search_text')) {
            try {
                // MySQL 5.7+/8: ngram лучше работает с русским.
                $this->execute('ALTER TABLE `posts` ADD FULLTEXT INDEX `ft_search_text` (`search_text`) WITH PARSER ngram');
            } catch (\Throwable) {
                // MariaDB и старые MySQL парсер ngram не знают — обычный FULLTEXT.
                // Поиск всё равно работает, просто без частичных совпадений.
                $this->execute('ALTER TABLE `posts` ADD FULLTEXT INDEX `ft_search_text` (`search_text`)');
            }
        }

        $this->backfill();
    }

    public function down(): void
    {
        $this->execute('ALTER TABLE `posts` DROP INDEX `ft_search_text`');
        $table = $this->table('posts');
        if ($table->hasColumn('search_text')) {
            $table->removeColumn('search_text');
            $table->save();
        }
    }

    private function hasFulltextIndex(string $table, string $column): bool
    {
        $rows = $this->getAdapter()->fetchAll("SHOW INDEX FROM `$table` WHERE Column_name = '$column'");
        foreach ($rows as $row) {
            if (isset($row['Index_type']) && $row['Index_type'] === 'FULLTEXT') {
                return true;
            }
        }

        return false;
    }

    private function backfill(): void
    {
        $rows = $this->getAdapter()->fetchAll("SELECT `id`, `title`, `content_json` FROM `posts`");
        $stmt = $this->getAdapter()->getConnection()->prepare(
            "UPDATE `posts` SET `search_text` = ? WHERE `id` = ?"
        );
        foreach ($rows as $row) {
            $text = $this->searchableText($row['title'], $row['content_json']);
            $stmt->execute([$text, $row['id']]);
        }
    }

    /**
     * Чистый текст из EditorJS-блоков + заголовок.
     * Дублирует Post::searchableText, т.к. в среде миграций приложение
     * недоступно.
     */
    private function searchableText(string $title, ?string $contentJson): string
    {
        $parts = [];
        if ($title !== '') {
            $parts[] = $title;
        }
        if ($contentJson !== null && $contentJson !== '' && str_starts_with(ltrim($contentJson), '{')) {
            $data = json_decode($contentJson, true);
            if (is_array($data)) {
                foreach ((array) ($data['blocks'] ?? []) as $block) {
                    $d = is_array($block) ? ($block['data'] ?? []) : [];
                    if (!is_array($d)) {
                        continue;
                    }
                    foreach (['text', 'code', 'caption'] as $k) {
                        if (!empty($d[$k]) && is_string($d[$k])) {
                            $parts[] = $d[$k];
                        }
                    }
                    if (!empty($d['items']) && is_array($d['items'])) {
                        foreach ($d['items'] as $it) {
                            $parts[] = is_array($it) ? (string) ($it['text'] ?? '') : (string) $it;
                        }
                    }
                }
            }
        }

        return trim(implode("\n", $parts));
    }
}