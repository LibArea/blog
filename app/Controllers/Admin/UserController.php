<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Settings;
use App\Models\Taxonomy;
use App\Models\User;
use App\Models\UserQuery;
use App\Services\Auth\AuthService;
use App\Services\Security\Audit;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use App\Services\Security\RoleRegistry;
use App\Services\Security\SectionModerators;
use App\Services\Pagination\Paginator;
use App\Services\Profile\ProfileFields;
use Hleb\Http404NotFoundException;
use Hleb\Base\Controller;
use Hleb\Static\Redirect;
use Hleb\Static\Session;

/**
 * РђРґРјРёРЅРєР°: РїРѕР»СЊР·РѕРІР°С‚РµР»Рё вЂ” СЂРѕР»Рё, Р±Р»РѕРєРёСЂРѕРІРєРё, СѓРґР°Р»РµРЅРёРµ.
 */
final class UserController extends Controller
{
    use AdminHelpers;

    /**
     * РџРѕР»СЊР·РѕРІР°С‚РµР»Рё: СЃРїРёСЃРѕРє, СЂРѕР»Рё, Р±Р°РЅС‹.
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
            'roleOptions' => $this->roleOptionsFor((int) (new AuthService())->id()),
            'customRoles' => $customRoles,
            'customRoleUsers' => $customRoleUsers,
            'knownCaps' => Gate::known(),
            'capLabels' => $capLabels,
            'csrf' => Csrf::token(),
        ]);
    }

    /** Дополнительные поля профиля: список и форма добавления. */
    public function profileFields(): string
    {
        return $this->adminRender('admin/users/profile-fields', [
            'title' => $this->t('admin.profile_fields_title'),
            'active' => 'users',
            'fields' => array_values(ProfileFields::schema()),
            'builtin' => ProfileFields::builtinFields(),
            'types' => ProfileFields::TYPES,
            'csrf' => Csrf::token(),
        ]);
    }

    /** Добавить поле профиля или обновить существующее (POST). */
    public function profileFieldSave(): void
    {
        if (!$this->validCsrf('/admin/users/profile-fields')) {
            return;
        }

        $error = ProfileFields::upsert([
            'key' => (string) $this->request()->post('key')->asString(),
            'label' => (string) $this->request()->post('label')->asString(),
            'type' => (string) $this->request()->post('type')->asString(),
            'options' => preg_split('/[\r\n,]+/u', (string) $this->request()->post('options')->asString()) ?: [],
            'required' => $this->request()->post('required')->asString() === '1',
            'public' => $this->request()->post('public')->asString() === '1',
        ]);

        Session::setFlash(
            $error === '' ? 'admin' : 'admin_error',
            $this->t($error === '' ? 'admin.profile_field_saved' : $error)
        );

        Redirect::to('/admin/users/profile-fields');
    }

    /** Удалить поле профиля и его значения (POST). */
    public function profileFieldDelete(): void
    {
        if (!$this->validCsrf('/admin/users/profile-fields')) {
            return;
        }

        ProfileFields::remove(trim((string) $this->request()->post('key')->asString()));
        Session::setFlash('admin', $this->t('admin.profile_field_deleted'));

        Redirect::to('/admin/users/profile-fields');
    }







    /** РџСЂР°РІР° СЂРѕР»РµР№, РєРѕС‚РѕСЂС‹РјРё РјРѕР¶РЅРѕ СѓРїСЂР°РІР»СЏС‚СЊ РёР· Р°РґРјРёРЅРєРё. */
    private const MANAGED_CAPS = ['content.create', 'content.edit'];

    /** РЎРѕС…СЂР°РЅРёС‚СЊ РїРµСЂРµРєР»СЋС‡Р°С‚РµР»Рё РїСЂР°РІ СЂРѕР»РµР№. */
    public function saveRoleCaps(): void
    {
        if (!$this->validCsrf('/admin/users')) {
            return;
        }

        $roles = ['user', 'moderator', 'editor'];

        $me = (int) (new AuthService())->id();
        $actorCaps = $this->actorRole($me) === 'admin' ? Gate::known() : $this->actorCapabilities($me);

        // Прежние переключатели сохраняем: не-администратор не может менять
        // права, которых нет у него самого.
        $current = json_decode((string) Settings::get(Gate::OVERRIDES_KEY, ''), true);
        $overrides = is_array($current) ? $current : [];

        foreach ($roles as $role) {
            foreach (self::MANAGED_CAPS as $cap) {
                if (!in_array($cap, $actorCaps, true)) {
                    continue;
                }
                $overrides[$role][$cap] = trim((string) $this->request()->post('cap_' . $role . '_' . str_replace('.', '_', $cap))->asString()) === '1';
            }
        }

        Settings::set(Gate::OVERRIDES_KEY, json_encode($overrides, JSON_UNESCAPED_UNICODE) ?: '{}');
        Gate::clearCache();
        Audit::log('user.role_caps', 'settings', null, $overrides);
        Session::setFlash('admin', $this->t('admin.role_caps_saved'));
        Redirect::to('/admin/users#role-caps');
    }

