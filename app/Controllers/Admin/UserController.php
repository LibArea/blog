<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Settings;
use App\Models\User;
use App\Models\UserQuery;
use App\Services\Auth\AuthService;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use App\Services\Security\RoleRegistry;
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

        $roleCaps = [];
        foreach (['user', 'moderator', 'editor'] as $role) {
            $roleCaps[$role] = Gate::roleCapabilities($role);
        }

        $customRoles = RoleRegistry::custom();
        $customRoleUsers = [];
        foreach (array_keys($customRoles) as $slug) {
            $customRoleUsers[$slug] = RoleRegistry::usersCount($slug);
        }
        $capLabels = [];
        foreach (Gate::known() as $cap) {
            $key = 'admin.cap_' . str_replace('.', '_', $cap);
            $label = $this->t($key);
            $capLabels[$cap] = $label === $key ? $cap : $label;
        }

        return $this->adminRender('admin/users/index', [
            'title' => $this->t('admin.users_title'),
            'active' => 'users',
            'users' => $users,
            'query' => $search,
            'total' => $total,
            'page' => $page,
            'last_page' => Paginator::lastPageFor($total, $limit),
            'me' => (int) (new AuthService())->id(),
            'roleCaps' => $roleCaps,
            'managedCaps' => self::MANAGED_CAPS,
            'roleOptions' => RoleRegistry::all(),
            'customRoles' => $customRoles,
            'customRoleUsers' => $customRoleUsers,
            'knownCaps' => Gate::known(),
            'capLabels' => $capLabels,
            'csrf' => Csrf::token(),
        ]);
    }







    /** Права ролей, которыми можно управлять из админки. */
    private const MANAGED_CAPS = ['content.create', 'content.edit'];

    /** Сохранить переключатели прав ролей. */
    public function saveRoleCaps(): void
    {
        if (!$this->validCsrf('/admin/users')) {
            return;
        }

        $roles = ['user', 'moderator', 'editor'];
        $overrides = [];

        foreach ($roles as $role) {
            foreach (self::MANAGED_CAPS as $cap) {
                $overrides[$role][$cap] = trim((string) $this->request()->post('cap_' . $role . '_' . str_replace('.', '_', $cap))->asString()) === '1';
            }
        }

        Settings::set(Gate::OVERRIDES_KEY, json_encode($overrides, JSON_UNESCAPED_UNICODE) ?: '{}');
        Gate::clearCache();
        Audit::log('user.role_caps', 'settings', null, $overrides);
        Session::setFlash('admin', $this->t('admin.role_caps_saved'));
        Redirect::to('/admin/users#role-caps');
    }

    /** Создать или обновить пользовательскую роль. */
    public function saveCustomRole(): void
    {
        if (!$this->validCsrf('/admin/users#custom-roles')) {
            return;
        }

        $slug = trim((string) $this->request()->post('slug')->asString());
        $name = trim((string) $this->request()->post('name')->asString());
        $caps = array_values(array_filter((array) ($_POST['caps'] ?? []), 'is_string'));
        $caps = array_values(array_intersect($caps, Gate::known()));

        if (RoleRegistry::saveCustom($slug, $name, $caps)) {
            Audit::log('role.save', 'settings', null, ['slug' => $slug, 'capabilities' => $caps]);
            Session::setFlash('admin', $this->t('admin.role_saved'));
        } else {
            Session::setFlash('admin_error', $this->t('admin.role_bad'));
        }

        Redirect::to('/admin/users#custom-roles');
    }

    /** Удалить пользовательскую роль без назначенных пользователей. */
    public function deleteCustomRole(): void
    {
        if (!$this->validCsrf('/admin/users#custom-roles')) {
            return;
        }

        $slug = trim((string) $this->request()->post('slug')->asString());
        if (!isset(RoleRegistry::custom()[$slug])) {
            Session::setFlash('admin_error', $this->t('admin.role_bad'));
        } elseif (RoleRegistry::usersCount($slug) > 0) {
            Session::setFlash('admin_error', $this->t('admin.role_in_use'));
        } elseif (RoleRegistry::deleteCustom($slug)) {
            Audit::log('role.delete', 'settings', null, ['slug' => $slug]);
            Session::setFlash('admin', $this->t('admin.role_deleted'));
        }

        Redirect::to('/admin/users#custom-roles');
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
