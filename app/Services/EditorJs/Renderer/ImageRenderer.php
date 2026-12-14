<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Renderer;

use App\Services\EditorJs\InlineHtml;
use App\Services\Images\ImageProcessor;

final class ImageRenderer implements BlockRenderer
{
    public function supports(string $type): bool
    {
        return $type === 'image';
    }

    public function render(string $type, array $data, array $tunes): ?string
    {
        $url = InlineHtml::cleanUrl((string) ($data['file']['url'] ?? $data['url'] ?? ''));
        if ($url === '') {
            return null;
        }

        $caption = InlineHtml::escape((string) ($data['caption'] ?? ''));

        // Настройки блока: «растянуть», рамка и подложка.
        $imageTunes = is_array($tunes['image'] ?? null) ? $tunes['image'] : [];
        $stretched = !empty($imageTunes['stretched']) || !empty($data['stretched']);
        $withBorder = !empty($imageTunes['withBorder']) || !empty($data['withBorder']);
        $withBackground = !empty($imageTunes['withBackground']) || !empty($data['withBackground']);

        $classes = ['image-block'];
        if ($stretched) {
            $classes[] = 'image-stretched';
        }
        if ($withBorder) {
            $classes[] = 'image-bordered';
        }
        if ($withBackground) {
            $classes[] = 'image-background';
        }

        $src = ImageProcessor::variantPath($url, 1024);
        $srcset = ImageProcessor::srcset($url);
        $sizes = $stretched ? '(max-width: 767px) 100vw, 900px' : '(max-width: 767px) 100vw, 760px';

        return '<figure class="' . implode(' ', $classes) . '"><img src="' . InlineHtml::escape($src) . '"'
            . ($srcset !== '' ? ' srcset="' . InlineHtml::escape($srcset) . '" sizes="' . InlineHtml::escape($sizes) . '"' : '')
            . ' alt="' . $caption . '" loading="lazy" decoding="async">'
            . ($caption !== '' ? '<figcaption>' . $caption . '</figcaption>' : '') . '</figure>';
    }
}
