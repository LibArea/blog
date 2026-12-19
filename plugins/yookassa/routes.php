<?php

declare(strict_types=1);

/*
 * Вебхук ЮKassa: /plugin/yookassa/webhook.
 *
 * Маршрут публичный: ЮKassa присылает уведомление без авторизации.
 * Подлинность платежа проверяет WebhookController отдельным запросом к API.
 */

Route::post('/webhook', null)->controller(\Plugins\YooKassa\WebhookController::class, 'handle')->name('plugin.yookassa.webhook');
