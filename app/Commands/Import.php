<?php

declare(strict_types=1);

namespace App\Commands;

use App\Models\Db;
use App\Services\Export\ContentImport;
use Hleb\Base\Task;

/**
 * Импорт контента из архива «Экспорт контента» (export.json или ZIP).
 *
 *   php console import storage/exports/export-0.6.3-20261211-044635.zip
 *
 * Пароли и настройки не переносятся; пользователи создаются с недоступным
 * паролем и должны сбросить его через «Забыли пароль». Изображения
 * импортируются только при наличии файлов в public/uploads.
 */
class Import extends Task
{
    /** php console import [file] **/

    protected function run(string $file = ''): int
    {
        if ($file === '') {
            echo 'Укажите файл: php console import export.zip' . PHP_EOL;

            return self::ERROR_CODE;
        }

        $adminId = $this->adminId();
        $result = (new ContentImport(dirname(__DIR__, 2)))->import($file, $adminId);

        if (!$result['ok']) {
            echo 'Ошибка: ' . $result['error'] . PHP_EOL;

            return self::ERROR_CODE;
        }

        echo 'Импортировано: записей ' . $result['posts']
            . ', страниц ' . $result['pages']
            . ', комментариев ' . $result['comments']
            . ', пользователей ' . $result['users']
            . ', терминов ' . $result['terms']
            . ', медиа ' . $result['media']
            . ', пунктов меню ' . $result['menu'] . PHP_EOL;
        echo 'Пропущено: ' . $result['skipped'] . PHP_EOL;

        foreach ($result['warnings'] as $warning) {
            echo 'Примечание: ' . $warning . PHP_EOL;
        }

        return self::SUCCESS_CODE;
    }

    /** Первый админ как автор записей с неизвестным автором. */
    private function adminId(): int
    {
        try {
            $id = Db::run("SELECT `id` FROM `users` WHERE `role` = 'admin' AND `deleted_at` IS NULL ORDER BY `id` ASC LIMIT 1")
                ->fetchColumn();
        } catch (\Throwable) {
            return 0;
        }

        return $id === false ? 0 : (int) $id;
    }
}