    /** РЎРѕР·РґР°С‚СЊ РёР»Рё РѕР±РЅРѕРІРёС‚СЊ РїРѕР»СЊР·РѕРІР°С‚РµР»СЊСЃРєСѓСЋ СЂРѕР»СЊ. */
    public function saveCustomRole(): void
    {
        if (!$this->validCsrf('/admin/users#custom-roles')) {
            return;
        }

        $slug = trim((string) $this->request()->post('slug')->asString());
        $name = trim((string) $this->request()->post('name')->asString());
        $caps = array_values(array_filter((array) ($_POST['caps'] ?? []), 'is_string'));
        $caps = array_values(array_intersect($caps, Gate::known()));

        // Не-администратор не может объявлять права, которых нет у него самого.
        $me = (int) (new AuthService())->id();
        if ($this->actorRole($me) !== 'admin') {
            $caps = array_values(array_intersect($caps, $this->actorCapabilities($me)));
        }

        if (RoleRegistry::saveCustom($slug, $name, $caps)) {
            Audit::log('role.save', 'settings', null, ['slug' => $slug, 'capabilities' => $caps]);
            Session::setFlash('admin', $this->t('admin.role_saved'));
        } else {
            Session::setFlash('admin_error', $this->t('admin.role_bad'));
        }

        Redirect::to('/admin/users#custom-roles');
    }

    /** РЈРґР°Р»РёС‚СЊ РїРѕР»СЊР·РѕРІР°С‚РµР»СЊСЃРєСѓСЋ СЂРѕР»СЊ Р±РµР· РЅР°Р·РЅР°С‡РµРЅРЅС‹С… РїРѕР»СЊР·РѕРІР°С‚РµР»РµР№. */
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
    /** Р¤РѕСЂРјР° СЂРµРґР°РєС‚РёСЂРѕРІР°РЅРёСЏ РїРѕР»СЊР·РѕРІР°С‚РµР»СЏ: РёРјСЏ, email, СЂРѕР»СЊ, В«Рћ СЃРµР±РµВ». */
    public function userEdit(int $id): string
    {
        $user = UserQuery::findById($id);
        if ($user === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $this->adminRender('admin/users/edit', [
            'title' => $this->t('admin.user_edit_title'),
            'active' => 'users',
            'user' => $user,
            'roleOptions' => $this->roleOptionsFor((int) (new AuthService())->id()),
            'about' => User::about($user),
            'profile_fields' => ProfileFields::formFields($id),
            'categories' => Taxonomy::all(Taxonomy::CATEGORY),
            'userCategories' => SectionModerators::categoriesOf($id),
            'csrf' => Csrf::token(),
        ]);
    }

    /** РЎРѕС…СЂР°РЅРёС‚СЊ РёР·РјРµРЅРµРЅРёСЏ РїРѕР»СЊР·РѕРІР°С‚РµР»СЏ РёР· Р°РґРјРёРЅРєРё. */
    public function userUpdate(int $id): void
    {
        if (!$this->validCsrf('/admin/users/'.$id.'/edit')) {
            return;
        }

        $user = UserQuery::findById($id);
        if ($user === null) {
            Session::setFlash('admin_error', $this->t('admin.user_not_found'));
            Redirect::to('/admin/users');
            return;
        }

        $username = mb_substr(trim((string) $this->request()->post('username')->asString()), 0, 100);
        $email = mb_strtolower(trim((string) $this->request()->post('email')->asString()));
        $role = trim((string) $this->request()->post('role')->asString());
        $about = mb_substr(trim((string) $this->request()->post('about')->asString()), 0, 1000);

        $back = '/admin/users/'.$id.'/edit';

        $profileInput = (array) ($_POST['profile'] ?? []);
        $profileErrors = ProfileFields::validate($profileInput);
        if ($profileErrors !== []) {
            Session::setFlash('admin_error', implode(' ', array_map(fn (string $key): string => $this->t($key), $profileErrors)));
            Redirect::to($back);
            return;
        }

        if (mb_strlen($username) < 2) {
            Session::setFlash('admin_error', $this->t('admin.invalid_username'));
            Redirect::to($back);
            return;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Session::setFlash('admin_error', $this->t('admin.invalid_email'));
            Redirect::to($back);
            return;
        }
        if (UserQuery::emailExists($email, $id)) {
            Session::setFlash('admin_error', $this->t('auth.email_exists'));
            Redirect::to($back);
            return;
        }
        $otherWithUsername = UserQuery::findByUsername($username);
        if ($otherWithUsername !== null && (int) $otherWithUsername['id'] !== $id) {
            Session::setFlash('admin_error', $this->t('admin.username_taken'));
            Redirect::to($back);
            return;
        }
        if (!RoleRegistry::exists($role)) {
            Session::setFlash('admin_error', $this->t('admin.unknown_role'));
            Redirect::to($back);
            return;
        }

        $me = (int) (new AuthService())->id();
        $currentRole = User::role($user);

        if (!$this->canAssignRole($me, $currentRole, $role)) {
            Session::setFlash('admin_error', $this->t('admin.user_role_forbidden'));
            Redirect::to($back);
            return;
        }

        if (User::role($user) === 'admin' && $role !== 'admin' && UserQuery::countAdmins() <= 1) {
            Session::setFlash('admin_error', $this->t('admin.cannot_demote_last_admin'));
            Redirect::to($back);
            return;
        }
        if ($id === $me && $role !== $currentRole) {
            Session::setFlash('admin_error', $this->t('admin.user_role_self'));
            Redirect::to($back);
            return;
        }

        User::updateProfile($id, $username, $email);
        if ($role !== $currentRole) {
            User::setRole($id, $role);
        }
        User::setAbout($id, $about);
        ProfileFields::save($id, $profileInput);

        // Разделы (категории), которые пользователь модерирует.
        $rawSections = $_POST['section_categories'] ?? [];
        $selectedSections = is_array($rawSections) ? array_map('intval', $rawSections) : [];
        $knownSections = array_map(static fn (array $category): int => (int) $category['id'], Taxonomy::all(Taxonomy::CATEGORY));
        $selectedSections = array_values(array_intersect($selectedSections, $knownSections));
        SectionModerators::setForUser($id, $selectedSections);
        Gate::clearCache();

        Audit::log('user.update', 'user', $id, [
            'email_changed' => strcasecmp($email, (string) ($user['email'] ?? '')) !== 0,
            'section_moderators' => $selectedSections,
        ]);
        Session::setFlash('admin', $this->t('admin.user_updated'));
        Redirect::to('/admin/users');
    }
    /** РЎРјРµРЅРёС‚СЊ СЂРѕР»СЊ РїРѕР»СЊР·РѕРІР°С‚РµР»СЏ. */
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
        } elseif (!$this->canAssignRole($me, User::role($user), $role)) {
            Session::setFlash('admin_error', $this->t('admin.user_role_forbidden'));
        } elseif (User::role($user) === 'admin' && $role !== 'admin' && UserQuery::countAdmins() <= 1) {
            Session::setFlash('admin_error', $this->t('admin.cannot_demote_last_admin'));
        } elseif (User::setRole($id, $role)) {
            Audit::log('user.role', 'user', $id, ['role' => $role]);
            Session::setFlash('admin', $this->t('admin.role_updated'));
        }

