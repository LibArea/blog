<?php

declare(strict_types=1);

namespace App\Controllers\Concerns;

use App\Services\Hooks\Hooks;

/**
 * Единая точка применения фильтра seo.description.
 *
 * Плагину нужно уметь переписать meta description конкретной страницы
 * (добавить хвост вроде «— блог компании», подставить шаблон для записей
 * без своего описания). Без общей точки каждый контроллер пришлось бы
 * править отдельно, а плагин не знал бы, куда цепляться.
 */
trait FiltersSeo
{
    /**
     * Прогнать строку через фильтр seo.description.
     *
     * @param array<string, mixed> $context Что именно рендерится: 'type' => post|page|home|category|tag|archive|author|search
     */
    protected function seoDescription(string $description, array $context = []): string
    {
        return (string) $this->container->hooks()->applyFilters(Hooks::FILTER_SEO_DESCRIPTION, $description, $context);
    }

    /**
     * Прогнать массив seo через фильтр seo.description.
     *
     * @param array<string, mixed> $seo Поля title, description, image, robots
     * @param array<string, mixed> $context Что именно рендерится: 'type' => post|page|home|category|tag|archive|author|search
     * @return array<string, mixed>
     */
    protected function filterSeo(array $seo, array $context = []): array
    {
        if (!array_key_exists('description', $seo)) {
            return $seo;
        }

        $seo['description'] = $this->seoDescription((string) $seo['description'], $context);

        return $seo;
    }
}
