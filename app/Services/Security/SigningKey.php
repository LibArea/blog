<?php

declare(strict_types=1);

namespace App\Services\Security;

/**
 * Общий ключ подписи для CSRF-токенов и секретных ссылок.
 *
 * Берётся из APP_KEY (.env). Если переменной нет — создаётся один раз
 * и хранится в storage/keys/app.key, чтобы токены переживали перезапуск.
 *
 * Если сохранить ключ не удалось (нет прав, диск только для чтения), каждый
 * запрос получит новый ключ и все подписи станут недействительными. Такой
 * случай не замалчивается: пишем в лог и сообщаем через persistFailed(),
 * а страница «Состояние» показывает это как ошибку.
 */
final class SigningKey
{
    private const MIN_LENGTH = 32;

    private static ?string $key = null;

    private static bool $persistFailed = false;

    /** Подмена файла ключа — для тестов; null — storage/keys/app.key. */
    private static ?string $fileOverride = null;

    public static function get(): string
    {
        if (self::$key !== null) {
            return self::$key;
        }

        $fromEnv = trim((string) (getenv('APP_KEY') ?: ''));
        if (strlen($fromEnv) >= self::MIN_LENGTH) {
            return self::$key = $fromEnv;
        }

        $file = self::filePath();

        $stored = self::readStored($file);
        if ($stored !== null) {
            return self::$key = $stored;
        }

        $generated = bin2hex(random_bytes(32));

        if (!self::persist($file, $generated)) {
            self::$persistFailed = true;
            self::reportFailure($file);
        }

        return self::$key = $generated;
    }

    /** Удалось ли сохранить сгенерированный ключ на диск. */
    public static function persistFailed(): bool
    {
        return self::$persistFailed;
    }

    /** Подменить путь к файлу ключа (тесты). */
    public static function useFile(?string $file): void
    {
        self::$fileOverride = $file;
        self::$key = null;
        self::$persistFailed = false;
    }

    private static function filePath(): string
    {
        return self::$fileOverride ?? dirname(__DIR__, 3) . '/storage/keys/app.key';
    }

    /** Прочитать ключ из файла; null — файла нет, он нечитаем или испорчен. */
    private static function readStored(string $file): ?string
    {
        if (!is_file($file)) {
            return null;
        }

        $raw = @file_get_contents($file);
        if ($raw === false) {
            self::reportFailure($file, 'key file is not readable');

            return null;
        }

        $stored = trim($raw);

        if (strlen($stored) < self::MIN_LENGTH) {
            self::reportFailure($file, 'key file is too short, regenerating');

            return null;
        }

        return $stored;
    }

    /**
     * Записать ключ атомарно: временный файл рядом, затем rename.
     *
     * Так два параллельных первых запроса не оставят полузаписанный файл:
     * победит один, прочитан будет целый ключ.
     */
    private static function persist(string $file, string $key): bool
    {
        $dir = dirname($file);

        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return false;
        }

        if (!is_writable($dir)) {
            return false;
        }

        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (@file_put_contents($tmp, $key, LOCK_EX) === false) {
            return false;
        }

        @chmod($tmp, 0600);

        if (!@rename($tmp, $file)) {
            @unlink($tmp);

            return false;
        }

        @chmod($file, 0600);

        return true;
    }

    /**
     * Сообщить о проблеме с ключом: error_log сервера и storage/logs/app.log,
     * если туда можно писать.
     */
    private static function reportFailure(string $file, string $reason = 'key file can not be written'): void
    {
        $message = 'SigningKey: ' . $reason . ' (' . $file . '). '
            . 'Set APP_KEY in .env or make storage/keys writable: '
            . 'otherwise CSRF tokens and remember-me cookies break on every request.';

        error_log($message);

        $logDir = (string) (getenv('APP_LOG_DIR') ?: dirname(__DIR__, 3) . '/storage/logs');
        if (is_dir($logDir) && is_writable($logDir)) {
            @file_put_contents(
                $logDir . '/app.log',
                '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL,
                FILE_APPEND
            );
        }
    }
}
