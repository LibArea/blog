<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\Cache\PageCache;
use App\Services\Maintenance\Maintenance;
use Hleb\Base\Controller;

/**
 * Обслуживание по секретной ссылке: /cron/{token}.
 *
 * Нужно для хостингов, где cron умеет только открывать URL,
 * и для внешних мониторов. Токен создаётся при первом обращении
 * и виден в админке на странице «Состояние».
 */
final class CronController extends Controller
{
    public function maintenance(string $token): string
    {
        PageCache::disable();
        $this->response()->setHeader('Content-Type', 'application/json; charset=utf-8');
        $this->response()->setHeader('Cache-Control', 'no-store');

        $maintenance = $this->container->maintenanceService();

        if (!$maintenance->checkToken($token)) {
            http_response_code(404);

            \App\Services\Http\BinaryResponse::send(
                (string) json_encode(['ok' => false], JSON_UNESCAPED_SLASHES),
                'application/json; charset=utf-8'
            );
        }

        $report = $maintenance->run(true);
        $maintenance->touch();

        \App\Services\Http\BinaryResponse::send(
            (string) json_encode(['ok' => true, 'report' => $report], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'application/json; charset=utf-8',
            ['Cache-Control' => 'no-store']
        );
    }
}
