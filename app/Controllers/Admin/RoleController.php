<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Services\Auth\AuthService;
use App\Services\Security\Audit;
use App\Services\Security\Gate;
use App\Services\Security\RoleRegistry;
use Hleb\Base\Controller;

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
        $actorCaps = $this->container->roleRegistry()->userRole($me) === 'admin'
            ? Gate::known()
            : $this->container->roleRegistry()->userCapabilities($me);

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
        $this->container->auditService()->log('user.role_caps', 'settings', null, $overrides);
        $this->container->appSession()->setFlash('admin', $this->t('admin.role_caps_saved'));
        $this->container->appRedirect()->to(route('admin.users.index') . '#role-caps');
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
        if ($this->container->roleRegistry()->userRole($me) !== 'admin') {
            $caps = array_values(array_intersect($caps, $this->container->roleRegistry()->userCapabilities($me)));
        }

        if (RoleRegistry::saveCustom($slug, $name, $caps)) {
            $this->container->auditService()->log('role.save', 'settings', null, ['slug' => $slug, 'capabilities' => $caps]);
            $this->container->appSession()->setFlash('admin', $this->t('admin.role_saved'));
        } else {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.role_bad'));
        }

        $this->container->appRedirect()->to(route('admin.users.index') . '#custom-roles');
    }

    /** Удалить пользовательскую роль без назначенных пользователей. */
    public function deleteCustomRole(): void
    {
        $slug = trim((string) $this->request()->post('slug')->asString());
        if (!isset(RoleRegistry::custom()[$slug])) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.role_bad'));
        } elseif ($this->container->roleRegistry()->usersCount($slug) > 0) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.role_in_use'));
        } elseif (RoleRegistry::deleteCustom($slug)) {
            $this->container->auditService()->log('role.delete', 'settings', null, ['slug' => $slug]);
            $this->container->appSession()->setFlash('admin', $this->t('admin.role_deleted'));
        }

        $this->container->appRedirect()->to(route('admin.users.index') . '#custom-roles');
    }
}
