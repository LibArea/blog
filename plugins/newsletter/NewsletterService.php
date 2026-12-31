<?php

declare(strict_types=1);

namespace Plugins\Newsletter;

use App\Models\Db;
use App\Models\EntryAdminQuery;
use App\Services\Content\EntryTypes;
use App\Services\Http\Url;

/**
 * Подписчики, выпуски и очередь рассылки.
 *
 * Таблицы newsletter_subscribers, newsletter_campaigns и newsletter_queue
 * создаёт миграция плагина.
 */
final class NewsletterService
{
    public function __construct(private readonly ?EntryAdminQuery $entryAdminQuery = null)
    {
    }

    public const SUB_PENDING = 'pending';
    public const SUB_CONFIRMED = 'confirmed';
    public const SUB_UNSUBSCRIBED = 'unsubscribed';

    public const CAMP_DRAFT = 'draft';
    public const CAMP_QUEUED = 'queued';
    public const CAMP_SENDING = 'sending';
    public const CAMP_SENT = 'sent';
    public const CAMP_CANCELLED = 'cancelled';
    public const CAMP_PAUSED = 'paused';

    /** Срок захвата задания обработчиком, секунды. */
    private const CLAIM_TTL = 300;

    /** Тип записи, который рассылает плагин (обычные статьи). */
    private const ENTRY_TYPE = 'post';

    /**
     * Оформить подписку: новая запись pending или повторная отправка
     * подтверждения для ожидающего/отписавшегося адреса.
     *
     * @return array{ok:bool,error:?string,subscriber:?array<string,mixed>,state:?string}
     */
    public function subscribe(string $email, ?string $locale = null, string $source = 'subscribe'): array
    {
        $email = strtolower(trim($email));
        if ($email === '' || strlen($email) > 190 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => 'invalid', 'subscriber' => null, 'state' => null];
        }

        $row = Db::run(
            'SELECT `id`, `email`, `status`, `token`, `locale`, `source`, `created_at`, `confirmed_at`, `unsubscribed_at`
             FROM newsletter_subscribers WHERE email = ? LIMIT 1',
            [$email]
        )->fetch();
        $token = bin2hex(random_bytes(24));

        if (is_array($row)) {
            if ((string) ($row['status'] ?? '') === self::SUB_CONFIRMED) {
                return ['ok' => true, 'error' => null, 'subscriber' => $row, 'state' => 'already'];
            }

            Db::run(
                'UPDATE newsletter_subscribers
                 SET status = ?, token = ?, locale = ?, source = ?, confirmed_at = NULL, unsubscribed_at = NULL
                 WHERE id = ?',
                [self::SUB_PENDING, $token, $locale, $source, (int) $row['id']]
            );

            $row['status'] = self::SUB_PENDING;
            $row['token'] = $token;

            return ['ok' => true, 'error' => null, 'subscriber' => $row, 'state' => 'pending'];
        }

        Db::run(
            'INSERT INTO newsletter_subscribers (email, status, token, locale, source, created_at)
             VALUES (?, ?, ?, ?, ?, NOW())',
            [$email, self::SUB_PENDING, $token, $locale, $source]
        );

