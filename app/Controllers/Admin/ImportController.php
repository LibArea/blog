<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Admin\ImportAdminService;
use App\Services\Auth\AuthService;
use App\Services\Import\WordPressWxr;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;
use Hleb\Static\Log;

/**
 * Админка: импорт из WordPress (WXR) и из архива «Экспорт контента».
 */
final class ImportController extends Controller
{
    use AdminHelpers;

    /** Форма загрузки файла экспорта. */
    public function index(): string
    {
        return $this->adminRender('admin/import/index', [
            'title' => $this->t('admin.import_title'),
            'active' => 'import',
            'csrf' => Csrf::token(),
            'maxMb' => (int) round(WordPressWxr::MAX_BYTES / 1048576),
        ]);
    }

    /** Импорт архива «Экспорт контента» (POST). */
    public function importExport(): void
    {
        $file = $this->request()->getFiles('export_file');
        $adminId = (int) (($this->container->auth())->user()['id'] ?? 0);
        $preserveRoles = $this->request()->post('preserve_roles')->asString() === '1';

        $result = $this->service()->importExport(
            is_array($file) ? $file : [],
            $adminId,
            $preserveRoles
        );

        $this->container->appSession()->setFlash($result['ok'] ? 'admin' : 'admin_error', $result['message']);
        $this->container->appRedirect()->to(route('admin.import.index'));
    }

    /** Загрузить WXR и выполнить импорт (POST). */
    public function upload(): void
    {
        $file = $this->request()->getFiles('wxr');
        $adminId = (int) (($this->container->auth())->user()['id'] ?? 0);
        if ($adminId <= 0) {
            $this->container->appRedirect()->to(route('login'));
        }

        $result = $this->service()->importWordPress(
            is_array($file) ? $file : [],
            $adminId,
            (string) $this->container->requestId()->get()
        );

        if (!$result['ok']) {
            if (isset($result['log'])) {
                Log::error($result['log']['message'], $result['log']['context']);
            }
            $this->container->appSession()->setFlash('admin_error', $result['message']);
            $this->container->appRedirect()->to(route('admin.import.index'));

            return;
        }

        $this->container->appSession()->setFlash('admin', $result['message']);
        if ($result['errors'] !== '') {
            $this->container->appSession()->setFlash('admin_error', $result['errors']);
        }

        $this->container->appRedirect()->to(route('admin.import.index'));
    }

    private function service(): ImportAdminService
    {
        $root = dirname(__DIR__, 3);

        return new ImportAdminService(
            $this->container->contentImportService($root),
            fn (int $adminId): \App\Services\Import\WordPressImporter => $this->container->wordpressImporter($adminId),
            $this->container->auditService(),
        );
    }
}
