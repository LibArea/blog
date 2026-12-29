<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Renderer;

use App\Services\EditorJs\InlineHtml;

/**
 * Карточка внутренней статьи: фото (если есть), заголовок и анонс.
 */
final class EntryLinkRenderer implements BlockRenderer
{
    public function supports(string $type): bool
    {
        return $type === 'postLink';
    }

    public function render(string $type, array $data, array $tunes): ?string
    {
        $url = InlineHtml::cleanUrl((string) ($data['url'] ?? ''));
        $title = trim((string) ($data['title'] ?? ''));

        if ($url === '' || $title === '') {
            return null;
        }

        $html = '<a class="post-link-card" href="' . InlineHtml::escape($url) . '">';

        $image = InlineHtml::cleanUrl((string) ($data['image'] ?? ''));
        if ($image !== '') {
            $html .= '<img class="post-link-card__image" src="' . InlineHtml::escape($image)
                . '" alt="" loading="lazy" decoding="async">';
        }

        $html .= '<span class="post-link-card__body"><span class="post-link-card__title">'
            . InlineHtml::escape($title) . '</span>';

        $excerpt = trim((string) ($data['excerpt'] ?? ''));
        if ($excerpt !== '') {
            $html .= '<span class="post-link-card__excerpt">' . InlineHtml::escape($excerpt) . '</span>';
        }

        return $html . '</span></a>';
    }
}
