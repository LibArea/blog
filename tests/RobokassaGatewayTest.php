<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Plugins\Robokassa\RobokassaGateway;

require_once dirname(__DIR__) . '/plugins/robokassa/RobokassaGateway.php';

/**
 * Адаптер Robokassa: сумма, ссылка на оплату и проверка подписи ResultURL.
 */
final class RobokassaGatewayTest extends TestCase
{
    public function testAmountFormattingAndParsing(): void
    {
        $this->assertSame('299.00', RobokassaGateway::formatAmount(29900));
        $this->assertSame('299.50', RobokassaGateway::formatAmount(29950));
        $this->assertSame('0.05', RobokassaGateway::formatAmount(5));

        $gateway = $this->gateway();
        $this->assertSame(29900, $gateway->parseAmount('299.00'));
        $this->assertSame(29950, $gateway->parseAmount('299.5'));
        $this->assertSame(10000, $gateway->parseAmount('100.000000'));
        $this->assertSame(-1, $gateway->parseAmount('abc'));
        $this->assertSame(-1, $gateway->parseAmount('10.123'));
    }

    public function testConfiguredRequiresCredentials(): void
    {
        $this->assertFalse((new RobokassaGateway())->isConfigured());
        $this->assertFalse((new RobokassaGateway(['enabled' => false, 'login' => 'l', 'password1' => '1', 'password2' => '2']))->isConfigured());
        $this->assertFalse((new RobokassaGateway(['enabled' => true, 'login' => 'l', 'password1' => '1', 'password2' => '']))->isConfigured());
        $this->assertTrue($this->gateway()->isConfigured());
    }

    public function testCreatePaymentBuildsSignedUrl(): void
    {
        $result = $this->gateway()->createPayment([
            'id' => 42,
            'amount' => 29900,
            'currency' => 'RUB',
            'title' => 'Закрытая статья',
            'email' => 'reader@example.com',
        ], 'https://example.com/pay/return', 'idem-1');

        $this->assertSame('42', $result['payment_id']);
        $this->assertStringStartsWith('https://auth.robokassa.ru/Merchant/Index.aspx?', $result['confirmation_url']);

        parse_str((string) parse_url($result['confirmation_url'], PHP_URL_QUERY), $query);
        $this->assertSame('demo-login', $query['MerchantLogin']);
        $this->assertSame('299.00', $query['OutSum']);
        $this->assertSame('42', $query['InvId']);
        $this->assertSame('Закрытая статья', $query['Description']);
        $this->assertSame(md5('demo-login:299.00:42:password1'), $query['SignatureValue']);
        $this->assertSame('ru', $query['Culture']);
        $this->assertSame('utf-8', $query['Encoding']);
        $this->assertSame('reader@example.com', $query['Email']);
        $this->assertArrayNotHasKey('IsTest', $query);
        $this->assertSame('https://example.com/pay/return', $query['SuccessURL']);
        $this->assertSame('https://example.com/pay/return', $query['FailURL']);
    }

    public function testCreatePaymentIgnoresUnsafeReturnUrl(): void
    {
        $result = $this->gateway()->createPayment(
            ['id' => 42, 'amount' => 1000, 'title' => 'Тест'],
            'javascript:alert(1)',
            'idem'
        );
        parse_str((string) parse_url($result['confirmation_url'], PHP_URL_QUERY), $query);

        $this->assertArrayNotHasKey('SuccessURL', $query);
        $this->assertArrayNotHasKey('FailURL', $query);
    }

    public function testCreatePaymentAddsTestFlagAndUsesConfiguredHash(): void
    {
        $gateway = new RobokassaGateway([
            'enabled' => true,
            'login' => 'demo-login',
            'password1' => 'password1',
            'password2' => 'password2',
            'hash_algorithm' => 'sha256',
            'test_mode' => true,
        ]);

        $result = $gateway->createPayment(['id' => 7, 'amount' => 15000, 'title' => 'Тест'], 'https://example.com/pay/return', 'idem');
        parse_str((string) parse_url($result['confirmation_url'], PHP_URL_QUERY), $query);

        $this->assertSame('1', $query['IsTest']);
        $this->assertSame(hash('sha256', 'demo-login:150.00:7:password1'), $query['SignatureValue']);
    }

    public function testCreatePaymentRejectsUnconfiguredGateway(): void
    {
        $this->expectException(RuntimeException::class);
        (new RobokassaGateway(['enabled' => false]))->createPayment(['id' => 1, 'amount' => 100], 'https://example.com', 'idem');
    }

    public function testCreatePaymentRejectsCurrencyDifferentFromShopCurrency(): void
    {
        $order = ['id' => 42, 'amount' => 29900, 'title' => 'Закрытая статья'];

        foreach (['USD', 'EUR'] as $currency) {
            try {
                $this->gateway()->createPayment($order + ['currency' => $currency], 'https://example.com/pay/return', 'idem');
                $this->fail('Ожидался отказ для валюты ' . $currency);
            } catch (RuntimeException $e) {
                $this->assertSame('robokassa_currency_unsupported', $e->getMessage());
            }
        }

        $this->assertSame('RUB', $this->gateway()->currency());

        $usdGateway = new RobokassaGateway([
            'enabled' => true,
            'login' => 'demo-login',
            'password1' => 'password1',
            'password2' => 'password2',
            'hash_algorithm' => 'md5',
            'currency' => 'USD',
            'test_mode' => false,
        ]);
        $this->assertSame('USD', $usdGateway->currency());
        $result = $usdGateway->createPayment($order + ['currency' => 'USD'], 'https://example.com/pay/return', 'idem');
        $this->assertSame('42', $result['payment_id']);
    }

    public function testVerifyResultAcceptsValidMd5SignatureAndShpParams(): void
    {
        $params = [
            'OutSum' => '299.000000',
            'InvId' => '42',
            'SignatureValue' => strtoupper(md5('299.000000:42:password2:Shp_a=one:Shp_b=two')),
            'Shp_b' => 'two',
            'Shp_a' => 'one',
        ];

        $this->assertTrue($this->gateway()->verifyResult($params));
        $params['OutSum'] = '100.000000';
        $this->assertFalse($this->gateway()->verifyResult($params));
    }

    public function testVerifyResultSupportsConfiguredSha256(): void
    {
        $gateway = new RobokassaGateway([
            'enabled' => true,
            'login' => 'demo-login',
            'password1' => 'password1',
            'password2' => 'password2',
            'hash_algorithm' => 'sha256',
        ]);

        $params = [
            'OutSum' => '150.00',
            'InvId' => '7',
            'SignatureValue' => hash('sha256', '150.00:7:password2'),
        ];

        $this->assertTrue($gateway->verifyResult($params));
        $params['SignatureValue'] = md5('150.00:7:password2');
        $this->assertFalse($gateway->verifyResult($params));
    }

    /** @return RobokassaGateway */
    private function gateway(): RobokassaGateway
    {
        return new RobokassaGateway([
            'enabled' => true,
            'login' => 'demo-login',
            'password1' => 'password1',
            'password2' => 'password2',
            'hash_algorithm' => 'md5',
            'test_mode' => false,
        ]);
    }
}
