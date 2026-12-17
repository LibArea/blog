<?php

declare(strict_types=1);

namespace App\Services\OAuth;

/**
 * Вход через VK ID (OAuth 2.1 + PKCE).
 *
 * В настройках приложения VK ID нужен базовый домен и доверенный Redirect URL
 * `/oauth/vk/callback`, а для доступа к почте — право «Почта» и параметр scope=email.
 * Для конфиденциального приложения дополнительно укажите сервисный ключ доступа.
 */
final class VkOAuthProvider extends AbstractOAuthProvider
{
    public const ID = 'vk';

    private const AUTHORIZE_URL = 'https://id.vk.ru/authorize';

    private const TOKEN_URL = 'https://id.vk.ru/oauth2/auth';

    private const USERINFO_URL = 'https://id.vk.ru/oauth2/user_info';

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'settings.oauth_provider_vk';
    }

    public function settings(): array
    {
        return [
            'enabled' => [
                'key' => 'oauth.vk_enabled',
                'type' => 'bool',
                'label' => 'settings.oauth_vk_enabled',
                'help' => 'settings.oauth_vk_enabled_help',
                'placeholder' => '',
                'default' => '0',
            ],
            'client_id' => [
                'key' => 'oauth.vk_client_id',
                'type' => 'string',
                'label' => 'settings.oauth_vk_client_id',
                'help' => 'settings.oauth_vk_client_id_help',
                'placeholder' => 'ID приложения VK ID',
                'default' => '',
            ],
            'service_token' => [
                'key' => 'oauth.vk_service_token',
                'type' => 'string',
                'label' => 'settings.oauth_vk_service_token',
                'help' => 'settings.oauth_vk_service_token_help',
                'placeholder' => 'Сервисный ключ доступа',
                'default' => '',
            ],
        ];
    }

    public function isEnabled(): bool
    {
        return $this->flag('oauth.vk_enabled') && $this->clientId() !== '';
    }

    public function authorizationUrl(string $state, string $redirectUri, string $codeVerifier): string
    {
        $params = [
            'response_type' => 'code',
            'client_id' => $this->clientId(),
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'scope' => 'email',
            'code_challenge' => self::codeChallenge($codeVerifier),
            'code_challenge_method' => 'S256',
        ];

        return self::AUTHORIZE_URL . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public function fetchUser(string $code, string $redirectUri, string $codeVerifier, array $params = []): ?array
    {
        $deviceId = trim((string) ($params['device_id'] ?? ''));
        $state = trim((string) ($params['state'] ?? ''));

        if ($code === '' || $deviceId === '') {
            return null;
        }

        $tokenParams = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $codeVerifier,
            'redirect_uri' => $redirectUri,
            'client_id' => $this->clientId(),
            'device_id' => $deviceId,
            'state' => $state,
        ];
        $serviceToken = $this->setting('oauth.vk_service_token');
        if ($serviceToken !== '') {
            $tokenParams['service_token'] = $serviceToken;
        }

        $token = OAuthHttp::postForm(self::TOKEN_URL, $tokenParams);
        $accessToken = (string) ($token['data']['access_token'] ?? '');
        if (!$token['ok'] || $accessToken === '') {
            OAuthHttp::log('VK ID: token exchange failed: ' . $token['error']);

            return null;
        }

        $info = OAuthHttp::postForm(self::USERINFO_URL, [
            'client_id' => $this->clientId(),
            'access_token' => $accessToken,
        ]);
        if (!$info['ok']) {
            OAuthHttp::log('VK ID: user info failed: ' . $info['error']);

            return null;
        }

        $user = $info['data']['user'] ?? null;
        if (!is_array($user)) {
            return null;
        }

        $id = trim((string) ($user['user_id'] ?? ''));
        if ($id === '') {
            return null;
        }

        $emailRaw = trim((string) ($user['email'] ?? ''));
        $email = $emailRaw !== '' && filter_var($emailRaw, FILTER_VALIDATE_EMAIL) ? mb_strtolower($emailRaw) : null;

        $nameParts = array_filter([
            trim((string) ($user['first_name'] ?? '')),
            trim((string) ($user['last_name'] ?? '')),
        ], static fn (string $part): bool => $part !== '');
        $name = $nameParts !== [] ? implode(' ', $nameParts) : null;

        return [
            'id' => $id,
            'email' => $email,
            // VK ID не отдаёт отдельный признак подтверждения почты: для
            // автосвязывания по email такой адрес не считаем подтверждённым.
            'email_verified' => false,
            'name' => $name,
        ];
    }

    private function clientId(): string
    {
        return $this->setting('oauth.vk_client_id');
    }
}
