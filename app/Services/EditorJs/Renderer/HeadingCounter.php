<?php

declare(strict_types=1);

namespace App\Services\EditorJs\Renderer;

/**
 * Счётчик заголовков документа: анкоры оглавления (`sec-N`) совпадают
 * с id в HTML.
 */
final class HeadingCounter
{
    private int $value = 0;

    public function next(): int
    {
        return ++$this->value;
    }

    public function reset(): void
    {
        $this->value = 0;
    }
}
