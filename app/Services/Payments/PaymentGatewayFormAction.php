<?php

declare(strict_types=1);

namespace App\Services\Payments;

/**
 * Дополнительные источники для CSP-директивы `form-action`.
 *
 * Браузеры (в частности Chrome) проверяют по `form-action` не только адрес
 * формы, но и редирект после её отправки. Платёжный шлюз реализует этот
 * интерфейс, чтобы его домен подтверждения был разрешён в политике страницы.
 */
interface PaymentGatewayFormAction
{
    /** @return list<string> Источники CSP: например, `https://auth.robokassa.ru`. */
    public function formActionOrigins(): array;
}
