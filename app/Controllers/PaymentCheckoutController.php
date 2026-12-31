<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Controllers\Concerns\Translates;
use App\Models\AccessGrant;
use App\Models\Payment;
use App\Models\PaymentOrder;
use App\Services\Auth\AuthService;
use App\Services\Cache\PageCache;
use App\Services\Content\EntryAccess;
use App\Services\Http\Url;
use App\Services\I18n\ContentLocale;
use App\Services\I18n\Locales;
use App\Services\Payments\PaymentGateways;
use App\Services\Security\Throttle;
use App\Services\Session\FrontSession;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Покупка платной записи и страница статуса заказа.
 *
 * Контроллер не знает конкретный шлюз: он берёт зарегистрированный адаптер
 * из PaymentGateways, создаёт заказ через PaymentService и уводит на
 * подтверждение оплаты провайдера.
 */
final class PaymentCheckoutController extends Controller
{
    use Translates;

    /** Начать оплату записи (POST /pay/post/{id}). */
    public function startPostPayment(int $id): void
    {
        FrontSession::start();
        PageCache::disable();

        $locale = trim((string) $this->request()->post('content_locale')->asString());
        if ($locale !== '' && Locales::has($locale)) {
            ContentLocale::set($locale);
        }

        $post = $this->container->entryQuery()->findPublishedByIdAnyVisibility($id);
        if ($post === null
            || EntryAccess::normalizeVisibility((string) ($post['visibility'] ?? EntryAccess::PUBLIC)) === EntryAccess::PRIVATE) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $back = Url::post((string) ($post['slug'] ?? ''));

        $userId = (int) ($this->container->auth())->id();
        if ($userId < 1) {
            $this->container->appSession()->setFlash('payment_error', $this->errorMessage('auth_required'));
            $this->container->appRedirect()->to(route('login'));

            return;
        }

        if (!$this->container->throttle()->attempt('payment:start:' . $userId, 10, 600)) {
            $this->failAndBack('rate_limited', $back);
        }

        $gateway = PaymentGateways::default();
        if ($gateway === null) {
            $this->failAndBack('gateway_unavailable', $back);
        }

        $checkoutLock = 'payment-checkout:' . $userId . ':' . $id;
        if (!$this->container->paymentOrder()->acquireNamedLock($checkoutLock, 10)) {
            $this->failAndBack('rate_limited', $back);
        }

        try {
            $service = $this->container->paymentService();
            $result = $service->createPostOrder($id, $userId);
            if (!$result['ok']) {
                $this->failAndBack((string) ($result['error'] ?? 'generic'), $back);
            }

            $orderId = (int) ($result['order_id'] ?? 0);
            $order = $this->container->paymentOrder()->find($orderId);
            if ($order === null) {
                $this->failAndBack('generic', $back);
            }

            // Повторный клик/вторая вкладка: заказ уже мог получить платёжную
            // попытку у этого же шлюза — ведём пользователя по той же ссылке.
            foreach ($this->container->payment()->forOrder($orderId) as $paymentRow) {
                if ((string) ($paymentRow['status'] ?? '') !== Payment::STATUS_PENDING
                    || (string) ($paymentRow['provider'] ?? '') !== $gateway->id()
                ) {
                    continue;
                }
                $existingUrl = trim((string) ($paymentRow['confirmation_url'] ?? ''));
                $existingScheme = strtolower((string) parse_url($existingUrl, PHP_URL_SCHEME));
                if ($existingUrl !== ''
                    && in_array($existingScheme, ['http', 'https'], true)
                    && filter_var($existingUrl, FILTER_VALIDATE_URL) !== false
                ) {
                    $this->container->appRedirect()->to($existingUrl);

                    return;
                }
            }

            try {
                $created = $gateway->createPayment(
                    $order,
                    Url::absolute(route('pay.order', ['id' => $orderId])),
                    'order-' . $orderId
                );
            } catch (\Throwable $e) {
                $this->logFailure('createPayment order=' . $orderId . ': ' . $e->getMessage());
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
                $this->logFailure('attachPayment order=' . $orderId . ': ' . (string) ($attach['error'] ?? 'unknown'));
                $this->container->paymentOrder()->markCancelled($orderId);
                $this->failAndBack((string) ($attach['error'] ?? 'generic'), $back);
            }

            $confirmationUrl = $created['confirmation_url'];
            $scheme = strtolower((string) parse_url($confirmationUrl, PHP_URL_SCHEME));
            if (!in_array($scheme, ['http', 'https'], true) || filter_var($confirmationUrl, FILTER_VALIDATE_URL) === false) {
                $this->logFailure('createPayment order=' . $orderId . ': bad confirmation_url');
                $this->container->paymentOrder()->markCancelled($orderId);
                $this->failAndBack('gateway_failed', $back);
            }

            $this->container->appRedirect()->to($confirmationUrl);
        } finally {
            $this->container->paymentOrder()->releaseNamedLock($checkoutLock);
        }
    }

