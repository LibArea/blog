<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Backup\BackupService;
use App\Services\Backup\S3Storage;
use App\Services\Backup\RestoreService;
use App\Services\Content\ContentAudit;
use App\Services\Export\ContentExport;
use App\Services\Health\Readiness;
use App\Services\Http\BinaryResponse;
use App\Services\Maintenance\Maintenance;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\System\CacheCleaner;
use App\Services\System\SchemaStatus;
use App\Services\System\Updater;
use App\Services\System\Version;
use App\Services\Pagination\Paginator;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Админка: состояние сайта, журнал действий, отчёт по контенту, бэкапы и превью темы.
 */
final class SystemController extends Controller
{
    use AdminHelpers;

    /**
     * Состояние сайта: проверки готовности к работе в интернете.
     */
    public function status(): string
    {
        $checks = (new Readiness())->checks();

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

        $maintenance = new Maintenance();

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
            'schema' => Version::schema(),
            'schema_date' => Version::schemaDate(Version::schema()),
            'php_version' => PHP_VERSION,
            'cron_url' => '/cron/' . $maintenance->token(),
            'cron_last' => $maintenance->lastRunAt(),
            'backups' => $backups,
            'backup_s3' => S3Storage::configured(),
            'backup_s3_keep' => S3Storage::configured() ? (int) \App\Models\Settings::get('backup.s3_keep', '7') : 0,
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
        if (!$this->validCsrf('/admin/status/schema')) {
            return;
        }

        $root = dirname(__DIR__, 3);

        // Как и консольная миграция: сначала страховочная копия.
        $backup = (new \App\Services\Backup\BackupService($root))->create(9999);
        if (!$backup['ok']) {
            Session::setFlash('admin_error', $this->t('status.backup_failed', ['error' => $backup['error']]));
            Redirect::to('/admin/status/schema');

            return;
        }

        $result = (new SchemaStatus($root))->migrate();

        Audit::log('system.schema_migrate', 'settings', null, [
            'ok' => $result['ok'],
            'output' => $result['output'],
        ]);

        Session::setFlash(
            $result['ok'] ? 'admin' : 'admin_error',
            $result['output'] !== '' ? $result['output'] : $this->t('status.schema_nothing')
        );
        Redirect::to('/admin/status/schema');
    }
    /** Очистить файловый кэш (POST). */
    public function clearCache(): void
    {
        if (!$this->validCsrf('/admin/status')) {
            return;
        }

        $withRoutes = (string) $this->request()->post('routes')->asString() === '1';
        $result = CacheCleaner::clear($withRoutes);

        Audit::log('system.cache_clear', 'settings', null, [
            'files' => $result['files'],
            'dirs' => $result['dirs'],
        ]);

        Session::setFlash('admin', $this->t('status.cache_cleared', [
            'files' => $result['files'],
            'mb' => number_format($result['bytes'] / 1048576, 1, '.', ' '),
        ]));

        Redirect::to('/admin/status');
    }

    /**
     * Проверить cron сейчас: выполнить полное обслуживание вручную (POST).
     *
     * Делает то же, что /cron/{token}: чистка, бэкап, рассылка webmention.
     */
    public function cronTest(): void
    {
        if (!$this->validCsrf('/admin/status')) {
            return;
        }

        $maintenance = new Maintenance();
        $report = $maintenance->run(true);
        $maintenance->touch();

        $backup = '—';
        $backupReport = $report['backup'];
        if ($backupReport !== null && $backupReport['ok'] === true) {
            $backup = basename($backupReport['path']);
        }

        $mentions = $report['webmentions'];

        Audit::log('system.cron_test', 'settings', null, [
            'backup' => $backup,
            'webmentions' => $mentions,
            'outbox' => $report['outbox'],
        ]);

        Session::setFlash('admin', $this->t('status.cron_test_done', [
            'backup' => $backup,
            'sent' => $mentions['sent'],
            'errors' => $mentions['errors'],
            'outbox' => $report['outbox'],
        ]));

        Redirect::to('/admin/status');
    }

    public function audit(): string
    {
        $limit = 100;
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $offset = ($page - 1) * $limit;
        $total = Audit::count();

        return $this->adminRender('admin/audit/index', [
            'title' => $this->t('admin.audit_title'),
            'active' => 'audit',
            'rows' => Audit::latest($limit, $offset),
            'total' => $total,
            'page' => $page,
            'last_page' => Paginator::lastPageFor($total, $limit),
        ]);
    }

    /** Отчёт по качеству контента (GET). */
    public function content(): string
    {
        $report = (new ContentAudit())->report();

        return $this->adminRender('admin/content/index', [
            'title' => $this->t('admin.content_title'),
            'active' => 'content',
            'report' => $report,
        ]);
    }