        return [
            'ok' => true,
            'error' => null,
            'subscriber' => ['email' => $email, 'token' => $token, 'status' => self::SUB_PENDING],
            'state' => 'pending',
        ];
    }

    /** Подтвердить подписку по токену; вернуть e-mail или null. */
    public function confirm(string $token): ?string
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        $row = Db::run(
            'SELECT `id`, `email`, `status`, `token`, `locale`, `source`, `created_at`, `confirmed_at`, `unsubscribed_at`
             FROM newsletter_subscribers WHERE token = ? LIMIT 1',
            [$token]
        )->fetch();
        if (!is_array($row)) {
            return null;
        }

        if ((string) ($row['status'] ?? '') === self::SUB_CONFIRMED) {
            return (string) $row['email'];
        }

        if ((string) ($row['status'] ?? '') !== self::SUB_PENDING) {
            return null;
        }

        Db::run(
            'UPDATE newsletter_subscribers SET status = ?, confirmed_at = NOW() WHERE id = ?',
            [self::SUB_CONFIRMED, (int) $row['id']]
        );

        return (string) $row['email'];
    }

    /** Отписать по токену; вернуть e-mail или null. */
    public function unsubscribe(string $token): ?string
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        $row = Db::run(
            'SELECT `id`, `email`, `status`, `token`, `locale`, `source`, `created_at`, `confirmed_at`, `unsubscribed_at`
             FROM newsletter_subscribers WHERE token = ? LIMIT 1',
            [$token]
        )->fetch();
        if (!is_array($row)) {
            return null;
        }

        if ((string) ($row['status'] ?? '') !== self::SUB_UNSUBSCRIBED) {
            Db::run(
                'UPDATE newsletter_subscribers SET status = ?, unsubscribed_at = NOW() WHERE id = ?',
                [self::SUB_UNSUBSCRIBED, (int) $row['id']]
            );
            Db::run(
                "UPDATE newsletter_queue SET status = 'cancelled', error = 'unsubscribed'
                 WHERE subscriber_id = ? AND status = 'pending'",
                [(int) $row['id']]
            );
        }

        return (string) $row['email'];
    }

    /** @return array{confirmed:int,pending:int,unsubscribed:int} */
    public function stats(): array
    {
        $out = ['confirmed' => 0, 'pending' => 0, 'unsubscribed' => 0];
        foreach ((array) Db::run('SELECT status, COUNT(*) AS cnt FROM newsletter_subscribers GROUP BY status')->fetchAll() as $row) {
            $status = (string) ($row['status'] ?? '');
            if (isset($out[$status])) {
                $out[$status] = (int) ($row['cnt'] ?? 0);
            }
        }

        return [
            'confirmed' => (int) ($out['confirmed'] ?? 0),
            'pending' => (int) ($out['pending'] ?? 0),
            'unsubscribed' => (int) ($out['unsubscribed'] ?? 0),
        ];
    }

    /** @return list<array<string,mixed>> */
    public function subscribers(int $limit = 500): array
    {
        $limit = max(1, min(2000, $limit));

        return (array) Db::run(
            'SELECT id, email, status, locale, source, created_at, confirmed_at, unsubscribed_at
             FROM newsletter_subscribers ORDER BY id DESC LIMIT ' . $limit
        )->fetchAll();
    }

    public function deleteSubscriber(int $id): void
    {
        if ($id > 0) {
            Db::run('DELETE FROM newsletter_subscribers WHERE id = ?', [$id]);
        }
    }

    /** @return list<array<string,mixed>> */
    public function publishablePosts(int $limit = 100): array
    {
        $limit = max(1, min(300, $limit));

        // Рассылка поддерживает только обычные статьи; вопросы и прочие типы
        // с собственным маршрутом сюда не попадают.
        if (!EntryTypes::exists(self::ENTRY_TYPE) || !EntryTypes::isPublic(self::ENTRY_TYPE)) {
            return [];
        }

        return (array) Db::run(
            "SELECT id, type, title, slug, locale FROM entries
             WHERE deleted_at IS NULL AND status = 'published'
               AND type = ?
               AND (visibility IS NULL OR visibility = '' OR visibility = 'public')
               AND (password_hash IS NULL OR password_hash = '')
               AND (price IS NULL OR price = 0)
             ORDER BY COALESCE(published_at, created_at) DESC, id DESC
             LIMIT " . $limit,
            [self::ENTRY_TYPE]
        )->fetchAll();
    }

    /** @param array<string,mixed> $post */
    public function isPublishable(array $post): bool
    {
        $type = trim((string) ($post['type'] ?? self::ENTRY_TYPE));
        if ($type !== self::ENTRY_TYPE
            || !EntryTypes::exists($type)
            || !EntryTypes::isPublic($type)) {
            return false;
        }
        if ((string) ($post['status'] ?? '') !== 'published') {
            return false;
        }
        $visibility = (string) ($post['visibility'] ?? '');
        if ($visibility !== '' && $visibility !== 'public') {
            return false;
        }
        if ((string) ($post['password_hash'] ?? '') !== '') {
            return false;
        }
        if ((int) ($post['price'] ?? 0) > 0) {
            return false;
        }
        $publishedAt = (string) ($post['published_at'] ?? '');
        if ($publishedAt !== '' && strtotime($publishedAt) > time()) {
            return false;
        }
        $deletedAt = $post['deleted_at'] ?? null;
        if ($deletedAt !== null && (string) $deletedAt !== '') {
            return false;
        }

        return true;
    }

    private function adminQuery(): EntryAdminQuery
    {
        return $this->entryAdminQuery ?? new EntryAdminQuery(Db::adapter());
    }

    /** @return array{ok:bool,error:?string,id:int} */
    public function createCampaign(int $postId, int $userId): array
    {
        $post = $postId > 0 ? $this->adminQuery()->findById($postId) : null;
        if ($post === null || !$this->isPublishable($post)) {
            return ['ok' => false, 'error' => 'post', 'id' => 0];
        }

        $title = trim((string) ($post['title'] ?? ''));
        if ($title === '') {
            return ['ok' => false, 'error' => 'post', 'id' => 0];
        }

        $exists = Db::run(
            'SELECT id FROM newsletter_campaigns WHERE entry_id = ? AND status <> ? LIMIT 1',
            [$postId, self::CAMP_CANCELLED]
        )->fetchColumn();
        if ($exists) {
            return ['ok' => false, 'error' => 'exists', 'id' => 0];
        }

        Db::run(
            'INSERT INTO newsletter_campaigns (entry_id, subject, status, created_by, created_at)
             VALUES (?, ?, ?, ?, NOW())',
            [$postId, mb_substr($title, 0, 255), self::CAMP_DRAFT, $userId > 0 ? $userId : null]
        );

        return ['ok' => true, 'error' => null, 'id' => (int) Db::lastId()];
    }

    /** @return list<array<string,mixed>> */
    public function campaigns(int $limit = 100): array
    {
        $limit = max(1, min(300, $limit));

        return (array) Db::run(
            'SELECT c.`id`, c.`entry_id`, c.`subject`, c.`status`, c.`total`, c.`sent`, c.`failed`,
                    c.`created_by`, c.`created_at`, c.`started_at`, c.`finished_at`,
                    p.title AS post_title, p.slug AS post_slug, p.status AS post_status,
                    p.type AS post_type, p.locale AS post_locale
             FROM newsletter_campaigns c
             LEFT JOIN entries p ON p.id = c.entry_id
             ORDER BY c.id DESC LIMIT ' . $limit
        )->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function campaign(int $id): ?array
    {
        $row = Db::run(
            'SELECT c.`id`, c.`entry_id`, c.`subject`, c.`status`, c.`total`, c.`sent`, c.`failed`,
                    c.`created_by`, c.`created_at`, c.`started_at`, c.`finished_at`,
                    p.title AS post_title, p.slug AS post_slug, p.status AS post_status,
                    p.type AS post_type, p.locale AS post_locale
             FROM newsletter_campaigns c
             LEFT JOIN entries p ON p.id = c.entry_id
             WHERE c.id = ? LIMIT 1',
            [$id]
        )->fetch();

        return is_array($row) ? $row : null;
    }

    /** @return array{ok:bool,error:?string,total:int} */
    public function startCampaign(int $id): array
    {
        $campaign = $this->campaign($id);
        if ($campaign === null) {
            return ['ok' => false, 'error' => 'not_found', 'total' => 0];
        }
        if ((string) ($campaign['status'] ?? '') !== self::CAMP_DRAFT) {
            return ['ok' => false, 'error' => 'state', 'total' => 0];
        }

        $postId = (int) ($campaign['entry_id'] ?? 0);
        $post = $postId > 0 ? $this->adminQuery()->findById($postId) : null;
        if ($post === null || !$this->isPublishable($post)) {
            return ['ok' => false, 'error' => 'post', 'total' => 0];
        }

        Db::run(
            "INSERT IGNORE INTO newsletter_queue (campaign_id, subscriber_id, email, status, attempts, created_at)
             SELECT ?, id, email, 'pending', 0, NOW() FROM newsletter_subscribers WHERE status = ?",
            [$id, self::SUB_CONFIRMED]
        );

        $total = (int) Db::run('SELECT COUNT(*) FROM newsletter_queue WHERE campaign_id = ?', [$id])->fetchColumn();
        if ($total < 1) {
            return ['ok' => false, 'error' => 'no_subscribers', 'total' => 0];
        }

        Db::run(
            'UPDATE newsletter_campaigns
             SET status = ?, total = ?, sent = 0, failed = 0, started_at = NOW(), finished_at = NULL
             WHERE id = ?',
            [self::CAMP_QUEUED, $total, $id]
        );

        return ['ok' => true, 'error' => null, 'total' => $total];
    }

    public function cancelCampaign(int $id): void
    {
        $campaign = $this->campaign($id);
        if ($campaign === null) {
            return;
        }

        if (!in_array((string) ($campaign['status'] ?? ''), [self::CAMP_DRAFT, self::CAMP_QUEUED, self::CAMP_SENDING], true)) {
            return;
        }

        Db::run('UPDATE newsletter_campaigns SET status = ?, finished_at = NOW() WHERE id = ?', [self::CAMP_CANCELLED, $id]);
        Db::run("UPDATE newsletter_queue SET status = 'cancelled' WHERE campaign_id = ? AND status IN ('pending', 'sending')", [$id]);
    }

    /** @return list<array<string,mixed>> */
    public function pendingBatch(int $limit): array
    {
        $limit = max(1, min(200, $limit));

        return (array) Db::run(
            "SELECT q.id AS queue_id, q.campaign_id, q.subscriber_id, q.email, q.attempts, s.token
             FROM newsletter_queue q
             JOIN newsletter_subscribers s ON s.id = q.subscriber_id
             JOIN newsletter_campaigns c ON c.id = q.campaign_id
             WHERE q.status = 'pending' AND c.status IN ('queued', 'sending') AND s.status = ?
             ORDER BY q.id ASC LIMIT " . $limit,
            [self::SUB_CONFIRMED]
        )->fetchAll();
    }

    public function markSent(int $queueId): void
    {
        Db::run(
            "UPDATE newsletter_queue SET status = 'sent', sent_at = NOW(), error = NULL, attempts = attempts + 1 WHERE id = ?",
            [$queueId]
        );
    }

    public function markFailed(int $queueId, string $error): void
    {
        $error = trim((string) preg_replace('/\s+/', ' ', $error));
        if ($error === '') {
            $error = 'send_failed';
        }
        Db::run(
            "UPDATE newsletter_queue SET status = 'failed', error = ?, attempts = attempts + 1 WHERE id = ?",
            [mb_substr($error, 0, 250), $queueId]
        );
    }

    public function refreshCampaign(int $campaignId): void
    {
        $row = Db::run(
            "SELECT SUM(status = 'sent') AS sent, SUM(status = 'failed') AS failed,
                    SUM(status IN ('pending', 'sending')) AS active
             FROM newsletter_queue WHERE campaign_id = ?",
            [$campaignId]
        )->fetch();

        $sent = (int) ($row['sent'] ?? 0);
        $failed = (int) ($row['failed'] ?? 0);
        $active = (int) ($row['active'] ?? 0);

        if ($active > 0) {
            Db::run(
                'UPDATE newsletter_campaigns
                 SET sent = ?, failed = ?, status = CASE WHEN status = ? THEN ? ELSE status END
                 WHERE id = ?',
                [$sent, $failed, self::CAMP_QUEUED, self::CAMP_SENDING, $campaignId]
            );

            return;
        }

        Db::run(
            "UPDATE newsletter_campaigns
             SET sent = ?, failed = ?,
                 finished_at = CASE WHEN status IN ('queued', 'sending') THEN NOW() ELSE finished_at END,
                 status = CASE WHEN status IN ('queued', 'sending') THEN 'sent' ELSE status END
             WHERE id = ?",
            [$sent, $failed, $campaignId]
        );
    }

    /**
     * Отправить пачку писем из очереди (вызывается обслуживанием).
     *
     * @return int сколько писем отправлено
     */
    public function processQueue(int $limit, NewsletterMailer $mailer): int
    {
        $limit = max(1, min(200, $limit));
        $this->releaseStaleClaims();
        $token = bin2hex(random_bytes(16));
        $touched = [];
        $sent = 0;
        $processed = 0;

        while ($processed < $limit) {
            $row = $this->claimNext($token);
            if ($row === null) {
                break;
            }
            $processed++;

            $queueId = (int) $row['queue_id'];
            $campaignId = (int) $row['campaign_id'];
            $touched[$campaignId] = true;

            $campaign = $this->campaign($campaignId);
            if ($campaign === null || !in_array((string) ($campaign['status'] ?? ''), [self::CAMP_QUEUED, self::CAMP_SENDING], true)) {
                $this->markCancelledClaimed($queueId, $token, 'campaign_not_active');
                continue;
            }

            $subscriberStatus = (string) (Db::run(
                'SELECT `status` FROM newsletter_subscribers WHERE `id` = ? LIMIT 1',
                [(int) $row['subscriber_id']]
            )->fetchColumn() ?: '');
            if ($subscriberStatus !== self::SUB_CONFIRMED) {
                $this->markCancelledClaimed($queueId, $token, 'unsubscribed');
                continue;
            }

            $postId = (int) ($campaign['entry_id'] ?? 0);
            $post = $postId > 0
                ? $this->adminQuery()->findById($postId)
                : null;
            if ($post === null || !$this->isPublishable($post)) {
                $this->pauseCampaign($campaignId);
                $this->markCancelledClaimed($queueId, $token, 'post_unavailable');
                continue;
            }

            $subscriber = ['email' => (string) $row['email'], 'token' => (string) $row['token']];
            $error = '';

            try {
                $ok = $mailer->sendCampaign($campaign, $subscriber);
            } catch (\Throwable $e) {
                $ok = false;
                $error = $e->getMessage();
            }

            if ($ok) {
                if ($this->markSentClaimed($queueId, $token)) {
                    $sent++;
                }
            } else {
                $this->markFailedClaimed($queueId, $token, $error);
            }
        }

        if ($touched === []) {
            $this->closeStaleCampaigns();
        }
        foreach (array_keys($touched) as $campaignId) {
            $this->refreshCampaign((int) $campaignId);
        }

        return $sent;
    }

    private function releaseStaleClaims(): void
    {
        $cutoff = date('Y-m-d H:i:s', time() - self::CLAIM_TTL);
        Db::run(
            "UPDATE newsletter_queue
             SET status = 'pending', claim_token = NULL, claimed_at = NULL
             WHERE status = 'sending' AND (claimed_at IS NULL OR claimed_at < ?)",
            [$cutoff]
        );
    }

    /** @return array<string, mixed>|null */
    private function claimNext(string $token): ?array
    {
        for ($try = 0; $try < 5; $try++) {
            $row = Db::run(
                "SELECT q.id AS queue_id, q.campaign_id, q.subscriber_id, q.email, q.attempts, s.token
                 FROM newsletter_queue q
                 JOIN newsletter_subscribers s ON s.id = q.subscriber_id
                 JOIN newsletter_campaigns c ON c.id = q.campaign_id
                 WHERE q.status = 'pending' AND c.status IN ('queued', 'sending') AND s.status = ?
                 ORDER BY q.id ASC LIMIT 1",
                [self::SUB_CONFIRMED]
            )->fetch();
            if (!is_array($row) || $row === []) {
                return null;
            }
            $statement = Db::run(
                "UPDATE newsletter_queue
                 SET status = 'sending', claim_token = ?, claimed_at = NOW()
                 WHERE id = ? AND status = 'pending'",
                [$token, (int) $row['queue_id']]
            );
            if ($statement->rowCount() === 1) {
                return $row;
            }
        }

        return null;
    }

    private function markSentClaimed(int $queueId, string $token): bool
    {
        $statement = Db::run(
            "UPDATE newsletter_queue
             SET status = 'sent', sent_at = NOW(), error = NULL, attempts = attempts + 1, claim_token = NULL
             WHERE id = ? AND claim_token = ? AND status = 'sending'",
            [$queueId, $token]
        );

        return $statement->rowCount() === 1;
    }

    private function markFailedClaimed(int $queueId, string $token, string $error): bool
    {
        $error = trim((string) preg_replace('/\s+/', ' ', $error));
        if ($error === '') {
            $error = 'send_failed';
        }
        $statement = Db::run(
            "UPDATE newsletter_queue
             SET status = 'failed', error = ?, attempts = attempts + 1, claim_token = NULL
             WHERE id = ? AND claim_token = ? AND status = 'sending'",
            [mb_substr($error, 0, 250), $queueId, $token]
        );

        return $statement->rowCount() === 1;
    }

    private function markCancelledClaimed(int $queueId, string $token, string $error): bool
    {
        $statement = Db::run(
            "UPDATE newsletter_queue
             SET status = 'cancelled', error = ?, claim_token = NULL
             WHERE id = ? AND claim_token = ? AND status = 'sending'",
            [mb_substr($error, 0, 250), $queueId, $token]
        );

        return $statement->rowCount() === 1;
    }

    private function pauseCampaign(int $campaignId): void
    {
        Db::run(
            "UPDATE newsletter_campaigns SET status = ?, finished_at = NOW()
             WHERE id = ? AND status IN ('queued', 'sending')",
            [self::CAMP_PAUSED, $campaignId]
        );
        Db::run(
            "UPDATE newsletter_queue SET status = 'cancelled', error = 'post_unavailable'
             WHERE campaign_id = ? AND status IN ('pending', 'sending')",
            [$campaignId]
        );
    }

    private function closeStaleCampaigns(): void
    {
        $rows = (array) Db::run("SELECT id FROM newsletter_campaigns WHERE status IN ('queued', 'sending')")->fetchAll();
        foreach ($rows as $row) {
            $this->refreshCampaign((int) ($row['id'] ?? 0));
        }
    }

    /**
     * Абсолютный адрес записи с учётом её типа и языка (для сайта и писем).
     *
     * Пустая строка — если записи нет или тип не зарегистрирован/не публичен.
     *
     * @param array<string, mixed> $entry
     */
    public function entryUrl(array $entry): string
    {
        $slug = trim((string) ($entry['slug'] ?? ''));
        if ($slug === '') {
            return '';
        }
        $type = trim((string) ($entry['type'] ?? self::ENTRY_TYPE));
        if ($type === '' || !EntryTypes::exists($type) || !EntryTypes::isPublic($type)) {
            return '';
        }
        $locale = trim((string) ($entry['locale'] ?? ''));

        return Url::absoluteFromApp(EntryTypes::url($type, $slug, $locale !== '' ? $locale : null));
    }

    /**
     * Абсолютный адрес записи выпуска (пустая строка, если записи нет).
     *
     * @param array<string, mixed> $campaign
     */
    public function postUrl(array $campaign): string
    {
        return $this->entryUrl([
            'type' => $campaign['post_type'] ?? self::ENTRY_TYPE,
            'slug' => $campaign['post_slug'] ?? '',
            'locale' => $campaign['post_locale'] ?? '',
        ]);
    }
}
