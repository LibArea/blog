<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\Translates;
use App\Models\Payment;
use App\Models\PaymentOrder;
use App\Services\Auth\AuthService;
use App\Services\Cache\PageCache;
use App\Services\Http\Url;
use App\Services\I18n\TranslatorService;
use App\Services\Payments\DonationSettings;
use App\Services\Payments\PaymentGateways;
use App\Services\Payments\PaymentService;
use App\Services\Security\Throttle;
use App\Services\Session\FrontSession;
use App\Services\Settings\BlogMode;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Поддержка проекта: приём платежа из шорткода `[donate]` и страница «спасибо».
 *
 * Работает через любой включённый и настроенный платёжный шлюз (например,
 * плагин ЮKassa): заказ создаёт PaymentService::createDonation(), а подтверждение
 * приходит вебхуком шлюза или проверкой по возврату.
 */
final class SupportController extends Controller
{
    use Translates;

    /** POST /support/pay — создать заказ-донат и увести на оплату. */
    public function pay(): void
    {
        FrontSession::start();
        PageCache::disable();

        $back = $this->backPath((string) $this->request()->post('back')->value());
        $donateMode = DonationSettings::mode();

        if ($donateMode === DonationSettings::OFF) {
            $this->failAndBack('donations_disabled', $back);
        }

        $rubles = $this->request()->post('amount')->asPositiveInt();
        $amount = $rubles * 100;
        if ($amount < PaymentService::MIN_AMOUNT || $amount > PaymentService::MAX_AMOUNT) {
            $this->failAndBack('amount_invalid', $back);
        }

        $userId = (int) ($this->container->auth())->id();
        $throttleKey = 'support:start:' . ($userId > 0 ? 'u' . $userId : Throttle::ip());
        if (!$this->container->throttle()->attempt($throttleKey, 10, 600)) {
            $this->failAndBack('rate_limited', $back);
        }

        $gateway = PaymentGateways::default();
        if ($gateway === null) {
            $this->failAndBack('gateway_unavailable', $back);
        }

        $title = TranslatorService::instance()->t('payment.support_title');
        $resourceType = null;
        $resourceId = null;
        if ($donateMode === DonationSettings::AUTHOR && !BlogMode::isCollective()) {
            $authorId = $this->request()->post('author_id')->asPositiveInt();
            if ($authorId > 0) {
                $author = $this->container->userQuery()->findById($authorId);
                if ($author !== null && $this->container->user()->isActive($author)) {
                    $resourceType = PaymentOrder::RESOURCE_AUTHOR;
                    $resourceId = (int) $author['id'];
                    $title = TranslatorService::instance()->t('payment.support_author_title', [
                        'name' => (string) $author['username'],
                    ]);
                }
            }
        }

        $service = $this->container->paymentService();
        $result = $service->createDonation([
            'amount' => $amount,
            'currency' => 'RUB',
            'user_id' => $userId > 0 ? $userId : null,
            'title' => $title,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
        ]);
        if (!$result['ok']) {
            $this->failAndBack((string) ($result['error'] ?? 'generic'), $back);
        }

        $orderId = (int) ($result['order_id'] ?? 0);
        $order = $this->container->paymentOrder()->find($orderId);
        if ($order === null) {
            $this->failAndBack('generic', $back);
        }

        try {
            $created = $gateway->createPayment(
                $order,
                Url::absolute(route('support.return') . '?order=' . $orderId),
                'order-' . $orderId . '-' . bin2hex(random_bytes(8))
            );
        } catch (\Throwable $e) {
            $this->logFailure('createPayment order=' . $orderId . ' gateway=' . $gateway->id() . ': ' . $e->getMessage());
            $this->container->paymentOrder()->markCancelled($orderId);
            $this->failAndBack('gateway_failed', $back);
        }

        $attach = $service->attachPayment(
            $orderId,
            $gateway->id(),
            $created['payment_id'],
            $created['confirmation_url']
        );
        if (!$attach['ok']) {
            $this->logFailure('attachPayment order=' . $orderId . ' gateway=' . $gateway->id() . ': ' . (string) ($attach['error'] ?? 'unknown'));
            $this->container->paymentOrder()->markCancelled($orderId);
            $this->failAndBack('gateway_failed', $back);
        }

        $confirmationUrl = $created['confirmation_url'];
        $scheme = strtolower((string) parse_url($confirmationUrl, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true) || filter_var($confirmationUrl, FILTER_VALIDATE_URL) === false) {
            $this->logFailure('createPayment order=' . $orderId . ' gateway=' . $gateway->id() . ': bad confirmation_url');
            $this->container->paymentOrder()->markCancelled($orderId);
            $this->failAndBack('gateway_failed', $back);
        }

        $this->container->appRedirect()->to($confirmationUrl);
    }

