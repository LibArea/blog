<?php

declare(strict_types=1);

namespace Plugins\Robokassa;

use App\Services\Payments\PaymentGateways;
use App\Services\Plugins\AbstractPlugin;

/**
 * Платёжный шлюз Robokassa для покупки платных записей.
 */
final class Plugin extends AbstractPlugin
{
    public function register(): void
    {
        PaymentGateways::register(new RobokassaGateway());
    }
}
