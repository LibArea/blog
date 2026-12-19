<?php

declare(strict_types=1);

namespace Plugins\YooKassa;

use App\Services\Payments\PaymentGateways;
use App\Services\Plugins\AbstractPlugin;

/**
 * Платёжный шлюз ЮKassa для покупки платных записей.
 *
 * Плагин только регистрирует адаптер в реестре ядра. Заказы, доступы и
 * журнал событий остаются в ядре, а настройки магазина и вебхук — здесь.
 */
final class Plugin extends AbstractPlugin
{
    public function register(): void
    {
        PaymentGateways::register(new YooKassaGateway());
    }
}
