<?php

declare(strict_types=1);

namespace App\Services\OAuth;

/**
 * Общие помощники встроенных провайдеров: чтение настроек без падений
 * в CLI/тестах без базы.
 */
abstract class AbstractOAuthProvider implements OAuthProvider
{
    protected function setting(string $key, string $default = ''): string
    {
        try {
            return trim((string) \App\Repositories\SettingsLocator::get()->get($key, $default));
        } catch (\Throwable) {
            return $default;
        }
    }

    protected function flag(string $key): bool
    {
        try {
            return \App\Repositories\SettingsLocator::get()->flag($key);
        } catch (\Throwable) {
            return false;
        }
    }

    protected static function codeChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }
}
