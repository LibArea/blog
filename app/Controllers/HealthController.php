<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\Cache\PageCache;
use Hleb\Base\Controller;

/**
 * Проверка состояния сайта для мониторинга: /healthz.
 *
 * Отвечает JSON-ом, без сессии и без кэша. 200 — всё в порядке,
 * 503 — что-то из проверок не прошло.
 */
final class HealthController extends Controller
{
    public function index(): string
    {
        // Ответ зависит от состояния здесь и сейчас — кэшировать нельзя.
        PageCache::disable();

        $this->response()->setHeader('Content-Type', 'application/json; charset=utf-8');
        $this->response()->setHeader('Cache-Control', 'no-store');

        $checks = [
            'db' => $this->databaseOk(),
            'uploads' => $this->uploadsWritable(),
            'cache' => $this->cacheWritable(),
        ];

        $ok = !in_array(false, $checks, true);

        if (!$ok) {
            $this->response()->setStatus(503);
        }

        // Состав проверок раскрываем только в отладке: в проде наружу
        // уходит лишь общий статус, без деталей о правах на каталоги.
        $debug = filter_var(getenv('APP_DEBUG') ?: 'false', FILTER_VALIDATE_BOOL);
        $payload = [
            'status' => $ok ? 'ok' : 'fail',
            'time' => date('c'),
        ];
        if ($debug) {
            $payload['checks'] = $checks;
        }

        \App\Services\Http\BinaryResponse::send(
            (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'application/json; charset=utf-8',
            ['Cache-Control' => 'no-store']
        );
    }

    private function databaseOk(): bool
    {
        try {
            // Не только соединение: ключевая таблица должна существовать.
            return \App\Models\Db::run("SHOW TABLES LIKE 'users'")->fetchColumn() !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    private function uploadsWritable(): bool
    {
        $dir = (defined('HLEB_PUBLIC_DIR') ? (string) HLEB_PUBLIC_DIR : dirname(__DIR__, 2) . '/public') . '/uploads';

        return is_dir($dir) && is_writable($dir);
    }

    private function cacheWritable(): bool
    {
        $dir = dirname(__DIR__, 2) . '/storage/cache';

        return is_dir($dir) && is_writable($dir);
    }
}
