<?php

declare(strict_types=1);

namespace Plugins\Robokassa;

use App\Services\I18n\TranslatorService;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentGatewayFormAction;
use App\Services\Plugins\PluginSettings;

/**
 * Адаптер Robokassa для ядра оплаты.
 *
 * Оплата запускается через подписанную ссылку на Merchant/Index.aspx.
 * Подтверждение приходит на ResultURL (подпись проверяется Password2),
 * после чего ядро PaymentService идемпотентно выдаёт доступ к записи.
 */
final class RobokassaGateway implements PaymentGateway, PaymentGatewayFormAction
{
    public const PROVIDER_ID = 'robokassa';

    public const FORM_URL = 'https://auth.robokassa.ru/Merchant/Index.aspx';

    public const FORM_ORIGIN = 'https://auth.robokassa.ru';

    /** @var list<string> */
    private const HASH_ALGORITHMS = ['md5', 'sha1', 'sha256', 'sha512'];

    /** @var list<string> */
    public const CURRENCIES = ['RUB', 'USD', 'EUR'];

    /** @var array{enabled: bool, login: string, password1: string, password2: string, hash: string, currency: string, test: bool}|null */
    private ?array $configOverride;

    /**
     * @param array{enabled?: bool, login?: string, password1?: string, password2?: string, hash?: string, currency?: string, test?: bool}|null $config
     */
    public function __construct(?array $config = null)
    {
        $this->configOverride = $config !== null ? $this->normalizeConfig($config) : null;
    }

    public function id(): string
    {
        return self::PROVIDER_ID;
    }

    public function label(): string
    {
        $key = 'plugin.robokassa.gateway_label';
        try {
            $text = TranslatorService::instance()->t($key);
        } catch (\Throwable) {
            $text = $key;
        }

        return $text === $key ? 'Robokassa' : $text;
    }

    public function isConfigured(): bool
    {
        $config = $this->config();

        return $config['enabled']
            && $config['login'] !== ''
            && $config['password1'] !== ''
            && $config['password2'] !== '';
    }

