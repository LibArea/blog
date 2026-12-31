<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\Cache\PageCache;
use App\Services\Security\Audit;
use App\Services\Webmention\WebmentionService;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Приём Webmention по адресу /webmention.
 *
 * GET — отдача заглушки для удобства (эндпоинт реально обрабатывает POST).
 * POST — обработка присланного уведомления по протоколу Webmention.
 */
final class WebmentionController extends Controller
{
    public function endpoint(): string
    {
        if ($this->request()->isMethod('POST')) {
            $this->response()->setHeader('Cache-Control', 'no-store');

            return $this->receive();
        }

        // GET/HEAD — для верификации эндпоинта инструментами.
        $this->response()->setHeader('Content-Type', 'text/html; charset=utf-8');
        $this->response()->setHeader('Cache-Control', 'no-store');

        return '<html><head><title>Webmention endpoint</title></head>'
            . '<body>Send POST with source and target parameters.</body></html>';
    }

    private function receive(): string
    {
        PageCache::disable();

        $service = $this->container->webmentionService();
        $sourceValue = $this->request()->post('source')->value();
        $targetValue = $this->request()->post('target')->value();
        $source = is_scalar($sourceValue) ? (string) $sourceValue : '';
        $target = is_scalar($targetValue) ? (string) $targetValue : '';

        $result = $service->handle($source, $target);

        $this->response()->setHeader('Content-Type', 'application/json; charset=utf-8');

        switch ($result['status']) {
            case WebmentionService::ACCEPTED:
                http_response_code(202);
                break;
            case WebmentionService::RATE_LIMITED:
                http_response_code(429);
                break;
            default:
                http_response_code(400);
        }

        if ($result['status'] === WebmentionService::ACCEPTED && empty($result['error'])) {
            $this->container->auditService()->log('webmention.receive', 'webmention', null, ['source' => $source]);
        }

        $json = json_encode([
            'result' => $result['status'] === WebmentionService::ACCEPTED ? 'accepted' : 'error',
            'error' => $result['error'] ?? null,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $json === false ? '{"result":"error"}' : $json;
    }
}
