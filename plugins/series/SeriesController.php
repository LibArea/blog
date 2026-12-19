<?php

declare(strict_types=1);

namespace Plugins\Series;

use App\Bootstrap\BaseContainer;
use App\Services\Plugins\PluginText;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Страница серии: /series/{slug}.
 *
 * Список частей собирает Plugin::parts(), поэтому страница и блок на записи
 * всегда показывают одно и то же и не расходятся по порядку.
 */
final class SeriesController extends Controller
{
    public function show(string $slug): string
    {
        $slug = trim($slug);
        $parts = $slug === '' ? [] : Plugin::parts($slug);

        if ($parts === []) {
            throw new Http404NotFoundException(PluginText::translate('series', 'plugin.series.not_found'));
        }

        $title = Plugin::seriesTitle($slug);

        return BaseContainer::instance()->viewFinder()->render('@plugin-series/page', [
            'title' => $title,
            'series_title' => $title,
            'slug' => $slug,
            'parts' => $parts,
            'seo' => [
                'title' => $title,
                'description' => PluginText::translate('series', 'plugin.series.seo_description', ['title' => $title, 'count' => count($parts)]),
            ],
        ]);
    }
}
