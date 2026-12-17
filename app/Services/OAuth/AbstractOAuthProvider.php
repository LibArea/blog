<?php

declare(strict_types=1);

namespace App\Services\OAuth;

use App\Models\Settings;

/**
 * Общие помощники встроенных провайдеров: чтение настроек без падений
 * в CLI/тестах без базы.
 */
abstract class AbstractOAuthProvider implements OAuthProvider
{
    protected function setting(string $key, string $default = ''): string
    {
        try {
            return trim((string) Settings::get($key, $default));
        } catch (\Throwable) {
            return $default;
        }
    }

    protected function flag(string $key): bool
    {
        try {
            return Settings::flag($key);
        } catch (\Throwable) {
            return false;
        }
    }

    protected static function codeChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }
}
