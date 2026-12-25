<?php

declare(strict_types=1);

/*
 * Публичные адреса подписок на авторов.
 *
 * Маршруты объявлены относительно префикса `/feeds` из plugin.json
 * (его подключает routes/plugins.php), поэтому полные адреса:
 *   POST /feeds/subscribe/{author_id}
 *   POST /feeds/unsubscribe/{author_id}
 *
 * Классы плагина загружает ранний PluginAutoloader ещё до разбора маршрутов,
 * поэтому require_once здесь не нужен.
 *
 * Подписка/отписка принимают POST с CSRF-токеном. При запросе с заголовком
 * X-Requested-With возвращается JSON для кнопки на странице автора, иначе —
 * редирект назад с flash-сообщением.
 */

// Подписка / отписка от автора.
Route::post('/subscribe/{author_id}', null)->controller(\Plugins\Feeds\SubscribeController::class, 'subscribe')->where(['author_id' => '[0-9]+'])->name('plugin.feeds.subscribe');
Route::post('/unsubscribe/{author_id}', null)->controller(\Plugins\Feeds\SubscribeController::class, 'unsubscribe')->where(['author_id' => '[0-9]+'])->name('plugin.feeds.unsubscribe');

// Авторы для окна настройки ленты (JSON, поиск и пагинация).
Route::get('/authors', null)->controller(\Plugins\Feeds\FeedSettingsController::class, 'authors')->name('plugin.feeds.authors');

// Личные страницы автора: мои записи и статистика.
Route::get('/my-posts', null)->controller(\Plugins\Feeds\UserContentController::class, 'posts')->name('plugin.feeds.posts');
Route::get('/stats', null)->controller(\Plugins\Feeds\UserContentController::class, 'stats')->name('plugin.feeds.stats');
