<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;

/**
 * Админка: список входящих Webmention, модерация, удаление.
 */
final class WebmentionAdminController extends Controller
{
    use AdminHelpers;

    public function index(): string
    {
        $status = trim((string) $this->request()->get('status')?->asString()) ?: null;
        $page = $this->pageNumber();
        $limit = 50;
        $offset = ($page - 1) * $limit;

        return $this->adminRender('admin/webmentions/index', [
            'title' => $this->t('admin.webmentions_title'),
            'active' => 'webmentions',
            'mentions' => $this->container->webmention()->forAdmin($status, $limit, $offset),
            'status_filter' => $status,
            'counts' => $this->container->webmention()->counts(),
            'outbox' => $this->container->webmention()->outboxCounts(),
            'page' => $page,
            'csrf' => Csrf::token(),
        ]);
    }

    /** Изменить статус упоминания. */
    public function status(): void
    {

        $id = $this->request()->post('id')->asPositiveInt();
        $status = trim((string) $this->request()->post('status')->asString());

        if ($id > 0 && $this->container->webmention()->setStatus($id, $status)) {
            $this->container->auditService()->log('webmention.status', 'webmention', $id, ['status' => $status]);
            $this->container->appSession()->setFlash('admin', $this->t('admin.webmention_status_updated'));
        }

        $this->container->appRedirect()->to(route('admin.webmentions.index'));
    }

    /** Удалить упоминание. */
    public function delete(): void
    {

        $id = $this->request()->post('id')->asPositiveInt();

        if ($id > 0) {
            $this->container->webmention()->delete($id);
            $this->container->auditService()->log('webmention.delete', 'webmention', $id);
            $this->container->appSession()->setFlash('admin', $this->t('admin.webmention_deleted'));
        }

        $this->container->appRedirect()->to(route('admin.webmentions.index'));
    }
}
