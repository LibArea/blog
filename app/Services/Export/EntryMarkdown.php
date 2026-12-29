<?php

declare(strict_types=1);

namespace App\Services\Export;

use App\Services\Markdown\EditorJsToMarkdown;

/**
 * Пост в Markdown с front matter.
 *
 * Используется и одиночным скачиванием из админки, и полным экспортом сайта,
 * поэтому формат должен совпадать: front matter → заголовок → текст.
 */
final class EntryMarkdown
{
    /**
     * @param array<string, mixed> $post строка из posts (нужны title, slug, status, published_at)
     * @param array<int, array<string, mixed>> $terms категории и теги поста
     */
    public function render(array $post, array $terms): string
    {
        $markdown = (new EditorJsToMarkdown())->convert((string) ($post['content_json'] ?? ''));

        $category = '';
        $tags = [];
        foreach ($terms as $term) {
            if (($term['taxonomy'] ?? '') === 'category') {
                $category = (string) ($term['name'] ?? '');
            } elseif (($term['taxonomy'] ?? '') === 'tag') {
                $tags[] = (string) ($term['name'] ?? '');
            }
        }

        $quote = static fn (string $value): string => '"' . str_replace('"', '\\"', $value) . '"';

        $front = ['---'];
        $front[] = 'title: ' . $quote((string) ($post['title'] ?? ''));
        $front[] = 'slug: ' . (string) ($post['slug'] ?? '');
        $front[] = 'date: ' . (string) ($post['published_at'] ?? '');
        $front[] = 'status: ' . (string) ($post['status'] ?? '');
        if (($post['type'] ?? 'post') === 'page') {
            $front[] = 'type: page';
        }
        if ($category !== '') {
            $front[] = 'category: ' . $quote($category);
        }
        if ($tags !== []) {
            $front[] = 'tags: [' . implode(', ', array_map($quote, $tags)) . ']';
        }
        if (!empty($post['excerpt'])) {
            $front[] = 'description: ' . $quote((string) $post['excerpt']);
        }
        if (!empty($post['cover_path'])) {
            $front[] = 'cover: ' . $quote((string) $post['cover_path']);
        }
        $front[] = '---';

        return implode("\n", $front)
            . "\n\n# " . trim((string) ($post['title'] ?? '')) . "\n\n"
            . $markdown . "\n";
    }
}
