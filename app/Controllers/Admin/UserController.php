<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Admin\Concerns\AdminHelpers;
use App\Models\Taxonomy;
use App\Models\User;
use App\Services\Auth\AuthService;
use App\Services\Http\BinaryResponse;
use App\Services\Pagination\Paginator;
use App\Services\Profile\DonationUrl;
use App\Services\Profile\ProfileFields;
use App\Services\Security\Audit;
use App\Services\Settings\BlogMode;
use App\Services\Security\Csrf;
use App\Services\Security\Gate;
use App\Services\Security\RoleRegistry;
use App\Services\Security\SectionModerators;
use Hleb\Base\Controller;
use Hleb\Http404NotFoundException;

/**
 * Админка: пользователи — список, редактирование, роли, блокировки, удаление.
 *
 * Действия с правами ролей и полями профиля вынесены в RoleController и
 * ProfileFieldController.
 */
final class UserController extends Controller
{
    use AdminHelpers;

    /** Пользователи: список, роли, баны. */
    public function users(): string
    {
        $limit = 30;
        $requestedPage = (int) $this->request()->get('page')?->asPositiveInt();
        $page = $requestedPage > 0 ? $requestedPage : 1;
        $offset = ($page - 1) * $limit;
        $search = trim((string) $this->request()->get('q')?->asString());

        [$users, $total] = $this->container->userQuery()->forAdminPage($search, $limit, $offset);

        $roleCaps = [];
        foreach (['user', 'moderator', 'editor'] as $role) {
            $roleCaps[$role] = Gate::roleCapabilities($role);
        }

        $customRoles = RoleRegistry::custom();
        $customRoleUsers = [];
        foreach (array_keys($customRoles) as $slug) {
            $customRoleUsers[$slug] = $this->container->roleRegistry()->usersCount($slug);
        }
        $capLabels = [];
        foreach (Gate::known() as $cap) {
            $key = 'admin.cap_' . str_replace('.', '_', $cap);
            $label = $this->t($key);
            $capLabels[$cap] = $label === $key ? $cap : $label;
        }

        $me = (int) ($this->container->auth())->id();

        return $this->adminRender('admin/users/index', [
            'title' => $this->t('admin.users_title'),
            'active' => 'users',
            'users' => $users,
            'query' => $search,
            'total' => $total,
            'page' => $page,
            'last_page' => Paginator::lastPageFor($total, $limit),
            'me' => $me,
            'roleCaps' => $roleCaps,
            'managedCaps' => RoleRegistry::MANAGED_CAPS,
            'roleOptions' => $this->container->roleRegistry()->assignableRoles($me),
            'customRoles' => $customRoles,
            'customRoleUsers' => $customRoleUsers,
            'knownCaps' => Gate::known(),
            'capLabels' => $capLabels,
            'csrf' => Csrf::token(),
        ]);
    }

    /** Подсказки пользователей для поля «Соавторы» (JSON). */
    public function coauthorsSuggest(): string
    {
        $query = trim((string) $this->request()->get('q')?->asString());

        $items = [];
        foreach ($this->container->userQuery()->suggestCoauthors($query, 20) as $row) {
            $items[] = [
                'id' => $row['id'],
                'username' => $row['username'],
                'role' => RoleRegistry::label($row['role']),
            ];
        }

        BinaryResponse::send(
            $this->json(['items' => $items]),
            'application/json; charset=utf-8',
            ['Cache-Control' => 'no-store']
        );
    }

    /** Форма редактирования пользователя: имя, email, роль, «О себе». */
    public function userEdit(int $id): string
    {
        $user = $this->container->userQuery()->findById($id);
        if ($user === null) {
            throw new Http404NotFoundException($this->t('error.404.title'));
        }

        return $this->adminRender('admin/users/edit', [
            'title' => $this->t('admin.user_edit_title'),
            'active' => 'users',
            'user' => $user,
            'roleOptions' => $this->container->roleRegistry()->assignableRoles((int) ($this->container->auth())->id()),
            'about' => $this->container->user()->about($user),
            'is_collective' => BlogMode::isCollective(),
            'donate_url' => $this->container->user()->donateUrl($user),
            'profile_fields' => $this->container->profileFields()->formFields($id),
            'categories' => $this->container->taxonomy()->allForAdmin(Taxonomy::CATEGORY),
            'userCategories' => $this->container->sectionModerators()->categoriesOf($id),
            'csrf' => Csrf::token(),
        ]);
    }

