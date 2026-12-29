<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Services\Hooks\Hooks;
use App\Bootstrap\BaseContainer;
use App\Services\I18n\TranslatorService;
use App\Services\Security\Gate;

/**
 * Аутентификация читателей: вход/выход через PHP-сессию.
 *
 * В сессии храним: user_id, user_name, user_role, is_banned.
 */
final class AuthService
{
    public const SESSION_ID = 'user_id';

    /** Сессионный маркер: id пользователя, ожидающего второй шаг 2FA. */
    public const SESSION_PENDING_2FA = 'pending_2fa_user_id';

    /** Сессионный маркер: выбрано «Запомнить меня» (долгая жизнь cookie сессии). */
    public const SESSION_REMEMBER = 'remember_me';

    /** Срок жизни сессионной cookie при «Запомнить меня» (секунды: 30 дней). */
    public const REMEMBER_SECONDS = 2592000;

    /**
     * Публичный флаг «сессия долгая». Нужен, чтобы на каждом следующем запросе
     * поднять session.gc_maxlifetime до того, как PHP стартует сессию
     * (см. config/main.php): без этого файл сессии удалялся через 24 минуты.
     */
    public const REMEMBER_FLAG_COOKIE = 'mts_remember';

    /** Отпечаток хеша пароля в сессии: после смены пароля старые сессии перестают действовать. */
    private const SESSION_PASSWORD = 'auth_password_fp';

    /**
     * Текущий пользователь (кэш на запрос) или null.
     *
     * @var array<string, mixed>|null
     */
    private static ?array $current = null;

    /**
     * Текущий авторизованный пользователь без создания сервиса вручную.
     *
     * @return array<string, mixed>|null
     */
    public static function current(): ?array
    {
        return (new self())->user();
    }

    /** Id текущего авторизованного пользователя или null. */
    public static function currentId(): ?int
    {
        return (new self())->id();
    }

    private static bool $loaded = false;

    /** Путь к аватару текущего пользователя (кэш на запрос). */
    private static ?string $avatar = null;

    private static bool $avatarLoaded = false;

    /**
     * Авторизован ли посетитель.
     *
     * Проверяется не только наличие id в сессии, но и сама запись: аккаунт
     * могли удалить или заблокировать, пока сессия жива. Иначе шаблоны получали
     * user = null при check() = true и падали на обращении к его полям.
     */
    public function check(): bool
    {
        return $this->id() !== null && $this->user() !== null;
    }

    public function id(): ?int
    {
        $id = BaseContainer::instance()->appSession()->get(self::SESSION_ID);

        return $id === null ? null : (int) $id;
    }

    /**
     * Получить текущего пользователя (с проверкой базы/бана) или null.
     *
     * @return array<string, mixed>|null
     */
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

        $user = BaseContainer::instance()->userQuery()->findById($id);
        if ($user === null || !BaseContainer::instance()->user()->isActive($user)) {
            return self::$current = null;
        }

        $fingerprint = self::passwordFingerprint($user);
        $stored = (string) BaseContainer::instance()->appSession()->get(self::SESSION_PASSWORD);

        if ($stored !== '' && !hash_equals($stored, $fingerprint)) {
            // Пароль сменили (например, через сброс) — прежняя сессия недействительна.
            $this->logout();

            return self::$current = null;
        }

        if ($stored === '') {
            // Сессия выдана до появления отпечатка: принимаем и запоминаем.
            BaseContainer::instance()->appSession()->set(self::SESSION_PASSWORD, $fingerprint);
        }

