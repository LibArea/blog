<?php

declare(strict_types=1);

/*
 * Публичные адреса серии: /series/{slug}.
 *
 * Классы плагина загружает ранний PluginAutoloader ещё до разбора маршрутов,
 * поэтому require_once здесь не нужен.
 */

Route::get('/{slug}', null)->controller(\Plugins\Series\SeriesController::class, 'show')->name('plugin.series.show');
