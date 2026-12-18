<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\System\Updater;
use Hleb\Base\Task;

/**
 * Обновление движка из ZIP-архива.
 *
 *   php console update path/to/myblog-hleb2-0.8.0-github.zip
 *
 * Перед заменой файлов создаётся страховочная копия базы и uploads. При
 * ошибке записи файлов или миграций изменённые файлы возвращаются, а база —
 * из страховочной копии. .env и storage/ из архива не перезаписываются.
 */
class Update extends Task
{
    /** php console update [zip] **/

    protected function run(string $file = ''): int
    {
        $root = dirname(__DIR__, 2);

        if ($file === '') {
            echo 'Укажите ZIP-архив: php console update path/to/release.zip' . PHP_EOL;

            return self::ERROR_CODE;
        }

        if (!is_file($file) && is_file($root . '/' . ltrim($file, '/\\'))) {
            $file = $root . '/' . ltrim($file, '/\\');
        }

        $result = (new Updater($root))->update($file);

        if (!$result['ok']) {
            echo 'Ошибка обновления: ' . $result['error'] . PHP_EOL;
            if ($result['backup'] !== '') {
                echo 'Страховочная копия: ' . $result['backup'] . PHP_EOL;
            }

            return self::ERROR_CODE;
        }

        echo 'Обновлено: ' . $result['from'] . ' → ' . $result['to'] . PHP_EOL;
        echo 'Файлов применено: ' . $result['files'] . PHP_EOL;
        echo 'Страховочная копия: ' . $result['backup'] . PHP_EOL;
        echo 'Миграции: ' . ($result['migrations'] !== '' ? $result['migrations'] : '—') . PHP_EOL;
        echo 'Кэш очищен.' . PHP_EOL;

        return self::SUCCESS_CODE;
    }
}
