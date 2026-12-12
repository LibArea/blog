<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\User;
use App\Models\UserQuery;
use App\Services\Auth\AuthService;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Pagination\Paginator;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Админка: пользователи — роли, блокировки, удаление.
 */
final class UserController extends Controller
{
    use AdminHelpers;

    /**
     * Пользователи: список, роли, баны.
     */
    public function users(): string
    {
        $limit = 30;
        $requestedPage = (int) $this->request()->get('page')?->asPositiveInt();
        $page = $requestedPage > 0 ? $requestedPage : 1;
        $offset = ($page - 1) * $limit;
        $search = trim((string) $this->request()->get('q')?->asString());

        [$users, $total] = UserQuery::forAdminPage($search, $limit, $offset);

        return $this->adminRender('admin/users/index', [
            'title' => $this->t('admin.users_title'),
            'active' => 'users',
            'users' => $users,
            'query' => $search,
            'total' => $total,
            'page' => $page,
            'last_page' => Paginator::lastPageFor($total, $limit),
            'me' => (int) (new AuthService())->id(),
            'csrf' => Csrf::token(),
        ]);
    }







    /** Сменить роль пользователя. */
    public function userRole(int $id): void
    {
        if (!$this->validCsrf('/admin/users')) {
            return;
        }

        $role = trim((string) $this->request()->post('role')->asString());
        $me = (int) (new AuthService())->id();
        $user = UserQuery::findById($id);

        if ($user === null) {
            Session::setFlash('admin_error', $this->t('admin.user_not_found'));
        } elseif ($id === $me) {
            Session::setFlash('admin_error', $this->t('admin.user_role_self'));
        } elseif (!in_array($role, User::ROLES, true)) {
            Session::setFlash('admin_error', $this->t('admin.unknown_role'));
        } elseif (User::role($user) === 'admin' && $role !== 'admin' && UserQuery::countAdmins() <= 1) {
            Session::setFlash('admin_error', $this->t('admin.cannot_demote_last_admin'));
        } elseif (User::setRole($id, $role)) {
            Audit::log('user.role', 'user', $id, ['role' => $role]);
            Session::setFlash('admin', $this->t('admin.role_updated'));
        }

        Redirect::to('/admin/users');
    }







    /** Забанить пользователя (срок в днях, 0 — бессрочно). */
    public function userBan(int $id): void
    {
        if (!$this->validCsrf('/admin/users')) {
            return;
        }

        $rawDays = trim((string) $this->request()->post('days')->asString());
        if ($rawDays !== '' && (!ctype_digit($rawDays) || (int) $rawDays > 3650)) {
            Session::setFlash('admin_error', $this->t('admin.invalid_ban_days'));
            Redirect::to('/admin/users');
        }

        $days = (int) $rawDays;
        $reason = trim((string) $this->request()->post('reason')->asString());
        $me = (int) (new AuthService())->id();
        $user = UserQuery::findById($id);

        if ($user === null) {
            Session::setFlash('admin_error', $this->t('admin.user_not_found'));
        } elseif ($id === $me) {
            Session::setFlash('admin_error', $this->t('admin.cannot_ban_self'));
        } elseif (User::role($user) === 'admin') {
            Session::setFlash('admin_error', $this->t('admin.cannot_ban_admin'));
        } else {
            $until = $days > 0 ? date('Y-m-d H:i:s', time() + $days * 86400) : null;
            User::ban($id, $reason !== '' ? $reason : null, $until, $me);
            Audit::log('user.ban', 'user', $id, ['days' => $days, 'reason' => $reason]);
            Session::setFlash('admin', $this->t('admin.user_banned'));
        }

        Redirect::to('/admin/users');
    }







    /** Снять бан. */
    public function userUnban(int $id): void
    {
        if (!$this->validCsrf('/admin/users')) {
            return;
        }

        User::unban($id, (int) (new AuthService())->id());
        Audit::log('user.unban', 'user', $id);
        Session::setFlash('admin', $this->t('admin.ban_lifted'));

        Redirect::to('/admin/users');
    }







    /** Удалить (скрыть) пользователя. */
    public function userDelete(int $id): void
    {
        if (!$this->validCsrf('/admin/users')) {
            return;
        }

        $me = (int) (new AuthService())->id();
        $user = UserQuery::findById($id);

        if ($user === null) {
            Session::setFlash('admin_error', $this->t('admin.user_not_found'));
        } elseif ($id === $me) {
            Session::setFlash('admin_error', $this->t('admin.cannot_delete_self'));
        } elseif (User::role($user) === 'admin' && UserQuery::countAdmins() <= 1) {
            Session::setFlash('admin_error', $this->t('admin.cannot_delete_last_admin'));
        } else {
            User::delete($id, $me);
            Audit::log('user.delete', 'user', $id);
            Session::setFlash('admin', $this->t('admin.user_deleted'));
        }

        Redirect::to('/admin/users');
    }
}
