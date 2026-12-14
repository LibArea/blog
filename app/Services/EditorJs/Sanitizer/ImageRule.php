<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Sanitizer;

use App\Services\EditorJs\Limits;
use App\Services\EditorJs\TextSanitizer;

final class ImageRule implements BlockRule
{
    public function supports(string $type): bool
    {
        return $type === 'image';
    }

    public function sanitize(string $type, array $data): ?array
    {
        $url = TextSanitizer::url((string) ($data['file']['url'] ?? $data['url'] ?? ''));
        if ($url === '') {
            return null;
        }

        $block = [
            'file' => ['url' => $url],
            'caption' => TextSanitizer::text((string) ($data['caption'] ?? ''), Limits::MAX_CAPTION),
        ];

        // Настройки блока изображения: инструмент хранит их в data, а не в tunes.
        foreach (['stretched', 'withBorder', 'withBackground'] as $flag) {
            if (!empty($data[$flag])) {
                $block[$flag] = true;
            }
        }

        return $block;
    }
}
