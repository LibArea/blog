<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Auth\AuthService;
use App\Services\Security\Audit;
use App\Services\Security\Gate;
use App\Services\Security\RoleRegistry;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * Админка: права ролей и пользовательские роли.
 *
 * Страница со списком пользователей и формами прав остаётся в UserController;
 * сюда вынесены действия сохранения переключателей и пользовательских ролей.
 */
final class RoleController extends Controller
{
    use AdminHelpers;

    /** Сохранить переключатели прав ролей. */
    public function saveRoleCaps(): void
    {
        $roles = ['user', 'moderator', 'editor'];

        $me = (int) ($this->container->auth())->id();
        $actorCaps = RoleRegistry::userRole($me) === 'admin'
            ? Gate::known()
            : RoleRegistry::userCapabilities($me);

        // Прежние переключатели сохраняем: не-администратор не может менять
        // права, которых нет у него самого.
        $current = json_decode((string) $this->container->typedSettings()->get(Gate::OVERRIDES_KEY, ''), true);
        $overrides = is_array($current) ? $current : [];

        foreach ($roles as $role) {
            foreach (RoleRegistry::MANAGED_CAPS as $cap) {
                if (!in_array($cap, $actorCaps, true)) {
                    continue;
                }
                $overrides[$role][$cap] = trim((string) $this->request()->post(
                    'cap_' . $role . '_' . str_replace('.', '_', $cap)
                )->asString()) === '1';
            }
        }

        $this->container->typedSettings()->set(Gate::OVERRIDES_KEY, json_encode($overrides, JSON_UNESCAPED_UNICODE) ?: '{}');
        Gate::clearCache();
        Audit::log('user.role_caps', 'settings', null, $overrides);
        Session::setFlash('admin', $this->t('admin.role_caps_saved'));
        Redirect::to(route('admin.users.index') . '#role-caps');
    }

    /** Создать или обновить пользовательскую роль. */
    public function saveCustomRole(): void
    {
        $slug = trim((string) $this->request()->post('slug')->asString());
        $name = trim((string) $this->request()->post('name')->asString());
        $caps = array_values(array_filter((array) $this->request()->post('caps')->value(), 'is_string'));
        $caps = array_values(array_intersect($caps, Gate::known()));

        // Не-администратор не может объявлять права, которых нет у него самого.
        $me = (int) ($this->container->auth())->id();
        if (RoleRegistry::userRole($me) !== 'admin') {
            $caps = array_values(array_intersect($caps, RoleRegistry::userCapabilities($me)));
        }

        if (RoleRegistry::saveCustom($slug, $name, $caps)) {
            Audit::log('role.save', 'settings', null, ['slug' => $slug, 'capabilities' => $caps]);
            Session::setFlash('admin', $this->t('admin.role_saved'));
        } else {
            Session::setFlash('admin_error', $this->t('admin.role_bad'));
        }

        Redirect::to(route('admin.users.index') . '#custom-roles');
    }

    /** Удалить пользовательскую роль без назначенных пользователей. */
    public function deleteCustomRole(): void
    {
        $slug = trim((string) $this->request()->post('slug')->asString());
        if (!isset(RoleRegistry::custom()[$slug])) {
            Session::setFlash('admin_error', $this->t('admin.role_bad'));
        } elseif (RoleRegistry::usersCount($slug) > 0) {
            Session::setFlash('admin_error', $this->t('admin.role_in_use'));
        } elseif (RoleRegistry::deleteCustom($slug)) {
            Audit::log('role.delete', 'settings', null, ['slug' => $slug]);
            Session::setFlash('admin', $this->t('admin.role_deleted'));
        }

        Redirect::to(route('admin.users.index') . '#custom-roles');
    }
}
