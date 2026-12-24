<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Renderer;

use App\Services\EditorJs\EmbedResolver;
use App\Services\EditorJs\InlineHtml;

/**
 * Блок «Встройка»: iframe по правилам config/embeds.php или ссылка-фолбэк,
 * если правило провайдера не найдено.
 */
final class EmbedRenderer implements BlockRenderer
{
    public function __construct(private readonly ?EmbedResolver $resolver = null)
    {
    }

    public function supports(string $type): bool
    {
        return $type === 'embed';
    }

    public function render(string $type, array $data, array $tunes): ?string
    {
        $url = InlineHtml::cleanUrl((string) ($data['url'] ?? ''));
        if ($url === '' || preg_match('#^https?://#i', $url) !== 1) {
            return null;
        }

        $embed = ($this->resolver ?? new EmbedResolver())->resolve($url);
        if ($embed === null) {
            return '<p class="embed-fallback"><a href="' . InlineHtml::escape($url)
                . '" rel="noopener nofollow" target="_blank">' . InlineHtml::escape($url) . '</a></p>';
        }

        $ratio = preg_replace('/[^a-z0-9_-]/i', '', $embed['ratio']) ?: '16x9';
        $classes = 'embed embed--' . InlineHtml::escape($embed['provider']) . ' embed--ratio-' . InlineHtml::escape($ratio);

        $html = '<div class="' . $classes . '">';
        $html .= '<div class="embed__frame">';
        $html .= '<iframe src="' . InlineHtml::escape($embed['src']) . '" title="' . InlineHtml::escape($embed['title'])
            . '" loading="lazy" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"';
        if ($embed['allow'] !== '') {
            $html .= ' allow="' . InlineHtml::escape($embed['allow']) . '"';
        }

        return $html . '></iframe></div></div>';
    }
}
