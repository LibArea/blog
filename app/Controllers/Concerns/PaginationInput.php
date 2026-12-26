<?php

declare(strict_types=1);

namespace App\Controllers\Concerns;

/**
 * Разбор параметров пагинации: номер страницы из запроса и размер страницы
 * из настройки сайта. Единая точка, чтобы листинги и админ-списки не расходились.
 */
trait PaginationInput
{
    /** Номер страницы из параметра `page` (минимум 1). */
    protected function pageNumber(): int
    {
        return max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
    }

    /** Записей на страницу из настройки `site.posts_per_page` (минимум 1). */
    protected function postsPerPage(): int
    {
        return max(1, (int) $this->container->typedSettings()->get('site.posts_per_page', 10));
    }
}
