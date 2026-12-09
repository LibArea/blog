<?php

declare(strict_types=1);

namespace App\Services\Maintenance;

use App\Models\Settings;
use App\Services\Backup\BackupService;
use App\Services\Cache\PageCache;
use Hleb\Static\DB;
use Throwable;

/**
 * Ежедневное обслуживание: чистка служебных таблиц, кэша и логов,
 * резервная копия и защита от повторного запуска.
 *
 * Запускается тремя способами:
 *   - php console maintenance  (SSH, cron)
 *   - GET /cron/{token}        (cron по URL на любом хостинге)
 *   - автоматически раз в сутки при обычном посещении, если ничего не настроено
 */
final class Maintenance
{
    /** Как часто выполнять обслуживание, секунды. */
    private const INTERVAL = 86400;

    /** Срок хранения записей аудита, дней. */
    private const AUDIT_DAYS = 90;

    /** Срок хранения автосохранений, дней. */
    private const AUTOSAVE_DAYS = 7;

    /** Срок хранения логов, дней. */
    private const LOG_DAYS = 7;

    /** Через сколько дней пора делать новый бэкап. */
    private const BACKUP_DAYS = 7;

    private readonly string $root;

    public function __construct()
    {
        $this->root = dirname(__DIR__, 3);
    }

    /**
     * Выполнить обслуживание.
     *
     * @return array{rate_limits:int,audit_logs:int,autosaves:int,page_cache:int,logs:int,backup:?array<string,mixed>}
     */
    public function run(bool $withBackup = true, int $keepBackups = 7): array
    {
        $report = [
            'rate_limits' => $this->purgeRateLimits(),
            'audit_logs' => $this->purgeAuditLogs(),
            'autosaves' => $this->purgeAutosaves(),
            'page_cache' => PageCache::purgeExpired(),
            'logs' => $this->purgeLogs(),
            'backup' => null,
        ];

        if ($withBackup) {
            $result = (new BackupService($this->root))->create($keepBackups);
            $report['backup'] = $result['ok'] ? $result : ['ok' => false, 'error' => $result['error'] ?? ''];
        }

        $report['webmentions'] = $this->dispatchWebmentions();

        return $report;
    }

    /**
     * Отправить накопившиеся исходящие Webmention (очередь).
     *
     * Возвращает статистику, чтобы её можно было посмотреть в отчёте обслуживания.
     *
     * @return array{sent:int, errors:int}
     */
    private function dispatchWebmentions(): array
    {
        try {
            if (!Settings::flag('webmention.outgoing')) {
                return ['sent' => 0, 'errors' => 0];
            }

            return (new \App\Services\Webmention\WebmentionOutgoingService())->dispatchPending(10);
        } catch (Throwable) {
            return ['sent' => 0, 'errors' => 0];
        }
    }

    /** Пора ли выполнять обслуживание. */
    public function due(): bool
    {
        $stamp = $this->root . '/storage/cache/maintenance.at';
        if (!is_file($stamp)) {
            return true;
        }

        return time() - (int) filemtime($stamp) > self::INTERVAL;
    }

    /** Отметить выполнение. */
    public function touch(): void
    {
        $dir = $this->root . '/storage/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($dir . '/maintenance.at', (string) time(), LOCK_EX);
    }

    /** Когда обслуживание выполнялось в последний раз (timestamp) или 0. */
    public function lastRunAt(): int
    {
        $stamp = $this->root . '/storage/cache/maintenance.at';

        return is_file($stamp) ? (int) filemtime($stamp) : 0;
    }

    /**
     * Автоматический запуск при обычном посещении: не чаще раза в сутки,
     * с блокировкой от параллельных запросов. Ошибки не должны ломать страницу.
     */
    public function runIfDue(): void
    {
        if (!$this->due()) {
            return;
        }

        $dir = $this->root . '/storage/cache';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }

        $handle = @fopen($dir . '/maintenance.lock', 'c');
        if ($handle === false) {
            return;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return;
        }

        try {
            // Бэкап — только если его давно не было: не тормозим посетителя зря.
            $lastBackup = (new BackupService($this->root))->lastBackupAt();
            $needBackup = $lastBackup === 0 || time() - $lastBackup > self::BACKUP_DAYS * 86400;

            $this->run($needBackup, 7);
        } catch (Throwable) {
            // Обслуживание не должно ронять запрос.
        } finally {
            $this->touch();
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Секретный токен для вызова обслуживания по URL.
     * Создаётся при первом обращении и хранится в настройках.
     */
    public function token(): string
    {
        $token = (string) Settings::get('service.cron_token', '');

        if (preg_match('/^[a-f0-9]{32}$/', $token) === 1) {
            return $token;
        }

        $token = bin2hex(random_bytes(16));

        try {
            Settings::set('service.cron_token', $token);
        } catch (Throwable) {
            // Без записи в настройки токен будет новым при каждом запросе.
        }

        return $token;
    }

    public function checkToken(string $given): bool
    {
        $token = $this->token();

        return $token !== '' && hash_equals($token, $given);
    }

    private function purgeRateLimits(): int
    {
        try {
            return (int) DB::run(
                'DELETE FROM `rate_limits` WHERE `window_start` < DATE_SUB(NOW(), INTERVAL 1 DAY)'
            )->rowCount();
        } catch (Throwable) {
            return 0;
        }
    }

    private function purgeAuditLogs(): int
    {
        try {
            return (int) DB::run(
                'DELETE FROM `audit_logs` WHERE `created_at` < DATE_SUB(NOW(), INTERVAL ? DAY)',
                [self::AUDIT_DAYS]
            )->rowCount();
        } catch (Throwable) {
            return 0;
        }
    }

    private function purgeAutosaves(): int
    {
        try {
            return (int) DB::run(
                'DELETE FROM `post_autosaves` WHERE `updated_at` < DATE_SUB(NOW(), INTERVAL ? DAY)',
                [self::AUTOSAVE_DAYS]
            )->rowCount();
        } catch (Throwable) {
            return 0;
        }
    }

    private function purgeLogs(): int
    {
        $dir = $this->root . '/storage/logs';
        if (!is_dir($dir)) {
            return 0;
        }

        $removed = 0;
        $limit = time() - self::LOG_DAYS * 86400;

        foreach (glob($dir . '/*') ?: [] as $file) {
            if (!is_file($file) || basename($file) === '.gitkeep') {
                continue;
            }
            if ((int) filemtime($file) < $limit && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }
}
