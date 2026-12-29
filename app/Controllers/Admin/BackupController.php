<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Backup\BackupService;
use App\Services\Backup\RestoreService;
use App\Services\Export\ContentExport;
use App\Services\Http\BinaryResponse;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Админка: резервные копии, восстановление и экспорт контента.
 */
final class BackupController extends Controller
{
    use AdminHelpers;

    /** Создать резервную копию по кнопке (POST). */
    public function backupNow(): void
    {
        $includeEnv = $this->request()->post('include_env')->asString() === '1';

        $result = (new BackupService(dirname(__DIR__, 3)))->create(7, $includeEnv);

        if ($result['ok']) {
            $name = basename($result['path']);
            if (($result['s3_error'] ?? null) !== null) {
                $this->container->appSession()->setFlash('admin_error', $this->t('status.backup_s3_partial', [
                    'name' => $name,
                    'error' => $result['s3_error'],
                ]));
            } else {
                $this->container->appSession()->setFlash('admin', $this->t('status.backup_created', ['name' => $name]));
            }
        } else {
            $this->container->appSession()->setFlash('admin_error', $this->t('status.backup_failed', ['error' => $result['error']]));
        }

        $this->container->appRedirect()->to(route('admin.status.index'));
    }

    /** Повторно отправить уже созданный локальный архив в S3 (POST). */
    public function sendBackupS3(): void
    {
        $file = (string) $this->request()->post('file')->value();

        $result = (new BackupService(dirname(__DIR__, 3)))->uploadToS3($file);

        if ($result['ok']) {
            $message = $this->t('status.backup_s3_sent', ['name' => basename($file)]);
            if (($result['error'] ?? '') !== '') {
                $message .= ' ' . $result['error'];
            }
            $this->container->appSession()->setFlash('admin', $message);
        } else {
            $this->container->appSession()->setFlash('admin_error', $this->t('status.backup_s3_send_failed', [
                'error' => (string) ($result['error'] ?? ''),
            ]));
        }

        $this->container->appRedirect()->to(route('admin.status.index'));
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

    /**
     * Восстановить сайт из выбранной копии (POST).
     *
     * Сервис сам делает страховочную копию, а при ошибке дампа возвращает её
     * обратно. Само действие необратимо для всего, что появилось после копии,
     * поэтому кнопка спрашивает подтверждение.
     */
    public function restoreBackup(): void
    {
        $file = (string) $this->request()->post('file')->asString('');

        $result = (new RestoreService(dirname(__DIR__, 3)))->restore($file);

        if ($result['ok']) {
            $this->container->appSession()->setFlash('admin', $this->t('status.restore_done', [
                'name' => $result['file'],
                'statements' => $result['statements'],
                'uploads' => $result['uploads'],
                'safety' => $result['safety'],
            ]));
        } else {
            $this->container->appSession()->setFlash('admin_error', $this->t('status.restore_failed', ['error' => $result['error']]));
        }

        $this->container->appRedirect()->to(route('admin.status.index'));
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
            $this->container->appSession()->setFlash('admin_error', $this->t('status.export_failed', ['error' => $result['error']]));
            $this->container->appRedirect()->to(route('admin.status.index'));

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
}
