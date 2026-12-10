<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\Db;
use App\Services\Auth\AuthService;
use App\Services\I18n\TranslatorService;

/**
 * Аудит действий в админке на существующей таблице `audit_logs`.
 *
 * Записываем: кто (id, имя, роль), что (код действия), объект, детали и IP.
 */
final class Audit
{
    /** @param array<string, mixed> $details */
    public static function log(string $action, ?string $targetType = null, ?int $targetId = null, array $details = []): void
    {
        try {
            $auth = new AuthService();
            $user = $auth->user();

            $description = self::label($action);
            if ($targetType !== null) {
                $description .= ' · ' . $targetType . ($targetId !== null ? ' #' . $targetId : '');
            }

            $payload = $details === []
                ? null
                : (string) json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            Db::run(
                'INSERT INTO `audit_logs`
                    (`user_id`, `username`, `role`, `ip_address`, `action`, `description`, `category`, `payload`, `created_at`)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())',
                [
                    $auth->id(),
                    mb_substr((string) ($user['username'] ?? 'system'), 0, 100),
                    mb_substr((string) ($user['role'] ?? 'system'), 0, 20),
                    mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
                    mb_substr($action, 0, 100),
                    $description,
                    explode('.', $action)[0],
                    $payload,
                ]
            );
        } catch (\Throwable) {
            // Аудит не должен мешать основному действию.
        }
    }

    /**
     * Последние записи для страницы журнала.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function latest(int $limit = 100, int $offset = 0): array
    {
        $rows = Db::run(
            'SELECT * FROM `audit_logs` ORDER BY `id` DESC LIMIT ? OFFSET ?',
            [$limit, $offset]
        )->fetchAll();

        return $rows;
    }

    public static function count(): int
    {
        return (int) Db::run('SELECT COUNT(*) FROM `audit_logs`')->fetchColumn();
    }

    /** Человекочитаемое название действия. */
    public static function label(string $action): string
    {
        $t = static fn (string $key) => TranslatorService::instance()->t($key);

        return match ($action) {
            'user.role' => $t('audit.user_role'),
            'user.ban' => $t('audit.user_ban'),
            'user.unban' => $t('audit.user_unban'),
            'user.delete' => $t('audit.user_delete'),
            'post.create' => $t('audit.post_create'),
            'post.update' => $t('audit.post_update'),
            'post.delete' => $t('audit.post_delete'),
            'post.restore' => $t('audit.post_restore'),
            'post.force_delete' => $t('audit.post_force_delete'),
            'comment.status' => $t('audit.comment_status'),
            'comment.delete' => $t('audit.comment_delete'),
            'media.delete' => $t('audit.media_delete'),
            'settings.save' => $t('audit.settings_save'),
            'system.cache_clear' => $t('audit.cache_clear'),
            'plugin.activate' => $t('audit.plugin_activate'),
            'plugin.deactivate' => $t('audit.plugin_deactivate'),
            default => $action,
        };
    }
}
