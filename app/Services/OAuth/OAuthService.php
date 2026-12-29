<?php

declare(strict_types=1);

namespace App\Services\OAuth;

use App\Bootstrap\BaseContainer;
use App\Services\Auth\AccountMailer;
use App\Services\Auth\AuthService;
use App\Services\Hooks\Hooks;
use App\Services\Http\Url;
use App\Services\I18n\TranslatorService;

/**
 * Вход через внешних провайдеров: state/PKCE, привязка аккаунтов и сессия.
 */
final class OAuthService
{
    /** Ожидающий подтверждения вход: провайдер, state, verifier, время и режим привязки. */
    private const PENDING_KEY = 'oauth_pending';

    /** Привязка внешнего аккаунта после входа паролем (email не подтверждён провайдером). */
    private const PENDING_LINK_KEY = 'oauth_pending_link';

    private const STATE_TTL = 900;

    private const LINK_TTL = 1800;

    /**
     * Собрать адрес авторизации и сохранить state/PKCE в сессии.
     */
    public static function startUrl(string $providerId, ?int $linkUserId = null): ?string
    {
        $provider = OAuthRegistry::get($providerId);
        if ($provider === null || !$provider->isEnabled()) {
            return null;
        }

        $state = bin2hex(random_bytes(16));
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');

        BaseContainer::instance()->appSession()->set(self::PENDING_KEY, [
            'provider' => $providerId,
            'state' => $state,
            'verifier' => $verifier,
            'ts' => time(),
            'link_user_id' => $linkUserId !== null && $linkUserId > 0 ? $linkUserId : null,
        ]);

        return $provider->authorizationUrl($state, self::redirectUri($providerId), $verifier);
    }

    public static function redirectUri(string $providerId): string
    {
        return route_absolute('oauth.callback', ['provider' => $providerId]);
    }

    public static function codeChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * Обработать callback провайдера.
     *
     * @param array<string, mixed> $query параметры callback (code, state, device_id, error)
     * @return array{status:string, redirect:string, flash:string, message:string}
     */
    public static function callback(string $providerId, array $query): array
    {
        $t = static fn (string $key, array $params = []): string => TranslatorService::instance()->t($key, $params);
        $provider = OAuthRegistry::get($providerId);

        $pending = BaseContainer::instance()->appSession()->get(self::PENDING_KEY);
        $pending = is_array($pending) ? $pending : null;
        BaseContainer::instance()->appSession()->set(self::PENDING_KEY, null);

        $linkMode = $pending !== null && (int) ($pending['link_user_id'] ?? 0) > 0;
        $errorRedirect = $linkMode ? route('account.index') : route('login');
        $errorFlash = $linkMode ? 'account_error' : 'form';

        if ($provider === null || !$provider->isEnabled()) {
            return self::result('error', $errorRedirect, $errorFlash, $t('oauth.error_disabled'));
        }

        if (trim((string) ($query['error'] ?? '')) !== '') {
            return self::result('error', $errorRedirect, $errorFlash, $t('oauth.error_denied'));
        }

        $state = (string) ($query['state'] ?? '');
        if (!self::validPending($pending, $providerId, $state) || $pending === null) {
            return self::result('error', $errorRedirect, $errorFlash, $t('oauth.error_state'));
        }

        $code = (string) ($query['code'] ?? '');
        if ($code === '') {
            return self::result('error', $errorRedirect, $errorFlash, $t('oauth.error_provider'));
        }

        $identity = $provider->fetchUser(
            $code,
            self::redirectUri($providerId),
            (string) $pending['verifier'],
            [
                'device_id' => (string) ($query['device_id'] ?? ''),
                'state' => $state,
            ]
        );

        if ($identity === null || $identity['id'] === '') {
            return self::result('error', $errorRedirect, $errorFlash, $t('oauth.error_provider'));
        }

        $linkUserId = (int) ($pending['link_user_id'] ?? 0);
        if ($linkUserId > 0) {
            return self::attachToLoggedIn($providerId, $identity, $linkUserId);
        }

        return self::loginOrRegister($provider, $identity);
    }

