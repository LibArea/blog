<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Auth\AuthService;
use App\Services\Security\ContentPolicy;
use Hleb\Base\Controller;

/**
 * Главная страница админки: сводка, активность, ожидающие модерации
 * и состояние системы. Список записей переехал в /admin/entries.
 */
final class DashboardController extends Controller
{
    use AdminHelpers;

    public function index(): string
    {
        // Без права на чужие записи дашборд считает только свои.
        $userId = (int) ($this->container->auth())->id();
        $authorId = $this->container->contentPolicy()->canManageType('post', $userId) ? null : $userId;
        $service = $this->container->dashboardService($authorId);

        return $this->adminRender('admin/dashboard', [
            'title' => $this->t('dashboard.title'),
            'active' => 'dashboard',
            'summary' => $service->summary(),
            'activity' => $service->activity(),
            'recent_comments' => $service->recentComments(5),
            'recent_entries' => $service->recentEntries(5),
            'recent_posts' => $service->recentEntries(5),
            'recent_messages' => $service->recentMessages(4),
            'scheduled' => $service->scheduled(7, 4),
            'system' => $service->system(),
            'legalNeedsPolicy' => $this->container->legalPages()->needsPolicy(),
            'privacyPage' => $this->container->legalPages()->privacyPage(),
        ]);
    }
}
