<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Sanitizer;

use App\Services\EditorJs\EmbedResolver;
use App\Services\EditorJs\TextSanitizer;

/** Блок «Встройка»: хранит только ссылку, распознанную правилами config/embeds.php. */
final class EmbedRule implements BlockRule
{
    public function __construct(private readonly ?EmbedResolver $resolver = null)
    {
    }

    public function supports(string $type): bool
    {
        return $type === 'embed';
    }

    public function sanitize(string $type, array $data): ?array
    {
        $url = TextSanitizer::url((string) ($data['url'] ?? ''));
        if ($url === '' || preg_match('#^https?://#i', $url) !== 1) {
            return null;
        }

        $embed = ($this->resolver ?? new EmbedResolver())->resolve($url);
        if ($embed === null) {
            return null;
        }

        return ['url' => $url];
    }
}
