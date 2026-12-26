<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\AccessGrant;
use App\Models\Db;
use App\Models\Payment;
use App\Bootstrap\BaseContainer;
use App\Models\PaymentOrder;
use App\Services\Content\PostAccess;

/**
 * Ядро оплаты: создание заказов и подтверждение платежей.
 *
 * Сервис не знает HTTP и конкретных шлюзов: провайдер передаёт сюда
 * нормализованное событие об успешной оплате, а сервис идемпотентно
 * меняет статусы и выдаёт доступ к записи.
 */
final class PaymentService
{
    /** Минимальная сумма платежа — 1 рубль в копейках. */
    public const MIN_AMOUNT = PostAccess::MIN_PRICE;

    /** Максимальная сумма одного платежа — 1 000 000 рублей в копейках. */
    public const MAX_AMOUNT = 100000000;

    private const PROVIDER_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,31}$/';

    private const EXTERNAL_ID_PATTERN = '/^[A-Za-z0-9._:-]{1,191}$/';

    /**
     * Создать заказ на покупку платной записи.
     *
     * @return array{ok: bool, error: ?string, order_id: ?int, amount: int, currency: string}
     */
    public function createPostOrder(int $postId, int $userId): array
    {
        if ($userId < 1) {
            return $this->orderResult(false, 'auth_required');
        }

        $post = BaseContainer::instance()->postQuery()->findPublishedByIdAnyVisibility($postId);
        if ($post === null
            || PostAccess::normalizeVisibility((string) ($post['visibility'] ?? PostAccess::PUBLIC)) === PostAccess::PRIVATE) {
            return $this->orderResult(false, 'post_not_found');
        }

        $price = PostAccess::price($post);
        if ($price <= 0) {
            return $this->orderResult(false, 'not_paid');
        }
        if ($price < self::MIN_AMOUNT || $price > self::MAX_AMOUNT) {
            return $this->orderResult(false, 'amount_invalid');
        }

        if ((int) ($post['author_id'] ?? 0) === $userId || BaseContainer::instance()->postAuthor()->isCoAuthor($postId, $userId)) {
            return $this->orderResult(false, 'already_available');
        }

        if (BaseContainer::instance()->accessGrant()->hasActive($userId, AccessGrant::RESOURCE_POST, $postId)) {
            return $this->orderResult(false, 'already_purchased');
        }

        $currency = PostAccess::currency($post);
        $orderId = BaseContainer::instance()->paymentOrder()->create([
            'user_id' => $userId,
            'kind' => PaymentOrder::KIND_POST,
            'resource_type' => AccessGrant::RESOURCE_POST,
            'resource_id' => $postId,
            'title' => mb_substr((string) ($post['title'] ?? ''), 0, 191),
            'amount' => $price,
            'currency' => $currency,
        ]);

        return $this->orderResult(true, null, $orderId, $price, $currency);
    }

    /**
     * Создать заказ на донат.
     *
     * @param array{amount?: mixed, user_id?: mixed, email?: mixed, currency?: mixed, title?: mixed} $input
     * @return array{ok: bool, error: ?string, order_id: ?int, amount: int, currency: string}
     */
    public function createDonation(array $input): array
    {
        $amount = (int) ($input['amount'] ?? 0);
        if ($amount < self::MIN_AMOUNT || $amount > self::MAX_AMOUNT) {
            return $this->orderResult(false, 'amount_invalid', null, $amount);
        }

        $currency = PostAccess::normalizeCurrency((string) ($input['currency'] ?? 'RUB'));
        $userId = isset($input['user_id']) ? (int) $input['user_id'] : null;
        if ($userId !== null && $userId < 1) {
            $userId = null;
        }

        $email = isset($input['email']) ? trim((string) $input['email']) : null;
        if ($email === '') {
            $email = null;
        }
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->orderResult(false, 'email_invalid', null, $amount, $currency);
        }

        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            $title = 'Донат';
        }
        $title = mb_substr($title, 0, 191);

        $orderId = BaseContainer::instance()->paymentOrder()->create([
            'user_id' => $userId,
            'email' => $email,
            'kind' => PaymentOrder::KIND_DONATION,
            'title' => $title,
            'amount' => $amount,
            'currency' => $currency,
        ]);

        return $this->orderResult(true, null, $orderId, $amount, $currency);
    }

    /**
     * Зарегистрировать созданную у провайдера попытку оплаты.
     *
     * @return array{ok: bool, error: ?string, payment_id: ?int}
     */
    public function attachPayment(
        int $orderId,
        string $provider,
        string $providerPaymentId,
        ?string $confirmationUrl = null
    ): array {
        $provider = trim($provider);
        if (!preg_match(self::PROVIDER_PATTERN, $provider)) {
            return ['ok' => false, 'error' => 'invalid_provider', 'payment_id' => null];
        }

        $providerPaymentId = trim($providerPaymentId);
        if (!preg_match(self::EXTERNAL_ID_PATTERN, $providerPaymentId)) {
            return ['ok' => false, 'error' => 'invalid_payment_id', 'payment_id' => null];
        }

        $order = BaseContainer::instance()->paymentOrder()->find($orderId);
        if ($order === null) {
            return ['ok' => false, 'error' => 'order_not_found', 'payment_id' => null];
        }
        if ((string) $order['status'] !== PaymentOrder::STATUS_PENDING) {
            return ['ok' => false, 'error' => 'order_not_pending', 'payment_id' => null];
        }

        if (BaseContainer::instance()->payment()->findByProvider($provider, $providerPaymentId) !== null) {
            return ['ok' => false, 'error' => 'duplicate_payment', 'payment_id' => null];
        }

        $paymentId = BaseContainer::instance()->payment()->create(
            $orderId,
            $provider,
            $providerPaymentId,
            (int) $order['amount'],
            (string) $order['currency'],
            $confirmationUrl
        );
        BaseContainer::instance()->paymentOrder()->setProvider($orderId, $provider);

        return ['ok' => true, 'error' => null, 'payment_id' => $paymentId];
    }

    /**
     * Подтвердить успешную оплату (вызывается после проверки вебхука шлюза).
     *
     * Повторный вызов с тем же платежом безопасен: доступ выдаётся один раз.
     *
     * @return array{ok: bool, error: ?string, duplicate: bool, order_id: ?int, granted: bool}
     */
    public function completePayment(
        string $provider,
        string $providerPaymentId,
        ?int $amount = null,
        ?string $currency = null,
        ?string $eventId = null,
        string $payload = ''
    ): array {
        $payment = BaseContainer::instance()->payment()->findByProvider($provider, $providerPaymentId);
        if ($payment === null) {
            return $this->completeResult(false, 'payment_not_found');
        }

        $orderId = (int) $payment['order_id'];
        $paymentId = (int) $payment['id'];

        if ($eventId !== null && $eventId !== '' && BaseContainer::instance()->paymentEvent()->has($provider, $eventId)) {
            return $this->completeResult(true, null, true, $orderId);
        }

        $order = BaseContainer::instance()->paymentOrder()->find($orderId);
        if ($order === null) {
            return $this->completeResult(false, 'order_not_found', false, $orderId);
        }

        if ($amount !== null && $amount !== (int) $order['amount']) {
            return $this->completeResult(false, 'amount_mismatch', false, $orderId);
        }
        if ($currency !== null && strtoupper($currency) !== strtoupper((string) $order['currency'])) {
            return $this->completeResult(false, 'currency_mismatch', false, $orderId);
        }

        if ((string) $order['status'] === PaymentOrder::STATUS_PAID
            && (string) $payment['status'] === Payment::STATUS_SUCCEEDED) {
            return $this->completeResult(true, null, true, $orderId);
        }

        if (in_array((string) $order['status'], [PaymentOrder::STATUS_CANCELLED, PaymentOrder::STATUS_REFUNDED], true)) {
            return $this->completeResult(false, 'order_not_payable', false, $orderId);
        }

        return Db::transaction(function () use (
            $order,
            $orderId,
            $paymentId,
            $provider,
            $eventId,
            $payload
        ): array {
            $paymentUpdated = BaseContainer::instance()->payment()->markSucceeded($paymentId);
            $orderUpdated = BaseContainer::instance()->paymentOrder()->markPaid($orderId, $provider);

            if (!$paymentUpdated && !$orderUpdated) {
                return $this->completeResult(false, 'status_transition_failed', false, $orderId);
            }

            $granted = false;
            if ((string) $order['kind'] === PaymentOrder::KIND_POST
                && (string) $order['resource_type'] === AccessGrant::RESOURCE_POST
                && (int) ($order['resource_id'] ?? 0) > 0
                && (int) ($order['user_id'] ?? 0) > 0) {
                $userId = (int) $order['user_id'];
                $postId = (int) $order['resource_id'];
                if (!BaseContainer::instance()->accessGrant()->hasActive($userId, AccessGrant::RESOURCE_POST, $postId)) {
                    BaseContainer::instance()->accessGrant()->grant(
                        $userId,
                        AccessGrant::RESOURCE_POST,
                        $postId,
                        AccessGrant::TYPE_PURCHASE,
                        $orderId
                    );
                }
                $granted = true;
            }

            if (($eventId !== null && $eventId !== '') || $payload !== '') {
                BaseContainer::instance()->paymentEvent()->log(
                    $orderId,
                    $paymentId,
                    $provider,
                    $eventId !== '' ? $eventId : null,
                    'payment.succeeded',
                    $payload !== '' ? $payload : '{}',
                    true
                );
            }

            return $this->completeResult(true, null, false, $orderId, $granted);
        });
    }

    /**
     * @return array{ok: bool, error: ?string, order_id: ?int, amount: int, currency: string}
     */
    private function orderResult(
        bool $ok,
        ?string $error,
        ?int $orderId = null,
        int $amount = 0,
        string $currency = 'RUB'
    ): array {
        return [
            'ok' => $ok,
            'error' => $error,
            'order_id' => $orderId,
            'amount' => $amount,
            'currency' => $currency,
        ];
    }

    /**
     * @return array{ok: bool, error: ?string, duplicate: bool, order_id: ?int, granted: bool}
     */
    private function completeResult(
        bool $ok,
        ?string $error,
        bool $duplicate = false,
        ?int $orderId = null,
        bool $granted = false
    ): array {
        return [
            'ok' => $ok,
            'error' => $error,
            'duplicate' => $duplicate,
            'order_id' => $orderId,
            'granted' => $granted,
        ];
    }
}
