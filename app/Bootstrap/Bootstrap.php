<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Services\Plugins\PluginAutoloader;

/**
 * Общая инициализация точки входа: веб-запрос (`public/index.php`) и консоль
 * (`console`) обязаны одинаково загрузить `.env` и зарегистрировать
 * автозагрузчик плагинов.
 *
 * Иначе консольные задачи (миграции, cron, обслуживание) подключаются к другой
 * базе или не видят классы плагинов. Вызывается до старта фреймворка HLEB.
 */
final class Bootstrap
{
    /**
     * Загрузить окружение и автозагрузчик классов плагинов.
     *
     * @param string $root корень приложения (каталог с `.env` и `plugins/`)
     */
    public static function init(string $root): void
    {
        $root = rtrim($root, '/\\');

        require_once $root . '/app/Bootstrap/Env.php';
        Env::load($root . '/.env');

        // Классы плагинов нужны уже при разборе их маршрутов (до boot плагинов).
        require_once $root . '/app/Services/Plugins/PluginAutoloader.php';
        PluginAutoloader::register($root);
    }
}
