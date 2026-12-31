<?php

declare(strict_types=1);

namespace App\Services\Security;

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
    public function __construct(
        private readonly UserQuery $userQuery,
        private readonly User $userModel,
        private readonly SectionModerators $sectionModerators,
    ) {
    }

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
            $raw = \App\Repositories\SettingsLocator::get()->get(self::OVERRIDES_KEY, '');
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
     * Все известные возможности: из конфига + права, объявленные плагинами.
     *
     * Плагины вводят собственные права секцией `capabilities` в plugin.json;
     * их собирает CapabilityRegistry. Нужны проверкам манифестов плагинов и
     * админке ролей: объявленное право должно существовать, иначе опечатка
     * превратит плагин в «доступен всем».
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

        return \App\Services\Plugins\CapabilityRegistry::mergeWithCore(array_keys($all));
    }

    /**
     * Есть ли у пользователя данная возможность.
     *
     * @param array<string, mixed>|null $user готовый массив пользователя,
     *        если он уже известен (иначе грузится из базы по $userId)
     * @param array<string, mixed>|null $context необязательный контекст доступа.
     *        Поддерживает ключи `type` — символьное имя типа записи, и `category`
     *        — id раздела (категории). Если передан `type`, проверяется право
     *        этого типа; если `category` — учитывается также назначение
     *        пользователя модератором этого раздела (SectionModerators).
     *        Без контекста поведение совпадает с прежним (обратная совместимость).
     */
    public function allows(int $userId, string $cap, ?array $user = null, ?array $context = null): bool
    {
        $cacheKey = $cap;
        if (is_array($context)) {
            if (isset($context['type']) && is_string($context['type']) && $context['type'] !== '') {
                $cacheKey = $cacheKey . '@' . $context['type'];
            }
            $categoryId = self::contextCategory($context);
            if ($categoryId !== null) {
                $cacheKey = $cacheKey . '#' . $categoryId;
            }
        }

        if (isset(self::$cache[$userId][$cacheKey])) {
            return self::$cache[$userId][$cacheKey];
        }

        $granted = $this->compute($userId, $cap, $user, $context);
        self::$cache[$userId][$cacheKey] = $granted;

        return $granted;
    }

    /**
     * Есть ли возможность у текущего авторизованного пользователя.
     *
     * @param array<string, mixed>|null $context контекст доступа (см. allows())
     */
    public function allowsCurrent(string $cap, ?array $context = null): bool
    {
        $id = \App\Services\Auth\AuthService::currentId();

        return $id !== null && $this->allows($id, $cap, null, $context);
    }

    /**
     * Положительный id категории из контекста или null.
     *
     * @param array<string, mixed> $context
     */
    private static function contextCategory(array $context): ?int
    {
        $category = $context['category'] ?? null;
        if (is_int($category) && $category > 0) {
            return $category;
        }
        if (is_string($category) && ctype_digit($category) && (int) $category > 0) {
            return (int) $category;
        }

        return null;
    }

    /**
     * @param array<string, mixed>|null $user
     * @param array<string, mixed>|null $context
     */
    private function compute(int $userId, string $cap, ?array $user, ?array $context = null): bool
    {
        // Роль не передана — берём из базы.
        if ($user === null) {
            $row = $this->userQuery->findById($userId);
            if ($row === null) {
                return false;
            }
            $user = $row;
        }

        // Неактивный аккаунт прав не имеет, даже если массив пользователя
        // передали готовым: иначе заблокированный редактор сохранял бы доступ
        // в обход проверки активности.
        if (!$this->userModel->isActive($user)) {
            return false;
        }

        $role = $this->userModel->role($user);

        // Администратору доступно всё, независимо от контекста.
        if ($role === 'admin') {
            return true;
        }

        // Контекст типа: проверяем право именно этого типа. Право типа
        // вычисляется из EntryTypes, и роль должна иметь его в своих capabilities.
        $type = is_array($context) ? ($context['type'] ?? null) : null;
        $type = is_string($type) && $type !== '' ? $type : null;

        $categoryId = is_array($context) ? self::contextCategory($context) : null;
        $caps = self::capabilities()[$role] ?? [];
        $targetCap = $type !== null ? \App\Services\Content\EntryTypes::capability($type) : $cap;

        // Неподтверждённый e-mail не даёт публиковать и вести записи:
        // право на контент действует только после подтверждения почты.
        if (!$this->userModel->isEmailVerified($user) && self::requiresVerifiedEmail($targetCap)) {
            return false;
        }

        // Модератор раздела получает права управления контентом только в своих
        // категориях, если запрошенное право относится к контенту/типу.
        if ($categoryId !== null
            && $this->sectionModerators->isModerator($userId, $categoryId)
            && SectionModerators::covers($targetCap, $type)) {
            return true;
        }

        return in_array($targetCap, $caps, true);
    }

    /**
     * Относится ли возможность к публикации и ведению записей.
     *
     * Для таких прав нужен подтверждённый e-mail: иначе свежий аккаунт
     * с выданным content.create мог бы публиковать статьи без проверки почты.
     */
    private static function requiresVerifiedEmail(string $capability): bool
    {
        if ($capability === 'content.create' || $capability === 'content.edit' || $capability === 'media.upload') {
            return true;
        }

        foreach (\App\Services\Content\EntryTypes::all() as $type => $config) {
            if (\App\Services\Content\EntryTypes::capability($type) === $capability) {
                return true;
            }
        }

        return false;
    }
}
