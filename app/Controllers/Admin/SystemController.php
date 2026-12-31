<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Backup\BackupService;
use App\Services\Backup\S3Storage;
use App\Services\Content\ContentAudit;
use App\Services\Health\Readiness;
use App\Services\Http\BinaryResponse;
use App\Services\Maintenance\Maintenance;
use App\Services\Pagination\Paginator;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\System\CacheCleaner;
use App\Services\System\SchemaStatus;
use App\Services\System\Updater;
use App\Services\System\Version;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Админка: состояние сайта, миграции схемы, кэш, cron, журнал, контент-аудит,
 * обновление движка и превью темы. Резервные копии и экспорт — BackupController.
 */
final class SystemController extends Controller
{
    use AdminHelpers;

    /** Состояние сайта: проверки готовности к работе в интернете. */
    public function status(): string
    {
        $checks = $this->container->readinessService()->checks();

        $errors = 0;
        $warnings = 0;

        foreach ($checks as $check) {
            if (!$check['ok']) {
                if ($check['severity'] === 'error') {
                    $errors++;
                } else {
                    $warnings++;
                }
            }
        }

        $maintenance = $this->container->maintenanceService();

        $backups = [];
        foreach (glob(dirname(__DIR__, 3) . '/storage/backups/backup-*.tar.gz') ?: [] as $file) {
            $backups[] = [
                'name' => basename($file),
                'size' => (int) filesize($file),
                'time' => (int) filemtime($file),
            ];
        }
        usort($backups, static fn (array $a, array $b): int => $b['time'] <=> $a['time']);

        return $this->adminRender('admin/status/index', [
            'title' => $this->t('status.title'),
            'active' => 'status',
            'checks' => $checks,
            'errors' => $errors,
            'warnings' => $warnings,
            'version' => Version::current(),
            'schema' => $this->container->version()->schema(),
            'schema_date' => Version::schemaDate($this->container->version()->schema()),
            'php_version' => PHP_VERSION,
            'cron_url' => '/cron/' . $maintenance->token(),
            'cron_last' => $maintenance->lastRunAt(),
            'backups' => $backups,
            'backup_s3' => $this->container->s3Storage()->configured(),
            'backup_s3_keep' => $this->container->s3Storage()->configured() ? (int) $this->container->typedSettings()->get('backup.s3_keep', '7') : 0,
            'cache' => CacheCleaner::stats(),
        ]);
    }

    /** Сверка миграций HLEB с файлами: что не применено. */
    public function schema(): string
    {
        $state = (new SchemaStatus(dirname(__DIR__, 3)))->pending();

        return $this->adminRender('admin/status/schema', [
            'title' => $this->t('status.schema_title'),
            'active' => 'status',
            'state' => $state,
            'csrf' => Csrf::token(),
        ]);
    }

    /** Применить неприменённые миграции (POST). */
    public function migrateSchema(): void
    {
        $root = dirname(__DIR__, 3);

        // Как и консольная миграция: сначала страховочная копия.
        $backup = (new BackupService($root))->create(9999);
        if (!$backup['ok']) {
            $this->container->appSession()->setFlash('admin_error', $this->t('status.backup_failed', ['error' => $backup['error']]));
            $this->container->appRedirect()->to(route('admin.status.schema'));

            return;
        }

        $result = (new SchemaStatus($root))->migrate();

        $this->container->auditService()->log('system.schema_migrate', 'settings', null, [
            'ok' => $result['ok'],
            'output' => $result['output'],
        ]);

        $this->container->appSession()->setFlash(
            $result['ok'] ? 'admin' : 'admin_error',
            $result['output'] !== '' ? $result['output'] : $this->t('status.schema_nothing')
        );
        $this->container->appRedirect()->to(route('admin.status.schema'));
    }

    /** Очистить файловый кэш (POST). */
    public function clearCache(): void
    {
        $withRoutes = (string) $this->request()->post('routes')->asString() === '1';
        // URL считаем до очистки: иначе route() останется без кэша маршрутов.
        $redirect = route('admin.status.index');
        $result = CacheCleaner::clear($withRoutes);

        $this->container->auditService()->log('system.cache_clear', 'settings', null, [
            'files' => $result['files'],
            'dirs' => $result['dirs'],
        ]);

        $this->container->appSession()->setFlash('admin', $this->t('status.cache_cleared', [
            'files' => $result['files'],
            'mb' => number_format($result['bytes'] / 1048576, 1, '.', ' '),
        ]));

        $this->container->appRedirect()->to($redirect);
    }

