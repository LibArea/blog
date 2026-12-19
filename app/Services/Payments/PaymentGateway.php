<?php

declare(strict_types=1);

namespace App\Services\Payments;

/**
 * Контракт платёжного шлюза.
 *
 * Ядро хранит заказы, платежи и выданные доступы, а конкретный провайдер
 * (адаптер плагина или встроенный модуль) создаёт платёж, проверяет его
 * статус у провайдера и делает возврат. Подпись и разбор вебхука остаются
 * на стороне адаптера: в ядро он передаёт уже проверенное событие.
 */
interface PaymentGateway
{
    /** Короткий идентификатор провайдера: латиница, цифры, дефис, подчёркивание. */
    public function id(): string;

    /** Человекочитаемое название для интерфейса. */
    public function label(): string;

    /** Готов ли шлюз принимать платежи (заполнены ключи и включена оплата). */
    public function isConfigured(): bool;

    /**
     * Создать платёж у провайдера.
     *
     * @param array<string, mixed> $order строка payment_orders
     * @return array{payment_id: string, confirmation_url: string}
     */
    public function createPayment(array $order, string $returnUrl, string $idempotenceKey): array;

    /**
     * Получить фактический статус платежа у провайдера.
     *
     * Нужен для проверки вебхука и обновления статуса после возврата
     * пользователя с платёжной страницы.
     *
     * @return array{ok: bool, status: string, amount: int, currency: string, error: string}
     */
    public function fetchPayment(string $providerPaymentId): array;

    /** Вернуть оплату провайдеру. Сумма — в копейках. */
    public function refund(string $providerPaymentId, int $amount, string $currency): bool;
}
