<?php

declare(strict_types=1);

namespace App\Services\Pagination;

/**
 * Номера страниц и смещения в одном месте.
 *
 * Раньше `last_page` считался выражением `max(1, (int) ceil($total / $perPage))`
 * в десятке контроллеров, а «страница за пределами списка» обрабатывалась
 * вручную в двух — с повторным запросом и без гарантии, что код не забудут
 * поправить в третьем. Здесь же приводится и `limit` из запроса: он не должен
 * уходить в SQL без верхней границы.
 */
final class Paginator
{
    public const DEFAULT_LIMIT = 20;

    public const MAX_LIMIT = 100;

    private function __construct(
        private readonly int $page,
        private readonly int $perPage,
        private readonly int $total,
    ) {
    }

    /**
     * Загрузить страницу выборки, не выходя за последнюю.
     *
     * Колбэк получает уже проверенные limit и offset и возвращает
     * `[строки, всего]`. Если запрошена страница за пределами списка,
     * выборка повторяется с корректным смещением — ровно один раз.
     *
     * @param callable(int, int): array{0: array<int, array<string, mixed>>, 1: int} $fetch
     * @return array{0: self, 1: array<int, array<string, mixed>>}
     */
    public static function load(int $page, int $perPage, callable $fetch): array
    {
        $perPage = max(1, $perPage);
        $page = max(1, $page);

        [$rows, $total] = $fetch($perPage, ($page - 1) * $perPage);
        $total = max(0, (int) $total);

        $lastPage = self::lastPageFor($total, $perPage);

        if ($page > $lastPage) {
            $page = $lastPage;
            [$rows, $total] = $fetch($perPage, ($page - 1) * $perPage);
            $rows = (array) $rows;
            $total = max(0, (int) $total);
        }

        return [new self($page, $perPage, $total), (array) $rows];
    }

    /** Страница по уже известному количеству строк; выход за список клампится. */
    public static function forTotal(int $page, int $perPage, int $total): self
    {
        $perPage = max(1, $perPage);
        $total = max(0, $total);
        $page = min(max(1, $page), self::lastPageFor($total, $perPage));

        return new self($page, $perPage, $total);
    }

    /** Сколько всего страниц (минимум одна — пустой список тоже страница). */
    public static function lastPageFor(int $total, int $perPage): int
    {
        return max(1, (int) ceil(max(0, $total) / max(1, $perPage)));
    }

    /**
     * Привести limit из запроса к разумным границам.
     *
     * Ноль, отрицательное число и «хочу миллион» превращаются в понятные
     * значения; вызывающая сторона избавлена от собственных проверок.
     */
    public static function clampLimit(int $value, int $default = self::DEFAULT_LIMIT, int $max = self::MAX_LIMIT): int
    {
        $max = max(1, $max);
        $default = max(1, min($max, $default));

        return $value <= 0 ? $default : min($value, $max);
    }

    /** Первая страница списка — для случаев, когда параметра в запросе нет. */
    public static function firstPage(): self
    {
        return new self(1, 1, 0);
    }

    public function page(): int
    {
        return $this->page;
    }

    public function perPage(): int
    {
        return $this->perPage;
    }

    public function total(): int
    {
        return $this->total;
    }

    public function lastPage(): int
    {
        return self::lastPageFor($this->total, $this->perPage);
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    /**
     * Массив для шаблона: pager.page, pager.last_page, pager.total.
     *
     * @return array{page: int, last_page: int, total: int}
     */
    public function toArray(): array
    {
        return [
            'page' => $this->page,
            'last_page' => $this->lastPage(),
            'total' => $this->total,
        ];
    }
}