    /**
     * Проверить cron сейчас: выполнить полное обслуживание вручную (POST).
     *
     * Делает то же, что /cron/{token}: чистка, бэкап, рассылка webmention.
     */
    public function cronTest(): void
    {
        $maintenance = $this->container->maintenanceService();
        $report = $maintenance->run(true);
        $maintenance->touch();

        $backup = '—';
        $backupReport = $report['backup'];
        if ($backupReport !== null && $backupReport['ok'] === true) {
            $backup = basename($backupReport['path']);
        }

        $mentions = $report['webmentions'];

        $this->container->auditService()->log('system.cron_test', 'settings', null, [
            'backup' => $backup,
            'webmentions' => $mentions,
            'outbox' => $report['outbox'],
        ]);

        $this->container->appSession()->setFlash('admin', $this->t('status.cron_test_done', [
            'backup' => $backup,
            'sent' => $mentions['sent'],
            'errors' => $mentions['errors'],
            'outbox' => $report['outbox'],
        ]));

        $this->container->appRedirect()->to(route('admin.status.index'));
    }

    /** Журнал действий в админке. */
    public function audit(): string
    {
        $limit = 100;
        $page = $this->pageNumber();
        $offset = ($page - 1) * $limit;
        $total = $this->container->auditService()->count();

        return $this->adminRender('admin/audit/index', [
            'title' => $this->t('admin.audit_title'),
            'active' => 'audit',
            'rows' => $this->container->auditService()->latest($limit, $offset),
            'total' => $total,
            'page' => $page,
            'last_page' => Paginator::lastPageFor($total, $limit),
        ]);
    }

    /** Отчёт по качеству контента (GET). */
    public function content(): string
    {
        $report = $this->container->contentAuditService()->report();

        return $this->adminRender('admin/content/index', [
            'title' => $this->t('admin.content_title'),
            'active' => 'content',
            'report' => $report,
        ]);
    }

    /** Обновить движок из загруженного ZIP-архива (POST). */
    public function updatePackage(): void
    {
        $file = $this->request()->getFiles('package');

        if (!is_array($file)
            || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            $this->container->appSession()->setFlash('admin_error', $this->t('status.update_upload_failed'));
            $this->container->appRedirect()->to(route('admin.status.index'));

            return;
        }

        if (strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION)) !== 'zip') {
            $this->container->appSession()->setFlash('admin_error', $this->t('status.update_upload_failed'));
            $this->container->appRedirect()->to(route('admin.status.index'));

            return;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'mts-update-');
        if ($tmp === false || !move_uploaded_file((string) $file['tmp_name'], $tmp)) {
            if (is_string($tmp)) {
                @unlink($tmp);
            }
            $this->container->appSession()->setFlash('admin_error', $this->t('status.update_upload_failed'));
            $this->container->appRedirect()->to(route('admin.status.index'));

            return;
        }

        try {
            $result = (new Updater(dirname(__DIR__, 3)))->update($tmp);
        } finally {
            @unlink($tmp);
        }

        $this->container->auditService()->log('system.update', 'settings', null, [
            'ok' => $result['ok'],
            'from' => $result['from'],
            'to' => $result['to'],
            'files' => $result['files'],
            'rolled_back' => $result['rolled_back'],
        ]);

        if ($result['ok']) {
            $this->container->appSession()->setFlash('admin', $this->t('status.update_done', [
                'from' => $result['from'],
                'to' => $result['to'],
                'files' => (string) $result['files'],
                'backup' => $result['backup'],
                'migrations' => $result['migrations'] !== '' ? $result['migrations'] : '—',
            ]));
        } else {
            $this->container->appSession()->setFlash('admin_error', $this->t('status.update_failed', ['error' => $result['error']]));
        }

        $this->container->appRedirect()->to(route('admin.status.index'));
    }

    /** Картинка-превью темы для выбора оформления (GET). */
    public function themePreview(string $slug): string
    {
        $path = $this->container->themes()->previewPath($slug);

        if ($path === null || !is_file($path)) {
            throw new Http404NotFoundException();
        }

        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => null,
        };

        if ($mime === null) {
            throw new Http404NotFoundException();
        }

        BinaryResponse::send((string) file_get_contents($path), $mime, ['Cache-Control' => 'public, max-age=3600']);
    }
}
