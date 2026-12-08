<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use App\Models\UserQuery;
use App\Services\I18n\TranslatorService;
use Hleb\Base\Container;
use Hleb\Static\Session;

/**
 * Аутентификация читателей: вход/выход через PHP-сессию.
 *
 * В сессии храним: user_id, user_name, user_role, is_banned.
 */
final class AuthService extends Container
{
    public const SESSION_ID = 'user_id';

    /** Текущий пользователь (кэш на запрос) или null. */
    private static ?array $current = null;

    private static bool $loaded = false;

    public function check(): bool
    {
        return Session::get(self::SESSION_ID) !== null;
    }

    public function id(): ?int
    {
        $id = Session::get(self::SESSION_ID);

        return $id === null ? null : (int) $id;
    }

    /** Получить текущего пользователя (с проверкой базы/бана) или null. */
    public function user(): ?array
    {
        if (self::$loaded) {
            return self::$current;
        }
        self::$loaded = true;

        $id = $this->id();
        if ($id === null) {
            return self::$current = null;
        }

        $user = UserQuery::findById($id);
        if ($user === null || !User::isActive($user)) {
            return self::$current = null;
        }

        return self::$current = $user;
    }

    public function isAdmin(): bool
    {
        $user = $this->user();

        return $user !== null && User::isAdmin($user);
    }

    public function isModerator(): bool
    {
        $user = $this->user();

        return $user !== null && User::isModerator($user);
    }

    /**
     * Войти: проверить учётные данные и установить сессию.
     *
     * @return array{ok:bool, error?:string}
     */
    public function attempt(string $email, string $password): array
    {
        $user = UserQuery::findByEmail($email);

        if ($user === null || !User::verifyPassword($user, $password)) {
            return ['ok' => false, 'error' => TranslatorService::instance()->t('auth.bad_credentials')];
        }

        if (!User::isActive($user)) {
            return ['ok' => false, 'error' => TranslatorService::instance()->t('auth.account_not_active')];
        }

        if (UserQuery::isBanned((int) $user['id'])) {
            return ['ok' => false, 'error' => TranslatorService::instance()->t('auth.account_banned')];
        }

        User::touchLogin((int) $user['id'], $_SERVER['REMOTE_ADDR'] ?? null);
        $this->login($user);

        return ['ok' => true];
    }

    /** Установить сессию для данного пользователя (без проверки учётных данных). */
    public function login(array $user): void
    {
        // Защита от session fixation: новый id при каждом входе.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        Session::set(self::SESSION_ID, (int) $user['id']);
        Session::set('user_name', (string) $user['username']);
        Session::set('user_role', User::role($user));
        Session::set('is_banned', UserQuery::isBanned((int) $user['id']));

        self::$loaded = false;
        self::$current = null;
    }

    /** Выход: очистить сессию. */
    public function logout(): void
    {
        Session::clear();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        self::$loaded = false;
        self::$current = null;
    }
}