<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Backup\BackupService;
use App\Services\Content\ContentAudit;
use App\Services\Health\Readiness;
use App\Services\Http\BinaryResponse;
use App\Services\Maintenance\Maintenance;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\System\CacheCleaner;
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
        foreach (glob(dirname(__DIR__, 2) . '/storage/backups/backup-*.tar.gz') ?: [] as $file) {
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
            'cron_url' => '/cron/' . $maintenance->token(),
            'cron_last' => $maintenance->lastRunAt(),
            'backups' => $backups,
            'cache' => CacheCleaner::stats(),
        ]);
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
            'last_page' => max(1, (int) ceil($total / $limit)),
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
        }

        $result = (new BackupService(dirname(__DIR__, 2)))->create();

        if ($result['ok']) {
            Session::setFlash('admin', $this->t('status.backup_created', ['name' => basename($result['path'])]));
        } else {
            Session::setFlash('admin_error', $this->t('status.backup_failed', ['error' => $result['error']]));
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

        $path = dirname(__DIR__, 2) . '/storage/backups/' . $name;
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
}
