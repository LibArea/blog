<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Sanitizer;

/** Правило очистки одного типа блока EditorJS (или нескольких родственных). */
interface BlockRule
{
    public function supports(string $type): bool;

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    public function sanitize(string $type, array $data): ?array;
}
