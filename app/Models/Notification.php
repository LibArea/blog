<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\Database;

/**
 * Уведомления на сайте.
 *
 * Адресные события — по строке на получателя; ролевые (модерация)
 * агрегируются в одну непрочитанную строку с количеством.
 */
final class Notification
{
    private const TABLE = 'notifications';

    private const COLUMNS = '`id`, `user_id`, `type`, `actor_id`, `target_type`, `target_id`, `url`, `data_json`, `read_at`, `created_at`';

    /** Ответ на ваш комментарий. */
    public const REPLY = 'comment.reply';

    /** Новый ответ в ветке, за которой следит пользователь. */
    public const THREAD_REPLY = 'comment.thread_reply';

    /** Новый комментарий к вашей статье. */
    public const POST_COMMENT = 'post.comment';

    /** Ваш комментарий одобрен. */
    public const APPROVED = 'comment.approved';

    /** Ваш комментарий отмечен лучшим ответом. */
    public const COMMENT_BEST = 'comment.best';

    /** Комментарии ждут модерации (ролевое, агрегируется). */
    public const PENDING_COMMENTS = 'comment.pending';

    /** Webmention ждут модерации (ролевое, агрегируется). */
    public const PENDING_WEBMENTIONS = 'webmention.pending';

    /** Ваш пост упомянули на другом сайте. */
    public const WEBMENTION = 'webmention.received';

    /** Новый вопрос читателя ждёт проверки (ролевое, агрегируется). */
    public const QUESTION_PENDING = 'question.pending';

    /** Автор ответил на вопрос читателя (адресное). */
    public const QUESTION_ANSWERED = 'question.answered';

    /** Сообщение с формы обратной связи (ролевое). */
    public const CONTACT_MESSAGE = 'contact.message';

    /** Не удалось создать резервную копию (ролевое, агрегируется). */
    public const SYSTEM_BACKUP = 'system.backup_failed';

    /** Сбой обслуживания (ролевое, агрегируется). */
    public const SYSTEM_MAINTENANCE = 'system.maintenance_failed';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Добавить адресное уведомление.
     *
     * @param array<string, mixed> $data произвольные данные для шаблона
     */
    public function add(
        int $userId,
        string $type,
        string $url,
        array $data = [],
        ?int $actorId = null,
        ?string $targetType = null,
        ?int $targetId = null
    ): void {
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->db->run(
            "INSERT INTO `" . self::TABLE . "`
             (`user_id`, `type`, `actor_id`, `target_type`, `target_id`, `url`, `data_json`, `created_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())",
            [$userId, $type, $actorId, $targetType, $targetId, mb_substr($url, 0, 500), $encoded === false ? null : $encoded]
        );
    }

    /**
     * Агрегированное ролевое уведомление: обновляет непрочитанную строку,
     * увеличивая счётчик, или создаёт новую.
     *
     * @param array<string, mixed> $data
     */
    public function bumpAggregate(int $userId, string $type, string $url, array $data = []): void
    {
        $existing = $this->db->run(
            "SELECT `id`, `data_json` FROM `" . self::TABLE . "`
             WHERE `user_id` = ? AND `type` = ? AND `read_at` IS NULL AND `target_id` IS NULL
             ORDER BY `id` DESC LIMIT 1",
            [$userId, $type]
        )->fetch();

        if (is_array($existing)) {
            $current = json_decode((string) ($existing['data_json'] ?? ''), true);
            $count = (int) (is_array($current) ? ($current['count'] ?? 1) : 1);
            $data['count'] = $count + 1;

            $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->db->run(
                "UPDATE `" . self::TABLE . "` SET `data_json` = ?, `url` = ?, `created_at` = NOW() WHERE `id` = ?",
                [$encoded === false ? null : $encoded, mb_substr($url, 0, 500), (int) $existing['id']]
            );

            return;
        }

        $data['count'] = 1;
        $this->add($userId, $type, $url, $data);
    }

    public function unreadCount(int $userId): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "` WHERE `user_id` = ? AND `read_at` IS NULL",
            [$userId]
        )->fetchColumn();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function latest(int $userId, int $limit = 30, int $offset = 0): array
    {
        $rows = $this->db->run(
            "SELECT " . self::COLUMNS . " FROM `" . self::TABLE . "`
             WHERE `user_id` = ?
             ORDER BY `created_at` DESC, `id` DESC
             LIMIT ? OFFSET ?",
            [$userId, $limit, $offset]
        )->fetchAll();

        return array_map(static function (array $row): array {
            $data = json_decode((string) ($row['data_json'] ?? ''), true);
            $row['data'] = is_array($data) ? $data : [];

            return $row;
        }, (array) $rows);
    }

    public function countForUser(int $userId): int
    {
        return (int) $this->db->run(
            "SELECT COUNT(*) FROM `" . self::TABLE . "` WHERE `user_id` = ?",
            [$userId]
        )->fetchColumn();
    }

    public function markAllRead(int $userId): int
    {
        $statement = $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `read_at` = NOW() WHERE `user_id` = ? AND `read_at` IS NULL",
            [$userId]
        );

        return $statement->rowCount();
    }

    /** Отметить одно уведомление прочитанным (только своё). */
    public function markRead(int $userId, int $id): bool
    {
        $statement = $this->db->run(
            "UPDATE `" . self::TABLE . "` SET `read_at` = NOW()
             WHERE `id` = ? AND `user_id` = ? AND `read_at` IS NULL",
            [$id, $userId]
        );

        return $statement->rowCount() > 0;
    }

    /**
     * Своё уведомление по id — для перехода по ссылке.
     *
     * @return array<string, mixed>|null
     */
    public function findForUser(int $userId, int $id): ?array
    {
        $row = $this->db->run(
            "SELECT `id`, `url`, `target_type`, `target_id` FROM `" . self::TABLE . "` WHERE `id` = ? AND `user_id` = ? LIMIT 1",
            [$id, $userId]
        )->fetch();

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Безопасный адрес перехода из уведомления: только локальный путь.
     *
     * Внешние ссылки, протоколы и обратные слэши отбрасываются — уведомление
     * не должно превращаться в открытый редирект. Якорь (#comment-12) сохраняется.
     */
    public static function safeUrl(string $url): string
    {
        $url = trim($url);

        if ($url === '' || $url[0] !== '/' || str_starts_with($url, '//')) {
            return route('notifications.index');
        }

        if (preg_match('~[\x00-\x1F\x7F\\\\]~', $url) === 1) {
            return route('notifications.index');
        }

        return $url;
    }

    /**
     * Удалить старые уведомления: прочитанные и совсем древние непрочитанные.
     */
    public function purge(int $readDays = 90, int $unreadDays = 180): int
    {
        $removed = 0;

        $removed += $this->db->run(
            "DELETE FROM `" . self::TABLE . "`
             WHERE `read_at` IS NOT NULL AND `read_at` < DATE_SUB(NOW(), INTERVAL ? DAY)",
            [$readDays]
        )->rowCount();

        $removed += $this->db->run(
            "DELETE FROM `" . self::TABLE . "`
             WHERE `read_at` IS NULL AND `created_at` < DATE_SUB(NOW(), INTERVAL ? DAY)",
            [$unreadDays]
        )->rowCount();

        return $removed;
    }
}
