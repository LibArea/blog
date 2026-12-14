<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Sanitizer;

use App\Services\EditorJs\Limits;
use App\Services\EditorJs\TextSanitizer;

final class GalleryRule implements BlockRule
{
    public function supports(string $type): bool
    {
        return $type === 'gallery';
    }

    public function sanitize(string $type, array $data): ?array
    {
        $images = $data['images'] ?? null;
        if (!is_array($images)) {
            return null;
        }

        $clean = [];
        foreach (array_slice($images, 0, Limits::MAX_GALLERY) as $image) {
            if (!is_array($image)) {
                continue;
            }
            $url = TextSanitizer::url((string) ($image['url'] ?? $image['file']['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            $clean[] = ['url' => $url, 'alt' => TextSanitizer::text((string) ($image['alt'] ?? ''), 255)];
        }

        return $clean === [] ? null : ['images' => $clean];
    }
}
