<?php

declare(strict_types=1);

use App\Services\Payments\PaymentGateways;
use PHPUnit\Framework\TestCase;
use Plugins\YooKassa\YooKassaClient;
use Plugins\YooKassa\YooKassaGateway;

require_once dirname(__DIR__) . '/plugins/yookassa/YooKassaClient.php';
require_once dirname(__DIR__) . '/plugins/yookassa/YooKassaGateway.php';

/**
 * Адаптер ЮKassa: суммы, создание платежа, проверка статуса и реестр шлюзов.
 */
final class YooKassaGatewayTest extends TestCase
{
    protected function tearDown(): void
    {
        PaymentGateways::clear();
    }

    public function testAmountConversion(): void
    {
        $this->assertSame('299.00', YooKassaGateway::formatAmount(29900));
        $this->assertSame('299.50', YooKassaGateway::formatAmount(29950));
        $this->assertSame('0.05', YooKassaGateway::formatAmount(5));
        $this->assertSame('1.00', YooKassaGateway::formatAmount(100));
        $this->assertSame(29900, YooKassaGateway::toKopecks('299.00'));
        $this->assertSame(29950, YooKassaGateway::toKopecks('299.5'));
        $this->assertSame(5, YooKassaGateway::toKopecks('0.05'));
        $this->assertSame(0, YooKassaGateway::toKopecks('bad'));
    }

    public function testConfiguredRequiresEnabledAndCredentials(): void
    {
        $this->assertFalse((new YooKassaGateway())->isConfigured());
        $this->assertFalse((new YooKassaGateway(['enabled' => false, 'shop_id' => '1', 'secret_key' => 's']))->isConfigured());
        $this->assertFalse((new YooKassaGateway(['enabled' => true, 'shop_id' => '', 'secret_key' => 's']))->isConfigured());
        $this->assertTrue((new YooKassaGateway(['enabled' => true, 'shop_id' => '1', 'secret_key' => 's']))->isConfigured());
    }

    public function testCreatePaymentSendsCorrectRequestAndParsesResponse(): void
    {
        $seen = null;
        $transport = static function (string $method, string $url, array $headers, string $body) use (&$seen): array {
            $seen = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

            return [
                'status' => 200,
                'body' => json_encode([
                    'id' => 'pay-123',
                    'status' => 'pending',
                    'confirmation' => ['confirmation_url' => 'https://yoomoney.ru/checkout/payments/v2/contract?orderId=pay-123'],
                ], JSON_UNESCAPED_SLASHES),
            ];
        };

        $client = new YooKassaClient('shop-1', 'secret-1', $transport);
        $gateway = new YooKassaGateway(['enabled' => true, 'shop_id' => 'shop-1', 'secret_key' => 'secret-1'], $client);

        $result = $gateway->createPayment([
            'id' => 42,
            'amount' => 29900,
            'currency' => 'RUB',
            'title' => 'Закрытая статья',
        ], 'https://example.com/pay/order/42', 'idem-1');

        $this->assertSame('pay-123', $result['payment_id']);
        $this->assertStringStartsWith('https://yoomoney.ru/', $result['confirmation_url']);
        $this->assertNotNull($seen);
        $this->assertSame('POST', $seen['method']);
        $this->assertSame('https://api.yookassa.ru/v3/payments', $seen['url']);
        $this->assertContains('Authorization: Basic ' . base64_encode('shop-1:secret-1'), $seen['headers']);
        $this->assertContains('Idempotence-Key: idem-1', $seen['headers']);
        $this->assertContains('Content-Type: application/json', $seen['headers']);

        $payload = json_decode($seen['body'], true);
        $this->assertSame('299.00', $payload['amount']['value']);
        $this->assertSame('RUB', $payload['amount']['currency']);
        $this->assertTrue($payload['capture']);
        $this->assertSame('redirect', $payload['confirmation']['type']);
        $this->assertSame('https://example.com/pay/order/42', $payload['confirmation']['return_url']);
        $this->assertSame('42', $payload['metadata']['order_id']);
    }

    public function testCreatePaymentThrowsOnApiError(): void
    {
        $transport = static fn (string $method, string $url, array $headers, string $body): array => [
            'status' => 401,
            'body' => json_encode(['description' => 'Invalid credentials']),
        ];
        $client = new YooKassaClient('shop-1', 'bad', $transport);
        $gateway = new YooKassaGateway(['enabled' => true, 'shop_id' => 'shop-1', 'secret_key' => 'bad'], $client);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid credentials');
        $gateway->createPayment(['id' => 1, 'amount' => 100, 'currency' => 'RUB'], 'https://example.com/return', 'idem');
    }

    public function testFetchPaymentReturnsNormalizedStatusAndAmount(): void
    {
        $seenUrl = '';
        $transport = static function (string $method, string $url, array $headers, string $body) use (&$seenUrl): array {
            $seenUrl = $url;

            return [
                'status' => 200,
                'body' => json_encode([
                    'id' => 'pay-123',
                    'status' => 'succeeded',
                    'amount' => ['value' => '299.50', 'currency' => 'RUB'],
                ]),
            ];
        };
        $client = new YooKassaClient('shop-1', 'secret-1', $transport);
        $gateway = new YooKassaGateway(['enabled' => true, 'shop_id' => 'shop-1', 'secret_key' => 'secret-1'], $client);

        $result = $gateway->fetchPayment('pay-123');

        $this->assertSame('https://api.yookassa.ru/v3/payments/pay-123', $seenUrl);
        $this->assertTrue($result['ok']);
        $this->assertSame('succeeded', $result['status']);
        $this->assertSame(29950, $result['amount']);
        $this->assertSame('RUB', $result['currency']);
    }

    public function testFetchPaymentReportsTemporaryNetworkError(): void
    {
        $transport = static fn (string $method, string $url, array $headers, string $body): array => [
            'status' => 503,
            'body' => json_encode(['description' => 'Service unavailable']),
        ];
        $client = new YooKassaClient('shop-1', 'secret-1', $transport);
        $gateway = new YooKassaGateway(['enabled' => true, 'shop_id' => 'shop-1', 'secret_key' => 'secret-1'], $client);

        $result = $gateway->fetchPayment('pay-123');

        $this->assertFalse($result['ok']);
        $this->assertSame('', $result['status']);
        $this->assertNotSame('', $result['error']);
    }

    public function testRegistrySelectsConfiguredGateway(): void
    {
        $disabled = new YooKassaGateway(['enabled' => false, 'shop_id' => '1', 'secret_key' => 's']);
        $enabled = new YooKassaGateway(['enabled' => true, 'shop_id' => '1', 'secret_key' => 's']);

        PaymentGateways::register($disabled);
        $this->assertNull(PaymentGateways::default());

        PaymentGateways::register($enabled);
        $this->assertSame($enabled, PaymentGateways::default());
        $this->assertSame($enabled, PaymentGateways::get('yookassa'));
    }
}
