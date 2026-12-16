<?php

declare(strict_types=1);

/*
 * Публичная страница публикации: /publish.
 *
 * Маршруты подключаются относительно префикса из plugin.json.
 * Классы плагина загружает ранний PluginAutoloader (public/index.php, console),
 * поэтому require_once здесь не нужен.
 */

Route::get('/', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'index');
Route::post('/', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'store');
Route::get('/posts', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'posts');
Route::get('/edit/{id}', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'edit');
Route::post('/edit/{id}', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'update');
Route::post('/edit/{id}/delete', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'destroy');
