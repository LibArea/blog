<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\AuditLog;
use App\Services\Auth\AuthService;
use App\Services\I18n\TranslatorService;

/**
 * Аудит действий в админке на существующей таблице `audit_logs`.
 *
 * Записываем: кто (id, имя, роль), что (код действия), объект, детали и IP.
 */
final class Audit
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly AuditLog $auditLog,
    ) {
    }

    /** @param array<string, mixed> $details */
    public function log(string $action, ?string $targetType = null, ?int $targetId = null, array $details = []): void
    {
        try {
            $auth = $this->auth;
            $user = $auth->user();

            $description = self::label($action);
            if ($targetType !== null) {
                $description .= ' · ' . $targetType . ($targetId !== null ? ' #' . $targetId : '');
            }

            $payload = $details === []
                ? null
                : (string) json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $this->auditLog->log([
                'user_id' => $auth->id(),
                'username' => (string) ($user['username'] ?? 'system'),
                'role' => (string) ($user['role'] ?? 'system'),
                'ip_address' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                'action' => $action,
                'description' => $description,
                'category' => explode('.', $action)[0],
                'payload' => $payload,
            ]);
        } catch (\Throwable) {
            // Аудит не должен мешать основному действию.
        }
    }

    /**
     * Последние записи для страницы журнала.
     *
     * @return array<int, array<string, mixed>>
     */
    public function latest(int $limit = 100, int $offset = 0): array
    {
        return $this->auditLog->latest($limit, $offset);
    }

    public function count(): int
    {
        return $this->auditLog->count();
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
