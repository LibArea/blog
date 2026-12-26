<?php

declare(strict_types=1);

/*
 * Converts existing uploaded images to WebP and creates resized variants.
 *
 * Конвертирует ранее загруженные изображения в WebP и создаёт варианты
 * нужных размеров (480 / 1024 / 1600). Старые файлы удаляются.
 */

namespace App\Commands;

use App\Services\Filesystem\PublicPath;
use App\Services\Images\ImageProcessor;
use Hleb\Base\Task;

class OptimizeImages extends Task
{
    /** php console optimize-images **/

    protected function run(): int
    {
        $rows = \App\Bootstrap\BaseContainer::instance()->media()->allPaths();
        $processor = new ImageProcessor();
        $publicDir = PublicPath::dir();

        $converted = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($rows as $row) {
            $path = $row['path'];
            if ($path === '') {
                continue;
            }
            if (str_ends_with(strtolower($path), '.webp')) {
                $skipped++;
                continue;
            }

            $abs = $publicDir . '/' . $path;

            $avatarUserId = \App\Bootstrap\BaseContainer::instance()->user()->findByAvatarId((int) $row['id']);
            $dir = $avatarUserId > 0 ? 'uploads/users/avatars/' . $avatarUserId : null;

            try {
                $image = $processor->processFile($abs, $dir);
            } catch (\Throwable $e) {
                echo 'Ошибка #' . $row['id'] . ': ' . $e->getMessage() . PHP_EOL;
                $failed++;
                continue;
            }

            \App\Bootstrap\BaseContainer::instance()->media()->updateOptimized((int) $row['id'], $image);

            if (is_file($abs)) {
                @unlink($abs);
            }

            echo 'ok #' . $row['id'] . ': ' . $path . ' -> ' . $image['path'] . PHP_EOL;
            $converted++;
        }

        echo 'Готово: ' . $converted . ' конвертировано, ' . $skipped . ' уже WebP, ' . $failed . ' ошибок.' . PHP_EOL;

        return $failed > 0 ? self::ERROR_CODE : self::SUCCESS_CODE;
    }
}
