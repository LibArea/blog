<?php

declare(strict_types=1);

namespace App\Services\Security;

/**
 * Общий ключ подписи для CSRF-токенов и секретных ссылок.
 *
 * Берётся из APP_KEY (.env). Если переменной нет — создаётся один раз
 * и хранится в storage/keys/app.key, чтобы токены переживали перезапуск.
 */
final class SigningKey
{
    private const MIN_LENGTH = 32;

    private static ?string $key = null;

    public static function get(): string
    {
        if (self::$key !== null) {
            return self::$key;
        }

        $fromEnv = (string) (getenv('APP_KEY') ?: '');
        if (strlen($fromEnv) >= self::MIN_LENGTH) {
            return self::$key = $fromEnv;
        }

        $file = dirname(__DIR__, 3) . '/storage/keys/app.key';

        if (is_file($file)) {
            $stored = trim((string) @file_get_contents($file));
            if (strlen($stored) >= self::MIN_LENGTH) {
                return self::$key = $stored;
            }
        }

        $generated = bin2hex(random_bytes(32));

        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($file, $generated, LOCK_EX);

        return self::$key = $generated;
    }
}
