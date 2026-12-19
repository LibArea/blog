<?php

declare(strict_types=1);

/*
 * ResultURL Robokassa: /plugin/robokassa/result.
 *
 * Robokassa присылает сюда GET или POST после успешной оплаты. Маршрут
 * публичный, подлинность подтверждается подписью Password2 в контроллере.
 */

Route::get('/result', null)->controller(\Plugins\Robokassa\ResultController::class, 'handle');
Route::post('/result', null)->controller(\Plugins\Robokassa\ResultController::class, 'handle');
