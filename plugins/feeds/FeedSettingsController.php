<?php

declare(strict_types=1);

namespace Plugins\Feeds;

use App\Services\Http\Url;
use App\Services\Images\ImageProcessor;
use App\Services\Plugins\PluginController;
use App\Services\Settings\BlogMode;

/**
 * JSON-список авторов для окна «Настройка ленты».
 *
 * GET /feeds/authors?q=...&page=1
 */
final class FeedSettingsController extends PluginController
{
    protected function pluginSlug(): string
    {
        return 'feeds';
    }

    public function authors(): string
    {
        $user = $this->currentUser();
        $userId = is_array($user) ? (int) ($user['id'] ?? 0) : 0;
        if ($userId < 1) {
            return $this->json(['ok' => false, 'error' => 'auth'], 401);
        }
        if (!BlogMode::isCollective()) {
            return $this->json(['ok' => false, 'error' => 'disabled'], 403);
        }

        $query = trim((string) ($this->request()->get('q')?->asString() ?? ''));
        if (mb_strlen($query) > 100) {
            $query = mb_substr($query, 0, 100);
        }
        $page = max(1, (int) ($this->request()->get('page')?->asPositiveInt() ?? 1));

        $result = (new SubscriptionService($this->container->subscription()))->authorsPage($userId, $query, $page, 20);

        $items = [];
        foreach ($result['items'] as $item) {
            $avatarPath = $item['avatar_path'];
            $items[] = [
                'id' => $item['id'],
                'username' => $item['username'],
                'author_url' => Url::author($item['username']),
                'avatar_url' => $avatarPath !== null ? ImageProcessor::variantPath($avatarPath, 96) : null,
                'posts_count' => $item['posts_count'],
                'subscribed' => $item['subscribed'],
                'subscribe_url' => plugin_route('feeds.subscribe', ['author_id' => $item['id']], 'post'),
                'unsubscribe_url' => plugin_route('feeds.unsubscribe', ['author_id' => $item['id']], 'post'),
            ];
        }

        return $this->json([
            'ok' => true,
            'items' => $items,
            'page' => $result['page'],
            'pages' => $result['pages'],
            'total' => $result['total'],
            'has_more' => $result['has_more'],
        ]);
    }
}