    /**
     * Привязать отложенную привязку после входа паролем (в т.ч. после 2FA).
     *
     * @param array<string, mixed> $user
     */
    public static function attachPending(array $user): void
    {
        $pending = BaseContainer::instance()->appSession()->get(self::PENDING_LINK_KEY);
        if (!is_array($pending)) {
            return;
        }

        $userId = (int) ($user['id'] ?? 0);
        if ($userId < 1) {
            return;
        }

        $ts = (int) ($pending['ts'] ?? 0);
        if ($ts < time() - self::LINK_TTL) {
            BaseContainer::instance()->appSession()->set(self::PENDING_LINK_KEY, null);

            return;
        }

        if (!array_key_exists('email', $user)) {
            $user = BaseContainer::instance()->userQuery()->findById($userId) ?? $user;
        }

        $providerId = (string) ($pending['provider'] ?? '');
        $providerUserId = (string) ($pending['provider_user_id'] ?? '');
        $email = mb_strtolower(trim((string) ($pending['email'] ?? '')));
        $userEmail = mb_strtolower(trim((string) ($user['email'] ?? '')));

        if ($providerId === '' || $providerUserId === '' || $email === '' || $userEmail !== $email) {
            BaseContainer::instance()->appSession()->set(self::PENDING_LINK_KEY, null);

            return;
        }

        BaseContainer::instance()->appSession()->set(self::PENDING_LINK_KEY, null);

        if (BaseContainer::instance()->oauthIdentity()->link($userId, $providerId, $providerUserId, $email)) {
            BaseContainer::instance()->appSession()->setFlash('account_success', TranslatorService::instance()->t('oauth.linked'));
        }
    }

    /**
     * @param array<string, mixed>|null $pending
     */
    private static function validPending(?array $pending, string $providerId, string $state): bool
    {
        if (!is_array($pending)) {
            return false;
        }

        if ((string) ($pending['provider'] ?? '') !== $providerId) {
            return false;
        }

        $stored = (string) ($pending['state'] ?? '');
        $verifier = (string) ($pending['verifier'] ?? '');
        $ts = (int) ($pending['ts'] ?? 0);

        if ($stored === '' || $verifier === '' || $state === '') {
            return false;
        }

        if ($ts < time() - self::STATE_TTL) {
            return false;
        }

        return hash_equals($stored, $state);
    }

    /**
     * @param array{id:string, email:?string, name:?string, email_verified:bool} $identity
     * @return array{status:string, redirect:string, flash:string, message:string}
     */
    private static function attachToLoggedIn(string $providerId, array $identity, int $userId): array
    {
        $t = static fn (string $key, array $params = []): string => TranslatorService::instance()->t($key, $params);
        $user = BaseContainer::instance()->userQuery()->findById($userId);
        if ($user === null) {
            return self::result('error', route('login'), 'form', $t('oauth.error_account_blocked'));
        }

        $existing = BaseContainer::instance()->oauthIdentity()->findByProvider($providerId, $identity['id']);
        if ($existing !== null) {
            if ((int) $existing['user_id'] !== $userId) {
                return self::result('error', route('account.index'), 'account_error', $t('oauth.error_identity_taken'));
            }

            BaseContainer::instance()->oauthIdentity()->touchLogin((int) $existing['id']);

            return self::result('ok', route('account.index'), 'account_success', $t('oauth.already_linked'));
        }

        if (!BaseContainer::instance()->oauthIdentity()->link($userId, $providerId, $identity['id'], $identity['email'])) {
            return self::result('error', route('account.index'), 'account_error', $t('oauth.error_generic'));
        }

        $row = BaseContainer::instance()->oauthIdentity()->findForUser($userId, $providerId);
        if ($row !== null) {
            BaseContainer::instance()->oauthIdentity()->touchLogin((int) $row['id']);
        }

        return self::result('ok', route('account.index'), 'account_success', $t('oauth.linked'));
    }

    /**
     * @param array{id:string, email:?string, name:?string, email_verified:bool} $identity
     * @return array{status:string, redirect:string, flash:string, message:string}
     */
    private static function loginOrRegister(OAuthProvider $provider, array $identity): array
    {
        $t = static fn (string $key, array $params = []): string => TranslatorService::instance()->t($key, $params);
        $providerId = $provider->id();

        $existing = BaseContainer::instance()->oauthIdentity()->findByProvider($providerId, $identity['id']);
        if ($existing !== null) {
            $user = BaseContainer::instance()->userQuery()->findById((int) $existing['user_id']);
            if ($user === null) {
                return self::result('error', route('login'), 'form', $t('oauth.error_account_blocked'));
            }

            return self::loginUser($user, (int) $existing['id']);
        }

        $email = $identity['email'];
        if ($email === null || trim($email) === '') {
            return self::result('error', route('login'), 'form', $t('oauth.error_no_email'));
        }

        $user = BaseContainer::instance()->userQuery()->findByEmail($email);
        if ($user !== null) {
            if (!$identity['email_verified']) {
                BaseContainer::instance()->appSession()->set(self::PENDING_LINK_KEY, [
                    'provider' => $providerId,
                    'provider_user_id' => $identity['id'],
                    'email' => $email,
                    'ts' => time(),
                ]);

                return self::result(
                    'error',
                    route('login'),
                    'form',
                    $t('oauth.pending_login', ['provider' => $t($provider->label())])
                );
            }

            if (!BaseContainer::instance()->user()->isActive($user) || BaseContainer::instance()->userQuery()->isBanned((int) $user['id'])) {
                return self::result('error', route('login'), 'form', $t('oauth.error_account_blocked'));
            }

            if (!BaseContainer::instance()->oauthIdentity()->link((int) $user['id'], $providerId, $identity['id'], $email)) {
                return self::result('error', route('login'), 'form', $t('oauth.error_identity_taken'));
            }

            $row = BaseContainer::instance()->oauthIdentity()->findByProvider($providerId, $identity['id']);

            return self::loginUser($user, $row !== null ? (int) $row['id'] : null);
        }

        if (!(bool) \App\Repositories\SettingsLocator::get()->get('site.registration_enabled', true)) {
            return self::result('error', route('login'), 'form', $t('oauth.error_registration_disabled'));
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return self::result('error', route('login'), 'form', $t('oauth.error_email_invalid'));
        }

        if (BaseContainer::instance()->userQuery()->emailExists($email)) {
            return self::result('error', route('login'), 'form', $t('oauth.error_email_taken'));
        }

        $username = self::uniqueUsername($identity['name'], $email);
        $password = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT) ?: '';

