<?php

declare(strict_types=1);

use App\Services\Payments\PaymentGateways;
use PHPUnit\Framework\TestCase;
use Plugins\Robokassa\RobokassaGateway;
use Plugins\YooKassa\YooKassaGateway;

require_once dirname(__DIR__) . '/plugins/robokassa/RobokassaGateway.php';
require_once dirname(__DIR__) . '/plugins/yookassa/YooKassaClient.php';
require_once dirname(__DIR__) . '/plugins/yookassa/YooKassaGateway.php';

/**
 * CSP form-action: настроенные шлюзы добавляют домены подтверждения оплаты.
 */
final class PaymentGatewayFormActionTest extends TestCase
{
    protected function setUp(): void
    {
        PaymentGateways::clear();
    }

    protected function tearDown(): void
    {
        PaymentGateways::clear();
    }

    public function testOnlyConfiguredGatewaysContributeFormActionOrigins(): void
    {
        PaymentGateways::register(new RobokassaGateway([
            'enabled' => false,
            'login' => 'login',
            'password1' => 'pass1',
            'password2' => 'pass2',
        ]));
        $this->assertSame([], PaymentGateways::formActionOrigins());

        PaymentGateways::register(new RobokassaGateway([
            'enabled' => true,
            'login' => 'login',
            'password1' => 'pass1',
            'password2' => 'pass2',
        ]));
        $this->assertSame(['https://auth.robokassa.ru'], PaymentGateways::formActionOrigins());
    }

    public function testYooKassaOriginsAreAvailableForCsp(): void
    {
        PaymentGateways::register(new YooKassaGateway([
            'enabled' => true,
            'shop_id' => 'shop-1',
            'secret_key' => 'secret-1',
        ]));

        $origins = PaymentGateways::formActionOrigins();

        $this->assertContains('https://yoomoney.ru', $origins);
        $this->assertContains('https://*.yoomoney.ru', $origins);
        $this->assertContains('https://yookassa.ru', $origins);
        $this->assertContains('https://*.yookassa.ru', $origins);
    }
}
