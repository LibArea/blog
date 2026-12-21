<?php

declare(strict_types=1);

namespace Plugins\Robokassa;

use App\Services\Cache\PageCache;
use App\Services\Http\BinaryResponse;
use App\Services\Payments\PaymentService;
use App\Services\Plugins\PluginController;

/**
 * ResultURL Robokassa: подтверждение оплаты.
 *
 * Robokassa присылает GET или POST с OutSum, InvId и SignatureValue.
 * Подпись проверяется Password2, после чего PaymentService идемпотентно
 * отмечает заказ оплаченным и выдаёт доступ. Успешный ответ — строго OK{InvId}.
 */
final class ResultController extends PluginController
{
    protected function pluginSlug(): string
    {
        return 'robokassa';
    }

    public function handle(): string
    {
        PageCache::disable();

        $params = array_merge(
            $this->request()->allGet(false),
            $this->request()->allPost(false)
        );

        $gateway = new RobokassaGateway();
        if (!$gateway->isConfigured()) {
            $this->log('result: gateway not configured');

            return $this->text(503, 'not configured');
        }

        $invId = trim((string) ($params['InvId'] ?? ''));
        $outSum = trim((string) ($params['OutSum'] ?? ''));
        $orderId = (int) $invId;
        if ($invId === '' || $orderId < 1 || $outSum === '') {
            return $this->text(400, 'bad request');
        }

        if (!$gateway->verifyResult($params)) {
            $this->log('result: bad signature inv=' . $invId);

            return $this->text(400, 'bad sign');
        }

        $amount = $gateway->parseAmount($outSum);
        if ($amount < 0) {
            $this->log('result: bad amount inv=' . $invId . ' value=' . $outSum);

            return $this->text(400, 'bad sum');
        }

        $payload = (string) json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $result = (new PaymentService())->completePayment(
            $gateway->id(),
            (string) $orderId,
            $amount,
            $gateway->currency(),
            'robokassa:result:' . hash('sha256', http_build_query($params)),
            $payload
        );

        if (!$result['ok']) {
            $this->log('result: complete error inv=' . $invId . ': ' . (string) ($result['error'] ?? 'unknown'));

            return $this->text(400, 'error');
        }

        return $this->text(200, 'OK' . $orderId);
    }

    private function text(int $status, string $text): never
    {
        http_response_code($status);

        BinaryResponse::send(
            $text . "\n",
            'text/plain; charset=utf-8',
            ['Cache-Control' => 'no-store']
        );
    }

    private function log(string $message): void
    {
        try {
            $dir = dirname(__DIR__, 3) . '/storage/logs';
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents(
                $dir . '/robokassa.log',
                '[' . date('c') . '] ' . $message . PHP_EOL,
                FILE_APPEND | LOCK_EX
            );
        } catch (\Throwable) {
            // Логирование не должно ломать вебхук.
        }
    }
}
