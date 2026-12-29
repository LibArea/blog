<?php

declare(strict_types=1);

namespace Plugins\Feeds;

use App\Bootstrap\BaseContainer;
use App\Models\EntryContent;
use App\Services\Http\Url;
use App\Services\Plugins\PluginController;
use App\Services\Plugins\PluginText;
use App\Services\Security\Gate;

/**
 * Личные страницы автора в социальном плагине:
 * «Мои записи» (`/feeds/my-posts`) и «Статистика» (`/feeds/stats`).
 *
 * Не зависят от плагина публикации с фронта: он лишь даёт ссылку на
 * редактирование, если включён. Без него управление остаётся в админке.
 */
final class UserContentController extends PluginController
{
    private const LABEL_KEYS = [
        'nav_write',
        'home',
        'auth_notice_title',
        'auth_notice_text',
        'login',
        'no_rights_title',
        'no_rights_text',
        'my_posts_title',
        'my_posts_intro',
        'my_empty',
        'my_posts_col_actions',
        'badge_draft',
        'badge_published',
        'badge_scheduled',
        'edit',
        'open',
        'preview',
        'delete',
        'delete_confirm',
        'pager_prev',
        'pager_next',
        'pager_info',
        'stats_title',
        'stats_intro',
        'stats_posts_title',
        'stat_all',
        'stat_published',
        'stat_draft',
        'stat_scheduled',
        'stat_views',
        'stats_col_post',
        'stats_col_status',
        'stats_col_views',
        'stats_col_comments',
        'stats_col_reactions',
        'stats_col_date',
    ];

    protected function pluginSlug(): string
    {
        return 'feeds';
    }

    /** Полный список записей автора: /feeds/my-posts. */
    public function posts(): string
    {
        $user = $this->requireAuthor();
        if (is_string($user)) {
            return $user;
        }

        $labels = $this->labels();
        $userId = (int) ($user['id'] ?? 0);
        $limit = 20;
        $page = max(1, (int) ($this->request()->get('page')?->asPositiveInt() ?? 1));

        [$rows, $total] = BaseContainer::instance()->entryAdminQuery()->adminPage('post', '', 'all', $limit, ($page - 1) * $limit, $userId);
        $pages = max(1, (int) ceil($total / $limit));
        if ($page > $pages) {
            $page = $pages;
            [$rows, $total] = BaseContainer::instance()->entryAdminQuery()->adminPage('post', '', 'all', $limit, ($page - 1) * $limit, $userId);
        }

        $frontendActive = $this->frontendPostsActive();

        return $this->renderPage('my-posts', array_merge($this->pageData($labels), [
            'title' => $labels['my_posts_title'],
            'heading' => $labels['my_posts_title'],
            'intro' => $labels['my_posts_intro'],
            'wide_content' => true,
            'seo' => [
                'title' => $labels['my_posts_title'],
                'description' => $labels['my_posts_intro'],
                'robots' => 'noindex, nofollow',
            ],
            'my_posts_all' => $this->postsForList($rows, $frontendActive),
            'pager' => ['page' => $page, 'pages' => $pages, 'total' => $total],
        ]));
    }

    /** Статистика записей автора: /feeds/stats. */
    public function stats(): string
    {
        $user = $this->requireAuthor();
        if (is_string($user)) {
            return $user;
        }

        $labels = $this->labels();
        $userId = (int) ($user['id'] ?? 0);
        $limit = 20;
        $page = max(1, (int) ($this->request()->get('page')?->asPositiveInt() ?? 1));

        [$rows, $total] = BaseContainer::instance()->entryAdminQuery()->adminPage('post', '', 'all', $limit, ($page - 1) * $limit, $userId);
        $pages = max(1, (int) ceil($total / $limit));
        if ($page > $pages) {
            $page = $pages;
            [$rows, $total] = BaseContainer::instance()->entryAdminQuery()->adminPage('post', '', 'all', $limit, ($page - 1) * $limit, $userId);
        }

        $counts = BaseContainer::instance()->entryAdminQuery()->adminCounts('post', $userId);
        $frontendActive = $this->frontendPostsActive();

        return $this->renderPage('stats', array_merge($this->pageData($labels), [
            'title' => $labels['stats_title'],
            'heading' => $labels['stats_title'],
            'intro' => $labels['stats_intro'],
            'wide_content' => true,
            'seo' => [
                'title' => $labels['stats_title'],
                'description' => $labels['stats_intro'],
                'robots' => 'noindex, nofollow',
            ],
            'stats' => [
                'all' => (int) ($counts['all'] ?? 0),
                'published' => (int) ($counts['published'] ?? 0),
                'draft' => (int) ($counts['draft'] ?? 0),
                'scheduled' => (int) ($counts['scheduled'] ?? 0),
                'views' => BaseContainer::instance()->entryStats()->totalViews($userId),
            ],
            'stats_posts' => $this->postsForList(EntryContent::decorate($rows, $user), $frontendActive),
            'pager' => ['page' => $page, 'pages' => $pages, 'total' => $total],
        ]));
    }

