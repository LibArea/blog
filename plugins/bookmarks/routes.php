<?php

declare(strict_types=1);

/*
 * Маршруты плагина «Закладки» относительно префикса /bookmarks из plugin.json:
 *   GET  /bookmarks                 — страница «Читать позже»
 *   POST /bookmarks/toggle/{post_id} — добавить/убрать запись из закладок
 */

Route::get('/', null)->controller(\Plugins\Bookmarks\BookmarkController::class, 'index')->name('plugin.bookmarks.index');
Route::post('/toggle/{post_id}', null)->controller(\Plugins\Bookmarks\BookmarkController::class, 'toggle')->where(['post_id' => '[0-9]+'])->name('plugin.bookmarks.toggle');
