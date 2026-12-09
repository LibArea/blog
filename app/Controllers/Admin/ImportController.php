<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Auth\AuthService;
use App\Services\Import\WordPressImporter;
use App\Services\Import\WordPressWxr;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Админка: импорт из WordPress (файл экспорта WXR).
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

    /** Загрузить WXR и выполнить импорт (POST). */
    public function upload(): void
    {
        if (!$this->validCsrf('/admin/import')) {
            return;
        }

        $file = $_FILES['wxr'] ?? null;
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))
        ) {
            Session::setFlash('admin_error', $this->t('admin.import_no_file'));
            Redirect::to('/admin/import');
        }

        $name = (string) ($file['name'] ?? '');
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'xml') {
            Session::setFlash('admin_error', $this->t('admin.import_bad_ext'));
            Redirect::to('/admin/import');
        }

        if ((int) ($file['size'] ?? 0) > WordPressWxr::MAX_BYTES) {
            Session::setFlash('admin_error', $this->t('admin.import_too_big', ['mb' => 64]));
            Redirect::to('/admin/import');
        }

        $auth = new AuthService();
        $adminId = (int) ($auth->user()['id'] ?? 0);
        if ($adminId <= 0) {
            Redirect::to('/login');
        }

        try {
            $stats = (new WordPressImporter($adminId))->importFile((string) $file['tmp_name']);
        } catch (\Throwable $e) {
            Session::setFlash('admin_error', $this->t('admin.import_error') . ' ' . $e->getMessage());
            Redirect::to('/admin/import');
            return;
        }

        Audit::log('content.import', 'settings', null, [
            'posts' => $stats['posts'],
            'pages' => $stats['pages'],
            'comments' => $stats['comments'],
        ]);

        Session::setFlash('admin', $this->t('admin.import_report', [
            'posts' => $stats['posts'],
            'pages' => $stats['pages'],
            'skipped' => $stats['skipped'],
            'comments' => $stats['comments'],
            'categories' => $stats['categories'],
            'tags' => $stats['tags'],
        ]));

        if ($stats['errors'] !== []) {
            Session::setFlash('admin_error', $this->t('admin.import_report_errors') . ' ' . implode('; ', $stats['errors']));
        }

        Redirect::to('/admin/import');
    }
}
