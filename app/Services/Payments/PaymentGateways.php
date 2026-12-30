<?php

declare(strict_types=1);

namespace App\Services\Payments;

/**
 * Реестр платёжных шлюзов, которые зарегистрировали активные плагины.
 *
 * Плагин в register() вызывает PaymentGateways::register($gateway).
 * Ядро выбирает первый доступный шлюз; когда провайдеров станет несколько,
 * выбор можно вынести в настройку без изменения контроллеров.
 */
final class PaymentGateways
{
    /** @var array<string, PaymentGateway> */
    private static array $gateways = [];

    public static function register(PaymentGateway $gateway): void
    {
        $id = strtolower(trim($gateway->id()));
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $id)) {
            return;
        }

        self::$gateways[$id] = $gateway;
    }

    public static function get(string $id): ?PaymentGateway
    {
        return self::$gateways[strtolower(trim($id))] ?? null;
    }

    /** @return array<string, PaymentGateway> */
    public static function all(): array
    {
        return self::$gateways;
    }

    /** @return list<PaymentGateway> */
    public static function available(): array
    {
        $list = [];
        foreach (self::$gateways as $gateway) {
            if ($gateway->isConfigured()) {
                $list[] = $gateway;
            }
        }

        return $list;
    }

    public static function default(): ?PaymentGateway
    {
        foreach (self::$gateways as $gateway) {
            if ($gateway->isConfigured()) {
                return $gateway;
            }
        }

        return null;
    }

    /**
     * Домены подтверждения доступных шлюзов для CSP `form-action`.
     *
     * Нужны, потому что Chrome проверяет по `form-action` и редирект после
     * отправки формы на локальный `/support/pay`.
     *
     * @return list<string>
     */
    public static function formActionOrigins(): array
    {
        $origins = [];
        foreach (self::available() as $gateway) {
            if (!$gateway instanceof PaymentGatewayFormAction) {
                continue;
            }
            foreach ($gateway->formActionOrigins() as $origin) {
                $origin = rtrim(trim((string) $origin), '/');
                if ($origin !== '' && preg_match('#^https?://[^/\s]+$#i', $origin) === 1) {
                    $origins[$origin] = true;
                }
            }
        }

        return array_keys($origins);
    }

    /** Сбросить реестр (тесты). */
    public static function clear(): void
    {
        self::$gateways = [];
    }
}
