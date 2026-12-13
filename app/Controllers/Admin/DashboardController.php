<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Admin\Dashboard as DashboardService;
use App\Services\Admin\LegalPages;
use App\Services\Auth\AuthService;
use App\Services\Content\PostTypes;
use App\Services\Security\Gate;
use Hleb\Base\Controller;

/**
 * Главная страница админки: сводка, активность, ожидающие модерации
 * и состояние системы. Список записей переехал в /admin/posts.
 */
final class DashboardController extends Controller
{
    use AdminHelpers;

    public function index(): string
    {
        // Без права на чужие записи дашборд считает только свои.
        $authorId = Gate::allowsCurrent(PostTypes::capability('post')) ? null : (new AuthService())->id();
        $service = new DashboardService($authorId);

        return $this->adminRender('admin/dashboard', [
            'title' => $this->t('dashboard.title'),
            'active' => 'dashboard',
            'summary' => $service->summary(),
            'activity' => $service->activity(),
            'recent_comments' => $service->recentComments(5),
            'recent_posts' => $service->recentPosts(5),
            'recent_messages' => $service->recentMessages(4),
            'scheduled' => $service->scheduled(7, 4),
            'system' => $service->system(),
            'analyticsNeedsPolicy' => LegalPages::needsPolicy(),
            'privacyPage' => LegalPages::privacyPage(),
        ]);
    }
}
