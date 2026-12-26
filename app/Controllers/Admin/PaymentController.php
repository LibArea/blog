<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\PaymentOrder;
use App\Services\Pagination\Paginator;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Админка: заказы и платежи.
 *
 * Просмотр журнала заказов, попыток оплаты, вебхуков и выданных доступов.
 * Возвраты и подключение конкретных шлюзов появятся на следующем этапе.
 */
final class PaymentController extends Controller
{
    use AdminHelpers;

    public function index(): string
    {
        $limit = 30;
        $requestedPage = (int) $this->request()->get('page')?->asPositiveInt();
        $page = $requestedPage > 0 ? $requestedPage : 1;
        $offset = ($page - 1) * $limit;

        $search = trim((string) $this->request()->get('q')?->asString());
        $status = (string) $this->request()->get('status')?->asString();
        if (!in_array($status, PaymentOrder::STATUSES, true)) {
            $status = '';
        }

        [$orders, $total] = $this->container->paymentOrder()->adminPage($search, $status, $limit, $offset);

        return $this->adminRender('admin/payments/index', [
            'title' => $this->t('admin.payments_title'),
            'active' => 'payments',
            'orders' => $orders,
            'query' => $search,
            'status' => $status,
            'total' => $total,
            'page' => $page,
            'last_page' => Paginator::lastPageFor($total, $limit),
            'summary' => $this->container->paymentOrder()->summary(),
        ]);
    }

    public function show(int $id): string
    {
        $order = $this->container->paymentOrder()->find($id);
        if ($order === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $this->adminRender('admin/payments/show', [
            'title' => $this->t('admin.payments_order_title', ['id' => $id]),
            'active' => 'payments',
            'order' => $order,
            'payments' => $this->container->payment()->forOrder($id),
            'events' => $this->container->paymentEvent()->forOrder($id),
            'grants' => $this->container->accessGrant()->forOrder($id),
        ]);
    }
}
