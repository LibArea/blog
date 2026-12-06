<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Оптимизация: хранить готовое время чтения вместо пересчёта на каждую выдачу.
 *
 *  - Добавляет колонку posts.reading_minutes (INT UNSIGNED NULL).
 *  - Backfill: считает значение из content_json для существующих постов.
 *
 * Значение пересчитывается и записывается при создании/обновлении поста,
 * поэтому на страницах лент не нужно декодировать JSON в PHP на каждый пост.
 */
final class AddPostReadingMinutes extends AbstractMigration
{
    public function up(): void
    {
        $table = $this->table('posts');

        if (!$table->hasColumn('reading_minutes')) {
            $table->addColumn('reading_minutes', 'integer', ['signed' => false, 'null' => true])
                ->save();
        }

        $this->backfill();
    }

    public function down(): void
    {
        $table = $this->table('posts');
        if ($table->hasColumn('reading_minutes')) {
            $table->removeColumn('reading_minutes');
            $table->save();
        }
    }

    private function backfill(): void
    {
        $rows = $this->getAdapter()->fetchAll("SELECT `id`, `content_json` FROM `posts`");
        $stmt = $this->getAdapter()->getConnection()->prepare(
            "UPDATE `posts` SET `reading_minutes` = ? WHERE `id` = ?"
        );
        foreach ($rows as $row) {
            $stmt->execute([$this->readingFor($row['content_json']), $row['id']]);
        }
    }

    /** Время чтения из чистого текста блоков (~180 слов/мин). */
    private function readingFor(?string $contentJson): int
    {
        $text = '';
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
                            $text .= ' ' . $d[$k];
                        }
                    }
                    if (!empty($d['items']) && is_array($d['items'])) {
                        foreach ($d['items'] as $it) {
                            $text .= ' ' . (is_array($it) ? (string) ($it['text'] ?? '') : (string) $it);
                        }
                    }
                }
            }
        }

        if (trim($text) === '') {
            return 1;
        }

        preg_match_all('/[\p{L}\p{N}]+/u', $text, $m);

        return max(1, (int) ceil(count($m[0]) / 180));
    }
}