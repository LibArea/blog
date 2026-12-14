<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Renderer;

/** Рендерер одного типа блока EditorJS (или нескольких родственных). */
interface BlockRenderer
{
    public function supports(string $type): bool;

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $tunes
     */
    public function render(string $type, array $data, array $tunes): ?string;
}
