<?php

declare(strict_types=1);

namespace App\Commands;

use Hleb\Base\Task;

/**
 * Создать пару ключей для подписи плагинов.
 *
 *   php console plugin-keygen
 *
 * Приватный ключ сохраняется в storage/keys/plugin-private.pem (0600),
 * публичный выводится в консоль — его отпечаток и PEM добавляются
 * в настройку plugins.trusted_keys.
 */
class PluginKeygen extends Task
{
    /** php console plugin-keygen **/

    protected function run(): int
    {
        $root = dirname(__DIR__, 2);
        $dir = $root . '/storage/keys';
        $path = $dir . '/plugin-private.pem';

        if (is_file($path)) {
            echo 'Ключ уже существует: storage/keys/plugin-private.pem' . PHP_EOL;
            echo 'Удалите его вручную, если нужен новый.' . PHP_EOL;

            return self::ERROR_CODE;
        }

        try {
            $pair = \App\Services\Plugins\PluginSignature::generateKeyPair();
        } catch (\RuntimeException $e) {
            echo 'Не удалось создать ключ: ' . $e->getMessage() . PHP_EOL;

            return self::ERROR_CODE;
        }

        $privatePem = $pair['private'];
        $publicPem = $pair['public'];

        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            echo 'Не удалось создать каталог storage/keys.' . PHP_EOL;

            return self::ERROR_CODE;
        }

        file_put_contents($path, $privatePem);
        @chmod($path, 0600);

        $fingerprint = \App\Services\Plugins\PluginSignature::fingerprint($publicPem);

        echo 'Приватный ключ: storage/keys/plugin-private.pem' . PHP_EOL;
        echo 'Отпечаток: ' . $fingerprint . PHP_EOL;
        echo 'Добавьте в настройку plugins.trusted_keys JSON-объект:' . PHP_EOL;
        echo json_encode([$fingerprint => $publicPem], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;

        return self::SUCCESS_CODE;
    }
}
