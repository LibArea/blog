<?php

declare(strict_types=1);

use App\Bootstrap\BaseContainer;
use App\Middlewares\AdminMiddleware;

/*
 * Маршруты активных плагинов.
 *
 * Каждый плагин объявляет их в своём файле (по умолчанию `routes.php`)
 * относительно префикса `/plugin/{slug}`. Если в манифесте указано
 * `"admin": true`, вся группа дополнительно закрывается AdminMiddleware.
 *
 * Файл существует постоянно: активность плагинов меняется через админку,
 * и после изменения PluginManager трогает этот файл, чтобы HLEB пересобрал
 * кеш маршрутов (config/common.php, `routes.auto-update`).
 */

$manager = BaseContainer::instance()->plugins();

foreach ($manager->routeGroups() as $group) {
    // Плагин может занять свой «человеческий» префикс (/series/...), иначе — /plugin/{slug}.
    $prefix = (string) ($group['prefix'] ?? '') ?: '/plugin/' . $group['slug'];

    try {
        if ($group['admin']) {
            Route::toGroup()->prefix($prefix)->middleware(AdminMiddleware::class);
        } else {
            Route::toGroup()->prefix($prefix);
        }

        require $group['file'];
    } catch (\Throwable $e) {
        // Сломанный файл маршрутов не должен ронять весь сайт.
        @file_put_contents(
            dirname(__DIR__) . '/storage/logs/plugins.log',
            sprintf("[%s] %s: маршруты не загружены: %s\n", date('Y-m-d H:i:s'), $group['slug'], $e->getMessage()),
            FILE_APPEND | LOCK_EX
        );
    } finally {
        Route::endGroup();
    }
}
