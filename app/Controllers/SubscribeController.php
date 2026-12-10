<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Taxonomy;
use App\Services\I18n\TranslatorService;
use Hleb\Base\Controller;

/**
 * Подписка на новые записи без писем: адреса лент и короткая инструкция.
 *
 * Рассылки на сайте нет — читатель подписывается на RSS/JSON Feed
 * в своей программе, агрегаторе или боте.
 */
final class SubscribeController extends Controller
{
    /**
     * Перевод строки интерфейса.
     *
     * @param array<string, scalar> $params
     */
    private function t(string $key, array $params = []): string
    {
        return TranslatorService::instance()->t($key, $params);
    }

    public function show(): string
    {
        $categories = [];
        foreach (Taxonomy::all(Taxonomy::CATEGORY) as $category) {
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
                'description' => $this->t('subscribe.meta_description'),
            ],
            'categories' => $categories,
        ]);
    }
}