    /** Сохранить изменения пользователя из админки. */
    public function userUpdate(int $id): void
    {
        $user = $this->container->userQuery()->findById($id);
        if ($user === null) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.user_not_found'));
            $this->container->appRedirect()->to(route('admin.users.index'));

            return;
        }

        $username = mb_substr(trim((string) $this->request()->post('username')->asString()), 0, 100);
        $email = mb_strtolower(trim((string) $this->request()->post('email')->asString()));
        $role = trim((string) $this->request()->post('role')->asString());
        $about = mb_substr(trim((string) $this->request()->post('about')->asString()), 0, 1000);

        $back = route('admin.users.edit', ['id' => $id]);

        $profileInput = (array) $this->request()->post('profile')->value();
        $profileErrors = ProfileFields::validate($profileInput);
        if ($profileErrors !== []) {
            $this->container->appSession()->setFlash('admin_error', implode(' ', array_map(fn (string $key): string => $this->t($key), $profileErrors)));
            $this->container->appRedirect()->to($back);

            return;
        }

        $isCollective = BlogMode::isCollective();
        $donateUrl = null;
        if ($isCollective) {
            $parsedDonateUrl = DonationUrl::validate((string) $this->request()->post('donate_url')->value());
            if (!$parsedDonateUrl['valid']) {
                $errorKey = ($parsedDonateUrl['error'] ?? '') === DonationUrl::ERROR_DOMAIN
                    ? 'auth.donate_url_domain_forbidden'
                    : 'auth.donate_url_invalid';
                $this->container->appSession()->setFlash('admin_error', $this->t($errorKey));
                $this->container->appRedirect()->to($back);

                return;
            }
            $donateUrl = $parsedDonateUrl['value'];
        }

        if (mb_strlen($username) < 2) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.invalid_username'));
            $this->container->appRedirect()->to($back);

            return;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.invalid_email'));
            $this->container->appRedirect()->to($back);

