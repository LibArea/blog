<?php

declare(strict_types=1);

namespace App\Services\Feed;

/**
 * Провайдер главной ленты.
 *
 * Ядро больше не знает, «как сортировать»: оно спрашивает провайдера по id.
 * Плагин регистрирует свой провайдер в `register()` через `FeedRegistry::register()`.
 */
interface FeedProvider
{
    /** Идентификатор для `?sort=`: латиница, цифры, дефис, до 32 символов. */
    public function id(): string;

    /** Подпись: ключ перевода (`feed.hot`) или готовый текст. */
    public function label(): string;

    /**
     * Одна страница ленты: записи и общее количество.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    public function page(int $limit, int $offset): array;

    /** Порядок в списке провайдеров: меньше — раньше. */
    public function priority(): int;
}
