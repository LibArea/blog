<?php

declare(strict_types=1);

namespace Plugins\YooKassa;

use App\Services\I18n\TranslatorService;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentGatewayFormAction;
use App\Services\Plugins\PluginSettings;

/**
 * Адаптер ЮKassa для ядра оплаты.
 *
 * Настройки магазина читаются из страницы настроек плагина. Для тестов
 * можно передать конфигурацию и клиент напрямую.
 */
final class YooKassaGateway implements PaymentGateway, PaymentGatewayFormAction
{
    public const PROVIDER_ID = 'yookassa';

    /** @var list<string> Домены страницы подтверждения ЮKassa. */
    private const FORM_ORIGINS = [
        'https://yoomoney.ru',
        'https://*.yoomoney.ru',
        'https://yookassa.ru',
        'https://*.yookassa.ru',
    ];

    /** @var array{enabled: bool, shop_id: string, secret_key: string}|null */
    private ?array $configOverride;

    private ?YooKassaClient $client;

    /**
     * @param array{enabled?: bool, shop_id?: string, secret_key?: string}|null $config
     */
    public function __construct(?array $config = null, ?YooKassaClient $client = null)
    {
        $this->configOverride = $config !== null ? [
            'enabled' => (bool) ($config['enabled'] ?? false),
            'shop_id' => trim((string) ($config['shop_id'] ?? '')),
            'secret_key' => trim((string) ($config['secret_key'] ?? '')),
        ] : null;
        $this->client = $client;
    }

    public function id(): string
    {
        return self::PROVIDER_ID;
    }

    public function label(): string
    {
        $key = 'plugin.yookassa.gateway_label';
        try {
            $text = TranslatorService::instance()->t($key);
        } catch (\Throwable) {
            $text = $key;
        }

        return $text === $key ? 'ЮKassa' : $text;
    }

    public function isConfigured(): bool
    {
        $config = $this->config();

        return $config['enabled'] && $config['shop_id'] !== '' && $config['secret_key'] !== '';
    }

    /** @return list<string> */
    public function formActionOrigins(): array
    {
        return self::FORM_ORIGINS;
    }

    /**
     * @param array<string, mixed> $order
     * @return array{payment_id: string, confirmation_url: string}
     */
    public function createPayment(array $order, string $returnUrl, string $idempotenceKey): array
    {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('gateway_not_configured');
        }

        $amount = max(0, (int) ($order['amount'] ?? 0));
        $currency = strtoupper(trim((string) ($order['currency'] ?? 'RUB')));
        $title = trim((string) ($order['title'] ?? ''));
        if ($title === '') {
            $title = 'Оплата заказа #' . (int) ($order['id'] ?? 0);
        }

        $payload = [
            'amount' => [
                'value' => self::formatAmount($amount),
                'currency' => $currency,
            ],
            'capture' => true,
            'confirmation' => [
                'type' => 'redirect',
                'return_url' => $returnUrl,
            ],
            'description' => mb_substr($title, 0, 128),
            'metadata' => [
                'order_id' => (string) (int) ($order['id'] ?? 0),
            ],
        ];

        $response = $this->client()->request('POST', '/v3/payments', $payload, $idempotenceKey);
        if (!$response['ok']) {
            throw new \RuntimeException($response['error'] !== '' ? $response['error'] : 'yookassa_error');
        }

        $id = trim((string) ($response['data']['id'] ?? ''));
        $confirmation = is_array($response['data']['confirmation'] ?? null) ? $response['data']['confirmation'] : [];
        $url = trim((string) ($confirmation['confirmation_url'] ?? ''));
        if ($id === '' || $url === '') {
            throw new \RuntimeException('yookassa_bad_response');
        }

        return ['payment_id' => $id, 'confirmation_url' => $url];
    }

    /**
     * @return array{ok: bool, status: string, amount: int, currency: string, error: string}
     */
    public function fetchPayment(string $providerPaymentId): array
    {
        $providerPaymentId = trim($providerPaymentId);
        if ($providerPaymentId === '') {
            return ['ok' => false, 'status' => '', 'amount' => 0, 'currency' => '', 'error' => 'empty_payment_id'];
        }
        if (!$this->isConfigured()) {
            return ['ok' => false, 'status' => '', 'amount' => 0, 'currency' => '', 'error' => 'gateway_not_configured'];
        }

        $response = $this->client()->request('GET', '/v3/payments/' . rawurlencode($providerPaymentId));
        if (!$response['ok']) {
            return [
                'ok' => false,
                'status' => '',
                'amount' => 0,
                'currency' => '',
                'error' => $response['error'] !== '' ? $response['error'] : 'yookassa_error',
            ];
        }

        $data = $response['data'];
        $amountData = is_array($data['amount'] ?? null) ? $data['amount'] : [];

        return [
            'ok' => true,
            'status' => trim((string) ($data['status'] ?? '')),
            'amount' => self::toKopecks((string) ($amountData['value'] ?? '')),
            'currency' => strtoupper(trim((string) ($amountData['currency'] ?? ''))),
            'error' => '',
        ];
    }

    public function refund(string $providerPaymentId, int $amount, string $currency): bool
    {
        $providerPaymentId = trim($providerPaymentId);
        if ($providerPaymentId === '' || $amount < 1 || !$this->isConfigured()) {
            return false;
        }

        $response = $this->client()->request(
            'POST',
            '/v3/refunds',
            [
                'payment_id' => $providerPaymentId,
                'amount' => [
                    'value' => self::formatAmount($amount),
                    'currency' => strtoupper(trim($currency)) ?: 'RUB',
                ],
            ],
            'refund-' . $providerPaymentId . '-' . $amount . '-' . bin2hex(random_bytes(4))
        );

        return $response['ok'];
    }

    /** @return array{enabled: bool, shop_id: string, secret_key: string} */
    private function config(): array
    {
        if ($this->configOverride !== null) {
            return $this->configOverride;
        }

        try {
            $values = PluginSettings::for(self::PROVIDER_ID)->values();
        } catch (\Throwable) {
            $values = [];
        }

        return [
            'enabled' => (bool) ($values['enabled'] ?? false),
            'shop_id' => trim((string) ($values['shop_id'] ?? '')),
            'secret_key' => trim((string) ($values['secret_key'] ?? '')),
        ];
    }

    private function client(): YooKassaClient
    {
        if ($this->client === null) {
            $config = $this->config();
            $this->client = new YooKassaClient($config['shop_id'], $config['secret_key']);
        }

        return $this->client;
    }

    public static function formatAmount(int $kopecks): string
    {
        $kopecks = max(0, $kopecks);

        return sprintf('%d.%02d', intdiv($kopecks, 100), $kopecks % 100);
    }

    public static function toKopecks(string $value): int
    {
        $value = trim($value);
        if (preg_match('/^(\d+)(?:\.(\d{1,2}))?$/', $value, $m) !== 1) {
            return 0;
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }
}
