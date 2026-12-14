<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\Plugins\PluginSignature;
use Hleb\Base\Task;

/**
 * Подписать плагин приватным ключом.
 *
 *   php console plugin-sign series
 *   php console plugin-sign series --key=storage/keys/other.pem
 *
 * В каталог плагина записывается plugin.sig — подпись отсортированного списка
 * хешей файлов. Изменение любого файла после подписи ломает проверку.
 */
class PluginSign extends Task
{
    /** php console plugin-sign <slug> [--key=path] **/

    protected function run(string $slug = '', string $key = ''): int
    {
        $root = dirname(__DIR__, 2);

        if ($slug === '') {
            echo 'Укажите slug плагина: php console plugin-sign series' . PHP_EOL;

            return self::ERROR_CODE;
        }

        $dir = $root . '/plugins/' . basename($slug);
        if (!is_dir($dir) || !is_file($dir . '/plugin.json')) {
            echo 'Плагин не найден: ' . $slug . PHP_EOL;

            return self::ERROR_CODE;
        }

        $keyPath = $key !== '' ? $key : $root . '/storage/keys/plugin-private.pem';
        if (!str_starts_with($keyPath, '/') && !preg_match('/^[A-Za-z]:[\\\\\/]/', $keyPath)) {
            $keyPath = $root . '/' . ltrim($keyPath, '/\\');
        }

        if (!is_file($keyPath)) {
            echo 'Приватный ключ не найден: ' . $keyPath . PHP_EOL;
            echo 'Создайте его командой: php console plugin-keygen' . PHP_EOL;

            return self::ERROR_CODE;
        }

        try {
            $result = PluginSignature::sign($dir, (string) file_get_contents($keyPath));
        } catch (\RuntimeException $e) {
            echo 'Подпись не создана: ' . $e->getMessage() . PHP_EOL;

            return self::ERROR_CODE;
        }

        echo 'Подписано: ' . $slug . PHP_EOL;
        echo 'Ключ: ' . $result['key_id'] . PHP_EOL;
        echo 'Файл: plugins/' . $slug . '/' . PluginSignature::FILE . PHP_EOL;

        return self::SUCCESS_CODE;
    }
}
