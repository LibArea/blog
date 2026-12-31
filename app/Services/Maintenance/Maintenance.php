<?php

declare(strict_types=1);

namespace App\Services\Maintenance;

use App\Bootstrap\ContainerInterface;
use App\Contracts\UrlRouter;
use App\Models\AuditLog;
use App\Models\ContactMessage;
use App\Models\EntryAutosave;
use App\Models\Notification;
use App\Models\RateLimit;
use App\Models\Webmention;
use App\Services\Backup\BackupService;
use App\Services\Cache\PageCache;
use App\Services\Hooks\HookManager;
use App\Services\Notifications\Notify;
use App\Services\Plugins\PluginManager;
use App\Services\Settings\TypedSettings;
use App\Services\Webmention\WebmentionOutgoingService;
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

    /** Срок хранения сообщений с формы связи, дней. */
    private const CONTACT_DAYS = 365;

    /** Через сколько дней пора делать новый бэкап. */
    private const BACKUP_DAYS = 7;

    /** Как часто выполнять лёгкую чистку, секунды. */
    private const LIGHT_INTERVAL = 3600;

    /** Бюджет запасного запуска webmention из запроса посетителя, секунды. */
    private const FALLBACK_WEBMENTION_BUDGET = 15;

    /** Сколько дней хранить старые задачи очереди webmention. */
    private const OUTBOX_DAYS = 30;

    private readonly string $root;

    public function __construct(
        private readonly Notify $notify,
        private readonly Webmention $webmention,
        private readonly Notification $notification,
        private readonly ContactMessage $contactMessage,
        private readonly RateLimit $rateLimit,
        private readonly AuditLog $auditLog,
        private readonly EntryAutosave $entryAutosave,
        private readonly WebmentionOutgoingService $webmentionOutgoing,
        private readonly PluginManager $plugins,
        private readonly UrlRouter $urlRouter,
        private readonly HookManager $hooks,
        private readonly ContainerInterface $container,
        private readonly TypedSettings $settings,
    ) {
        $this->root = dirname(__DIR__, 3);
    }

    /**
     * Выполнить обслуживание.
     *
     * @param int $webmentionBudget ограничение времени на очередь webmention
     *                              (0 — без ограничения, режим крона)
     * @return array{rate_limits:int,audit_logs:int,autosaves:int,page_cache:int,logs:int,outbox:int,notifications:int,contact_messages:int,backup:array{ok:false,error:string}|array{ok:true,path:string,size:int,tables:int,rows:int,files:int,removed:int,s3_attempted:bool,s3_ok:bool,s3_uploaded:?string,s3_removed:int,s3_error:?string}|null,webmentions:array{sent:int,errors:int}}
     */
    public function run(bool $withBackup = true, int $keepBackups = 7, int $webmentionBudget = 0): array
    {
        $report = $this->purgeAll();
        $report['backup'] = null;

        if ($withBackup) {
            $result = (new BackupService($this->root))->create($keepBackups);
            $report['backup'] = $result['ok']
                ? $result
                : ['ok' => false, 'error' => $result['error']];

            if (!$result['ok']) {
                $this->notify->backupFailed($result['error']);
            } elseif (($result['s3_error'] ?? null) !== null) {
                $this->notify->backupFailed('S3: ' . $result['s3_error']);
            }
        }

        $report['webmentions'] = $this->dispatchWebmentions($webmentionBudget);
        $this->dispatchPlugins();

        return $report;
    }

    /** Хук для плагинов: очередь рассылок и другие фоновые задачи. */
    private function dispatchPlugins(): void
    {
        try {
            // В HTTP-запросе плагины загружает ControllerEvent::before(); в
            // консоли (php console maintenance) его нет — без явной загрузки
            // хук maintenance.tick никто не подписывает и очередь стоит.
            $this->plugins->boot($this->container);

            // Вне HTTP маршрутизация ещё не выполнялась, поэтому кэш маршрутов
            // может отсутствовать или быть устаревшим. Без него route_absolute()
            // в письмах плагинов падает при первой генерации (HLEB ожидает
            // готовый Preview-кэш). Строим кэш до фонового события.
            if (PHP_SAPI === 'cli') {
                try {
                    $this->urlRouter->warmCache();
                } catch (\Throwable) {
                    // Если кэш не обновить, фоновые задачи всё равно должны выполниться.
                }
            }

            $this->hooks->doAction(\App\Services\Hooks\Hooks::MAINTENANCE_TICK);
        } catch (\Throwable) {
            // Плагин не должен ломать обслуживание.
        }
    }

    /**
     * Только дешёвая чистка — без бэкапа и сетевых запросов.
     *
     * @return array{rate_limits:int,audit_logs:int,autosaves:int,page_cache:int,logs:int,outbox:int,notifications:int,contact_messages:int}
     */
    public function runLight(): array
    {
        $report = $this->purgeAll();
        $this->dispatchPlugins();

        return $report;
    }

    /** @return array{rate_limits:int,audit_logs:int,autosaves:int,page_cache:int,logs:int,outbox:int,notifications:int,contact_messages:int} */
    private function purgeAll(): array
    {
        return [
            'rate_limits' => $this->purgeRateLimits(),
            'audit_logs' => $this->purgeAuditLogs(),
            'autosaves' => $this->purgeAutosaves(),
            'page_cache' => PageCache::purgeExpired(),
            'logs' => $this->purgeLogs(),
            'outbox' => $this->webmention->purgeOutbox(self::OUTBOX_DAYS),
            'notifications' => $this->notification->purge(),
            'contact_messages' => $this->contactMessage->purge(self::CONTACT_DAYS),
        ];
    }

    /**
     * Отправить накопившиеся исходящие Webmention (очередь).
     *
     * Возвращает статистику, чтобы её можно было посмотреть в отчёте обслуживания.
     *
     * @return array{sent:int, errors:int}
     */
    private function dispatchWebmentions(int $budget = 0): array
    {
        try {
            if (!$this->settings->flag('webmention.outgoing')) {
                return ['sent' => 0, 'errors' => 0];
            }

            return $this->webmentionOutgoing->dispatchPending(10, $budget);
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

    /** Пора ли выполнять лёгкую чистку (раз в час). */
    private function lightDue(): bool
    {
        $stamp = $this->root . '/storage/cache/maintenance-light.at';
        if (!is_file($stamp)) {
            return true;
        }

        return time() - (int) filemtime($stamp) > self::LIGHT_INTERVAL;
    }

    /** Отметить лёгкую чистку. */
    private function touchLight(): void
    {
        $dir = $this->root . '/storage/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($dir . '/maintenance-light.at', (string) time(), LOCK_EX);
    }

    /**
     * Запасной триггер без cron: обслуживание после отправки ответа.
     *
     * Посетитель получает страницу и не ждёт ни бэкапа, ни рассылки.
     * Лёгкая чистка — не чаще раза в час, тяжёлое — не чаще раза в сутки
     * и с бюджетом времени на очередь webmention.
     */
    public function scheduleAfterResponse(): void
    {
        static $scheduled = false;

        if ($scheduled) {
            return;
        }
        $scheduled = true;

        register_shutdown_function(function (): void {
            ignore_user_abort(true);

            // Отдаём ответ до начала работы.
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                @litespeed_finish_request();
            } else {
                while (ob_get_level() > 0) {
                    @ob_end_flush();
                }
                @flush();
            }

            @set_time_limit(0);

            try {
                if ($this->lightDue()) {
                    $this->runLight();
                    $this->touchLight();
                }

                if ($this->due()) {
                    $this->runIfDue(self::FALLBACK_WEBMENTION_BUDGET);
                }
            } catch (Throwable $e) {
                // Обслуживание не должно влиять на ответ посетителю.
                $this->notify->maintenanceFailed($e->getMessage());
            }
        });
    }

    /**
     * Автоматический запуск при обычном посещении: не чаще раза в сутки,
     * с блокировкой от параллельных запросов. Ошибки не должны ломать страницу.
     */
    public function runIfDue(int $webmentionBudget = 0): void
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

            $this->run($needBackup, 7, $webmentionBudget);
        } catch (Throwable $e) {
            // Обслуживание не должно ронять запрос, но сбой виден админу.
            $this->notify->maintenanceFailed($e->getMessage());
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
        $token = (string) $this->settings->get('service.cron_token', '');

        if (preg_match('/^[a-f0-9]{32}$/', $token) === 1) {
            return $token;
        }

        $token = bin2hex(random_bytes(16));

        try {
            $this->settings->set('service.cron_token', $token);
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
            return $this->rateLimit->purgeOld();
        } catch (Throwable) {
            return 0;
        }
    }

    private function purgeAuditLogs(): int
    {
        try {
            return $this->auditLog->purgeOld(self::AUDIT_DAYS);
        } catch (Throwable) {
            return 0;
        }
    }

    private function purgeAutosaves(): int
    {
        try {
            return $this->entryAutosave->purgeOld(self::AUTOSAVE_DAYS);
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
