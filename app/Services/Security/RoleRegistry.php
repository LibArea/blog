<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\User;
use App\Models\UserQuery;
use App\Services\I18n\TranslatorService;

/**
 * Роли пользователей: встроенные и добавленные из админки.
 *
 * Встроенные роли и их базовые права лежат в config/capabilities.php.
 * Пользовательские роли хранятся в настройке roles.custom как карта
 * «slug → name + capabilities»; их права не перекрывают встроенные роли.
 */
final class RoleRegistry
{
    public function __construct(
        private readonly UserQuery $userQuery,
        private readonly User $userModel,
    ) {
    }

    public const CUSTOM_KEY = 'roles.custom';

    /** @var list<string> */
    public const BASE = ['user', 'moderator', 'editor', 'admin'];

    /** Права ролей, которыми можно управлять переключателями из админки. */
    public const MANAGED_CAPS = ['content.create', 'content.edit', 'media.upload'];

    private const SLUG_PATTERN = '/^[a-z][a-z0-9_-]{1,31}$/';
    private const MAX_CUSTOM = 30;

    /** @return array<string, array{name:string, capabilities:list<string>}> */
    public static function custom(): array
    {
        try {
            $raw = (string) \App\Repositories\SettingsLocator::get()->get(self::CUSTOM_KEY, '');
        } catch (\Throwable) {
            return [];
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return [];
        }

        $roles = [];
        foreach ($data as $slug => $row) {
            if (!is_string($slug) || !preg_match(self::SLUG_PATTERN, $slug) || in_array($slug, self::BASE, true)) {
                continue;
            }
            if (!is_array($row)) {
                continue;
            }

            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                $name = $slug;
            }

            $caps = [];
            foreach ((array) ($row['capabilities'] ?? []) as $cap) {
                if (is_string($cap) && $cap !== '') {
                    $caps[$cap] = true;
                }
            }

            $roles[$slug] = [
                'name' => mb_substr($name, 0, 60),
                'capabilities' => array_keys($caps),
            ];
        }

        return $roles;
    }

    /** @return array<string, string> */
    public static function all(): array
    {
        $roles = self::base();
        foreach (self::custom() as $slug => $row) {
            $roles[$slug] = $row['name'];
        }

        return $roles;
    }

    /** @return array<string, string> */
    public static function base(): array
    {
        $labels = [];
        foreach (self::BASE as $slug) {
            $labels[$slug] = self::label($slug);
        }

        return $labels;
    }

    public static function exists(string $slug): bool
    {
        return in_array($slug, self::BASE, true) || isset(self::custom()[$slug]);
    }

    public static function label(string $slug): string
    {
        $custom = self::custom()[$slug]['name'] ?? null;
        if (is_string($custom) && $custom !== '') {
            return $custom;
        }

        $key = 'role.' . $slug;
        $translated = TranslatorService::instance()->t($key);

        return $translated === $key ? ucfirst($slug) : $translated;
    }

    /** @return list<string> */
    public static function capabilities(string $slug): array
    {
        return self::custom()[$slug]['capabilities'] ?? [];
    }

    /**
     * Может ли носитель роли $actorRole менять роль пользователя.
     *
     * Роль `admin` назначается и снимается только администратором: иначе
     * кастомная роль с правом `user.manage` могла бы повысить себя до admin
     * (эскалация привилегий).
     *
     * @param string|null $targetRole текущая роль изменяемого пользователя
     */
    public static function canAssignRole(string $actorRole, ?string $targetRole, string $newRole): bool
    {
        if ($actorRole === 'admin') {
            return true;
        }

        return $newRole !== 'admin' && $targetRole !== 'admin';
    }

    /** Роль пользователя по его id или пустая строка, если пользователя нет. */
    public function userRole(int $userId): string
    {
        if ($userId < 1) {
            return '';
        }

        $user = $this->userQuery->findById($userId);

        return $user !== null ? $this->userModel->role($user) : '';
    }

    /** @return list<string> права пользователя с учётом переключателей ролей */
    public function userCapabilities(int $userId): array
    {
        $role = $this->userRole($userId);
        if ($role === '') {
            return [];
        }

        return array_values(array_map('strval', Gate::roleCapabilities($role)));
    }

    /**
     * Можно ли пользователю-актору назначить роль.
     *
     * Не-администратор не может выдать роль `admin`, снять её или выдать роль
     * с правами шире собственных (иначе `user.manage` превращается в админа).
     */
    public function canUserAssignRole(int $actorId, ?string $targetRole, string $newRole): bool
    {
        $actorRole = $this->userRole($actorId);

        if (!self::canAssignRole($actorRole, $targetRole, $newRole)) {
            return false;
        }
        if ($actorRole === 'admin') {
            return true;
        }

        return array_diff(Gate::roleCapabilities($newRole), $this->userCapabilities($actorId)) === [];
    }

    /**
     * Доступные роли для форм. Роль `admin` показывается только администратору:
     * остальным она недоступна и на сервере (см. canUserAssignRole()).
     *
     * @return array<string, string>
     */
    public function assignableRoles(int $actorId): array
    {
        $roles = self::all();

        if ($this->userRole($actorId) !== 'admin') {
            foreach (array_keys($roles) as $role) {
                if (!$this->canUserAssignRole($actorId, null, (string) $role)) {
                    unset($roles[$role]);
                }
            }
        }

        return $roles;
    }

    /**
     * @param array<int, mixed> $capabilities
     */
    public static function saveCustom(string $slug, string $name, array $capabilities): bool
    {
        $slug = trim($slug);
        $name = mb_substr(trim($name), 0, 60);

        if (!preg_match(self::SLUG_PATTERN, $slug) || in_array($slug, self::BASE, true) || $name === '') {
            return false;
        }

        $roles = self::custom();
        if (!isset($roles[$slug]) && count($roles) >= self::MAX_CUSTOM) {
            return false;
        }

        $caps = [];
        foreach ($capabilities as $cap) {
            if (is_string($cap) && $cap !== '') {
                $caps[$cap] = true;
            }
        }

        $roles[$slug] = [
            'name' => $name,
            'capabilities' => array_keys($caps),
        ];

        \App\Repositories\SettingsLocator::get()->set(self::CUSTOM_KEY, json_encode($roles, JSON_UNESCAPED_UNICODE) ?: '{}');
        self::clearCache();

        return true;
    }

    public static function deleteCustom(string $slug): bool
    {
        if (in_array($slug, self::BASE, true)) {
            return false;
        }

        $roles = self::custom();
        if (!isset($roles[$slug])) {
            return false;
        }

        unset($roles[$slug]);
        \App\Repositories\SettingsLocator::get()->set(self::CUSTOM_KEY, json_encode($roles, JSON_UNESCAPED_UNICODE) ?: '{}');
        self::clearCache();

        return true;
    }

    public function usersCount(string $slug): int
    {
        if (!self::exists($slug)) {
            return 0;
        }

        return $this->userQuery->countByRole($slug);
    }

    /** Сбросить кэш после изменения списка ролей. */
    public static function clearCache(): void
    {
        Gate::clearCache();
    }
}
