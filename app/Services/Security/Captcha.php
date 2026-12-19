<?php

declare(strict_types=1);

namespace App\Services\Security;

/**
 * Капча: Google reCAPTCHA v2 и Яндекс SmartCaptcha.
 *
 * Настройки: captcha.provider (none|recaptcha|smartcaptcha), ключи сайта и секрета,
 * а также флаги captcha.on_register / captcha.on_login / captcha.on_comment / captcha.on_questions / captcha.on_contact.
 */
final class Captcha
{
    public const PROVIDERS = ['none', 'recaptcha', 'smartcaptcha'];

    /** Таймаут запроса к сервису проверки, секунды. */
    private const TIMEOUT = 8;

    public static function provider(): string
    {
        $provider = \App\Repositories\SettingsLocator::get()->value('captcha.provider');

        return in_array($provider, self::PROVIDERS, true) ? $provider : 'none';
    }

    public static function siteKey(): string
    {
        return match (self::provider()) {
            'recaptcha' => \App\Repositories\SettingsLocator::get()->value('captcha.recaptcha_site'),
            'smartcaptcha' => \App\Repositories\SettingsLocator::get()->value('captcha.smartcaptcha_site'),
            default => '',
        };
    }

    public static function secretKey(): string
    {
        return match (self::provider()) {
            'recaptcha' => \App\Repositories\SettingsLocator::get()->value('captcha.recaptcha_secret'),
            'smartcaptcha' => \App\Repositories\SettingsLocator::get()->value('captcha.smartcaptcha_secret'),
            default => '',
        };
    }

    /** Капча настроена целиком (выбран провайдер и заполнены оба ключа). */
    public static function enabled(): bool
    {
        return self::provider() !== 'none' && self::siteKey() !== '' && self::secretKey() !== '';
    }

    /** Включена ли капча для конкретной формы: register, login, comment. */
    public static function enabledFor(string $form): bool
    {
        if (!self::enabled()) {
            return false;
        }

        return match ($form) {
            'register' => \App\Repositories\SettingsLocator::get()->flag('captcha.on_register'),
            'login' => \App\Repositories\SettingsLocator::get()->flag('captcha.on_login'),
            'comment' => \App\Repositories\SettingsLocator::get()->flag('captcha.on_comment'),
            'contact' => \App\Repositories\SettingsLocator::get()->flag('captcha.on_contact'),
            'questions' => \App\Repositories\SettingsLocator::get()->flag('captcha.on_questions'),
            default => false,
        };
    }

    /** Имя поля, в котором браузер присылает токен. */
    public static function fieldName(): string
    {
        return self::provider() === 'smartcaptcha' ? 'smart-token' : 'g-recaptcha-response';
    }

    /** Проверить токен на стороне сервиса. */
    public static function verify(?string $token): bool
    {
        $token = trim((string) $token);
        if ($token === '' || !self::enabled()) {
            return false;
        }

        [$url, $payload] = match (self::provider()) {
            'recaptcha' => [
                'https://www.google.com/recaptcha/api/siteverify',
                ['secret' => self::secretKey(), 'response' => $token],
            ],
            'smartcaptcha' => [
                'https://smartcaptcha.yandexcloud.net/validate',
                ['secret' => self::secretKey(), 'token' => $token],
            ],
            default => ['', []],
        };

        if ($url === '') {
            return false;
        }

        $payload['remoteip'] = $_SERVER['REMOTE_ADDR'] ?? '';
        if (self::provider() === 'smartcaptcha') {
            $payload['ip'] = $payload['remoteip'];
            unset($payload['remoteip']);
        }

        $response = self::post($url, $payload);
        if ($response === null) {
            return false;
        }

        $data = json_decode($response, true);
        if (!is_array($data)) {
            return false;
        }

        return self::provider() === 'smartcaptcha'
            ? (($data['status'] ?? '') === 'ok')
            : (bool) ($data['success'] ?? false);
    }

    /** Разметка виджета для формы. */
    public static function widget(string $form = 'register'): string
    {
        if (!self::enabledFor($form)) {
            return '';
        }

        $key = htmlspecialchars(self::siteKey(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return self::provider() === 'smartcaptcha'
            ? '<script src="https://smartcaptcha.yandexcloud.net/captcha.js" defer></script>'
                . '<div class="smart-captcha mb-3" data-sitekey="' . $key . '"></div>'
            : '<script src="https://www.google.com/recaptcha/api.js" async defer></script>'
                . '<div class="g-recaptcha mb-3" data-sitekey="' . $key . '"></div>';
    }

    /**
     * Домены, которые нужно разрешить в CSP при включённой капче.
     *
     * @return array<string, array<int, string>>
     */
    public static function cspSources(): array
    {
        if (!self::enabled()) {
            return [];
        }

        return match (self::provider()) {
            'smartcaptcha' => [
                'script' => ['https://smartcaptcha.yandexcloud.net'],
                'frame' => ['https://smartcaptcha.yandexcloud.net'],
                'connect' => ['https://smartcaptcha.yandexcloud.net'],
            ],
            'recaptcha' => [
                'script' => ['https://www.google.com/recaptcha/', 'https://www.gstatic.com/recaptcha/'],
                'frame' => ['https://www.google.com/recaptcha/', 'https://recaptcha.google.com/recaptcha/'],
                'connect' => ['https://www.google.com/recaptcha/'],
            ],
            default => [],
        };
    }

    /**
     * POST-запрос; null при сетевой ошибке.
     *
     * @param array<string, scalar> $data
     */
    private static function post(string $url, array $data): ?string
    {
        $body = http_build_query($data);

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                return null;
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_TIMEOUT => self::TIMEOUT,
                CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
            ]);
            $result = curl_exec($ch);
            curl_close($ch);

            return is_string($result) ? $result : null;
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => $body,
                'timeout' => self::TIMEOUT,
            ],
        ]);

        $result = @file_get_contents($url, false, $context);

        return is_string($result) ? $result : null;
    }
}
