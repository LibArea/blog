<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\Plugins\PluginLock;
use Hleb\Base\Task;

/**
 * Проверить контрольные суммы файлов плагинов.
 *
 *   php console plugin-verify           # все плагины
 *   php console plugin-verify series    # один плагин
 *   php console plugin-verify 0 1       # записать хеши заново
 *
 * Хеши записываются при установке плагина в storage/plugin-lock.json.
 * Команда показывает файлы, которые изменились, пропали или появились.
 */
class PluginVerify extends Task
{
    /** php console plugin-verify [slug] **/

    protected function run(string $slug = '', int $write = 0): int
    {
        $root = dirname(__DIR__, 2);
        $pluginsPath = $root . '/plugins';

        if (!is_dir($pluginsPath)) {
            echo 'Каталог plugins не найден.' . PHP_EOL;

            return self::ERROR_CODE;
        }

        $checked = 0;
        $failed = 0;

        foreach (glob($pluginsPath . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);

            if ($slug !== '' && $slug !== '0' && $slug !== $name) {
                continue;
            }

            $checked++;

            if ($write === 1) {
                $version = '';
                $manifest = json_decode((string) @file_get_contents($dir . '/plugin.json'), true);
                if (is_array($manifest)) {
                    $version = trim((string) ($manifest['version'] ?? ''));
                }

                PluginLock::snapshot($root, $name, $dir, $version);
                echo $name . ': хеши записаны' . PHP_EOL;

                continue;
            }

            $result = PluginLock::verify($root, $name, $dir);

            if (!$result['known']) {
                echo $name . ': хеши не записаны (плагин ставился до появления plugin.lock).' . PHP_EOL;

                continue;
            }

            if ($result['ok']) {
                echo $name . ': ok' . PHP_EOL;

                continue;
            }

            $failed++;
            echo $name . ': файлы изменились' . PHP_EOL;

            foreach ($result['changed'] as $path) {
                echo '  изменён: ' . $path . PHP_EOL;
            }
            foreach ($result['missing'] as $path) {
                echo '  удалён: ' . $path . PHP_EOL;
            }
            foreach ($result['extra'] as $path) {
                echo '  добавлен: ' . $path . PHP_EOL;
            }
        }

        if ($checked === 0) {
            echo 'Плагины не найдены.' . PHP_EOL;

            return self::ERROR_CODE;
        }

        return $failed === 0 ? self::SUCCESS_CODE : self::ERROR_CODE;
    }
}
