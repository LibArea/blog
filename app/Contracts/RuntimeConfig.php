<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Конфигурация выполнения (конфиг-файлы приложения).
 *
 * Отделена от App\Models\Settings (настройки сайта из БД): здесь — параметры
 * конфиг-файлов (main.php, common.php и др.), которые предоставляет фреймворк.
 * Hleb-адаптер (App\Models\HlebConfigAdapter) реализует интерфейс; сервисы
 * не знают, откуда читается конфиг.
 */
interface RuntimeConfig
{
    /**
     * Параметр из конфиг-файла $name по ключу $key.
     */
    public function param(string $name, string $key): mixed;

    /**
     * Параметр из конфиг-файла 'main' по ключу $key.
     */
    public function main(string $key): mixed;
}
