<?php

declare(strict_types=1);

namespace App\Services\Feed;

/**
 * Лента, доступная не всем зрителям.
 *
 * Ядро и плагины скрывают такую ленту из переключателя, если она недоступна
 * текущему зрителю (например, персональная лента для гостя), а прямой запрос
 * `?sort=<id>` возвращает на ленту по умолчанию.
 */
interface ViewerAwareFeed
{
    /**
     * @param array<string, mixed>|null $viewer null — гость
     */
    public function isAvailableFor(?array $viewer): bool;
}
