<?php

declare(strict_types=1);

namespace Plugins\YooKassa;

use App\Services\Cache\PageCache;
use App\Services\Http\BinaryResponse;
use App\Services\Payments\PaymentService;
use App\Services\Plugins\PluginController;

/**
 * Приём HTTP-уведомлений ЮKassa.
 *
 * Уведомления не подписаны, поэтому статус платежа перепроверяется запросом
 * к API ЮKassa. Подтверждение оплаты выполняет ядро PaymentService —
 * идемпотентно и с проверкой суммы и валюты заказа.
 */
final class WebhookController extends PluginController
{
    protected function pluginSlug(): string
    {
        return 'yookassa';
    }

    public function handle(): string
    {
        PageCache::disable();

        $raw = $this->request()->getRawBody();
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return $this->respond(400, ['error' => 'invalid_json']);
        }

        $event = trim((string) ($data['event'] ?? ''));
        $object = is_array($data['object'] ?? null) ? $data['object'] : [];
        $paymentId = trim((string) ($object['id'] ?? ''));

        if (!in_array($event, ['payment.succeeded', 'payment.canceled'], true) || $paymentId === '') {
            return $this->respond(200, ['status' => 'ignored']);
        }

        $gateway = new YooKassaGateway();
        if (!$gateway->isConfigured()) {
            $this->log('webhook: gateway not configured');

            return $this->respond(503, ['error' => 'not_configured']);
        }

        $remote = $gateway->fetchPayment($paymentId);
        if (!$remote['ok']) {
            $this->log('webhook: verify failed for ' . $paymentId . ': ' . $remote['error']);

            return $this->respond(502, ['error' => 'verify_failed']);
        }

        // Решение принимаем по фактическому статусу у провайдера, а не по
        // типу события: устаревшее или переставленное событие не должно
        // менять локальное состояние неверно.
        if ($remote['status'] === 'canceled') {
            $result = (new PaymentService())->cancelPayment(
                $gateway->id(),
                $paymentId,
                hash('sha256', $raw),
                $raw
            );
            if (!$result['ok']) {
                $this->log('webhook: cancel error for ' . $paymentId . ': ' . (string) ($result['error'] ?? 'unknown'));
                if (in_array($result['error'], ['payment_not_found', 'order_not_found'], true)) {
                    return $this->respond(200, ['status' => 'ignored']);
                }

                return $this->respond(500, ['error' => 'cancel_failed']);
            }

            return $this->respond(200, ['status' => 'ok']);
        }

        if ($remote['status'] !== 'succeeded') {
            return $this->respond(200, ['status' => 'ignored']);
        }

        $result = (new PaymentService())->completePayment(
            $gateway->id(),
            $paymentId,
            $remote['amount'],
            $remote['currency'],
            hash('sha256', $raw),
            $raw
        );

        if (!$result['ok']) {
            $this->log('webhook: complete error for ' . $paymentId . ': ' . (string) ($result['error'] ?? 'unknown'));
            if (in_array($result['error'], ['payment_not_found', 'amount_mismatch', 'currency_mismatch', 'order_not_payable'], true)) {
                return $this->respond(200, ['status' => 'ignored']);
            }

            return $this->respond(500, ['error' => 'complete_failed']);
        }

        return $this->respond(200, ['status' => 'ok']);
    }

    /** @param array<string, mixed> $payload */
    private function respond(int $status, array $payload): never
    {
        http_response_code($status);
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        BinaryResponse::send(
            $json === false ? '{}' : $json,
            'application/json; charset=utf-8',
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
                $dir . '/yookassa.log',
                '[' . date('c') . '] ' . $message . PHP_EOL,
                FILE_APPEND | LOCK_EX
            );
        } catch (\Throwable) {
            // Логирование не должно ломать вебхук.
        }
    }
}
