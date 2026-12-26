<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Taxonomy;
use App\Controllers\Concerns\FiltersSeo;
use App\Controllers\Concerns\Translates;
use Hleb\Base\Controller;

/**
 * Подписка на новые записи без писем: адреса лент и короткая инструкция.
 *
 * Рассылки на сайте нет — читатель подписывается на RSS/JSON Feed
 * в своей программе, агрегаторе или боте.
 */final class SubscribeController extends Controller
{
    use FiltersSeo;
    use Translates;


    public function show(): string
    {
        $categories = [];
        foreach ($this->container->taxonomy()->all(Taxonomy::CATEGORY) as $category) {
            if ((int) ($category['cnt'] ?? 0) < 1) {
                continue;
            }
            $categories[] = [
                'name' => (string) ($category['name'] ?? ''),
                'slug' => (string) ($category['slug'] ?? ''),
            ];
        }

        return $this->container->viewFinder()->render('blog/subscribe', [
            'title' => $this->t('subscribe.title'),
            'seo' => [
                'title' => $this->t('subscribe.title'),
                'description' => $this->seoDescription($this->t('subscribe.meta_description'), ['type' => 'subscribe']),
            ],
            'categories' => $categories,
        ]);
    }
}
