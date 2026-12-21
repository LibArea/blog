<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Auth\AuthService;
use App\Services\Export\ContentImport;
use App\Services\Import\ImportException;
use App\Services\Import\WordPressImporter;
use App\Services\Import\WordPressWxr;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;
use Hleb\Static\Log;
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

    /**
     * Импорт архива «Экспорт контента» (POST).
     *
     * Принимает ZIP с export.json или сам JSON. Пароли, секреты и настройки
     * не переносятся; пользователи создаются с недоступным паролем.
     */
    public function importExport(): void
    {

        $file = $this->request()->getFiles('export_file');
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))
        ) {
            Session::setFlash('admin_error', $this->t('admin.import_no_file'));
            Redirect::to(route('admin.import.index'));

            return;
        }

        $name = strtolower((string) ($file['name'] ?? ''));
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        if (!in_array($extension, ['zip', 'json'], true)) {
            Session::setFlash('admin_error', $this->t('admin.import_bad_ext'));
            Redirect::to(route('admin.import.index'));

            return;
        }

        if ((int) ($file['size'] ?? 0) > ContentImport::MAX_BYTES) {
            Session::setFlash('admin_error', $this->t('admin.import_too_big', ['mb' => 64]));
            Redirect::to(route('admin.import.index'));

            return;
        }

        $auth = new AuthService();
        $adminId = (int) ($auth->user()['id'] ?? 0);

        $preserveRoles = $this->request()->post('preserve_roles')->asString() === '1';
        $result = (new ContentImport(dirname(__DIR__, 3)))
            ->import((string) $file['tmp_name'], $adminId, $extension, $preserveRoles);

        if (!$result['ok']) {
            Session::setFlash('admin_error', $this->t('admin.import_export_error', ['error' => $this->t($result['error'])]));
            Redirect::to(route('admin.import.index'));

            return;
        }

        Audit::log('content.import_export', 'settings', null, [
            'posts' => $result['posts'],
            'pages' => $result['pages'],
            'comments' => $result['comments'],
        ]);

        $report = $this->t('admin.import_export_report', [
            'posts' => $result['posts'],
            'pages' => $result['pages'],
            'comments' => $result['comments'],
            'users' => $result['users'],
            'terms' => $result['terms'],
            'media' => $result['media'],
            'menu' => $result['menu'],
            'skipped' => $result['skipped'],
        ]);

        $warnings = array_values(array_unique(array_map(
            fn (string $key): string => $this->t($key),
            $result['warnings']
        )));
        if ($warnings !== []) {
            $report .= ' ' . implode(' ', $warnings);
        }

        Session::setFlash('admin', $report);

        Redirect::to(route('admin.import.index'));
    }
    /** Загрузить WXR и выполнить импорт (POST). */
    public function upload(): void
    {

        $file = $this->request()->getFiles('wxr');
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))
        ) {
            Session::setFlash('admin_error', $this->t('admin.import_no_file'));
            Redirect::to(route('admin.import.index'));

            return;
        }

        $name = (string) ($file['name'] ?? '');
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'xml') {
            Session::setFlash('admin_error', $this->t('admin.import_bad_ext'));
            Redirect::to(route('admin.import.index'));

            return;
        }

        if ((int) ($file['size'] ?? 0) > WordPressWxr::MAX_BYTES) {
            Session::setFlash('admin_error', $this->t('admin.import_too_big', ['mb' => 64]));
            Redirect::to(route('admin.import.index'));

            return;
        }

        $auth = new AuthService();
        $adminId = (int) ($auth->user()['id'] ?? 0);
        if ($adminId <= 0) {
            Redirect::to(route('login'));
        }

        try {
            $stats = (new WordPressImporter($adminId))->importFile((string) $file['tmp_name']);
        } catch (ImportException $e) {
            Session::setFlash('admin_error', $this->t('admin.import_error') . ' ' . $e->getMessage());
            Redirect::to(route('admin.import.index'));
            return;
        } catch (\Throwable $e) {
            Log::error('admin.import: ' . $e->getMessage(), [
                'request_id' => $this->container->requestId()->get(),
                'place' => $e->getFile() . ':' . $e->getLine(),
            ]);
            Session::setFlash('admin_error', $this->t('admin.import_failed'));
            Redirect::to(route('admin.import.index'));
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

        Redirect::to(route('admin.import.index'));
    }
}