            return;
        }
        if ($this->container->userQuery()->emailExists($email, $id)) {
            $this->container->appSession()->setFlash('admin_error', $this->t('auth.email_exists'));
            $this->container->appRedirect()->to($back);

            return;
        }
        $otherWithUsername = $this->container->userQuery()->findByUsername($username);
        if ($otherWithUsername !== null && (int) $otherWithUsername['id'] !== $id) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.username_taken'));
            $this->container->appRedirect()->to($back);

            return;
        }
        if (!RoleRegistry::exists($role)) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.unknown_role'));
            $this->container->appRedirect()->to($back);

            return;
        }

        $me = (int) ($this->container->auth())->id();
        $currentRole = $this->container->user()->role($user);

        if (!$this->container->roleRegistry()->canUserAssignRole($me, $currentRole, $role)) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.user_role_forbidden'));
            $this->container->appRedirect()->to($back);

            return;
        }

        if ($this->container->user()->role($user) === 'admin' && $role !== 'admin' && $this->container->userQuery()->countAdmins() <= 1) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.cannot_demote_last_admin'));
            $this->container->appRedirect()->to($back);

            return;
        }
        if ($id === $me && $role !== $currentRole) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.user_role_self'));
            $this->container->appRedirect()->to($back);

            return;
        }

        $this->container->user()->updateProfile($id, $username, $email);
        if ($role !== $currentRole) {
            $this->container->user()->setRole($id, $role);
        }
        $this->container->user()->setAbout($id, $about);
        if ($isCollective) {
            $this->container->user()->setDonateUrl($id, $donateUrl);
        }
        $this->container->profileFields()->save($id, $profileInput);

        // Разделы (категории), которые пользователь модерирует.
        $rawSections = $this->request()->post('section_categories')->value();
        $selectedSections = is_array($rawSections) ? array_map('intval', $rawSections) : [];
        $knownSections = array_map(static fn (array $category): int => (int) $category['id'], $this->container->taxonomy()->allForAdmin(Taxonomy::CATEGORY));
        $selectedSections = array_values(array_intersect($selectedSections, $knownSections));
        $this->container->sectionModerators()->setForUser($id, $selectedSections);
        Gate::clearCache();

        $this->container->auditService()->log('user.update', 'user', $id, [
            'email_changed' => strcasecmp($email, (string) ($user['email'] ?? '')) !== 0,
            'section_moderators' => $selectedSections,
        ]);
        $this->container->appSession()->setFlash('admin', $this->t('admin.user_updated'));
        $this->container->appRedirect()->to(route('admin.users.index'));
    }

    /** Сменить роль пользователя. */
    public function userRole(int $id): void
    {
        $role = trim((string) $this->request()->post('role')->asString());
        $me = (int) ($this->container->auth())->id();
        $user = $this->container->userQuery()->findById($id);

        if ($user === null) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.user_not_found'));
        } elseif ($id === $me) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.user_role_self'));
        } elseif (!in_array($role, User::ROLES, true)) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.unknown_role'));
        } elseif (!$this->container->roleRegistry()->canUserAssignRole($me, $this->container->user()->role($user), $role)) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.user_role_forbidden'));
        } elseif ($this->container->user()->role($user) === 'admin' && $role !== 'admin' && $this->container->userQuery()->countAdmins() <= 1) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.cannot_demote_last_admin'));
        } elseif ($this->container->user()->setRole($id, $role)) {
            $this->container->auditService()->log('user.role', 'user', $id, ['role' => $role]);
            $this->container->appSession()->setFlash('admin', $this->t('admin.role_updated'));
        }

        $this->container->appRedirect()->to(route('admin.users.index'));
    }

    /** Забанить пользователя (срок в днях, 0 — бессрочно). */
    public function userBan(int $id): void
    {
        $rawDays = trim((string) $this->request()->post('days')->asString());
        if ($rawDays !== '' && (!ctype_digit($rawDays) || (int) $rawDays > 3650)) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.invalid_ban_days'));
            $this->container->appRedirect()->to(route('admin.users.index'));
        }

        $days = (int) $rawDays;
        $reason = trim((string) $this->request()->post('reason')->asString());
        $me = (int) ($this->container->auth())->id();
        $user = $this->container->userQuery()->findById($id);

        if ($user === null) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.user_not_found'));
        } elseif ($id === $me) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.cannot_ban_self'));
        } elseif ($this->container->user()->role($user) === 'admin') {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.cannot_ban_admin'));
        } else {
            $until = $days > 0 ? date('Y-m-d H:i:s', time() + $days * 86400) : null;
            $this->container->user()->ban($id, $reason !== '' ? $reason : null, $until, $me);
            $this->container->auditService()->log('user.ban', 'user', $id, ['days' => $days, 'reason' => $reason]);
            $this->container->appSession()->setFlash('admin', $this->t('admin.user_banned'));
        }

        $this->container->appRedirect()->to(route('admin.users.index'));
    }

    /** Снять бан. */
    public function userUnban(int $id): void
    {
        $this->container->user()->unban($id, (int) ($this->container->auth())->id());
        $this->container->auditService()->log('user.unban', 'user', $id);
        $this->container->appSession()->setFlash('admin', $this->t('admin.ban_lifted'));

        $this->container->appRedirect()->to(route('admin.users.index'));
    }

    /** Удалить (скрыть) пользователя. */
    public function userDelete(int $id): void
    {
        $me = (int) ($this->container->auth())->id();
        $user = $this->container->userQuery()->findById($id);

        if ($user === null) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.user_not_found'));
        } elseif ($id === $me) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.cannot_delete_self'));
        } elseif ($this->container->user()->role($user) === 'admin' && $this->container->userQuery()->countAdmins() <= 1) {
            $this->container->appSession()->setFlash('admin_error', $this->t('admin.cannot_delete_last_admin'));
        } else {
            $this->container->user()->delete($id, $me);
            $this->container->auditService()->log('user.delete', 'user', $id);
            $this->container->appSession()->setFlash('admin', $this->t('admin.user_deleted'));
        }

        $this->container->appRedirect()->to(route('admin.users.index'));
    }
}