        try {
            $userId = (int) BaseContainer::instance()->database()->transaction(static function () use ($username, $email, $password, $providerId, $identity, $provider): int {
                $id = BaseContainer::instance()->user()->create([
                    'username' => $username,
                    'email' => $email,
                    'password' => $password,
                    'role' => 'user',
                    'is_active' => 1,
                    'registered_via' => mb_substr($provider->id(), 0, 20),
                    'email_verified' => $identity['email_verified'] ? 1 : 0,
                ]);

                if (!BaseContainer::instance()->oauthIdentity()->link($id, $providerId, $identity['id'], $email)) {
                    throw new \RuntimeException('Не удалось привязать внешний аккаунт.');
                }

                return $id;
            });
        } catch (\Throwable $e) {
            OAuthHttp::log($providerId . ': registration failed: ' . $e->getMessage());

            return self::result('error', route('login'), 'form', $t('oauth.error_generic'));
        }

        $newUser = BaseContainer::instance()->userQuery()->findById($userId);
        if ($newUser === null) {
            return self::result('error', route('login'), 'form', $t('oauth.error_generic'));
        }

        if (!$identity['email_verified']) {
            try {
                $token = BaseContainer::instance()->user()->issueEmailVerification($userId);
                (new AccountMailer())->sendVerification($userId, $email, $username, $token);
            } catch (\Throwable) {
                // Письмо не должно мешать входу.
            }
        }

        $row = BaseContainer::instance()->oauthIdentity()->findByProvider($providerId, $identity['id']);

        $result = self::loginUser($newUser, $row !== null ? (int) $row['id'] : null);
        if ($result['status'] === 'ok') {
            BaseContainer::instance()->hooks()->doAction(Hooks::USER_REGISTERED, $userId, $email, $username);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $user
     * @return array{status:string, redirect:string, flash:string, message:string}
     */
    private static function loginUser(array $user, ?int $identityId): array
    {
        $t = static fn (string $key, array $params = []): string => TranslatorService::instance()->t($key, $params);
        $userId = (int) ($user['id'] ?? 0);

        if ($userId < 1 || !BaseContainer::instance()->user()->isActive($user) || BaseContainer::instance()->userQuery()->isBanned($userId)) {
            return self::result('error', route('login'), 'form', $t('oauth.error_account_blocked'));
        }

        $auth = BaseContainer::instance()->auth();
        if ($auth->totpRequiredFor($user)) {
            BaseContainer::instance()->appSession()->set(AuthService::SESSION_PENDING_2FA, $userId);

            return self::result('need_2fa', route('login.2fa'), '', '');
        }

        if ($identityId !== null) {
            BaseContainer::instance()->oauthIdentity()->touchLogin($identityId);
        }
        BaseContainer::instance()->user()->touchLogin($userId, $_SERVER['REMOTE_ADDR'] ?? null);
        $auth->login($user);

        return self::result('ok', route('account.index'), '', '');
    }

    private static function uniqueUsername(?string $name, string $email): string
    {
        $source = trim((string) $name);
        if ($source === '') {
            $local = strstr($email, '@', true);
            $source = is_string($local) && $local !== '' ? $local : 'user';
        }

        $slug = \App\Models\Entry::makeSlug($source);
        if (mb_strlen($slug) < 3) {
            $slug .= '-user';
        }
        $base = mb_substr($slug, 0, 45);

        $candidate = $base;
        $suffix = 0;
        while (BaseContainer::instance()->userQuery()->usernameExists($candidate)) {
            $suffix++;
            $candidate = $base . $suffix;
        }

        return $candidate;
    }

    /**
     * @return array{status:string, redirect:string, flash:string, message:string}
     */
    private static function result(string $status, string $redirect, string $flash, string $message): array
    {
        return [
            'status' => $status,
            'redirect' => $redirect,
            'flash' => $flash,
            'message' => $message,
        ];
    }
}
