<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Webmention;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Админка: список входящих Webmention, модерация, удаление.
 */
final class WebmentionAdminController extends Controller
{
    use AdminHelpers;

    public function index(): string
    {
        $status = trim((string) $this->request()->get('status')?->asString()) ?: null;
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $limit = 50;
        $offset = ($page - 1) * $limit;

        return $this->adminRender('admin/webmentions/index', [
            'title' => $this->t('admin.webmentions_title'),
            'active' => 'webmentions',
            'mentions' => Webmention::forAdmin($status, $limit, $offset),
            'status_filter' => $status,
            'counts' => Webmention::counts(),
            'outbox' => Webmention::outboxCounts(),
            'page' => $page,
            'csrf' => Csrf::token(),
        ]);
    }

    /** Изменить статус упоминания. */
    public function status(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/webmentions');
            return;
        }

        $id = $this->request()->post('id')->asPositiveInt();
        $status = trim((string) $this->request()->post('status')->asString());

        if ($id > 0 && Webmention::setStatus($id, $status)) {
            Audit::log('webmention.status', 'webmention', $id, ['status' => $status]);
            Session::setFlash('admin', $this->t('admin.webmention_status_updated'));
        }

        Redirect::to('/admin/webmentions');
    }

    /** Удалить упоминание. */
    public function delete(): void
    {
        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('admin_error', $this->t('error.session_short'));
            Redirect::to('/admin/webmentions');
            return;
        }

        $id = $this->request()->post('id')->asPositiveInt();

        if ($id > 0) {
            Webmention::delete($id);
            Audit::log('webmention.delete', 'webmention', $id);
            Session::setFlash('admin', $this->t('admin.webmention_deleted'));
        }

        Redirect::to('/admin/webmentions');
    }
}