    /**
     * Возврат покупателя с платёжной страницы провайдера.
     *
     * Robokassa (и похожие шлюзы) перенаправляют на SuccessURL/FailURL с
     * параметром InvId — это номер заказа. Сам статус подтверждает только
     * ResultURL/вебхук, поэтому здесь лишь безопасный редирект:
     * донат — на нейтральную страницу поддержки, покупка — на страницу
     * заказа только для её владельца; гостю — вход.
     */
    public function returnFromPayment(): void
    {
        FrontSession::start();
        PageCache::disable();

        $invId = $this->request()->get('InvId')?->asPositiveInt();
        if ($invId === null) {
            $invId = $this->request()->post('InvId')->asPositiveInt();
        }

        if ($invId < 1) {
            $this->container->appRedirect()->to(content_route('homepage'));

            return;
        }

        $order = $this->container->paymentOrder()->find($invId);
        if ($order === null) {
            $this->container->appRedirect()->to(content_route('homepage'));

            return;
        }

        $kind = (string) ($order['kind'] ?? '');
        if ($kind === PaymentOrder::KIND_DONATION) {
            $this->container->appRedirect()->to(route('support.return') . '?order=' . $invId);

            return;
        }

        $userId = (int) $this->container->auth()->id();
        if ($userId < 1) {
            $this->container->appRedirect()->to(route('login'));

            return;
        }

        if ((int) ($order['user_id'] ?? 0) === $userId) {
            $this->container->appRedirect()->to(route('pay.order', ['id' => $invId]));

            return;
        }

        // Чужой заказ: не раскрываем его существование и данные.
        $this->container->appRedirect()->to(content_route('homepage'));
    }

    /** Страница статуса заказа (GET /pay/order/{id}). */
    public function showOrder(int $id): string
    {
        FrontSession::start();
        PageCache::disable();

        $userId = (int) ($this->container->auth())->id();
        if ($userId < 1) {
            $this->container->appSession()->setFlash('payment_error', $this->errorMessage('auth_required'));
            $this->container->appRedirect()->to(route('login'));
        }

        $order = $this->container->paymentOrder()->find($id);
        if ($order === null || (int) ($order['user_id'] ?? 0) !== $userId) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        $this->refreshPendingOrder($order);
        $order = $this->container->paymentOrder()->find($id) ?? $order;

        $postUrl = null;
        if ((string) $order['resource_type'] === AccessGrant::RESOURCE_POST
            && (int) ($order['resource_id'] ?? 0) > 0) {
            $post = $this->container->entryQuery()->findPublishedByIdAnyVisibility((int) $order['resource_id']);
            if ($post !== null) {
                $locale = trim((string) ($post['locale'] ?? ''));
                $postUrl = Url::post((string) $post['slug'], $locale !== '' ? $locale : null);
            }
        }

        $this->response()->setHeader('Cache-Control', 'private, no-store');
        $this->response()->setHeader('X-Robots-Tag', 'noindex, nofollow');

        $title = $this->t('payment.order_title', ['id' => $id]);

        return $this->container->viewFinder()->render('blog/payment-order', [
            'hide_sidebar' => true,
            'wide_content' => true,
            'title' => $title,
            'seo' => [
                'title' => $title,
                'description' => '',
                'robots' => 'noindex, nofollow',
            ],
            'order' => $order,
            'post_url' => $postUrl,
            'error' => $this->container->appSession()->getFlash('payment_error'),
        ]);
    }

    /**
     * Проверить фактический статус платежа у провайдера.
     *
     * Нужно, чтобы не ждать вебхука, если пользователь уже вернулся со
     * страницы оплаты. Ошибки сети не ломают страницу заказа.
     *
     * @param array<string, mixed> $order
     */
    private function refreshPendingOrder(array $order): void
    {
        if ((string) $order['status'] !== PaymentOrder::STATUS_PENDING) {
            return;
        }

        $provider = trim((string) ($order['provider'] ?? ''));
        $gateway = $provider !== '' ? PaymentGateways::get($provider) : null;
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
        } catch (\Throwable $e) {
            $this->logFailure('fetchPayment order=' . (int) $order['id'] . ': ' . $e->getMessage());

            return;
        }

        if (!$remote['ok']) {
            // Временная ошибка связи: оставляем попытку в ожидании.
            return;
        }

        if ($remote['status'] === 'canceled') {
            $cancel = ($this->container->paymentService())->cancelPayment(
                $gateway->id(),
                (string) $payment['provider_payment_id'],
                null,
                (string) json_encode(['source' => 'return_check'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
            if (!$cancel['ok']) {
                $this->logFailure('cancelPayment order=' . (int) $order['id'] . ': ' . (string) ($cancel['error'] ?? 'unknown'));
            }

            return;
        }

        if ($remote['status'] !== 'succeeded') {
            return;
        }

        $result = ($this->container->paymentService())->completePayment(
            $gateway->id(),
            (string) $payment['provider_payment_id'],
            $remote['amount'],
            $remote['currency'],
            null,
            (string) json_encode(['source' => 'return_check'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        if (!$result['ok']) {
            $this->logFailure('completePayment order=' . (int) $order['id'] . ': ' . (string) ($result['error'] ?? 'unknown'));
        }
    }

    private function failAndBack(string $error, string $back): never
    {
        $this->container->appSession()->setFlash('payment_error', $this->errorMessage($error));
        $this->container->appRedirect()->to($back);

        throw new \RuntimeException('Редирект не выполнен.');
    }

    private function errorMessage(string $code): string
    {
        $key = 'payment.error_' . $code;
        $text = $this->t($key);

        return $text === $key ? $this->t('payment.error_generic') : $text;
    }

    private function logFailure(string $message): void
    {
        try {
            $dir = dirname(__DIR__, 2) . '/storage/logs';
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents(
                $dir . '/payments.log',
                '[' . date('c') . '] ' . $message . PHP_EOL,
                FILE_APPEND | LOCK_EX
            );
        } catch (\Throwable) {
            // Лог не должен ломать оплату.
        }
    }
}