        Redirect::to('/admin/users');
    }







    /** Р—Р°Р±Р°РЅРёС‚СЊ РїРѕР»СЊР·РѕРІР°С‚РµР»СЏ (СЃСЂРѕРє РІ РґРЅСЏС…, 0 вЂ” Р±РµСЃСЃСЂРѕС‡РЅРѕ). */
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







    /** РЎРЅСЏС‚СЊ Р±Р°РЅ. */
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







    /** РЈРґР°Р»РёС‚СЊ (СЃРєСЂС‹С‚СЊ) РїРѕР»СЊР·РѕРІР°С‚РµР»СЏ. */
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

    /** Роль текущего администратора (для проверки права менять роли). */
    private function actorRole(int $actorId): string
    {
        $actor = UserQuery::findById($actorId);

        return $actor !== null ? User::role($actor) : '';
    }

    /** @return list<string> права актора с учётом переключателей ролей */
    private function actorCapabilities(int $actorId): array
    {
        $role = $this->actorRole($actorId);

        return $role !== '' ? Gate::roleCapabilities($role) : [];
    }

    /**
     * Можно ли назначить роль.
     *
     * `admin` — только администратору; не-администратор не может выдать роль
     * с правами шире собственных (иначе user.manage превращается в админа).
     */
    private function canAssignRole(int $actorId, ?string $targetRole, string $role): bool
    {
        $actorRole = $this->actorRole($actorId);

        if (!RoleRegistry::canAssignRole($actorRole, $targetRole, $role)) {
            return false;
        }
        if ($actorRole === 'admin') {
            return true;
        }

        return array_diff(Gate::roleCapabilities($role), $this->actorCapabilities($actorId)) === [];
    }

    /**
     * Доступные роли для форм. Роль `admin` показывается только администратору:
     * остальным она недоступна и на сервере (см. RoleRegistry::canAssignRole).
     *
     * @return array<string, string>
     */
    private function roleOptionsFor(int $actorId): array
    {
        $options = RoleRegistry::all();

        if ($this->actorRole($actorId) !== 'admin') {
            foreach (array_keys($options) as $role) {
                if (!$this->canAssignRole($actorId, null, (string) $role)) {
                    unset($options[$role]);
                }
            }
        }

        return $options;
    }
}
