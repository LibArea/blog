<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Sanitizer;

use App\Services\EditorJs\Limits;
use App\Services\EditorJs\TextSanitizer;

/** Блоки с текстом: абзац, заголовок, цитата, код, разделитель. */
final class TextRule implements BlockRule
{
    public function supports(string $type): bool
    {
        return in_array($type, ['paragraph', 'header', 'quote', 'code', 'delimiter'], true);
    }

    public function sanitize(string $type, array $data): ?array
    {
        if ($type === 'delimiter') {
            return [];
        }

        if ($type === 'code') {
            $out = ['code' => TextSanitizer::text((string) ($data['code'] ?? $data['text'] ?? ''), Limits::MAX_TEXT)];
            $language = strtolower(trim((string) ($data['language'] ?? '')));
            if ($language !== '' && preg_match('/^[a-z0-9_+#.-]{1,20}$/', $language) === 1) {
                $out['language'] = $language;
            }

            return $out;
        }

        $out = ['text' => TextSanitizer::text((string) ($data['text'] ?? ''), Limits::MAX_TEXT)];

        if ($type === 'header' && isset($data['level'])) {
            $level = (int) $data['level'];
            $out['level'] = in_array($level, [1, 2, 3, 4, 5, 6], true) ? $level : 2;
        }

        if ($type === 'quote') {
            $caption = TextSanitizer::text((string) ($data['caption'] ?? ''), Limits::MAX_CAPTION);
            if ($caption !== '') {
                $out['caption'] = $caption;
            }
        }

        return $out;
    }
}