        return self::$current = $user;
    }

    /** Запомнить отпечаток пароля в текущей сессии после плановой смены. */
    public function rememberPasswordHash(int $userId): void
    {
        $user = BaseContainer::instance()->userQuery()->findById($userId);
        if ($user !== null) {
            BaseContainer::instance()->appSession()->set(self::SESSION_PASSWORD, self::passwordFingerprint($user));
        }
    }

    /** @param array<string, mixed> $user */
    private static function passwordFingerprint(array $user): string
    {
        return hash('sha256', (string) ($user['password'] ?? ''));
    }

    /**
     * Путь к аватару текущего пользователя (или null).
     *
     * Отдельный запрос, поэтому кэшируется на время запроса: шапка
     * и страница профиля обращаются к нему несколько раз.
     */
    public function avatarPath(): ?string
    {
        if (self::$avatarLoaded) {
            return self::$avatar;
        }
        self::$avatarLoaded = true;

        $id = $this->id();

        return self::$avatar = $id === null ? null : BaseContainer::instance()->userQuery()->avatarPath($id);
    }

    public function isAdmin(): bool
    {
        $user = $this->user();

        return $user !== null && BaseContainer::instance()->user()->isAdmin($user);
    }

    /** Есть ли у текущего пользователя capability (см. config/capabilities.php). */
    public function can(string $cap): bool
    {
        $id = $this->id();

        return $id !== null && Gate::allows($id, $cap, $this->user());
    }

    public function isModerator(): bool
    {
        $user = $this->user();

        return $user !== null && BaseContainer::instance()->user()->isModerator($user);
    }

    /**
     * Войти: проверить учётные данные и установить сессию.
     *
     * @return array{ok:bool, error?:string, need_2fa?:bool}
     */
    public function attempt(string $email, string $password, bool $remember = false): array
    {
        // Запомнить выбор на случай двухшагового входа (2FA): флаг переживает
        // шаги, т.к. применяется в login().
        BaseContainer::instance()->appSession()->set(self::SESSION_REMEMBER, $remember);

        $user = BaseContainer::instance()->userQuery()->findByEmail($email);

        if ($user === null) {
            // Тратим столько же времени, сколько на реальную проверку:
            // иначе по скорости ответа видно, существует ли адрес.
            BaseContainer::instance()->user()->fakePasswordCheck($password);

            return ['ok' => false, 'error' => TranslatorService::instance()->t('auth.bad_credentials')];
        }

        if (!BaseContainer::instance()->user()->verifyPassword($user, $password)) {
            // Совместимость с аккаунтами, созданными старыми HTML-формами:
            // раньше asString() превращал & " < > в сущности до хеширования.
            $legacy = htmlspecialchars($password, ENT_QUOTES, 'UTF-8');
            if ($legacy === $password || !BaseContainer::instance()->user()->verifyPassword($user, $legacy)) {
                return ['ok' => false, 'error' => TranslatorService::instance()->t('auth.bad_credentials')];
            }

            BaseContainer::instance()->user()->setPassword((int) $user['id'], $password);
            $user = BaseContainer::instance()->userQuery()->findById((int) $user['id']) ?? $user;
        }

        // Алгоритм или стоимость хеша могли устареть — переносим на актуальные.
        // Если хеш обновился, перечитываем пользователя: вход сохраняет отпечаток
        // пароля в сессии, и со старым хешем он не совпадёт со следующим запросом.
        if (BaseContainer::instance()->user()->rehashPasswordIfNeeded($user, $password)) {
            $user = BaseContainer::instance()->userQuery()->findById((int) $user['id']) ?? $user;
        }

        if (!BaseContainer::instance()->user()->isActive($user)) {
            return ['ok' => false, 'error' => TranslatorService::instance()->t('auth.account_not_active')];
        }

        if (BaseContainer::instance()->userQuery()->isBanned((int) $user['id'])) {
            return ['ok' => false, 'error' => TranslatorService::instance()->t('auth.account_banned')];
        }

        // 2FA: если пользователь обязан/захочет ввести код — не входим сразу,
        // а запоминаем и ждём второй шаг.
        if ($this->totpRequiredFor($user)) {
            BaseContainer::instance()->appSession()->set(self::SESSION_PENDING_2FA, (int) $user['id']);

            return ['ok' => false, 'need_2fa' => true];
        }

        BaseContainer::instance()->user()->touchLogin((int) $user['id'], $_SERVER['REMOTE_ADDR'] ?? null);
        $this->login($user);

        return ['ok' => true];
    }

    /**
     * Требуется ли пользователю пройти TOTP при входе (включена 2FA и роль разрешена).
     *
     * @param array<string, mixed> $user
     */
    public function totpRequiredFor(array $user): bool
    {
        if (!BaseContainer::instance()->user()->totpEnabled($user)) {
            return false;
        }

        $role = BaseContainer::instance()->user()->role($user);
        $allowed = $this->allowedRoles();

        return in_array($role, $allowed, true);
    }

    /** Роли, для которых 2FA рекомендована (напоминание в профиле). Не блокирует вход.
     *
     * @return array<int, string>
     */
    public function requiredRoles(): array
    {
        return $this->rolesFromSetting('auth.totp_required_roles');
    }

    /** Роли, для которых 2FA активна (из настроек).
     *
     * @return array<int, string>
     */
    public function allowedRoles(): array
    {
        return $this->rolesFromSetting('auth.totp_allowed_roles');
    }

    /**
     * Стоит ли показать пользователю напоминание включить 2FA.
     *
     * @param array<string, mixed> $user
     */
    public function totpRecommended(array $user): bool
    {
        if (BaseContainer::instance()->user()->totpEnabled($user)) {
            return false;
        }

        return in_array(BaseContainer::instance()->user()->role($user), $this->requiredRoles(), true);
    }

    /**
     * Можно ли пользователю включать 2FA: роль в allowed или required.
     *
     * @param array<string, mixed> $user
     */
    public function totpAllowedFor(array $user): bool
    {
        $role = BaseContainer::instance()->user()->role($user);

        return in_array($role, $this->allowedRoles(), true)
            || in_array($role, $this->requiredRoles(), true);
    }

    /** @return array<int, string> */
    private function rolesFromSetting(string $key): array
    {
        return array_values(array_filter(array_map(
            'trim',
            explode(',', (string) \App\Repositories\SettingsLocator::get()->value($key))
        )));
    }

    /**
     * Проверить TOTP-код или recovery-код для пользователя из pending-состояния.
     *
     * @return array{ok:bool, error?:string}
     */
    public function completeTwoFactor(string $code): array
    {
        $id = (int) BaseContainer::instance()->appSession()->get(self::SESSION_PENDING_2FA);
        if ($id <= 0) {
            return ['ok' => false, 'error' => TranslatorService::instance()->t('auth.bad_credentials')];
        }

        $user = BaseContainer::instance()->userQuery()->findById($id);
        if ($user === null || !BaseContainer::instance()->user()->totpEnabled($user)) {
            return ['ok' => false, 'error' => TranslatorService::instance()->t('auth.bad_credentials')];
        }

        $secret = BaseContainer::instance()->user()->totpSecret($user);
        $recovery = BaseContainer::instance()->user()->totpRecovery($user);

        if ($secret !== null) {
            $step = \App\Services\Security\Totp::matchedStep($secret, $code);

            // Код из окна ±1 шаг живёт до 90 секунд: без проверки шага его
            // можно использовать повторно (перехваченный код, повтор запроса).
            if ($step !== null && BaseContainer::instance()->user()->consumeTotpStep($id, $step)) {
                $this->clearPending();
                BaseContainer::instance()->user()->touchLogin($id, $_SERVER['REMOTE_ADDR'] ?? null);
                $this->login($user);

                return ['ok' => true];
            }
        }

        if ($recovery !== []) {
            [$left, $ok] = \App\Services\Security\Totp::verifyAndConsumeRecovery($recovery, $code);
            if ($ok) {
                BaseContainer::instance()->user()->setTotpRecovery($id, $left);
                $this->clearPending();
                BaseContainer::instance()->user()->touchLogin($id, $_SERVER['REMOTE_ADDR'] ?? null);
                $this->login($user);

                return ['ok' => true];
            }
        }

        return ['ok' => false, 'error' => TranslatorService::instance()->t('auth.totp_invalid')];
    }

    /** Есть ли ожидающий второй шаг. */
    public function hasPendingTwoFactor(): bool
    {
        $id = (int) BaseContainer::instance()->appSession()->get(self::SESSION_PENDING_2FA);

        return $id > 0;
    }

    private function clearPending(): void
    {
        BaseContainer::instance()->appSession()->set(self::SESSION_PENDING_2FA, null);
    }

    /**
     * Установить сессию для данного пользователя (без проверки учётных данных).
     *
     * @param array<string, mixed> $user
     */
    public function login(array $user): void
    {
        // Защита от session fixation: новый id при каждом входе.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        BaseContainer::instance()->appSession()->set(self::SESSION_ID, (int) $user['id']);
        BaseContainer::instance()->appSession()->set(self::SESSION_PASSWORD, self::passwordFingerprint($user));
        BaseContainer::instance()->appSession()->set('user_name', (string) $user['username']);
        BaseContainer::instance()->appSession()->set('user_role', BaseContainer::instance()->user()->role($user));
        BaseContainer::instance()->appSession()->set('is_banned', BaseContainer::instance()->userQuery()->isBanned((int) $user['id']));

        // «Запомнить меня»: делаем cookie сессии долгоживущей (переживает
        // закрытие браузера). Флаг мог быть проставлен первым шагом входа.
        if (BaseContainer::instance()->appSession()->get(self::SESSION_REMEMBER)) {
            BaseContainer::instance()->appSession()->set(self::SESSION_REMEMBER, null);
            $this->persistSessionCookie(self::REMEMBER_SECONDS);
        } else {
            // Галочку сняли — снимаем и прошлый долгий вход, иначе сессия
            // останется долгой от предыдущего входа с этого браузера.
            $this->clearRememberFlag();
        }

        self::$loaded = false;
        self::$current = null;
        self::$avatarLoaded = false;
        self::$avatar = null;

        // Если перед входом паролем начинался OAuth-вход, привязываем внешний аккаунт.
        try {
            \App\Services\OAuth\OAuthService::attachPending($user);
        } catch (\Throwable) {
            // Привязка не должна мешать входу.
        }

        // Плагины узнают о входе: и после пароля, и после второго шага 2FA.
        BaseContainer::instance()->hooks()->doAction(Hooks::USER_LOGIN, $user);
    }

    /**
     * Переустановить cookie сессии с заданным сроком жизни (после входа)
     * и поставить флаг «сессия долгая».
     */
    private function persistSessionCookie(int $lifetime): void
    {
        $secure = \App\Services\Security\SessionPolicy::isSecureRequest($_SERVER);

        $name = (string) session_name();
        $id = (string) session_id();

        setcookie($name, $id, [
            'expires' => time() + $lifetime,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        // Значение не секрет: оно лишь разрешает PHP дольше хранить сессию
        // (см. config/main.php). Отдельная кука нужна потому, что по самой
        // сессионной куке нельзя отличить «долгую» от «до закрытия браузера».
        setcookie(self::REMEMBER_FLAG_COOKIE, '1', [
            'expires' => time() + $lifetime,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /** Снять флаг долгой сессии, если он остался от прошлого входа. */
    private function clearRememberFlag(): void
    {
        if (!isset($_COOKIE[self::REMEMBER_FLAG_COOKIE])) {
            return;
        }

        $secure = \App\Services\Security\SessionPolicy::isSecureRequest($_SERVER);

        setcookie(self::REMEMBER_FLAG_COOKIE, '', [
            'expires' => time() - 3600,
            'path' => '/',
            'domain' => '',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        unset($_COOKIE[self::REMEMBER_FLAG_COOKIE]);
    }

    /** Выход: очистить сессию и снять флаг долгого входа. */
    public function logout(): void
    {
        // Id нужен плагинам уже после очистки сессии, поэтому запоминаем заранее.
        $id = (int) BaseContainer::instance()->appSession()->get(self::SESSION_ID);

        $this->clearRememberFlag();
        BaseContainer::instance()->appSession()->clear();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
            $this->persistSessionCookie(0);
        }

        self::$loaded = false;
        self::$current = null;
        self::$avatarLoaded = false;
        self::$avatar = null;

        BaseContainer::instance()->hooks()->doAction(Hooks::USER_LOGOUT, $id);
    }
}
