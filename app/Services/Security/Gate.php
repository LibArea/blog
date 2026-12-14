<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\Settings;
use App\Models\User;
use App\Models\UserQuery;

/**
 * Проверка прав доступа по ролям (capabilities).
 *
 * Связка «роль → возможности» задана в config/capabilities.php.
 * В коде проверяют через Gate::allows($userId, $cap), а не разбирают
 * роли вручную — это позволяет раздавать права гранулярнее, чем
 * двумя булевыми флагами isAdmin()/isModerator().
 *
 * Администратор наследует ВСЕ возможности автоматически, независимо
 * от того, что написано в конфиге. Роль user прав не имеет.
 */
final class Gate
{
    /** @var array<string, list<string>>|null */
    private static ?array $capabilities = null;

    /** @var array<int, array<string, bool>> кэш на запрос: userId => cap => bool */
    private static array $cache = [];

    /** Настройка с ручными переключателями прав ролей (админка). */
    public const OVERRIDES_KEY = 'roles.capability_overrides';

    /** @return array<string, list<string>> */
    private static function capabilities(): array
    {
        if (self::$capabilities !== null) {
            return self::$capabilities;
        }

        $data = require dirname(__DIR__, 3) . '/config/capabilities.php';
        $config = is_array($data) ? $data : [];

        foreach (RoleRegistry::custom() as $slug => $role) {
            $config[$slug] = $role['capabilities'];
        }

        return self::$capabilities = self::merge($config, self::overrides());
    }

    /** @return array<string, array<string, bool>> */
    private static function overrides(): array
    {
        try {
            $raw = Settings::get(self::OVERRIDES_KEY, '');
        } catch (\Throwable) {
            return [];
        }

        $data = json_decode((string) $raw, true);

        return is_array($data) ? $data : [];
    }

    /**
     * Слить конфиг ролей с ручными переключателями.
     *
     * true — выдать право роли, false — снять. Администратор не трогается:
     * у него доступно всё независимо от карты.
     *
     * @param array<string, list<string>> $config
     * @param array<string, array<string, bool>> $overrides
     * @return array<string, list<string>>
     */
    public static function merge(array $config, array $overrides): array
    {
        foreach ($overrides as $role => $map) {
            if (!is_string($role) || $role === 'admin' || !is_array($map)) {
                continue;
            }

            $caps = array_values(array_filter((array) ($config[$role] ?? []), 'is_string'));

            foreach ($map as $cap => $enabled) {
                if (!is_string($cap) || $cap === '') {
                    continue;
                }

                $caps = array_values(array_diff($caps, [$cap]));
                if ($enabled === true) {
                    $caps[] = $cap;
                }
            }

            $config[$role] = array_values(array_unique($caps));
        }

        return $config;
    }

    /**
     * Действующие права роли (конфиг + переключатели).
     *
     * @return list<string>
     */
    public static function roleCapabilities(string $role): array
    {
        if ($role === 'admin') {
            return self::known();
        }

        return array_values((array) (self::capabilities()[$role] ?? []));
    }

    /** Сбросить кэш после смены прав в админке. */
    public static function clearCache(): void
    {
        self::$capabilities = null;
        self::$cache = [];
    }

    /**
     * Все известные возможности из конфига.
     *
     * Нужны проверкам манифестов плагинов: объявленное право должно существовать,
     * иначе опечатка превратит плагин в «доступен всем».
     *
     * @return array<int, string>
     */
    public static function known(): array
    {
        $all = [];
        foreach (self::capabilities() as $list) {
            foreach ((array) $list as $cap) {
                $all[(string) $cap] = true;
            }
        }

        return array_keys($all);
    }

    /**
     * Есть ли у пользователя данная возможность.
     *
     * @param array<string, mixed>|null $user готовый массив пользователя,
     *        если он уже известен (иначе грузится из базы по $userId)
     */
    public static function allows(int $userId, string $cap, ?array $user = null): bool
    {
        if (isset(self::$cache[$userId][$cap])) {
            return self::$cache[$userId][$cap];
        }

        $granted = self::compute($userId, $cap, $user);
        self::$cache[$userId][$cap] = $granted;

        return $granted;
    }

    /** Есть ли возможность у текущего авторизованного пользователя. */
    public static function allowsCurrent(string $cap): bool
    {
        $id = (new \App\Services\Auth\AuthService())->id();

        return $id !== null && self::allows($id, $cap);
    }

    /**
     * @param array<string, mixed>|null $user
     */
    private static function compute(int $userId, string $cap, ?array $user): bool
    {
        // Роль не передана — берём из базы.
        if ($user === null) {
            $row = UserQuery::findById($userId);
            if ($row === null) {
                return false;
            }
            $user = $row;
        }

        // Неактивный аккаунт прав не имеет, даже если массив пользователя
        // передали готовым: иначе заблокированный редактор сохранял бы доступ
        // в обход проверки активности.
        if (!User::isActive($user)) {
            return false;
        }

        $role = User::role($user);

        // Администратору доступно всё.
        if ($role === 'admin') {
            return true;
        }

        $caps = self::capabilities()[$role] ?? [];

        return in_array($cap, $caps, true);
    }
}
