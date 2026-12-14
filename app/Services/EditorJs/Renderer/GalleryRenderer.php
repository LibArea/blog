<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Renderer;

use App\Services\EditorJs\InlineHtml;
use App\Services\Images\ImageProcessor;

final class GalleryRenderer implements BlockRenderer
{
    public function supports(string $type): bool
    {
        return $type === 'gallery';
    }

    public function render(string $type, array $data, array $tunes): ?string
    {
        $images = [];

        foreach ((array) ($data['images'] ?? []) as $image) {
            if (!is_array($image)) {
                continue;
            }
            $url = InlineHtml::cleanUrl((string) ($image['url'] ?? $image['file']['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $images[] = [
                'url' => $url,
                'alt' => InlineHtml::escape(trim((string) ($image['alt'] ?? ''))),
            ];
        }

        if ($images === []) {
            return null;
        }

        $html = '<div class="m-gallery' . (count($images) > 1 ? ' m-gallery-grid' : '') . '">';

        foreach (array_slice($images, 0, 24) as $image) {
            $src = ImageProcessor::variantPath($image['url'], 640);
            $srcset = ImageProcessor::srcset($image['url']);

            // Картинка-ссылка на оригинал: по клику открывается полноразмерная версия.
            $html .= '<figure class="m-gallery-item"><a href="' . InlineHtml::escape($image['url']) . '" class="m-gallery-link">'
                . '<img src="' . InlineHtml::escape($src) . '"'
                . ($srcset !== '' ? ' srcset="' . InlineHtml::escape($srcset) . '" sizes="(max-width: 767px) 100vw, 320px"' : '')
                . ' alt="' . $image['alt'] . '" loading="lazy" decoding="async"></a>'
                . ($image['alt'] !== '' ? '<figcaption>' . $image['alt'] . '</figcaption>' : '')
                . '</figure>';
        }

        return $html . '</div>';
    }
}