    /**
     * Пользователь с правом публикации или страница-уведомление.
     *
     * @return array<string, mixed>|string
     */
    private function requireAuthor(): array|string
    {
        $labels = $this->labels();

        return $this->authorizeUser(
            fn (array $user): bool => $this->canPublish($user),
            function (?array $user) use ($labels): string {
                $loggedIn = $user !== null;
                $title = $loggedIn ? $labels['no_rights_title'] : $labels['auth_notice_title'];

                return $this->renderPage('notice', [
                    'logged_in' => $loggedIn,
                    'can_publish' => false,
                    'title' => $title,
                    'heading' => $title,
                    'intro' => $loggedIn ? $labels['no_rights_text'] : $labels['auth_notice_text'],
                    'seo' => ['title' => $title, 'description' => '', 'robots' => 'noindex, nofollow'],
                ]);
            }
        );
    }

    /** @param array<string, mixed> $user */
    private function canPublish(array $user): bool
    {
        $id = (int) ($user['id'] ?? 0);

        return $id > 0
            && (Gate::allows($id, 'content.create', $user) || Gate::allows($id, 'content.edit', $user));
    }

    private function frontendPostsActive(): bool
    {
        try {
            return BaseContainer::instance()->plugins()->isActive('frontend-posts');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function postsForList(array $rows, bool $frontendActive): array
    {
        $entries = [];

        foreach ($rows as $row) {
            $status = (string) ($row['status'] ?? 'draft');
            $id = (int) ($row['id'] ?? 0);
            $entries[] = [
                'id' => $id,
                'title' => (string) ($row['title'] ?? ''),
                'slug' => (string) ($row['slug'] ?? ''),
                'status' => $status,
                'scheduled' => $status === 'published' && $this->isScheduledRow($row),
                'published_at' => (string) ($row['published_at'] ?? ''),
                'created_at' => (string) ($row['created_at'] ?? ''),
                'preview_url' => $id > 0 ? BaseContainer::instance()->entry()->previewUrl($id) : '',
                'edit_url' => $id > 0 ? $this->editUrl($id, $frontendActive) : '',
                'delete_url' => $id > 0 && $frontendActive
                    ? route('plugin.frontend-posts.delete', ['id' => $id], 'post')
                    : '',
                'views' => (int) ($row['views'] ?? 0),
                'comments' => (int) ($row['comments_count'] ?? 0),
                'reactions' => (int) ($row['reactions_count'] ?? 0),
            ];
        }

        return $entries;
    }

    private function editUrl(int $id, bool $frontendActive): string
    {
        if ($frontendActive) {
            return route('plugin.frontend-posts.edit', ['id' => $id]);
        }

        return route('admin.entries.edit', ['id' => $id]);
    }

    /** @param array<string, mixed> $row */
    private function isScheduledRow(array $row): bool
    {
        $publishedAt = (string) ($row['published_at'] ?? '');
        if ($publishedAt === '') {
            return false;
        }

        $timestamp = strtotime($publishedAt);

        return $timestamp !== false && $timestamp > time();
    }

    /**
     * @param array<string, string> $labels
     * @return array<string, mixed>
     */
    private function pageData(array $labels): array
    {
        $frontendActive = $this->frontendPostsActive();

        return [
            'labels' => $labels,
            'csrf' => $this->csrfToken(),
            'write_url' => $frontendActive ? route('plugin.frontend-posts.index') : '',
            'posts_url' => route('plugin.feeds.posts'),
            'stats_url' => route('plugin.feeds.stats'),
            'latest_url' => Url::content('/') . '?sort=latest',
            'hide_sidebar' => true,
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function renderPage(string $template, array $params = []): string
    {
        $labels = $params['labels'] ?? $this->labels();

        return $this->renderPlugin($template, array_merge([
            'labels' => $labels,
            'title' => '',
            'heading' => '',
            'intro' => '',
            'seo' => ['title' => '', 'description' => '', 'robots' => 'noindex, nofollow'],
            'csrf' => $this->csrfToken(),
            'logged_in' => true,
            'can_publish' => true,
            'write_url' => '',
            'posts_url' => '',
            'stats_url' => '',
            'latest_url' => '',
            'hide_sidebar' => true,
        ], $params));
    }

    /** @return array<string, string> */
    private function labels(): array
    {
        $labels = [];
        foreach (self::LABEL_KEYS as $key) {
            $labels[$key] = PluginText::translate('feeds', 'plugin.feeds.' . $key);
        }

        return $labels;
    }
}
