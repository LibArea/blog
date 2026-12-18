<?php

declare(strict_types=1);

namespace App\Commands;

use App\Services\Backup\BackupService;
use App\Services\Backup\S3Storage;
use Hleb\Base\Task;

/**
 * Р РµР·РµСЂРІРЅР°СЏ РєРѕРїРёСЏ СЃР°Р№С‚Р° РѕРґРЅРѕР№ РєРѕРјР°РЅРґРѕР№.
 *
 * Р’ Р°СЂС…РёРІ РїРѕРїР°РґР°СЋС‚: РґР°РјРї Р±Р°Р·С‹ (СЃСЂРµРґСЃС‚РІР°РјРё PDO, Р±РµР· mysqldump), .env,
 * РїСЂРёР·РЅР°Рє СѓСЃС‚Р°РЅРѕРІРєРё Рё РІСЃРµ Р·Р°РіСЂСѓР¶РµРЅРЅС‹Рµ С„Р°Р№Р»С‹. РђСЂС…РёРІ РєР»Р°РґС‘С‚СЃСЏ РІ storage/backups,
 * СЃС‚Р°СЂС‹Рµ РєРѕРїРёРё СЃРІРµСЂС… Р»РёРјРёС‚Р° СѓРґР°Р»СЏСЋС‚СЃСЏ.
 *
 *   php console backup [keep] [with-env]
 *
 * with-env=1 включает .env и installed.lock (только для переноса на другой сервер).
 *
 * Р’РѕСЃСЃС‚Р°РЅРѕРІР»РµРЅРёРµ:
 *   php console restore backup-...tar.gz
 */
class Backup extends Task
{
    /** php console backup [keep] **/

    protected function run(int $keep = 7, int $withEnv = 0): int
    {
        $service = new BackupService(dirname(__DIR__, 2));
        $result = $service->create($keep, $withEnv !== 0);

        if (!$result['ok']) {
            echo $result['error'] . PHP_EOL;

            return self::ERROR_CODE;
        }

        echo 'Р“РѕС‚РѕРІРѕ: ' . $result['path'] . PHP_EOL;
        echo 'Р Р°Р·РјРµСЂ: ' . BackupService::humanSize((int) $result['size']) . PHP_EOL;
        echo 'РўР°Р±Р»РёС†: ' . $result['tables'] . ', СЃС‚СЂРѕРє: ' . $result['rows'] . ', С„Р°Р№Р»РѕРІ: ' . $result['files'] . PHP_EOL;
        if ((int) $result['removed'] > 0) {
            echo 'РЈРґР°Р»РµРЅРѕ СЃС‚Р°СЂС‹С… РєРѕРїРёР№: ' . $result['removed'] . PHP_EOL;
        }
        if (!empty($result['s3_uploaded'])) {
            echo 'Р’РЅРµС€РЅРµРµ С…СЂР°РЅРёР»РёС‰Рµ (S3): ' . $result['s3_uploaded'] . PHP_EOL;
            if ((int) $result['s3_removed'] > 0) {
                echo '  СѓРґР°Р»РµРЅРѕ РІ S3: ' . $result['s3_removed'] . PHP_EOL;
            }
        } elseif (S3Storage::configured()) {
            echo 'Р’РЅРµС€РЅРµРµ С…СЂР°РЅРёР»РёС‰Рµ (S3): РЅРµ Р·Р°РіСЂСѓР¶РµРЅРѕ' . PHP_EOL;
        }
        echo 'Р’РѕСЃСЃС‚Р°РЅРѕРІР»РµРЅРёРµ: php console restore ' . basename($result['path']) . PHP_EOL;

        return self::SUCCESS_CODE;
    }
}
