<?php

declare(strict_types=1);

namespace App\Services\OAuth;

/**
 * Вход через Яндекс ID (OAuth 2.0 + PKCE).
 *
 * В приложении Яндекс OAuth должны быть включены права «Доступ к адресу
 * электронной почты» и «Доступ к логину, имени и фамилии».
 */
final class YandexOAuthProvider extends AbstractOAuthProvider
{
    public const ID = 'yandex';

    private const AUTHORIZE_URL = 'https://oauth.yandex.ru/authorize';

    private const TOKEN_URL = 'https://oauth.yandex.ru/token';

    private const USERINFO_URL = 'https://login.yandex.ru/info?format=json';

    public function id(): string
    {
        return self::ID;
    }

    public function label(): string
    {
        return 'settings.oauth_provider_yandex';
    }

    public function settings(): array
    {
        return [
            'enabled' => [
                'key' => 'oauth.yandex_enabled',
                'type' => 'bool',
                'label' => 'settings.oauth_yandex_enabled',
                'help' => 'settings.oauth_yandex_enabled_help',
                'placeholder' => '',
                'default' => '0',
            ],
            'client_id' => [
                'key' => 'oauth.yandex_client_id',
                'type' => 'string',
                'label' => 'settings.oauth_yandex_client_id',
                'help' => 'settings.oauth_yandex_client_id_help',
                'placeholder' => 'Client ID приложения',
                'default' => '',
            ],
            'client_secret' => [
                'key' => 'oauth.yandex_client_secret',
                'type' => 'string',
                'label' => 'settings.oauth_yandex_client_secret',
                'help' => 'settings.oauth_yandex_client_secret_help',
                'placeholder' => 'Client secret приложения',
                'default' => '',
            ],
        ];
    }

    public function isEnabled(): bool
    {
        return $this->flag('oauth.yandex_enabled')
            && $this->clientId() !== ''
            && $this->clientSecret() !== '';
    }

    public function authorizationUrl(string $state, string $redirectUri, string $codeVerifier): string
    {
        $params = [
            'response_type' => 'code',
            'client_id' => $this->clientId(),
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'code_challenge' => self::codeChallenge($codeVerifier),
            'code_challenge_method' => 'S256',
        ];

        return self::AUTHORIZE_URL . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    public function fetchUser(string $code, string $redirectUri, string $codeVerifier, array $params = []): ?array
    {
        if ($code === '') {
            return null;
        }

        $token = OAuthHttp::postForm(self::TOKEN_URL, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $this->clientId(),
            'client_secret' => $this->clientSecret(),
            'redirect_uri' => $redirectUri,
            'code_verifier' => $codeVerifier,
        ]);

        $accessToken = (string) ($token['data']['access_token'] ?? '');
        if (!$token['ok'] || $accessToken === '') {
            OAuthHttp::log('Yandex ID: token exchange failed: ' . $token['error']);

            return null;
        }

        $info = OAuthHttp::getJson(self::USERINFO_URL, ['Authorization: OAuth ' . $accessToken]);
        if (!$info['ok']) {
            OAuthHttp::log('Yandex ID: user info failed: ' . $info['error']);

            return null;
        }

        $data = $info['data'];
        $id = trim((string) ($data['id'] ?? ''));
        if ($id === '') {
            return null;
        }

        $emailRaw = trim((string) ($data['default_email'] ?? $data['email'] ?? ''));
        if ($emailRaw === '' && is_array($data['emails'] ?? null)) {
            $emailRaw = trim((string) ($data['emails'][0] ?? ''));
        }
        $email = $emailRaw !== '' && filter_var($emailRaw, FILTER_VALIDATE_EMAIL) ? mb_strtolower($emailRaw) : null;

        $nameRaw = trim((string) ($data['display_name'] ?? $data['real_name'] ?? $data['login'] ?? ''));

        return [
            'id' => $id,
            'email' => $email,
            // Яндекс отдаёт почту только из подтверждённого аккаунта.
            'email_verified' => $email !== null,
            'name' => $nameRaw !== '' ? $nameRaw : null,
        ];
    }

    private function clientId(): string
    {
        return $this->setting('oauth.yandex_client_id');
    }

    private function clientSecret(): string
    {
        return $this->setting('oauth.yandex_client_secret');
    }
}
