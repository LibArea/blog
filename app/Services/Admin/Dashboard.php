<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Models\Comment;
use App\Models\ContactMessage;
use App\Models\Media;
use App\Models\PostAdminQuery;
use App\Models\PostStats;
use App\Models\PostViewDaily;
use App\Models\UserQuery;
use App\Models\Webmention;
use App\Services\Backup\BackupService;
use App\Services\Backup\S3Storage;
use App\Services\Health\Readiness;
use App\Services\Maintenance\Maintenance;
use App\Services\System\Version;

/**
 * Данные главной страницы админки: сводка, активность и «что требует внимания».
 *
 * Отдельный сервис, а не контроллер: страницу собирают несколько виджетов,
 * и каждый должен получать готовые числа, а не тянуть SQL в шаблоне.
 */
final class Dashboard
{
    /** Сколько дней показывать в графике активности. */
    public const ACTIVITY_DAYS = 14;

    /** Автор, если роль видит только свои записи; null — все. */
    public function __construct(private readonly ?int $authorId = null)
    {
    }

    /**
     * Сводка по разделам.
     *
     * @return array{
     *   posts: array{all:int,published:int,scheduled:int,draft:int,deleted:int},
     *   comments: array{pending:int,approved:int,spam:int,total:int,deleted:int},
     *   users: array{total:int,active:int,banned:int},
     *   media: int,
     *   messages: array{total:int,unread:int},
     *   webmentions: int,
     *   views: array{total:int,today:int,week:int}
     * }
     */
    public function summary(): array
    {
        $posts = PostAdminQuery::adminCounts('post', $this->authorId);
        $comments = Comment::counts();

        $total = 0;
        foreach ($comments as $count) {
            $total += (int) $count;
        }

        return [
            'posts' => [
                'all' => (int) ($posts['all'] ?? 0),
                'published' => (int) ($posts['published'] ?? 0),
                'scheduled' => (int) ($posts['scheduled'] ?? 0),
                'draft' => (int) ($posts['draft'] ?? 0),
                'deleted' => (int) ($posts['deleted'] ?? 0),
            ],
            'comments' => [
                'pending' => (int) ($comments['pending'] ?? 0),
                'approved' => (int) ($comments['approved'] ?? 0),
                'spam' => (int) ($comments['spam'] ?? 0),
                'total' => $total,
                'deleted' => Comment::countDeleted(),
            ],
            'users' => $this->users(),
            'media' => Media::count(),
            'messages' => [
                'total' => ContactMessage::countAll(),
                'unread' => ContactMessage::countUnread(),
            ],
            'webmentions' => Webmention::countPending(),
            'questions' => $this->questions($this->authorId),
            'views' => $this->views(),
        ];
    }

    /**
     * Просмотры записей: всего из posts.views, за сегодня и 7 дней из post_views_daily.
     *
     * @return array{total:int,today:int,week:int}
     */
    private function views(): array
    {
        $today = date('Y-m-d');
        $weekStart = (new \DateTimeImmutable('today'))->modify('-6 days')->format('Y-m-d');

        $total = PostStats::totalViews($this->authorId);
        $daily = PostViewDaily::summary($today, $weekStart, $this->authorId);

        return [
            'total' => $total,
            'today' => $daily['today'],
            'week' => $daily['week'],
        ];
    }

