<?php

declare(strict_types=1);

namespace Plugins\Newsletter;

use App\Models\Db;
use App\Services\Http\Url;

/**
 * Подписчики, выпуски и очередь рассылки.
 *
 * Таблицы newsletter_subscribers, newsletter_campaigns и newsletter_queue
 * создаёт миграция плагина.
 */
final class NewsletterService
{
    public const SUB_PENDING = 'pending';
    public const SUB_CONFIRMED = 'confirmed';
    public const SUB_UNSUBSCRIBED = 'unsubscribed';

    public const CAMP_DRAFT = 'draft';
    public const CAMP_QUEUED = 'queued';
    public const CAMP_SENDING = 'sending';
    public const CAMP_SENT = 'sent';
    public const CAMP_CANCELLED = 'cancelled';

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

        $row = Db::run('SELECT * FROM newsletter_subscribers WHERE email = ? LIMIT 1', [$email])->fetch();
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

        $row = Db::run('SELECT * FROM newsletter_subscribers WHERE token = ? LIMIT 1', [$token])->fetch();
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

        $row = Db::run('SELECT * FROM newsletter_subscribers WHERE token = ? LIMIT 1', [$token])->fetch();
        if (!is_array($row)) {
            return null;
        }

        if ((string) ($row['status'] ?? '') !== self::SUB_UNSUBSCRIBED) {
            Db::run(
                'UPDATE newsletter_subscribers SET status = ?, unsubscribed_at = NOW() WHERE id = ?',
                [self::SUB_UNSUBSCRIBED, (int) $row['id']]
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

        return (array) Db::run(
            "SELECT id, title, slug FROM posts
             WHERE deleted_at IS NULL AND status = 'published'
               AND (visibility IS NULL OR visibility = '' OR visibility = 'public')
               AND (password_hash IS NULL OR password_hash = '')
               AND (price IS NULL OR price = 0)
             ORDER BY COALESCE(published_at, created_at) DESC, id DESC
             LIMIT " . $limit
        )->fetchAll();
    }

    /** @param array<string,mixed> $post */
    private function isPublishable(array $post): bool
    {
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

        return true;
    }

    /** @return array{ok:bool,error:?string,id:int} */
    public function createCampaign(int $postId, int $userId): array
    {
        $post = $postId > 0 ? \App\Bootstrap\BaseContainer::instance()->postAdminQuery()->findById($postId) : null;
        if ($post === null || !$this->isPublishable($post)) {
            return ['ok' => false, 'error' => 'post', 'id' => 0];
        }

        $title = trim((string) ($post['title'] ?? ''));
        if ($title === '') {
            return ['ok' => false, 'error' => 'post', 'id' => 0];
        }

        $exists = Db::run(
            'SELECT id FROM newsletter_campaigns WHERE post_id = ? AND status <> ? LIMIT 1',
            [$postId, self::CAMP_CANCELLED]
        )->fetchColumn();
        if ($exists) {
            return ['ok' => false, 'error' => 'exists', 'id' => 0];
        }

        Db::run(
            'INSERT INTO newsletter_campaigns (post_id, subject, status, created_by, created_at)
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
            'SELECT c.*, p.title AS post_title, p.slug AS post_slug, p.status AS post_status
             FROM newsletter_campaigns c
             LEFT JOIN posts p ON p.id = c.post_id
             ORDER BY c.id DESC LIMIT ' . $limit
        )->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function campaign(int $id): ?array
    {
        $row = Db::run(
            'SELECT c.*, p.title AS post_title, p.slug AS post_slug, p.status AS post_status
             FROM newsletter_campaigns c
             LEFT JOIN posts p ON p.id = c.post_id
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

        $postId = (int) ($campaign['post_id'] ?? 0);
        $post = $postId > 0 ? \App\Bootstrap\BaseContainer::instance()->postAdminQuery()->findById($postId) : null;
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
        Db::run("UPDATE newsletter_queue SET status = 'cancelled' WHERE campaign_id = ? AND status = 'pending'", [$id]);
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
             WHERE q.status = 'pending' AND c.status IN ('queued', 'sending')
             ORDER BY q.id ASC LIMIT " . $limit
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
            "SELECT SUM(status = 'sent') AS sent, SUM(status = 'failed') AS failed, SUM(status = 'pending') AS pending
             FROM newsletter_queue WHERE campaign_id = ?",
            [$campaignId]
        )->fetch();

        $sent = (int) ($row['sent'] ?? 0);
        $failed = (int) ($row['failed'] ?? 0);
        $pending = (int) ($row['pending'] ?? 0);

        if ($pending > 0) {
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
        $batch = $this->pendingBatch($limit);
        if ($batch === []) {
            $this->closeStaleCampaigns();

            return 0;
        }

        $campaigns = [];
        $touched = [];
        $sent = 0;

        foreach ($batch as $row) {
            $queueId = (int) $row['queue_id'];
            $campaignId = (int) $row['campaign_id'];
            if (!array_key_exists($campaignId, $campaigns)) {
                $campaigns[$campaignId] = $this->campaign($campaignId);
            }
            $touched[$campaignId] = true;

            $campaign = $campaigns[$campaignId];
            if ($campaign === null) {
                $this->markFailed($queueId, 'campaign_missing');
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
                $this->markSent($queueId);
                $sent++;
            } else {
                $this->markFailed($queueId, $error);
            }
        }

        foreach (array_keys($touched) as $campaignId) {
            $this->refreshCampaign((int) $campaignId);
        }

        return $sent;
    }

    private function closeStaleCampaigns(): void
    {
        $rows = (array) Db::run("SELECT id FROM newsletter_campaigns WHERE status IN ('queued', 'sending')")->fetchAll();
        foreach ($rows as $row) {
            $this->refreshCampaign((int) ($row['id'] ?? 0));
        }
    }

    /**
     * Абсолютный адрес записи выпуска (пустая строка, если записи нет).
     *
     * @param array<string, mixed> $campaign
     */
    public function postUrl(array $campaign): string
    {
        $slug = trim((string) ($campaign['post_slug'] ?? ''));
        if ($slug === '') {
            return '';
        }

        return Url::absolute(Url::post($slug));
    }
}
