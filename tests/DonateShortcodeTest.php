<?php

declare(strict_types=1);

use App\Models\Db;
use App\Repositories\SettingsLocator;
use App\Services\Content\DonateShortcode;
use App\Services\Content\Shortcodes;
use App\Services\Hooks\HookManager;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentGateways;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/MockDatabase.php';

/**
 * Шорткод [donate]: без шлюза — заглушка, со шлюзом — форма с CSRF и суммой.
 */
final class DonateShortcodeTest extends TestCase
{
    protected function setUp(): void
    {
        PaymentGateways::clear();
    }

    protected function tearDown(): void
    {
        PaymentGateways::clear();
        Db::setAdapter(null);
        SettingsLocator::reset();
    }

    private function registerGateway(): void
    {
        PaymentGateways::register(new class () implements PaymentGateway {
            public function id(): string
            {
                return 'fake';
            }

            public function label(): string
            {
                return 'Fake';
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function createPayment(array $order, string $returnUrl, string $idempotenceKey): array
            {
                return ['payment_id' => 'p1', 'confirmation_url' => 'https://example.test/pay'];
            }

            public function fetchPayment(string $providerPaymentId): array
            {
                return ['ok' => true, 'status' => 'succeeded', 'amount' => 0, 'currency' => 'RUB', 'error' => ''];
            }

            public function refund(string $providerPaymentId, int $amount, string $currency): bool
            {
                return true;
            }
        });
    }

    public function testWithoutGatewayShowsUnavailableNote(): void
    {
        $html = (new DonateShortcode())->render();

        $this->assertStringContainsString('note', $html);
        $this->assertStringNotContainsString('<form', $html);
    }

    public function testWithGatewayRendersForm(): void
    {
        $this->registerGateway();

        $html = (new DonateShortcode())->render([], ['slug' => 'support', 'locale' => '']);

        $this->assertStringContainsString('<form', $html);
        $this->assertStringContainsString('name="csrf"', $html);
        $this->assertStringContainsString('data-csrf="cookie"', $html);
        $this->assertStringContainsString('/support/pay', $html);
        $this->assertStringContainsString('name="amount"', $html);
        $this->assertStringContainsString('type="number"', $html);
    }

    public function testDisabledModeRendersNothing(): void
    {
        $this->registerGateway();
        Db::setAdapter(new MockDatabase([
            'SELECT `setting_key`' => [
                ['setting_key' => 'site.donate_mode', 'setting_value' => 'off'],
            ],
        ]));
        SettingsLocator::reset();

        $this->assertSame('', (new DonateShortcode())->render());
    }

    public function testAmountAttributeRendersHiddenAmount(): void
    {
        $this->registerGateway();

        $html = (new DonateShortcode())->render(['amount' => '500', 'label' => 'Помочь']);

        $this->assertStringContainsString('<input type="hidden" name="amount" value="500">', $html);
        $this->assertStringContainsString('Помочь', $html);
        $this->assertStringNotContainsString('type="number"', $html);
    }

    public function testShortcodeExpandsWhenHtmlHasEscapedQuotes(): void
    {
        $this->registerGateway();
        $hooks = new HookManager();
        $hooks->addFilter('shortcode.donate', static function (mixed $value, array $attrs = [], array $post = []): string {
            return (new DonateShortcode())->render($attrs, $post);
        });

        $html = (new Shortcodes($hooks))->expand(
            '<p>[donate amount=500 label=&quot;Поддержать проект&quot;]</p>'
        );

        $this->assertStringContainsString('<form', $html);
        $this->assertStringContainsString('Поддержать проект', $html);
        $this->assertStringContainsString('value="500"', $html);
        $this->assertStringNotContainsString('[donate', $html);
    }
}