    /** Создать резервную копию по кнопке (POST). */
    public function backupNow(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_expired'));
            Redirect::to('/admin/status');
            return;
        }

        $includeEnv = $this->request()->post('include_env')->asString() === '1';

        $result = (new BackupService(dirname(__DIR__, 3)))->create(7, $includeEnv);

        if ($result['ok']) {
            Session::setFlash('admin', $this->t('status.backup_created', ['name' => basename($result['path'])]));
        } else {
            Session::setFlash('admin_error', $this->t('status.backup_failed', ['error' => $result['error']]));
        }

        Redirect::to('/admin/status');
    }

    /** Обновить движок из загруженного ZIP-архива (POST). */
    public function updatePackage(): void
    {
        if (!$this->validCsrf('/admin/status')) {
            return;
        }

        $file = $_FILES['package'] ?? null;

        if (!is_array($file)
            || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
            Session::setFlash('admin_error', $this->t('status.update_upload_failed'));
            Redirect::to('/admin/status');

            return;
        }

        if (strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION)) !== 'zip') {
            Session::setFlash('admin_error', $this->t('status.update_upload_failed'));
            Redirect::to('/admin/status');

            return;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'mts-update-');
        if ($tmp === false || !move_uploaded_file((string) $file['tmp_name'], $tmp)) {
            if (is_string($tmp)) {
                @unlink($tmp);
            }
            Session::setFlash('admin_error', $this->t('status.update_upload_failed'));
            Redirect::to('/admin/status');

            return;
        }

        try {
            $result = (new Updater(dirname(__DIR__, 3)))->update($tmp);
        } finally {
            @unlink($tmp);
        }

        Audit::log('system.update', 'settings', null, [
            'ok' => $result['ok'],
            'from' => $result['from'],
            'to' => $result['to'],
            'files' => $result['files'],
            'rolled_back' => $result['rolled_back'],
        ]);

        if ($result['ok']) {
            Session::setFlash('admin', $this->t('status.update_done', [
                'from' => $result['from'],
                'to' => $result['to'],
                'files' => (string) $result['files'],
                'backup' => $result['backup'],
                'migrations' => $result['migrations'] !== '' ? $result['migrations'] : '—',
            ]));
        } else {
            Session::setFlash('admin_error', $this->t('status.update_failed', ['error' => $result['error']]));
        }

        Redirect::to('/admin/status');
    }

    /** Скачать готовый архив (GET). */
    public function downloadBackup(string $file): string
    {
        $name = basename($file);

        if (!preg_match('/^backup-[A-Za-z0-9._-]+\.tar\.gz$/', $name)) {
            throw new Http404NotFoundException();
        }

        $path = dirname(__DIR__, 3) . '/storage/backups/' . $name;
        if (!is_file($path)) {
            throw new Http404NotFoundException();
        }

        BinaryResponse::send((string) file_get_contents($path), 'application/gzip', [
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Content-Length' => (string) filesize($path),
            'Cache-Control' => 'no-store',
        ]);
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


    /**
     * Скачать экспорт контента (GET).
     *
     * Архив собирается во временный файл в storage/exports и сразу удаляется:
     * держать копии контента на диске незачем, это не резервная копия.
     */
    public function exportContent(): string
    {
        $result = (new ContentExport(dirname(__DIR__, 3)))->build();

        if (!$result['ok']) {
            Session::setFlash('admin_error', $this->t('status.export_failed', ['error' => $result['error']]));
            Redirect::to('/admin/status');

            return '';
        }

        $name = basename($result['path']);
        $content = (string) file_get_contents($result['path']);
        @unlink($result['path']);

        BinaryResponse::send($content, 'application/zip', [
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Content-Length' => (string) strlen($content),
            'Cache-Control' => 'no-store',
        ]);
    }
    /**
     * Восстановить сайт из выбранной копии (POST).
     *
     * Сервис сам делает страховочную копию, а при ошибке дампа возвращает её
     * обратно. Само действие необратимо для всего, что появилось после копии,
     * поэтому кнопка спрашивает подтверждение.
     */
    public function restoreBackup(): void
    {
        if (!$this->validCsrf('/admin/status')) {
            return;
        }

        $file = (string) $this->request()->post('file')->asString('');

        $result = (new RestoreService(dirname(__DIR__, 3)))->restore($file);

        if ($result['ok']) {
            Session::setFlash('admin', $this->t('status.restore_done', [
                'name' => $result['file'],
                'statements' => $result['statements'],
                'uploads' => $result['uploads'],
                'safety' => $result['safety'],
            ]));
        } else {
            Session::setFlash('admin_error', $this->t('status.restore_failed', ['error' => $result['error']]));
        }

        Redirect::to('/admin/status');
    }

}
