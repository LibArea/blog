<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Notification;
use App\Services\Auth\AuthService;
use App\Controllers\Concerns\PaginationInput;
use App\Controllers\Concerns\Translates;
use App\Services\Security\Csrf;
use App\Services\Pagination\Paginator;
use Hleb\Base\Controller;

/**
 * Уведомления на сайте: список и отметка «прочитано».
 */
final class NotificationsController extends Controller
{
    use PaginationInput;
    use Translates;

    public function index(): string
    {
        $user = $this->requireUser();
        $userId = (int) $user['id'];

        $perPage = 30;
        $page = $this->pageNumber();
        $pager = Paginator::forTotal($page, $perPage, $this->container->notification()->countForUser($userId));
        $page = $pager->page();

        return $this->container->viewFinder()->render('auth/notifications', [
            'hide_sidebar' => true,
            'wide_content' => true,
            'title' => $this->t('notify.page_title'),
            'items' => $this->container->notification()->latest($userId, $perPage, ($page - 1) * $perPage),
            'unread' => $this->container->notification()->unreadCount($userId),
            'csrf' => Csrf::token(),
            'pager' => $pager->toArray(),
        ]);
    }

    /** Отметить одно уведомление прочитанным (POST). */
    public function read(): void
    {
        $user = $this->requireUser();


        $id = $this->request()->post('id')->asPositiveInt();
        if ($id > 0) {
            $this->container->notification()->markRead((int) $user['id'], $id);
        }

        $this->container->appRedirect()->to(route('notifications.index'));
    }

    /**
     * Переход по уведомлению: отметить прочитанным и увести на адрес события.
     */
    public function open(int $id): void
    {
        $user = $this->requireUser();
        $userId = (int) $user['id'];

        $notification = $this->container->notification()->findForUser($userId, $id);

        if ($notification === null) {
            $this->container->appRedirect()->to(route('notifications.index'));
        }

        $this->container->notification()->markRead($userId, $id);

        if (in_array((string) ($notification['target_type'] ?? ''), ['entry', 'post'], true)) {
            $targetId = (int) ($notification['target_id'] ?? 0);
            $post = $targetId > 0 ? $this->container->entryAdminQuery()->findById($targetId) : null;
            $publishedAt = $post !== null ? strtotime((string) ($post['published_at'] ?? '')) : false;
            $available = $post !== null
                && ($post['status'] ?? '') === 'published'
                && ($publishedAt === false || $publishedAt <= time());

            if (!$available) {
                $this->container->appSession()->setFlash('account_error', $this->t('notify.target_missing'));
                $this->container->appRedirect()->to(route('notifications.index'));

                return;
            }
        }

        $this->container->appRedirect()->to(Notification::safeUrl((string) ($notification['url'] ?? '')));
    }

    /** Отметить всё прочитанным (POST). */
    public function readAll(): void
    {
        $user = $this->requireUser();


        $this->container->notification()->markAllRead((int) $user['id']);
        $this->container->appSession()->setFlash('account_success', $this->t('notify.marked_read'));
        $this->container->appRedirect()->to(route('notifications.index'));
    }

    /**
     * @return array<string, mixed>
     */
    private function requireUser(): array
    {
        $user = ($this->container->auth())->user();

        if ($user === null) {
            $this->container->appRedirect()->to(route('login'));

            throw new \RuntimeException('Требуется авторизация.');
        }

        return $user;
    }

}