    /** @return list<string> */
    public function formActionOrigins(): array
    {
        return [self::FORM_ORIGIN];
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

        $orderId = (int) ($order['id'] ?? 0);
        $amount = max(0, (int) ($order['amount'] ?? 0));
        if ($orderId < 1 || $amount < 1) {
            throw new \RuntimeException('robokassa_bad_order');
        }

        $config = $this->config();
        $currency = strtoupper(trim((string) ($order['currency'] ?? 'RUB')));
        if ($currency !== $config['currency']) {
            throw new \RuntimeException('robokassa_currency_unsupported');
        }

        $outSum = self::formatAmount($amount);
        $description = self::description((string) ($order['title'] ?? ''));

        $params = [
            'MerchantLogin' => $config['login'],
            'OutSum' => $outSum,
            'InvId' => (string) $orderId,
            'Description' => $description,
            'SignatureValue' => $this->paySignature($config['login'], $outSum, $orderId, $config['password1']),
            'Culture' => 'ru',
            'Encoding' => 'utf-8',
        ];

        if ($config['test']) {
            $params['IsTest'] = '1';
        }

        // Свой адрес возврата: у покупки и доната он разный. Robokassa
        // принимает SuccessURL/FailURL в запросе (в подпись они не входят).
        $returnUrl = trim($returnUrl);
        if ($returnUrl !== '' && filter_var($returnUrl, FILTER_VALIDATE_URL) !== false) {
            $scheme = strtolower((string) parse_url($returnUrl, PHP_URL_SCHEME));
            if (in_array($scheme, ['http', 'https'], true)) {
                $params['SuccessURL'] = $returnUrl;
                $params['FailURL'] = $returnUrl;
            }
        }

        $email = trim((string) ($order['email'] ?? $order['user_email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            $params['Email'] = $email;
        }

        $url = self::FORM_URL . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return ['payment_id' => (string) $orderId, 'confirmation_url' => $url];
    }

    /**
     * У Robokassa нет простого REST-статуса без отдельного XML-интерфейса,
     * поэтому подтверждение приходит только через ResultURL.
     *
     * @return array{ok: bool, status: string, amount: int, currency: string, error: string}
     */
    public function fetchPayment(string $providerPaymentId): array
    {
        return [
            'ok' => false,
            'status' => '',
            'amount' => 0,
            'currency' => '',
            'error' => 'not_supported',
        ];
    }

    public function refund(string $providerPaymentId, int $amount, string $currency): bool
    {
        return false;
    }

    /**
     * Проверить подпись ResultURL.
     *
     * Формула Robokassa: OutSum:InvId:Password2 (плюс Shp_* по алфавиту).
     *
     * @param array<string, mixed> $params
     */
    public function verifyResult(array $params): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        $outSum = trim((string) ($params['OutSum'] ?? ''));
        $invId = trim((string) ($params['InvId'] ?? ''));
        $signature = trim((string) ($params['SignatureValue'] ?? ''));
        if ($outSum === '' || $invId === '' || $signature === '') {
            return false;
        }

        $base = $outSum . ':' . $invId . ':' . $this->config()['password2'];

        $shp = [];
        foreach ($params as $key => $value) {
            $name = (string) $key;
            if (str_starts_with($name, 'Shp_')) {
                $shp[$name] = is_scalar($value) ? (string) $value : '';
            }
        }
        ksort($shp);
        foreach ($shp as $key => $value) {
            $base .= ':' . $key . '=' . $value;
        }

        $expected = strtoupper($this->hashString($base));

        return hash_equals($expected, strtoupper($signature));
    }

    public function parseAmount(string $value): int
    {
        $value = trim($value);
        if (preg_match('/^(\d+)(?:\.(\d+))?$/', $value, $m) !== 1) {
            return -1;
        }

        $fraction = $m[2] ?? '';
        if (strlen($fraction) > 2 && trim(substr($fraction, 2), '0') !== '') {
            return -1;
        }

        $cents = substr(str_pad($fraction, 2, '0'), 0, 2);

        return (int) $m[1] * 100 + (int) $cents;
    }

    public static function formatAmount(int $kopecks): string
    {
        $kopecks = max(0, $kopecks);

        return sprintf('%d.%02d', intdiv($kopecks, 100), $kopecks % 100);
    }

    private function paySignature(string $login, string $outSum, int $invId, string $password1): string
    {
        return $this->hashString($login . ':' . $outSum . ':' . $invId . ':' . $password1);
    }

    private function hashString(string $value): string
    {
        $algorithm = $this->config()['hash'];

        return hash($algorithm, $value);
    }

    private static function description(string $title): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        if ($title === '') {
            $title = 'Оплата заказа';
        }

        return mb_substr($title, 0, 100);
    }

    /** Валюта расчётов магазина Robokassa: сумма платежа приходит только числом. */
    public function currency(): string
    {
        return $this->config()['currency'];
    }

    /** @return array{enabled: bool, login: string, password1: string, password2: string, hash: string, currency: string, test: bool} */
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

        return $this->normalizeConfig($values);
    }

    /**
     * @param array<string, mixed> $values
     * @return array{enabled: bool, login: string, password1: string, password2: string, hash: string, currency: string, test: bool}
     */
    private function normalizeConfig(array $values): array
    {
        $hash = strtolower(trim((string) ($values['hash_algorithm'] ?? 'md5')));
        $currency = strtoupper(trim((string) ($values['currency'] ?? 'RUB')));

        return [
            'enabled' => (bool) ($values['enabled'] ?? false),
            'login' => trim((string) ($values['login'] ?? '')),
            'password1' => trim((string) ($values['password1'] ?? '')),
            'password2' => trim((string) ($values['password2'] ?? '')),
            'hash' => in_array($hash, self::HASH_ALGORITHMS, true) ? $hash : 'md5',
            'currency' => in_array($currency, self::CURRENCIES, true) ? $currency : 'RUB',
            'test' => (bool) ($values['test_mode'] ?? false),
        ];
    }
}
