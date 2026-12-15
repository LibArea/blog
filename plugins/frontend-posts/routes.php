<?php

declare(strict_types=1);

/*
 * Публичная страница публикации: /publish.
 *
 * Маршруты подключаются относительно префикса из plugin.json.
 * Классы подключаются явно: маршруты разбираются раньше загрузки плагинов.
 */

require_once __DIR__ . '/plugin.php';
require_once __DIR__ . '/PublishController.php';

Route::get('/', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'index');
Route::post('/', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'store');
Route::get('/edit/{id}', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'edit');
Route::post('/edit/{id}', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'update');
