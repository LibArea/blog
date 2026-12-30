<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\AccessGrant;
use App\Models\Payment;
use App\Bootstrap\BaseContainer;
use App\Models\PaymentOrder;
use App\Services\Content\EntryAccess;
use App\Services\Settings\BlogMode;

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
    public const MIN_AMOUNT = EntryAccess::MIN_PRICE;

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

        $post = BaseContainer::instance()->entryQuery()->findPublishedByIdAnyVisibility($postId);
        if ($post === null
            || EntryAccess::normalizeVisibility((string) ($post['visibility'] ?? EntryAccess::PUBLIC)) === EntryAccess::PRIVATE) {
            return $this->orderResult(false, 'post_not_found');
        }

        $price = EntryAccess::price($post);
        if ($price <= 0 || !BlogMode::paidPostsEnabled()) {
            return $this->orderResult(false, 'not_paid');
        }
        if ($price < self::MIN_AMOUNT || $price > self::MAX_AMOUNT) {
            return $this->orderResult(false, 'amount_invalid');
        }

        if ((int) ($post['author_id'] ?? 0) === $userId || BaseContainer::instance()->entryAuthor()->isCoAuthor($postId, $userId)) {
            return $this->orderResult(false, 'already_available');
        }

        if (BaseContainer::instance()->accessGrant()->hasActive($userId, AccessGrant::RESOURCE_POST, $postId)) {
            return $this->orderResult(false, 'already_purchased');
        }

        $currency = EntryAccess::currency($post);

        return BaseContainer::instance()->database()->transaction(function () use ($userId, $postId, $price, $currency, $post): array {
            $orders = BaseContainer::instance()->paymentOrder();
            $pending = $orders->findPendingPostOrder($userId, $postId);
            if ($pending !== null) {
                $sameSnapshot = (int) ($pending['amount'] ?? 0) === $price
                    && strtoupper((string) ($pending['currency'] ?? '')) === strtoupper($currency);
                if ($sameSnapshot) {
                    return $this->orderResult(true, null, (int) $pending['id'], $price, $currency);
                }
                $orders->markCancelled((int) $pending['id']);
            }

            $orderId = $orders->create([
                'user_id' => $userId,
                'kind' => PaymentOrder::KIND_POST,
                'resource_type' => AccessGrant::RESOURCE_POST,
                'resource_id' => $postId,
                'title' => mb_substr((string) ($post['title'] ?? ''), 0, 191),
                'amount' => $price,
                'currency' => $currency,
            ]);

            return $this->orderResult(true, null, $orderId, $price, $currency);
        });
    }

    /**
     * Создать заказ на донат.
     *
     * @param array{
     *     amount?: mixed, user_id?: mixed, email?: mixed, currency?: mixed, title?: mixed,
     *     resource_type?: mixed, resource_id?: mixed
     * } $input
     * @return array{ok: bool, error: ?string, order_id: ?int, amount: int, currency: string}
     */
    public function createDonation(array $input): array
    {
        $amount = (int) ($input['amount'] ?? 0);
        if ($amount < self::MIN_AMOUNT || $amount > self::MAX_AMOUNT) {
            return $this->orderResult(false, 'amount_invalid', null, $amount);
        }

        $currency = EntryAccess::normalizeCurrency((string) ($input['currency'] ?? 'RUB'));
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

        $resourceType = trim((string) ($input['resource_type'] ?? ''));
        $resourceId = (int) ($input['resource_id'] ?? 0);
        if ($resourceType === '' || $resourceId < 1) {
            $resourceType = null;
            $resourceId = null;
        } elseif (strlen($resourceType) > 32) {
            $resourceType = mb_substr($resourceType, 0, 32);
        }

        $orderId = BaseContainer::instance()->paymentOrder()->create([
            'user_id' => $userId,
            'email' => $email,
            'kind' => PaymentOrder::KIND_DONATION,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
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

        return BaseContainer::instance()->database()->transaction(function () use (
            $orderId,
            $provider,
            $providerPaymentId,
            $amount,
            $currency,
            $eventId,
            $payload
        ): array {
            // Повторное чтение под блокировкой строк: между первичной проверкой
            // и началом транзакции тот же платёж мог завершить параллельный
            // обработчик (вебхук, возврат из шлюза). Тогда его результат —
            // идентичное подтверждение, а не ошибка перехода статуса.
            $lockedPayment = BaseContainer::instance()->payment()->lockByProvider($provider, $providerPaymentId);
            if ($lockedPayment === null) {
                return $this->completeResult(false, 'payment_not_found', false, $orderId);
            }
            $paymentId = (int) $lockedPayment['id'];

            $lockedOrder = BaseContainer::instance()->paymentOrder()->lockById($orderId);
            if ($lockedOrder === null) {
                return $this->completeResult(false, 'order_not_found', false, $orderId);
            }

            if ($amount !== null && $amount !== (int) $lockedOrder['amount']) {
                return $this->completeResult(false, 'amount_mismatch', false, $orderId);
            }
            if ($currency !== null && strtoupper($currency) !== strtoupper((string) $lockedOrder['currency'])) {
                return $this->completeResult(false, 'currency_mismatch', false, $orderId);
            }

            if ((string) $lockedOrder['status'] === PaymentOrder::STATUS_PAID
                && (string) $lockedPayment['status'] === Payment::STATUS_SUCCEEDED) {
                return $this->completeResult(true, null, true, $orderId);
            }

            if (in_array((string) $lockedOrder['status'], [PaymentOrder::STATUS_CANCELLED, PaymentOrder::STATUS_REFUNDED], true)) {
                return $this->completeResult(false, 'order_not_payable', false, $orderId);
            }

            $paymentUpdated = BaseContainer::instance()->payment()->markSucceeded($paymentId);
            $orderUpdated = BaseContainer::instance()->paymentOrder()->markPaid($orderId, $provider);

            if (!$paymentUpdated && !$orderUpdated) {
                // Ноль изменённых строк: сверяем итоговое состояние — если
                // платёж и заказ уже завершены тем же подтверждением, это
                // успешный повтор; иначе переход действительно не удался.
                $finalPayment = BaseContainer::instance()->payment()->lockByProvider($provider, $providerPaymentId);
                $finalOrder = BaseContainer::instance()->paymentOrder()->lockById($orderId);
                if ($finalPayment !== null
                    && $finalOrder !== null
                    && (string) $finalOrder['status'] === PaymentOrder::STATUS_PAID
                    && (string) $finalPayment['status'] === Payment::STATUS_SUCCEEDED) {
                    return $this->completeResult(true, null, true, $orderId);
                }

                return $this->completeResult(false, 'status_transition_failed', false, $orderId);
            }

            $granted = false;
            if ((string) $lockedOrder['kind'] === PaymentOrder::KIND_POST
                && (string) $lockedOrder['resource_type'] === AccessGrant::RESOURCE_POST
                && (int) ($lockedOrder['resource_id'] ?? 0) > 0
                && (int) ($lockedOrder['user_id'] ?? 0) > 0) {
                $userId = (int) $lockedOrder['user_id'];
                $postId = (int) $lockedOrder['resource_id'];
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
     * Зафиксировать отмену попытки, подтверждённую провайдером.
     *
     * Заказ закрывается, только если у него не осталось другой действующей
     * попытки (ожидание или успех). Уже оплаченный платёж отменой не трогаем.
     * Повторное событие идемпотентно.
     *
     * @return array{ok: bool, error: ?string, duplicate: bool, order_id: ?int, order_cancelled: bool}
     */
    public function cancelPayment(
        string $provider,
        string $providerPaymentId,
        ?string $eventId = null,
        string $payload = ''
    ): array {
        return BaseContainer::instance()->database()->transaction(function () use ($provider, $providerPaymentId, $eventId, $payload): array {
            $payment = BaseContainer::instance()->payment()->lockByProvider($provider, $providerPaymentId);
            if ($payment === null) {
                return $this->cancelResult(false, 'payment_not_found');
            }
            $paymentId = (int) $payment['id'];
            $orderId = (int) $payment['order_id'];

            $order = BaseContainer::instance()->paymentOrder()->lockById($orderId);
            if ($order === null) {
                return $this->cancelResult(false, 'order_not_found', false, $orderId);
            }

            // Уже оплаченный заказ: устаревшее событие отмены игнорируем.
            if ((string) $payment['status'] === Payment::STATUS_SUCCEEDED
                || (string) $order['status'] === PaymentOrder::STATUS_PAID) {
                return $this->cancelResult(true, null, true, $orderId, false);
            }

            $alreadyCancelledPayment = (string) $payment['status'] === Payment::STATUS_CANCELLED;
            $alreadyCancelledOrder = (string) $order['status'] === PaymentOrder::STATUS_CANCELLED;

            if ($alreadyCancelledPayment && $alreadyCancelledOrder) {
                return $this->cancelResult(true, null, true, $orderId, false);
            }

            if (!$alreadyCancelledPayment) {
                $updated = BaseContainer::instance()->payment()->markCancelled($paymentId);
                if (!$updated) {
                    $fresh = BaseContainer::instance()->payment()->lockByProvider($provider, $providerPaymentId);
                    if ($fresh === null || (string) $fresh['status'] !== Payment::STATUS_CANCELLED) {
                        return $this->cancelResult(false, 'status_transition_failed', false, $orderId);
                    }
                }
            }

            $orderCancelled = false;
            if (!$alreadyCancelledOrder) {
                $hasOtherActive = BaseContainer::instance()->payment()->hasActiveForOrder($orderId, $paymentId);
                if (!$hasOtherActive) {
                    $orderCancelled = BaseContainer::instance()->paymentOrder()->markCancelled($orderId);
                }
            }

            if (!$alreadyCancelledPayment
                && (($eventId !== null && $eventId !== '') || $payload !== '')) {
                BaseContainer::instance()->paymentEvent()->log(
                    $orderId,
                    $paymentId,
                    $provider,
                    $eventId !== null && $eventId !== '' ? $eventId : null,
                    'payment.canceled',
                    $payload !== '' ? $payload : '{}',
                    true
                );
            }

            return $this->cancelResult(true, null, $alreadyCancelledPayment, $orderId, $orderCancelled);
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
     * @return array{ok: bool, error: ?string, duplicate: bool, order_id: ?int, order_cancelled: bool}
     */
    private function cancelResult(
        bool $ok,
        ?string $error,
        bool $duplicate = false,
        ?int $orderId = null,
        bool $orderCancelled = false
    ): array {
        return [
            'ok' => $ok,
            'error' => $error,
            'duplicate' => $duplicate,
            'order_id' => $orderId,
            'order_cancelled' => $orderCancelled,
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
