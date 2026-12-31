<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Services\Export\ContentImport;
use App\Services\I18n\TranslatorService;
use App\Services\Import\ImportException;
use App\Services\Import\WordPressImporter;
use App\Services\Import\WordPressWxr;
use App\Services\Security\Audit;

/**
 * Сценарии админского импорта: проверка загруженного файла, запуск нужного
 * импортёра, запись в аудит и подготовка сообщения для flash.
 *
 * Контроллер отвечает только за чтение запроса, редирект и вывод сообщения.
 */
final class ImportAdminService
{
    /**
     * @param \Closure(int): WordPressImporter $wordpressImporterFactory
     */
    public function __construct(
        private readonly ContentImport $contentImport,
        private readonly \Closure $wordpressImporterFactory,
        private readonly Audit $audit,
    ) {
    }

    /**
     * Импорт архива «Экспорт контента»: ZIP с export.json или сам JSON.
     *
     * @param array<string, mixed> $file элемент из getFiles('export_file')
     * @return array{ok: bool, message: string}
     */
    public function importExport(array $file, int $adminId, bool $preserveRoles): array
    {
        $upload = $this->validateUpload($file, ['zip', 'json'], ContentImport::MAX_BYTES);
        if ($upload['ok'] === false) {
            return ['ok' => false, 'message' => $this->t($upload['error'], $upload['params'])];
        }

        $result = $this->contentImport
            ->import($upload['path'], $adminId, $upload['extension'], $preserveRoles);

        if ($result['ok'] === false) {
            return [
                'ok' => false,
                'message' => $this->t('admin.import_export_error', [
                    'error' => $this->t($result['error']),
                ]),
            ];
        }

        $this->audit->log('content.import_export', 'settings', null, [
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

        $warnings = [];
        foreach ($result['warnings'] as $key) {
            $warnings[] = $this->t($key);
        }
        $warnings = array_values(array_unique($warnings));
        if ($warnings !== []) {
            $report .= ' ' . implode(' ', $warnings);
        }

        return ['ok' => true, 'message' => $report];
    }

    /**
     * Импорт файла WordPress WXR.
     *
     * @param array<string, mixed> $file элемент из getFiles('wxr')
     * @return array{
     *   ok: bool,
     *   message: string,
     *   errors: string,
     *   log?: array{message: string, context: array{request_id: string, place: string}}
     * }
     */
    public function importWordPress(array $file, int $adminId, string $requestId): array
    {
        $upload = $this->validateUpload($file, ['xml'], WordPressWxr::MAX_BYTES);
        if ($upload['ok'] === false) {
            return [
                'ok' => false,
                'message' => $this->t($upload['error'], $upload['params']),
                'errors' => '',
            ];
        }

        try {
            $stats = ($this->wordpressImporterFactory)($adminId)->importFile($upload['path']);
        } catch (ImportException $e) {
            return [
                'ok' => false,
                'message' => $this->t('admin.import_error') . ' ' . $e->getMessage(),
                'errors' => '',
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'message' => $this->t('admin.import_failed'),
                'errors' => '',
                'log' => [
                    'message' => 'admin.import: ' . $e->getMessage(),
                    'context' => [
                        'request_id' => $requestId,
                        'place' => $e->getFile() . ':' . $e->getLine(),
                    ],
                ],
            ];
        }

        $this->audit->log('content.import', 'settings', null, [
            'posts' => $stats['posts'],
            'pages' => $stats['pages'],
            'comments' => $stats['comments'],
        ]);

        $message = $this->t('admin.import_report', [
            'posts' => $stats['posts'],
            'pages' => $stats['pages'],
            'skipped' => $stats['skipped'],
            'comments' => $stats['comments'],
            'categories' => $stats['categories'],
            'tags' => $stats['tags'],
        ]);

        $errors = $stats['errors'] !== []
            ? $this->t('admin.import_report_errors') . ' ' . implode('; ', $stats['errors'])
            : '';

        return ['ok' => true, 'message' => $message, 'errors' => $errors];
    }

    /**
     * @param array<string, mixed> $file
     * @param list<string> $extensions
     * @return array{ok: true, path: string, extension: string}|array{ok: false, error: string, params: array<string, mixed>}
     */
    private function validateUpload(array $file, array $extensions, int $maxBytes): array
    {
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))
        ) {
            return ['ok' => false, 'error' => 'admin.import_no_file', 'params' => []];
        }

        $name = strtolower((string) ($file['name'] ?? ''));
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        if (!in_array($extension, $extensions, true)) {
            return ['ok' => false, 'error' => 'admin.import_bad_ext', 'params' => []];
        }

        if ((int) ($file['size'] ?? 0) > $maxBytes) {
            return [
                'ok' => false,
                'error' => 'admin.import_too_big',
                'params' => ['mb' => (int) round($maxBytes / 1048576)],
            ];
        }

        return ['ok' => true, 'path' => (string) ($file['tmp_name'] ?? ''), 'extension' => $extension];
    }

    /** @param array<string, mixed> $params */
    private function t(string $key, array $params = []): string
    {
        return TranslatorService::instance()->t($key, $params);
    }
}