    /** GET /support/return?order={id} — возврат с оплаты и статус доната. */
    public function result(): string
    {
        FrontSession::start();
        PageCache::disable();

        $orderId = $this->request()->get('order')?->asPositiveInt() ?? 0;
        $order = $orderId > 0 ? $this->container->paymentOrder()->find($orderId) : null;
        if ($order === null || (string) ($order['kind'] ?? '') !== PaymentOrder::KIND_DONATION) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $userId = (int) ($this->container->auth())->id();
        $isOwner = $userId > 0 && (int) ($order['user_id'] ?? 0) === $userId;

        // Детали заказа и обращение к провайдеру — только владельцу.
        // Гость видит нейтральное подтверждение без чужих данных.
        if ($isOwner) {
            $this->refreshPendingDonation($order);
            $order = $this->container->paymentOrder()->find($orderId) ?? $order;
        }

        $this->response()->setHeader('Cache-Control', 'private, no-store');
        $this->response()->setHeader('X-Robots-Tag', 'noindex, nofollow');

        $title = $this->t('payment.support_return_title');

        return $this->container->viewFinder()->render('blog/support-return', [
            'hide_sidebar' => true,
            'wide_content' => true,
            'title' => $title,
            'seo' => [
                'title' => $title,
                'description' => '',
                'robots' => 'noindex, nofollow',
            ],
            'order' => $isOwner ? $order : null,
            'is_owner' => $isOwner,
        ]);
    }

    /**
     * Проверить фактический статус доната у провайдера, не дожидаясь вебхука.
     *
     * @param array<string, mixed> $order
     */
    private function refreshPendingDonation(array $order): void
    {
        if ((string) $order['status'] !== PaymentOrder::STATUS_PENDING) {
            return;
        }

        $provider = trim((string) ($order['provider'] ?? ''));
        $gateway = $provider !== '' ? PaymentGateways::get($provider) : PaymentGateways::default();
        if ($gateway === null || !$gateway->isConfigured()) {
            return;
        }

        $payment = null;
        foreach ($this->container->payment()->forOrder((int) $order['id']) as $row) {
            if ((string) ($row['status'] ?? '') === Payment::STATUS_PENDING) {
                $payment = $row;
                break;
            }
        }
        if ($payment === null) {
            return;
        }

        try {
            $remote = $gateway->fetchPayment((string) $payment['provider_payment_id']);
        } catch (\Throwable) {
            return;
        }

        if (!$remote['ok']) {
            // Временная ошибка связи: оставляем попытку в ожидании.
            return;
        }

        if ($remote['status'] === 'canceled') {
            ($this->container->paymentService())->cancelPayment(
                $gateway->id(),
                (string) $payment['provider_payment_id'],
                null,
                (string) json_encode(['source' => 'support_return_check'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );

            return;
        }

        if ($remote['status'] !== 'succeeded') {
            return;
        }

        ($this->container->paymentService())->completePayment(
            $gateway->id(),
            (string) $payment['provider_payment_id'],
            $remote['amount'],
            $remote['currency'],
            null,
            (string) json_encode(['source' => 'support_return_check'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    /** Безопасный путь возврата: только внутренний относительный путь. */
    private function backPath(string $raw): string
    {
        $path = trim($raw);
        if ($path === '' || !str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '\\')) {
            return '/';
        }

        return $path;
    }

    /** Вернуться на страницу поддержки с кодом ошибки в query-параметре. */
    private function failAndBack(string $error, string $back): never
    {
        $separator = str_contains($back, '?') ? '&' : '?';
        $this->container->appRedirect()->to($back . $separator . 'support_error=' . rawurlencode($error));

        throw new \RuntimeException('Редирект не выполнен.');
    }

    /** Причина сбоя оплаты — в storage/logs/payments.log (лог не должен ломать оплату). */
    private function logFailure(string $message): void
    {
        try {
            $dir = dirname(__DIR__, 2) . '/storage/logs';
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents(
                $dir . '/payments.log',
                '[' . date('c') . '] support: ' . $message . PHP_EOL,
                FILE_APPEND | LOCK_EX
            );
        } catch (\Throwable) {
            // Лог не должен ломать оплату.
        }
    }
}
