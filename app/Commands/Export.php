<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\Backup\BackupService;
use App\Services\Export\ContentExport;
use Hleb\Base\Task;

/**
 * Экспорт контента: JSON со всеми данными и Markdown каждой записи.
 *
 *   php console export
 *   php console export /путь/для/архива
 *
 * Это не резервная копия: секреты и пароли в экспорт не попадают, а картинки
 * не дублируются. Для полного восстановления сайта — php console backup.
 */
class Export extends Task
{
    /** php console export [dir] **/

    protected function run(string $dir = ''): int
    {
        $service = new ContentExport(dirname(__DIR__, 2));
        $result = $service->build($dir !== '' ? $dir : null);

        if (!$result['ok']) {
            echo 'Ошибка: ' . $result['error'] . PHP_EOL;

            return self::ERROR_CODE;
        }

        echo 'Готово: ' . $result['path'] . PHP_EOL;
        echo 'Размер: ' . BackupService::humanSize((int) $result['size']) . PHP_EOL;
        echo 'Записей: ' . $result['posts'] . ', страниц: ' . $result['pages']
            . ', комментариев: ' . $result['comments'] . ', пользователей: ' . $result['users']
            . ', медиа: ' . $result['media'] . PHP_EOL;

        if ($result['omitted'] !== []) {
            echo 'Не выгружены настройки с секретами: ' . implode(', ', $result['omitted']) . PHP_EOL;
        }

        return self::SUCCESS_CODE;
    }
}
