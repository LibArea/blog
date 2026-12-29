<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Sanitizer;

use App\Services\EditorJs\TextSanitizer;

/**
 * Блок «Карточка статьи»: хранит id, адрес и снимок заголовка/анонса/фото.
 */
final class EntryLinkRule implements BlockRule
{
    public function supports(string $type): bool
    {
        return $type === 'postLink';
    }

    public function sanitize(string $type, array $data): ?array
    {
        $id = (int) ($data['post_id'] ?? 0);
        $url = TextSanitizer::url((string) ($data['url'] ?? ''));
        $title = TextSanitizer::text((string) ($data['title'] ?? ''), 300);

        if ($id < 1 || $url === '' || $title === '') {
            return null;
        }

        $block = [
            'post_id' => $id,
            'url' => $url,
            'title' => $title,
            'excerpt' => TextSanitizer::text((string) ($data['excerpt'] ?? ''), 500),
        ];

        $image = TextSanitizer::url((string) ($data['image'] ?? ''));
        if ($image !== '') {
            $block['image'] = $image;
        }

        return $block;
    }
}
