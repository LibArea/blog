<?php

declare(strict_types=1);

/*
 * Публичная страница публикации: /publish.
 *
 * Маршруты подключаются относительно префикса из plugin.json.
 * Классы плагина загружает ранний PluginAutoloader (public/index.php, console),
 * поэтому require_once здесь не нужен.
 */

Route::get('/', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'index')->name('plugin.frontend-posts.index');
Route::post('/', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'store')->name('plugin.frontend-posts.store');
Route::get('/tags-suggest', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'tagsSuggest')->name('plugin.frontend-posts.tags-suggest');
Route::get('/link-preview', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'linkPreview')->name('plugin.frontend-posts.link-preview');
Route::get('/embed-preview', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'embedPreview')->name('plugin.frontend-posts.embed-preview');
Route::get('/coauthors-suggest', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'coauthorsSuggest')->name('plugin.frontend-posts.coauthors-suggest');
Route::get('/edit/{id}', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'edit')->where(['id' => '[0-9]+'])->name('plugin.frontend-posts.edit');
Route::post('/edit/{id}', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'update')->where(['id' => '[0-9]+'])->name('plugin.frontend-posts.update');
Route::post('/edit/{id}/delete', null)->controller(\Plugins\FrontendPosts\PublishController::class, 'destroy')->where(['id' => '[0-9]+'])->name('plugin.frontend-posts.delete');
