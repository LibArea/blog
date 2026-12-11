<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Notification;
use App\Services\Auth\AuthService;
use App\Services\I18n\TranslatorService;
use App\Services\Security\Csrf;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Уведомления на сайте: список и отметка «прочитано».
 */
final class NotificationsController extends Controller
{
    public function index(): string
    {
        $user = $this->requireUser();
        $userId = (int) $user['id'];

        $perPage = 30;
        $page = max(1, $this->request()->get('page')?->asPositiveInt() ?? 1);
        $total = Notification::countForUser($userId);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($lastPage, $page);

        return $this->container->viewFinder()->render('auth/notifications', [
            'hide_sidebar' => true,
            'title' => $this->t('notify.page_title'),
            'items' => Notification::latest($userId, $perPage, ($page - 1) * $perPage),
            'unread' => Notification::unreadCount($userId),
            'csrf' => Csrf::token(),
            'pager' => [
                'page' => $page,
                'last_page' => $lastPage,
                'total' => $total,
            ],
        ]);
    }

    /** Отметить одно уведомление прочитанным (POST). */
    public function read(): void
    {
        $user = $this->requireUser();

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('account_error', $this->t('error.session_expired'));
            Redirect::to('/notifications');
            return;
        }

        $id = $this->request()->post('id')->asPositiveInt();
        if ($id > 0) {
            Notification::markRead((int) $user['id'], $id);
        }

        Redirect::to('/notifications');
    }

    /**
     * Переход по уведомлению: отметить прочитанным и увести на адрес события.
     */
    public function open(int $id): void
    {
        $user = $this->requireUser();
        $userId = (int) $user['id'];

        $notification = Notification::findForUser($userId, $id);

        if ($notification === null) {
            Redirect::to('/notifications');
        }

        Notification::markRead($userId, $id);

        Redirect::to(Notification::safeUrl((string) ($notification['url'] ?? '')));
    }

    /** Отметить всё прочитанным (POST). */
    public function readAll(): void
    {
        $user = $this->requireUser();

        if (!Csrf::validate($this->request()->post('csrf')->asString())) {
            Session::setFlash('account_error', $this->t('error.session_expired'));
            Redirect::to('/notifications');
            return;
        }

        Notification::markAllRead((int) $user['id']);
        Session::setFlash('account_success', $this->t('notify.marked_read'));
        Redirect::to('/notifications');
    }

    /**
     * @return array<string, mixed>
     */
    private function requireUser(): array
    {
        $user = (new AuthService())->user();

        if ($user === null) {
            Redirect::to('/login');

            throw new \RuntimeException('Требуется авторизация.');
        }

        return $user;
    }

    /** @param array<string, scalar> $params */
    private function t(string $key, array $params = []): string
    {
        return TranslatorService::instance()->t($key, $params);
    }
}
