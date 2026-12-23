<?php

declare(strict_types=1);

/*
 * Админ-маршруты плагина (группа под AdminMiddleware, префикс /plugin/newsletter).
 */

Route::get('/', null)->controller(\Plugins\Newsletter\AdminController::class, 'index')->name('plugin.newsletter.admin');
Route::post('/campaigns', null)->controller(\Plugins\Newsletter\AdminController::class, 'create')->name('plugin.newsletter.admin.create');
Route::post('/campaigns/{id}/send', null)->controller(\Plugins\Newsletter\AdminController::class, 'send')->where(['id' => '[0-9]+'])->name('plugin.newsletter.admin.send');
Route::post('/campaigns/{id}/test', null)->controller(\Plugins\Newsletter\AdminController::class, 'test')->where(['id' => '[0-9]+'])->name('plugin.newsletter.admin.test');
Route::post('/campaigns/{id}/cancel', null)->controller(\Plugins\Newsletter\AdminController::class, 'cancel')->where(['id' => '[0-9]+'])->name('plugin.newsletter.admin.cancel');
Route::get('/subscribers', null)->controller(\Plugins\Newsletter\AdminController::class, 'subscribers')->name('plugin.newsletter.admin.subscribers');
Route::post('/subscribers/{id}/delete', null)->controller(\Plugins\Newsletter\AdminController::class, 'deleteSubscriber')->where(['id' => '[0-9]+'])->name('plugin.newsletter.admin.subscriber.delete');
