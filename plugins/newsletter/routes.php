<?php

declare(strict_types=1);

/*
 * Публичные адреса рассылки относительно префикса /newsletter из plugin.json:
 *   POST /newsletter/subscribe     — подписка (письмо с подтверждением)
 *   GET  /newsletter/confirm       — подтверждение подписки по токену
 *   GET  /newsletter/unsubscribe   — отписка по ссылке из письма
 *   POST /newsletter/unsubscribe   — one-click отписка почтового клиента (RFC 8058)
 */

Route::post('/subscribe', null)->controller(\Plugins\Newsletter\SubscribeController::class, 'subscribe')->name('plugin.newsletter.subscribe');
Route::get('/confirm', null)->controller(\Plugins\Newsletter\SubscribeController::class, 'confirm')->name('plugin.newsletter.confirm');
Route::get('/unsubscribe', null)->controller(\Plugins\Newsletter\SubscribeController::class, 'unsubscribe')->name('plugin.newsletter.unsubscribe');
Route::post('/unsubscribe', null)->controller(\Plugins\Newsletter\SubscribeController::class, 'unsubscribePost')->name('plugin.newsletter.unsubscribe.post');