    /**
     * Вопросы читателей: всего, ждут проверки, опубликованы.
     *
     * @return array{total:int,pending:int,published:int}
     */
    private function questions(?int $authorId = null): array
    {
        return PostStats::questionCounts($authorId);
    }
    /**
     * Публикации и комментарии по дням за последние N дней.
     *
     * Дни без событий возвращаются с нулями: иначе график «сжимается»
     * и провал в активности выглядит как непрерывная работа.
     *
     * @return list<array{date:string,label:string,posts:int,comments:int,views:int,height_posts:int,height_comments:int,height_views:int}>
     */
    public function activity(int $days = self::ACTIVITY_DAYS): array
    {
        $days = max(1, min(60, $days));
        $from = (new \DateTimeImmutable('today'))->modify('-' . ($days - 1) . ' days');

        $posts = PostStats::publishedByDay($from->format('Y-m-d'), $this->authorId);
        $comments = Comment::countsByDay($from->format('Y-m-d'));
        $views = PostViewDaily::byDay($from->format('Y-m-d'), $this->authorId);

        // Одна шкала для постов и комментариев: иначе один пост и один комментарий
        // выглядят одинаково высокими и график врёт о соотношении.
        $max = max(1, ...array_values($posts ?: [0]), ...array_values($comments ?: [0]));
        // Просмотры обычно на порядки больше публикаций — для них отдельная шкала.
        $maxViews = max(1, ...array_values($views ?: [0]));

        $result = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $from->modify('+' . $i . ' days');
            $key = $date->format('Y-m-d');
            $postCount = $posts[$key] ?? 0;
            $commentCount = $comments[$key] ?? 0;
            $viewCount = $views[$key] ?? 0;

            $result[] = [
                'date' => $key,
                'label' => $date->format('d.m'),
                'posts' => $postCount,
                'comments' => $commentCount,
                'views' => $viewCount,
                'height_posts' => (int) round($postCount / $max * 100),
                'height_comments' => (int) round($commentCount / $max * 100),
                'height_views' => (int) round($viewCount / $maxViews * 100),
            ];
        }

        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recentComments(int $limit = 5): array
    {
        return Comment::forAdmin(null, max(1, $limit));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recentPosts(int $limit = 5): array
    {
        return $this->withAdminUrl(PostStats::recentForAdmin(max(1, $limit), $this->authorId));
    }

    /**
     * Ссылка на редактор записи по её типу: /admin/posts, /admin/pages,
     * /admin/type/{type} и т. п. Раздел статей не должен открывать чужой тип.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function withAdminUrl(array $rows): array
    {
        foreach ($rows as &$row) {
            $base = \App\Services\Content\PostTypes::adminUrl((string) ($row['type'] ?? 'post')) ?? route('admin.posts.index');
            $row['admin_url'] = rtrim($base, '/') . '/' . (int) ($row['id'] ?? 0) . '/edit';
        }
        unset($row);

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function recentMessages(int $limit = 5): array
    {
        return ContactMessage::latest(max(1, $limit));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function scheduled(int $days = 7, int $limit = 5): array
    {
        return $this->withAdminUrl(
            PostAdminQuery::scheduledUpcoming($days, max(1, $limit), $this->authorId)
        );
    }

    /**
     * Состояние системы для нижнего блока.
     *
     * @return array{engine:string,schema:?string,schema_date:?string,backup_at:int,cron_at:int,errors:int,warnings:int}
     */
    public function system(): array
    {
        $checks = (new Readiness())->checks();

        $errors = 0;
        $warnings = 0;
        foreach ($checks as $check) {
            if ($check['ok']) {
                continue;
            }
            if ($check['severity'] === 'error') {
                $errors++;
            } else {
                $warnings++;
            }
        }

        $root = dirname(__DIR__, 3);

        return [
            'engine' => Version::current(),
            'schema' => Version::schema(),
            'schema_date' => Version::schemaDate(Version::schema()),
            'backup_at' => (new BackupService($root))->lastBackupAt(),
            'backup_s3' => S3Storage::configured(),
            'backup_s3_keep' => S3Storage::configured() ? (int) \App\Repositories\SettingsLocator::get()->get('backup.s3_keep', '7') : 0,
            'cron_at' => (new Maintenance())->lastRunAt(),
            'errors' => $errors,
            'warnings' => $warnings,
        ];
    }

    /** @return array{total:int,active:int,banned:int} */
    private function users(): array
    {
        $summary = UserQuery::summary();

        return [
            'total' => $summary['total'],
            'active' => $summary['active'],
            'banned' => UserQuery::countBanned(),
        ];
    }
}
