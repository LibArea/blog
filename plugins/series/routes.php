<?php

declare(strict_types=1);

/*
 * Публичные адреса серии: /series/{slug}.
 *
 * Класс плагина грузится менеджером при boot, то есть уже после разбора
 * маршрутов, поэтому оба файла подключаются здесь явно. require_once
 * безопасен: повторная загрузка менеджером ничего не сделает.
 */

require_once __DIR__ . '/plugin.php';
require_once __DIR__ . '/SeriesController.php';

Route::get('/{slug}', null)->controller(\Plugins\Series\SeriesController::class, 'show');
